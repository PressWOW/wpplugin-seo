<?php
/**
 * Article Schema feature.
 *
 * @package PressWOW\SEO\Features\SchemaArticle
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\SchemaArticle;

use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Graph_Node_Provider;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\SchemaPost\Feature as Schema_Post_Feature;
use PressWOW\SEO\Features\Settings_UI;
use PressWOW\SEO\Options\Settings_Repository;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Singular_Schema_Snapshot;
use PressWOW\SEO\Schema\Site_Entity;
use PressWOW\SEO\Schema\Translation_Relationship_Builder;

/**
 * Outputs Article, BlogPosting, or NewsArticle JSON-LD nodes based on post type settings.
 */
class Feature implements Feature_Interface, Graph_Node_Provider, Settings_Feature_Interface {

	/** @var array<string, string> */
	private const ARTICLE_TYPE_LABELS = array(
		'none'        => 'None',
		'Article'     => 'Article',
		'BlogPosting' => 'Blog Post',
		'NewsArticle' => 'News Article',
	);

	private ?Schema_Post_Feature $schema_post = null;
	private ?Graph_Collector $graph_collector = null;

	public function __construct( private Language_Provider_Interface $language_provider ) {}

	public function set_schema_post_feature( Schema_Post_Feature $feature ): void {
		$this->schema_post = $feature;
	}

	public function set_graph_collector( Graph_Collector $collector ): void {
		$this->graph_collector = $collector;
	}

	public function get_name(): string {
		return __( 'Schema Types', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Control which schema types are available, which defaults apply to WordPress post types, and how article and author schema are handled.', 'presswow-seo' );
	}

	public function register_hooks(): void {
		if ( ! is_admin() && null !== $this->graph_collector ) {
			$this->graph_collector->register_provider( $this, 50 );
		}
	}

	/** @return array<int, array<string, mixed>> */
	public function provide_nodes( Schema_Context $context ): array {
		$post         = $context->is_singular() ? $context->get_post() : null;
		$snapshot     = null !== $post ? $context->get_singular_snapshot() : null;
		$post_type    = $context->get_post_type();
		$article_type = null !== $snapshot ? $this->get_article_type( '' !== $post_type ? $post_type : 'post' ) : 'none';
		if ( null === $post || null === $snapshot || 'none' === $article_type ) {
			return array();
		}

		$page       = $context->get_canonical_url();
		$webpage_id = Schema_Ids::webpage( $page );
		$categories = get_the_category( $post->ID );
		$tags       = get_the_tags( $post->ID );
		$word_count = (int) preg_match_all( '/\p{L}[\p{L}\p{N}\'-]*/u', wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ) );
		$comments   = (int) get_comments_number( $post );

		$node = array(
			'@type'            => $article_type,
			'@id'              => Schema_Ids::node( $page, 'article' ),
			'headline'         => $snapshot->get_title(),
			'datePublished'    => $snapshot->get_published_date(),
			'dateModified'     => $snapshot->get_modified_date(),
			'isPartOf'         => Schema_Ids::ref( $webpage_id ),
			'mainEntityOfPage' => Schema_Ids::ref( $webpage_id ),
			'publisher'        => Site_Entity::ref( $context->get_home_url() ),
			'inLanguage'       => $context->get_locale(),
			'url'              => $page,
		);

		$optional = array(
			'author'         => $this->get_article_author( $post, $article_type, $page, $snapshot ),
			'image'          => $snapshot->has_article_image() ? Schema_Ids::ref( Schema_Ids::primary_image( $page ) ) : null,
			'description'    => $snapshot->get_article_description(),
			'articleSection' => ! empty( $categories ) ? (string) $categories[0]->name : '',
			'keywords'       => ( is_array( $tags ) && array() !== $tags ) ? implode( ', ', array_map( static fn( \WP_Term $t ): string => $t->name, $tags ) ) : '',
			'wordCount'      => $word_count > 0 ? $word_count : null,
			'commentCount'   => $comments > 0 ? $comments : null,
		);
		foreach ( $optional as $key => $val ) {
			if ( null !== $val && '' !== $val ) {
				$node[ $key ] = $val;
			}
		}

		return array( array_merge( $node, $this->resolve_translations( $context, $post ) ) );
	}

	private function get_article_type( string $post_type ): string {
		$value = Settings_Repository::shared()->string( "pwseo_schema_article_{$post_type}", 'post' === $post_type ? 'BlogPosting' : 'none' );

		return isset( self::ARTICLE_TYPE_LABELS[ $value ] ) ? $value : 'none';
	}

	/** @return array<string, mixed>|null */
	private function get_article_author( \WP_Post $post, string $article_type, string $page, Singular_Schema_Snapshot $snapshot ): ?array {
		$source = $this->schema_post?->resolve_author_source( $post->ID, $article_type ) ?? 'user';
		if ( 'user' === $source ) {
			return get_the_author_meta( 'display_name', (int) $post->post_author )
			? Schema_Ids::ref( Schema_Ids::person_author( $snapshot->get_author_posts_url() ) )
			: null;
		}

		$author = $this->schema_post->get_resolved_author( $post->ID, $article_type )['author'];
		if ( ! is_array( $author ) ) {
			return null;
		}
		if ( 'custom' === $source ) {
			$author['@id'] = Schema_Ids::node( $page, 'author' );
		}

		return $author;
	}

	/** @return array<string, array{'@id': string}|array<int, array{'@id': string}>> */
	private function resolve_translations( Schema_Context $context, \WP_Post $post ): array {
		if ( $this->language_provider === $context->get_language_provider() ) {
			return $context->get_translation_relationships( 'article' );
		}

		return ( new Translation_Relationship_Builder( $this->language_provider ) )->build_for_post( $post->ID, $post->post_type, 'article' );
	}

	public function render_settings(): void {
		if ( null !== $this->schema_post ) {
			$this->schema_post->render_schema_type_settings();
			echo '<hr class="pwseo-divider">';
		}

		$rows = array();
		foreach ( Settings_UI::public_content_post_types( 'objects' ) as $pt ) {
			if ( $pt instanceof \WP_Post_Type ) {
				$rows[ $pt->name ] = (string) $pt->labels->singular_name;
			}
		}

		Settings_UI::section( __( 'Article Types', 'presswow-seo' ), false );
		Settings_UI::override_table(
			__( 'Post Type Assignment', 'presswow-seo' ),
			__( 'Choose the Article-family schema for each WordPress post type, such as BlogPosting or NewsArticle. Select None when a post type should not output article schema.', 'presswow-seo' ),
			'pwseo_schema_article_',
			$rows,
			self::ARTICLE_TYPE_LABELS,
			fn( string $pt ): string => $this->get_article_type( $pt )
		);

		if ( null !== $this->schema_post ) {
			echo '<hr class="pwseo-divider">';
			$this->schema_post->render_author_settings();
		}
	}

	/** @param array<string, mixed> $post_data */
	public function save_settings( array $post_data ): void {
		$repo = Settings_Repository::shared();
		foreach ( Settings_UI::public_content_post_types( 'names' ) as $pt ) {
			$key   = "pwseo_schema_article_{$pt}";
			$value = is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : 'none';
			$repo->update( $key, isset( self::ARTICLE_TYPE_LABELS[ $value ] ) ? $value : 'none' );
		}

		$this->schema_post?->save_settings( $post_data );
	}
}
