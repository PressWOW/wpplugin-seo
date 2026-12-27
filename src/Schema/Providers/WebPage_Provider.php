<?php
/**
 * WebPage graph node provider.
 *
 * @package PressWOW\SEO\Schema\Providers
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Schema\Providers;

use PressWOW\SEO\Contracts\Graph_Node_Provider;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Singular_Schema_Snapshot;
use PressWOW\SEO\Schema\Site_Entity;
use PressWOW\SEO\Schema\Translation_Relationship_Builder;

/**
 * Emits the single page node (WebPage / CollectionPage / ProfilePage) for the
 * current request, plus a primary ImageObject node when the page has a
 * representative image.
 *
 * The page node is the hub of the per-page graph: WebSite, BreadcrumbList,
 * Person and rich-type nodes all link to or from it.
 */
final class WebPage_Provider implements Graph_Node_Provider {

	private ?Translation_Relationship_Builder $translation_relationship_builder;

	public function __construct(
		?Language_Provider_Interface $language_provider = null,
	) {
		$this->translation_relationship_builder = null !== $language_provider
		? new Translation_Relationship_Builder( $language_provider )
		: null;
	}

	/**
	 * Provide the page node (and its primary ImageObject) for this request.
	 *
	 * @param Schema_Context $context Current request context.
	 * @return array<int, array<string, mixed>>
	 */
	public function provide_nodes( Schema_Context $context ): array {
		if ( $context->is_404() ) {
			return array();
		}

		$home = $context->get_home_url();
		$page = $context->get_canonical_url();

		if ( '' === $page ) {
			return array();
		}

		$type = $this->resolve_type( $context );

		$node = array(
			'@type'      => $type,
			'@id'        => Schema_Ids::webpage( $page ),
			'url'        => $page,
			'isPartOf'   => Schema_Ids::ref( Schema_Ids::website( $home ) ),
			'inLanguage' => $context->get_locale(),
		);

		$name = $this->resolve_name( $context );
		if ( '' !== $name ) {
			$node['name'] = $name;
		}

		if ( ! $context->is_front_page() ) {
			$node['breadcrumb'] = Schema_Ids::ref( Schema_Ids::breadcrumb( $page ) );
		}

		$nodes = array();

		// Singular metadata.
		if ( $context->is_singular() && null !== $context->get_post() ) {
			$post     = $context->get_post();
			$snapshot = $context->get_singular_snapshot();
			if ( null === $snapshot ) {
				return array();
			}

			$published = $snapshot->get_published_date();
			if ( '' !== $published ) {
				$node['datePublished'] = $published;
			}

			$modified = $snapshot->get_modified_date();
			if ( '' !== $modified ) {
				$node['dateModified'] = $modified;
			}

			$description = $snapshot->get_webpage_description();
			if ( '' !== $description ) {
				$node['description'] = $description;
			}

			$image_node = $this->build_primary_image( $context, $snapshot );
			if ( array() !== $image_node ) {
				$image_id                   = $image_node['@id'];
				$node['primaryImageOfPage'] = Schema_Ids::ref( $image_id );
				$node['image']              = Schema_Ids::ref( $image_id );
				$nodes[]                    = $image_node;
			}

			if ( null !== $this->translation_relationship_builder ) {
				$node = array_merge(
					$node,
					$this->translation_relationship_builder->build_for_post(
						$post->ID,
						$post->post_type,
						'webpage'
					)
				);
			}
		}

		// ProfilePage (author archive).
		if ( 'ProfilePage' === $type && null !== $context->get_author() ) {
			$author     = $context->get_author();
			$author_url = get_author_posts_url( $author->ID );

			$node['mainEntity'] = Schema_Ids::ref( Schema_Ids::person_author( $author_url ) );

			$profile_dates = $this->build_profile_dates( $author->ID );
			$node          = array_merge( $node, $profile_dates );
		}

		// WebPage / CollectionPage / ProfilePage node comes first, then images.
		array_unshift( $nodes, $node );

		// Blog node on the posts index, linking the recent posts.
		if ( $context->is_home() ) {
			$nodes[] = $this->build_blog_node( $context );
		}

		return $nodes;
	}

