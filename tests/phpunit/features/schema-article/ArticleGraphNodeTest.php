<?php
/**
 * Article graph-node provider integration tests.
 *
 * Verifies the schema-article Feature contributes a correctly linked Article
 * node to the unified JSON-LD @graph (Phase 0 design).
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Features\SchemaArticle\Feature as Schema_Article_Feature;
use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;

final class ArticleGraphNodeTest extends WP_UnitTestCase {

	private function make_language_provider( string $current = 'en' ): Language_Provider_Interface {
		return new class( $current ) extends Null_Provider {
			public function __construct( private string $current ) {}

			public function get_active_languages(): array {
				return array( $this->current );
			}

			public function get_current_language(): string {
				return $this->current;
			}

			public function get_default_language(): string {
				return $this->current;
			}
		};
	}

	/**
	 * Make a content-language provider with explicit translation membership.
	 *
	 * @param string             $mode             Post-type mode.
	 * @param string             $current_language Current post language.
	 * @param array<string, int> $translations     Language-to-post map.
	 * @param array<int, string> $exact_urls       Exact URLs keyed by post identifier.
	 * @return Language_Provider_Interface
	 */
	private function make_content_language_provider(
		string $mode,
		string $current_language,
		array $translations,
		array $exact_urls
	): Language_Provider_Interface {
		return new class( $mode, $current_language, $translations, $exact_urls ) implements Language_Provider_Interface {
			/**
			 * @param array<string, int> $translations Translation map.
			 * @param array<int, string> $exact_urls   Exact URLs.
			 */
			public function __construct(
				private string $mode,
				private string $current_language,
				private array $translations,
				private array $exact_urls
			) {}
			public function get_active_languages(): array { return array_keys( $this->translations ); }
			public function get_current_language(): string { return $this->current_language; }
			public function get_default_language(): string { return 'en'; }
			public function get_language_name( string $locale ): string { return $locale; }
			public function get_language_flag( string $locale ): string { return ''; }
			public function is_multilingual(): bool { return true; }
			public function get_language_locale( string $language ): string { return $language . '_CH'; }
			public function get_language_home_url( string $language ): string { return home_url( '/' . $language . '/' ); }
			public function get_post_language( int $post_id ): string { return $this->current_language; }
			public function get_term_language( int $term_id ): string { return ''; }
			public function get_post_type_mode( string $post_type ): string { return $this->mode; }
			public function get_taxonomy_mode( string $taxonomy ): string { return 'off'; }
			public function get_post_translations( int $post_id ): array { return $this->translations; }
			public function get_term_translations( int $term_id, string $taxonomy ): array { return array(); }
			public function get_post_translation( int $post_id, string $language ): int { return $this->translations[ $language ] ?? 0; }
			public function get_term_translation( int $term_id, string $taxonomy, string $language ): int { return 0; }
			public function get_exact_post_url( int $post_id ): string { return $this->exact_urls[ $post_id ] ?? ''; }
			public function get_exact_term_url( int $term_id, string $taxonomy ): string { return ''; }
			public function add_language_query_arg( array $args, string $language ): array { $args['language'] = $language; return $args; }
			public function with_language( string $language, callable $callback ): mixed { return $callback(); }
			public function with_all_languages( callable $callback ): mixed { return $callback(); }
			public function sync_post_taxonomy_assignments( int $post_id, string $taxonomy, array $term_ids ): void {}
		};
	}

	/**
	 * Build the Article node for a singular post via the collector pipeline.
	 *
	 * @param int                              $post_id          Post to render.
	 * @param bool                             $wire_schema_post Whether to wire schema-post author resolution.
	 * @param Language_Provider_Interface|null $language_provider Language provider override.
	 * @return array<string, mixed>|null The Article node, or null when absent.
	 */
	private function article_node_for(
		int $post_id,
		bool $wire_schema_post = false,
		?Language_Provider_Interface $language_provider = null
	): ?array {
		$lang    = $language_provider ?? $this->make_language_provider();
		$feature = new Schema_Article_Feature( $lang );

		if ( $wire_schema_post ) {
			$schema_post = new \PressWOW\SEO\Features\SchemaPost\Feature( $lang );
			$feature->set_schema_post_feature( $schema_post );
		}

		$collector = new Graph_Collector( $lang );
		$collector->register_provider( $feature );

		$this->go_to( get_permalink( $post_id ) );

		$graph = $collector->build_graph( Schema_Context::for_current_request( $lang ) );

		foreach ( $graph['@graph'] as $node ) {
			if ( isset( $node['@type'] ) && in_array( $node['@type'], array( 'Article', 'BlogPosting', 'NewsArticle' ), true ) ) {
				return $node;
			}
		}

		return null;
	}

	public function test_singular_post_emits_linked_article_node(): void {
		update_option( 'pwseo_schema_article_post', 'BlogPosting' );

		$author_id = self::factory()->user->create( array( 'display_name' => 'Linked Author' ) );
		$post_id   = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Linked Article',
				'post_content' => 'One two three four five.',
				'post_author'  => $author_id,
			)
		);

		$node = $this->article_node_for( $post_id );
		$this->assertNotNull( $node );

		$page       = get_permalink( $post_id );
		$home       = home_url( '/' );
		$webpage_id = Schema_Ids::webpage( $page );

		// @id present and is the article anchor.
		$this->assertSame( Schema_Ids::node( $page, 'article' ), $node['@id'] );
		$this->assertSame( 'BlogPosting', $node['@type'] );

		// isPartOf / mainEntityOfPage reference the WebPage @id.
		$this->assertSame( array( '@id' => $webpage_id ), $node['isPartOf'] );
		$this->assertSame( array( '@id' => $webpage_id ), $node['mainEntityOfPage'] );

		// Publisher references the site entity @id.
		$this->assertSame( Site_Entity::ref( $home ), $node['publisher'] );

		// Author references the Person @id (WP-author fallback, no schema-post wired).
		$author_id = (int) get_post( $post_id )->post_author;
		$this->assertSame(
			array( '@id' => Schema_Ids::person_author( get_author_posts_url( $author_id ) ) ),
			$node['author']
		);

		// inLanguage set.
		$this->assertArrayHasKey( 'inLanguage', $node );
		$this->assertNotSame( '', $node['inLanguage'] );

		// No featured image -> no image reference.
		$this->assertArrayNotHasKey( 'image', $node );

		// Word count populated.
		$this->assertSame( 5, $node['wordCount'] );
	}

	public function test_featured_image_emits_primary_image_reference(): void {
		update_option( 'pwseo_schema_article_post', 'Article' );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Imaged Article',
			)
		);

		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		set_post_thumbnail( $post_id, $attachment_id );

		$node = $this->article_node_for( $post_id );
		$this->assertNotNull( $node );

		$page = get_permalink( $post_id );
		$this->assertSame(
			array( '@id' => Schema_Ids::primary_image( $page ) ),
			$node['image']
		);
	}

	public function test_none_post_type_emits_no_article_node(): void {
		update_option( 'pwseo_schema_article_post', 'none' );

		$post_id = self::factory()->post->create(
			array( 'post_status' => 'publish' )
		);

		$node = $this->article_node_for( $post_id );
		$this->assertNull( $node );
	}

	public function test_translation_relationships_use_article_ids_and_source_direction(): void {
		update_option( 'pwseo_schema_article_post', 'BlogPosting' );

		$source_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$de_id     = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$fr_id     = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$map       = array( 'en' => $source_id, 'de' => $de_id, 'fr' => $fr_id );
		$urls      = array(
			$source_id => home_url( '/exact/en/source/' ),
			$de_id     => home_url( '/exact/de/translation/' ),
			$fr_id     => home_url( '/exact/fr/translation/' ),
		);

		$source_provider = $this->make_content_language_provider( 'linked', 'en', $map, $urls );
		$source          = $this->article_node_for( $source_id, false, $source_provider );
		$this->assertNotNull( $source );
		$this->assertSame(
			array(
				Schema_Ids::ref( Schema_Ids::node( $urls[ $de_id ], 'article' ) ),
				Schema_Ids::ref( Schema_Ids::node( $urls[ $fr_id ], 'article' ) ),
			),
			$source['workTranslation'] ?? array()
		);
		$this->assertArrayNotHasKey( 'translationOfWork', $source );

		$translation_provider = $this->make_content_language_provider( 'linked', 'de', $map, $urls );
		$translation          = $this->article_node_for( $de_id, false, $translation_provider );
		$this->assertNotNull( $translation );
		$this->assertSame(
			Schema_Ids::ref( Schema_Ids::node( $urls[ $source_id ], 'article' ) ),
			$translation['translationOfWork'] ?? array()
		);
		$this->assertArrayNotHasKey( 'workTranslation', $translation );

		$integrated_provider = $this->make_content_language_provider( 'integrated', 'en', $map, $urls );
		$integrated          = $this->article_node_for( $source_id, false, $integrated_provider );
		$this->assertNotNull( $integrated );
		$this->assertArrayNotHasKey( 'translationOfWork', $integrated );
		$this->assertArrayNotHasKey( 'workTranslation', $integrated );
	}

	public function test_author_reference_when_schema_post_resolves_user_source(): void {
		update_option( 'pwseo_schema_article_post', 'BlogPosting' );
		update_option( 'pwseo_schema_author_default', 'user' );

		$author_id = self::factory()->user->create( array( 'display_name' => 'Jane Author' ) );
		$post_id   = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_author' => $author_id,
			)
		);

		$node = $this->article_node_for( $post_id, true );
		$this->assertNotNull( $node );

		$this->assertSame(
			array( '@id' => Schema_Ids::person_author( get_author_posts_url( $author_id ) ) ),
			$node['author']
		);
	}

	public function test_custom_author_emits_inline_person_with_id(): void {
		update_option( 'pwseo_schema_article_post', 'BlogPosting' );
		update_option( 'pwseo_schema_author_default', 'custom' );
		update_option( 'pwseo_schema_author_custom_name', 'Custom Pseudonym' );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$node = $this->article_node_for( $post_id, true );
		$this->assertNotNull( $node );

		$page = get_permalink( $post_id );
		$this->assertIsArray( $node['author'] );
		$this->assertSame( 'Person', $node['author']['@type'] );
		$this->assertSame( 'Custom Pseudonym', $node['author']['name'] );
		$this->assertSame( Schema_Ids::node( $page, 'author' ), $node['author']['@id'] );
	}

	public function test_description_section_and_keywords_populate(): void {
		update_option( 'pwseo_schema_article_post', 'BlogPosting' );

		$cat_id  = self::factory()->category->create( array( 'name' => 'Guides' ) );
		$post_id = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_category' => array( $cat_id ),
			)
		);

		update_post_meta( $post_id, '_pwseo_description', 'A concise SEO summary.' );
		wp_set_post_tags( $post_id, array( 'alpha', 'beta' ) );

		$node = $this->article_node_for( $post_id );
		$this->assertNotNull( $node );

		$this->assertSame( 'A concise SEO summary.', $node['description'] );
		$this->assertSame( 'Guides', $node['articleSection'] );
		$this->assertStringContainsString( 'alpha', $node['keywords'] );
		$this->assertStringContainsString( 'beta', $node['keywords'] );
	}
}
