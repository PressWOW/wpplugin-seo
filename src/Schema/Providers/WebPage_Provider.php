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
use PressWOW\SEO\Schema\Schema_Nodes;
use PressWOW\SEO\Schema\Site_Entity;
use PressWOW\SEO\Schema\Translation_Relationship_Builder;

/**
 * Emits the page node (WebPage / CollectionPage / ProfilePage), primary ImageObject,
 * and Blog node for the current request.
 */
final class WebPage_Provider implements Graph_Node_Provider {

	public function __construct(
		private ?Language_Provider_Interface $language_provider = null,
	) {}

	/** @return array<int, array<string, mixed>> */
	public function provide_nodes( Schema_Context $context ): array {
		if ( $context->is_404() ) {
			return array();
		}

		$home = $context->get_home_url();
		$page = $context->get_canonical_url();
		if ( '' === $page ) {
			return array();
		}

		$type = $context->is_author() ? 'ProfilePage' : ( $context->is_home() || $context->is_archive() ? 'CollectionPage' : 'WebPage' );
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

		if ( $context->is_singular() && null !== $context->get_post() ) {
			$post     = $context->get_post();
			$snapshot = $context->get_singular_snapshot();
			if ( null === $snapshot ) {
				return array();
			}

			foreach (
				array(
					'datePublished' => $snapshot->get_published_date(),
					'dateModified'  => $snapshot->get_modified_date(),
					'description'   => $snapshot->get_webpage_description(),
				) as $prop => $value
			) {
				if ( '' !== $value ) {
					$node[ $prop ] = $value;
				}
			}

			if ( $snapshot->has_primary_image() ) {
				$url = $snapshot->get_primary_image_url();
				if ( '' !== $url ) {
					$image_id                   = Schema_Ids::primary_image( $page );
					$image_ref                  = Schema_Ids::ref( $image_id );
					$node['primaryImageOfPage'] = $image_ref;
					$node['image']              = $image_ref;
					$nodes[]                    = Schema_Nodes::image_object(
						$image_id,
						$url,
						$snapshot->get_primary_image_metadata(),
						$snapshot->get_primary_image_caption()
					);
				}
			}

			$node = array_merge( $node, $this->resolve_translations( $context, $post ) );
		}

		if ( 'ProfilePage' === $type && null !== $context->get_author() ) {
			$author             = $context->get_author();
			$node['mainEntity'] = Schema_Ids::ref( Schema_Ids::person_author( get_author_posts_url( $author->ID ) ) );
			$node               = array_merge( $node, $this->build_profile_dates( $author->ID ) );
		}

		array_unshift( $nodes, $node );

		if ( $context->is_home() ) {
			$nodes[] = $this->build_blog_node( $context );
		}

		return $nodes;
	}

	/** @return array<string, array{'@id': string}|array<int, array{'@id': string}>> */
	private function resolve_translations( Schema_Context $context, \WP_Post $post ): array {
		if ( null === $this->language_provider ) {
			return array();
		}

		if ( $this->language_provider === $context->get_language_provider() ) {
			return $context->get_translation_relationships( 'webpage' );
		}

		return ( new Translation_Relationship_Builder( $this->language_provider ) )->build_for_post( $post->ID, $post->post_type, 'webpage' );
	}

	/** @return array<string, mixed> */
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

		$blog_posts      = array();
		$latest_modified = '';

		foreach ( $this->get_recent_blog_posts( $context ) as $recent_post ) {
			$permalink = (string) get_permalink( $recent_post );
			if ( '' === $permalink ) {
				continue;
			}

			$blog_posts[] = Schema_Ids::ref( Schema_Ids::node( $permalink, 'article' ) );

			$modified = (string) get_the_modified_date( 'c', $recent_post );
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

	/** @return array<int, \WP_Post> */
	private function get_recent_blog_posts( Schema_Context $context ): array {
		global $wp_query;

		if ( ! $context->is_paged()
			&& $wp_query instanceof \WP_Query
			&& ! empty( $wp_query->posts )
			&& ( count( $wp_query->posts ) >= 10 || (int) $wp_query->max_num_pages <= 1 )
		) {
			$reusable = array();
			$all_ok   = true;

			foreach ( array_slice( $wp_query->posts, 0, 10 ) as $item ) {
				if ( $item instanceof \WP_Post && 'post' === $item->post_type && 'publish' === $item->post_status ) {
					$reusable[] = $item;
				} else {
					$all_ok = false;
					break;
				}
			}

			if ( $all_ok && array() !== $reusable ) {
				return $reusable;
			}
		}

		$posts = get_posts(
			array(
				'post_type'              => 'post',
				'post_status'            => 'publish',
				'posts_per_page'         => 10,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return array_values( array_filter( $posts, static fn( mixed $p ): bool => $p instanceof \WP_Post ) );
	}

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
			if ( null !== $context->get_term() ) {
				return (string) $context->get_term()->name;
			}
			$object = '' !== $context->get_post_type() ? get_post_type_object( $context->get_post_type() ) : null;
			if ( null !== $object ) {
				return (string) $object->labels->name;
			}
		}

		return (string) get_bloginfo( 'name' );
	}

	/** @return array<string, string> */
	private function build_profile_dates( int $user_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Single aggregate query replacing 4 post queries on author archive.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT MIN(NULLIF(post_date_gmt, '0000-00-00 00:00:00')) AS min_date, MAX(NULLIF(post_modified_gmt, '0000-00-00 00:00:00')) AS max_modified
				FROM {$wpdb->posts}
				WHERE post_author = %d AND post_type = 'post' AND post_status = 'publish'",
				$user_id
			)
		);

		if ( ! is_object( $row ) ) {
			return array();
		}

		$tz         = wp_timezone();
		$utc        = new \DateTimeZone( 'UTC' );
		$format_gmt = static function ( mixed $gmt ) use ( $tz, $utc ): string {
			if ( ! is_string( $gmt ) || '' === $gmt || '0000-00-00 00:00:00' === $gmt ) {
				return '';
			}
			$dt = date_create_immutable( $gmt, $utc );

			return false !== $dt ? $dt->setTimezone( $tz )->format( 'c' ) : '';
		};

		$dates = array();
		foreach (
			array(
				'dateCreated'  => $row->min_date ?? null,
				'dateModified' => $row->max_modified ?? null,
			) as $prop => $raw
		) {
			$formatted = $format_gmt( $raw );
			if ( '' !== $formatted ) {
				$dates[ $prop ] = $formatted;
			}
		}

		return $dates;
	}
}