	/**
	 * Build the Blog node for the posts index.
	 *
	 * Links the WebSite and current WebPage, and lists recent posts under
	 * `blogPost` (superseding the deprecated `blogPosts`).
	 *
	 * @param Schema_Context $context Current request context.
	 * @return array<string, mixed>
	 */
	private function build_blog_node( Schema_Context $context ): array {
		$home = $context->get_home_url();
		$page = $context->get_canonical_url();

		$node = array(
			'@type'            => 'Blog',
			'@id'              => Schema_Ids::node( $page, 'blog' ),
			'isPartOf'         => Schema_Ids::ref( Schema_Ids::website( $home ) ),
			'mainEntityOfPage' => Schema_Ids::ref( Schema_Ids::webpage( $page ) ),
			'name'             => (string) get_bloginfo( 'name' ),
			'inLanguage'       => $context->get_locale(),
			'publisher'        => Site_Entity::ref( $home ),
		);

		$description = (string) get_bloginfo( 'description' );
		if ( '' !== $description ) {
			$node['description'] = $description;
		}

		$recent = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => 10,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		$blog_posts      = array();
		$latest_modified = '';
		foreach ( $recent as $recent_id ) {
			$permalink = (string) get_permalink( (int) $recent_id );
			if ( '' === $permalink ) {
				continue;
			}

			$blog_posts[] = Schema_Ids::ref( Schema_Ids::node( $permalink, 'article' ) );

			$modified = (string) get_the_modified_date( 'c', (int) $recent_id );
			if ( $modified > $latest_modified ) {
				$latest_modified = $modified;
			}
		}

		if ( array() !== $blog_posts ) {
			$node['blogPost'] = $blog_posts;
		}
		if ( '' !== $latest_modified ) {
			$node['dateModified'] = $latest_modified;
		}

		return $node;
	}

	/**
	 * Resolve the page node `@type` for the current context.
	 *
	 * @param Schema_Context $context Current request context.
	 * @return string
	 */
	private function resolve_type( Schema_Context $context ): string {
		if ( $context->is_author() ) {
			return 'ProfilePage';
		}

		if ( $context->is_home() || $context->is_archive() ) {
			return 'CollectionPage';
		}

		return 'WebPage';
	}

	/**
	 * Resolve a sensible page title for the node `name`.
	 *
	 * @param Schema_Context $context Current request context.
	 * @return string
	 */
	private function resolve_name( Schema_Context $context ): string {
		if ( $context->is_front_page() ) {
			$name = (string) get_bloginfo( 'name' );
			return '' !== $name ? $name : (string) wp_parse_url( $context->get_home_url(), PHP_URL_HOST );
		}

		if ( $context->is_singular() && null !== $context->get_post() ) {
			$snapshot = $context->get_singular_snapshot();
			$title    = null !== $snapshot ? wp_strip_all_tags( $snapshot->get_title() ) : '';
			return '' !== $title ? $title : (string) get_bloginfo( 'name' );
		}

		if ( $context->is_author() && null !== $context->get_author() ) {
			return (string) $context->get_author()->display_name;
		}

		if ( $context->is_archive() || $context->is_home() ) {
			$title = wp_strip_all_tags( get_the_archive_title() );

			if ( '' !== $title ) {
				return $title;
			}

			$term = $context->get_term();
			if ( null !== $term ) {
				return (string) $term->name;
			}

			$post_type = $context->get_post_type();
			if ( '' !== $post_type ) {
				$object = get_post_type_object( $post_type );
				if ( null !== $object ) {
					return (string) $object->labels->name;
				}
			}
		}

		return (string) get_bloginfo( 'name' );
	}

	/**
	 * Build the primary ImageObject node from the post featured image.
	 *
	 * @param Schema_Context            $context  Current request context.
	 * @param Singular_Schema_Snapshot $snapshot Shared singular input.
	 * @return array<string, mixed> Empty array when no representative image.
	 */
	private function build_primary_image( Schema_Context $context, Singular_Schema_Snapshot $snapshot ): array {
		if ( ! $snapshot->has_primary_image() ) {
			return array();
		}

		$url = $snapshot->get_primary_image_url();
		if ( '' === $url ) {
			return array();
		}

		$page = $context->get_canonical_url();

		$node = array(
			'@type'      => 'ImageObject',
			'@id'        => Schema_Ids::primary_image( $page ),
			'url'        => $url,
			'contentUrl' => $url,
		);

		$meta   = $snapshot->get_primary_image_metadata();
		$width  = (int) ( $meta['width'] ?? 0 );
		$height = (int) ( $meta['height'] ?? 0 );
		if ( $width > 0 ) {
			$node['width'] = $width;
		}
		if ( $height > 0 ) {
			$node['height'] = $height;
		}

		$caption = $snapshot->get_primary_image_caption();
		if ( '' !== $caption ) {
			$node['caption'] = $caption;
		}

		return $node;
	}

	/**
	 * Build `dateCreated` / `dateModified` from the author's post range.
	 *
	 * @param int $user_id Author user id.
	 * @return array<string, string>
	 */
	private function build_profile_dates( int $user_id ): array {
		$dates = array();

		$oldest = get_posts(
			array(
				'author'         => $user_id,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'orderby'        => 'date',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		if ( ! empty( $oldest ) ) {
			$created = get_the_date( 'c', (int) $oldest[0] );
			if ( is_string( $created ) && '' !== $created ) {
				$dates['dateCreated'] = $created;
			}
		}

		$newest = get_posts(
			array(
				'author'         => $user_id,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		if ( ! empty( $newest ) ) {
			$modified = get_the_modified_date( 'c', (int) $newest[0] );
			if ( is_string( $modified ) && '' !== $modified ) {
				$dates['dateModified'] = $modified;
			}
		}

		return $dates;
	}
}
