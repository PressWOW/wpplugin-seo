<?php
/**
 * WebPage_Provider graph-node integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Providers\WebPage_Provider;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;

final class WebPageProviderTest extends WP_UnitTestCase {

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
	 * @param string             $mode                Post-type mode.
	 * @param string             $current_language    Current post language.
	 * @param array<string, int> $translations        Language-to-post map.
	 * @param array<int, string> $exact_urls          Exact URLs keyed by post identifier.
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
	 * Build the graph after navigating to a URL.
	 *
	 * @param string $url Destination URL.
	 * @return array<int, array<string, mixed>>
	 */
	private function graph_nodes_for( string $url ): array {
		$lang     = $this->make_language_provider();
		$provider = new WebPage_Provider( $lang );

		$collector = new Graph_Collector( $lang );
		$collector->register_provider( $provider );

		$this->go_to( $url );

		$graph = $collector->build_graph( Schema_Context::for_current_request( $lang ) );

		return $graph['@graph'];
	}

	/**
	 * Find the first node of a given @type in a node list.
	 *
	 * @param array<int, array<string, mixed>> $nodes Node list.
	 * @param string                           $type  Node @type to find.
	 * @return array<string, mixed>|null
	 */
	private function node_of_type( array $nodes, string $type ): ?array {
		foreach ( $nodes as $node ) {
			if ( isset( $node['@type'] ) && $type === $node['@type'] ) {
				return $node;
			}
		}

		return null;
	}

	public function test_author_archive_emits_profile_page_with_main_entity(): void {
		$author_id = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Jane Profile',
			)
		);
		self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_author' => $author_id,
			)
		);

		$author_url = get_author_posts_url( $author_id );
		$nodes      = $this->graph_nodes_for( $author_url );

		$node = $this->node_of_type( $nodes, 'ProfilePage' );
		$this->assertNotNull( $node );

		$home = home_url( '/' );
		$this->assertSame( Schema_Ids::webpage( $author_url ), $node['@id'] );
		$this->assertSame( array( '@id' => Schema_Ids::website( $home ) ), $node['isPartOf'] );
		$this->assertSame( 'Jane Profile', $node['name'] );

		// mainEntity references the author Person @id.
		$this->assertSame(
			array( '@id' => Schema_Ids::person_author( $author_url ) ),
			$node['mainEntity']
		);

		// Author archive is not the front page -> has a breadcrumb ref.
		$this->assertSame(
			array( '@id' => Schema_Ids::breadcrumb( $author_url ) ),
			$node['breadcrumb']
		);
	}

	public function test_category_archive_emits_collection_page(): void {
		$cat_id = self::factory()->category->create( array( 'name' => 'News' ) );
		self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_category' => array( $cat_id ),
			)
		);

		$cat_url = get_category_link( $cat_id );
		$nodes   = $this->graph_nodes_for( $cat_url );

		$node = $this->node_of_type( $nodes, 'CollectionPage' );
		$this->assertNotNull( $node );

		$home = home_url( '/' );
		$this->assertSame( Schema_Ids::webpage( $node['url'] ), $node['@id'] );
		$this->assertSame( array( '@id' => Schema_Ids::website( $home ) ), $node['isPartOf'] );
		$this->assertSame(
			array( '@id' => Schema_Ids::breadcrumb( $node['url'] ) ),
			$node['breadcrumb']
		);
		$this->assertArrayNotHasKey( 'mainEntity', $node );
	}

	public function test_singular_emits_webpage_with_primary_image_object(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Imaged Page',
			)
		);

		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		set_post_thumbnail( $post_id, $attachment_id );

		$page  = get_permalink( $post_id );
		$nodes = $this->graph_nodes_for( $page );

		$node = $this->node_of_type( $nodes, 'WebPage' );
		$this->assertNotNull( $node );

		$image_id = Schema_Ids::primary_image( $page );
		$this->assertSame( array( '@id' => $image_id ), $node['primaryImageOfPage'] );
		$this->assertSame( array( '@id' => $image_id ), $node['image'] );
		$this->assertSame( 'Imaged Page', $node['name'] );
		$this->assertArrayHasKey( 'datePublished', $node );
		$this->assertArrayHasKey( 'dateModified', $node );

		// A separate ImageObject node exists with the primary image @id.
		$image = $this->node_of_type( $nodes, 'ImageObject' );
		$this->assertNotNull( $image );
		$this->assertSame( $image_id, $image['@id'] );
		$this->assertArrayHasKey( 'contentUrl', $image );
	}

	public function test_blog_index_emits_blog_node_linked_to_website(): void {
		self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'A Recent Post',
			)
		);

		$nodes = $this->graph_nodes_for( home_url( '/' ) );

		$blog = $this->node_of_type( $nodes, 'Blog' );
		$this->assertNotNull( $blog );

		$home = home_url( '/' );
		$this->assertSame( array( '@id' => Schema_Ids::website( $home ) ), $blog['isPartOf'] );
		$this->assertSame( Site_Entity::ref( $home ), $blog['publisher'] );
		$this->assertArrayHasKey( 'blogPost', $blog );
		$this->assertNotEmpty( $blog['blogPost'] );
	}

	public function test_404_emits_no_page_node(): void {
		// Query a non-existent post id so WordPress sets a genuine 404 (an unknown
		// pretty path would otherwise resolve to the home query in the test env).
		$nodes = $this->graph_nodes_for( home_url( '/?p=99999999' ) );

		$this->assertNull( $this->node_of_type( $nodes, 'WebPage' ) );
		$this->assertNull( $this->node_of_type( $nodes, 'CollectionPage' ) );
		$this->assertNull( $this->node_of_type( $nodes, 'ProfilePage' ) );
	}

	public function test_translation_relationships_follow_source_direction_and_exact_urls(): void {
		$source_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$de_id     = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$fr_id     = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$map       = array( 'en' => $source_id, 'de' => $de_id, 'fr' => $fr_id );
		$urls      = array(
			$source_id => home_url( '/exact/en/source/' ),
			$de_id     => home_url( '/exact/de/translation/' ),
			$fr_id     => home_url( '/exact/fr/translation/' ),
		);

		$this->go_to( get_permalink( $source_id ) );
		$source_provider = $this->make_content_language_provider( 'linked', 'en', $map, $urls );
		$source_context  = Schema_Context::for_current_request( $source_provider );
		$source          = ( new WebPage_Provider( $source_provider ) )->provide_nodes( $source_context )[0];
		$this->assertSame(
			array(
				Schema_Ids::ref( Schema_Ids::webpage( $urls[ $de_id ] ) ),
				Schema_Ids::ref( Schema_Ids::webpage( $urls[ $fr_id ] ) ),
			),
			$source['workTranslation'] ?? array()
		);
		$this->assertArrayNotHasKey( 'translationOfWork', $source );

		$this->go_to( get_permalink( $de_id ) );
		$translation_provider = $this->make_content_language_provider( 'linked', 'de', $map, $urls );
		$translation_context  = Schema_Context::for_current_request( $translation_provider );
		$translation          = ( new WebPage_Provider( $translation_provider ) )->provide_nodes( $translation_context )[0];
		$this->assertSame(
			Schema_Ids::ref( Schema_Ids::webpage( $urls[ $source_id ] ) ),
			$translation['translationOfWork'] ?? array()
		);
		$this->assertArrayNotHasKey( 'workTranslation', $translation );

		$this->go_to( get_permalink( $source_id ) );
		$integrated_provider = $this->make_content_language_provider( 'integrated', 'en', $map, $urls );
		$integrated_context  = Schema_Context::for_current_request( $integrated_provider );
		$integrated          = ( new WebPage_Provider( $integrated_provider ) )->provide_nodes( $integrated_context )[0];
		$this->assertArrayNotHasKey( 'translationOfWork', $integrated );
		$this->assertArrayNotHasKey( 'workTranslation', $integrated );
	}
}
