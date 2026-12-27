<?php
/**
 * Base test case for end-to-end JSON-LD @graph integration tests.
 *
 * Renders the REAL combined wp_head output of the fully-booted plugin (every
 * registered graph provider working together), extracts the single JSON-LD
 * block, and exposes first-principles invariant assertions plus content helpers.
 *
 * Not a test itself (no `Test` suffix); loaded via tests/bootstrap.php so every
 * scenario suite can extend it.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Schema\Schema_Ids;

/**
 * Shared harness for schema graph end-to-end tests.
 */
abstract class Schema_Graph_TestCase extends WP_UnitTestCase {

	/**
	 * Reference properties whose `@id` targets live on OTHER pages, so they are
	 * not expected to resolve within the current page's graph.
	 *
	 * @var array<int, string>
	 */
	private const CROSS_PAGE_REFERENCE_KEYS = array(
		'blogPost',
		'translationOfWork',
		'workTranslation',
		'relatedLink',
		'significantLink',
	);

	/**
	 * Raw captured wp_head HTML from the last render.
	 *
	 * @var string
	 */
	protected string $last_head = '';

	/**
	 * Raw JSON-LD string from the last render.
	 *
	 * @var string
	 */
	protected string $last_json = '';

	/**
	 * Decoded `@graph` array from the last render.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	protected array $last_graph = array();

	/**
	 * Establish a clean, realistic baseline before each test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$_GET  = array();
		$_POST = array();

		// Pretty permalinks make canonical URLs and breadcrumb trails realistic.
		$this->set_permalink_structure( '/%postname%/' );

		// Known site-representation / business baseline; individual tests override.
		update_option( 'pwseo_schema_site_represents', 'organization' );
		delete_option( 'pwseo_schema_site_person_user' );
		delete_option( 'pwseo_locations' );
		delete_option( 'pwseo_schema_location' );
		update_option( 'pwseo_schema_website_enabled', true );

		// Author resolution baseline.
		delete_option( 'pwseo_schema_author_default' );
		delete_option( 'pwseo_schema_author_custom_name' );
		delete_option( 'pwseo_schema_author_custom_url' );
		delete_option( 'pwseo_schema_author_custom_image' );

		// All rich types available.
		update_option(
			'pwseo_schema_post_enabled',
			array( 'Product', 'Event', 'Recipe', 'VideoObject', 'JobPosting', 'Course', 'SoftwareApplication', 'LocalBusiness', 'Movie', 'Service' )
		);
	}

	/* --------------------------------------------------------------------- */
	/* Rendering                                                              */
	/* --------------------------------------------------------------------- */

	/**
	 * Navigate to a URL and capture the full wp_head output.
	 *
	 * @param string $url Destination URL.
	 * @return string Captured wp_head HTML.
	 */
	protected function capture_head( string $url ): string {
		$this->go_to( $url );

		ob_start();
		do_action( 'wp_head' );

		return (string) ob_get_clean();
	}

	/**
	 * Extract every JSON-LD block body from a chunk of head HTML.
	 *
	 * @param string $head Head HTML.
	 * @return array<int, string> Raw JSON strings.
	 */
	protected function ld_json_blocks( string $head ): array {
		preg_match_all(
			'#<script type="application/ld\+json">(.*?)</script>#s',
			$head,
			$matches
		);

		return $matches[1];
	}

	/**
	 * Render the current page and return its single JSON-LD `@graph` array.
	 *
	 * Asserts the page emits exactly one JSON-LD block with a valid
	 * `@context` + `@graph` envelope, and memoizes the raw head/json/graph for
	 * follow-up invariant assertions.
	 *
	 * @param string $url Destination URL.
	 * @return array<int, array<string, mixed>> The `@graph` node list.
	 */
	protected function graph_for( string $url ): array {
		$this->last_head = $this->capture_head( $url );

		$blocks = $this->ld_json_blocks( $this->last_head );
		$this->assertCount(
			1,
			$blocks,
			'Exactly one <script type="application/ld+json"> block is expected per page.'
		);

		$this->last_json = $blocks[0];
		$decoded         = json_decode( $this->last_json, true );

		$this->assertIsArray( $decoded, 'JSON-LD block must be valid JSON.' );
		$this->assertSame( 'https://schema.org', $decoded['@context'] ?? null, '@context must be schema.org.' );
		$this->assertArrayHasKey( '@graph', $decoded, 'Envelope must use @graph.' );
		$this->assertIsArray( $decoded['@graph'] );

		$this->last_graph = $decoded['@graph'];

		return $this->last_graph;
	}

	/**
	 * Render the current page and assert it emits NO JSON-LD block.
	 *
	 * @param string $url Destination URL.
	 * @return void
	 */
	protected function assertNoGraph( string $url ): void {
		$this->last_head = $this->capture_head( $url );
		$this->assertCount(
			0,
			$this->ld_json_blocks( $this->last_head ),
			'No JSON-LD block expected on this page.'
		);
	}

	/* --------------------------------------------------------------------- */
	/* Node lookups                                                           */
	/* --------------------------------------------------------------------- */

	/**
	 * All graph nodes of a given `@type` (matches single or array `@type`).
	 *
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @param string                           $type  Schema type.
	 * @return array<int, array<string, mixed>>
	 */
	protected function nodes_of_type( array $graph, string $type ): array {
		$out = array();
		foreach ( $graph as $node ) {
			$node_type = $node['@type'] ?? null;
			if ( $type === $node_type || ( is_array( $node_type ) && in_array( $type, $node_type, true ) ) ) {
				$out[] = $node;
			}
		}

		return $out;
	}

	/**
	 * The first graph node of a given `@type`, or null.
	 *
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @param string                           $type  Schema type.
	 * @return array<string, mixed>|null
	 */
	protected function node_of_type( array $graph, string $type ): ?array {
		$nodes = $this->nodes_of_type( $graph, $type );

		return $nodes[0] ?? null;
	}

	/**
	 * The graph node with a given `@id`, or null.
	 *
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @param string                           $id    Node id.
	 * @return array<string, mixed>|null
	 */
	protected function node_by_id( array $graph, string $id ): ?array {
		foreach ( $graph as $node ) {
			if ( ( $node['@id'] ?? null ) === $id ) {
				return $node;
			}
		}

		return null;
	}

	/* --------------------------------------------------------------------- */
	/* First-principles invariants                                            */
	/* --------------------------------------------------------------------- */

	/**
	 * Assert the full structural invariants of the last-rendered graph.
	 *
	 * @param array<int, array<string, mixed>>|null $graph Graph (defaults to last).
	 * @return void
	 */
	protected function assertGraphInvariants( ?array $graph = null ): void {
		$graph = $graph ?? $this->last_graph;
		$this->assertNotEmpty( $graph, 'Graph must contain at least one node.' );

		$ids = array();
		foreach ( $graph as $node ) {
			$this->assertArrayHasKey( '@type', $node, 'Every node must declare @type.' );
			$this->assertArrayHasKey( '@id', $node, 'Every owned node must declare @id: ' . wp_json_encode( $node['@type'] ?? null ) );

			$id = (string) $node['@id'];
			$this->assertArrayNotHasKey( $id, $ids, 'Duplicate full-node @id: ' . $id );
			$ids[ $id ] = true;

			$this->assert_no_empty_values( $node, $id );
		}

		$this->assert_in_page_references_resolve( $graph, $ids );
		$this->assert_script_safe();
	}

	/**
	 * Assert every in-page `@id` reference resolves to a node in the graph.
	 *
	 * Cross-page reference properties (blogPost, translation links, etc.) are
	 * exempt because they point at nodes that live on other pages.
	 *
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @param array<string, bool>              $ids   Set of present `@id`s.
	 * @return void
	 */
	protected function assert_in_page_references_resolve( array $graph, array $ids ): void {
		foreach ( $graph as $node ) {
			$this->walk_references( $node, '', $ids );
		}
	}

	/**
	 * Recursively validate pure `@id` reference stubs.
	 *
	 * @param mixed                $value       Current value.
	 * @param string               $context_key Nearest string key in the path.
	 * @param array<string, bool>  $ids         Set of present `@id`s.
	 * @return void
	 */
	private function walk_references( mixed $value, string $context_key, array $ids ): void {
		if ( ! is_array( $value ) ) {
			return;
		}

		// A pure reference stub: exactly { "@id": "…" }.
		if ( 1 === count( $value ) && array_key_exists( '@id', $value ) && is_string( $value['@id'] ) ) {
			if ( ! in_array( $context_key, self::CROSS_PAGE_REFERENCE_KEYS, true ) ) {
				$this->assertArrayHasKey(
					$value['@id'],
					$ids,
					"Dangling in-page @id reference under '{$context_key}': " . $value['@id']
				);
			}

			return;
		}

		foreach ( $value as $key => $sub ) {
			$next_key = is_string( $key ) ? $key : $context_key;
			$this->walk_references( $sub, $next_key, $ids );
		}
	}

	/**
	 * Assert a node contains no empty strings or empty arrays at any depth.
	 *
	 * @param mixed  $value Value to inspect.
	 * @param string $path  Diagnostic path.
	 * @return void
	 */
	protected function assert_no_empty_values( mixed $value, string $path ): void {
		if ( '' === $value ) {
			$this->fail( "Empty string emitted at {$path}" );
		}

		if ( is_array( $value ) ) {
			$this->assertNotSame( array(), $value, "Empty array emitted at {$path}" );
			foreach ( $value as $key => $sub ) {
				$this->assert_no_empty_values( $sub, $path . '/' . $key );
			}
		}
	}

	/**
	 * Assert the rendered JSON-LD is script-injection safe (HEX_TAG escaped).
	 *
	 * @return void
	 */
	protected function assert_script_safe(): void {
		$this->assertStringNotContainsStringIgnoringCase(
			'</script',
			$this->last_json,
			'JSON-LD body must HEX_TAG-escape angle brackets (no raw </script>).'
		);
	}

	/* --------------------------------------------------------------------- */
	/* Content helpers                                                        */
	/* --------------------------------------------------------------------- */

	/**
	 * Create a published post with a real author.
	 *
	 * @param array<string, mixed> $args Overrides for wp_insert_post args.
	 * @return int Post ID.
	 */
	protected function make_post( array $args = array() ): int {
		$defaults = array(
			'post_status'  => 'publish',
			'post_title'   => 'Test Post',
			'post_content' => 'Body content with several words here.',
		);

		if ( ! isset( $args['post_author'] ) ) {
			$args['post_author'] = $this->make_author();
		}

		return (int) self::factory()->post->create( array_merge( $defaults, $args ) );
	}

	/**
	 * Create a user, optionally with curated Person meta.
	 *
	 * @param array<string, mixed> $args User args.
	 * @param array<string, mixed> $meta Person meta (pwseo_person_* keys, unprefixed allowed).
	 * @return int User ID.
	 */
	protected function make_author( array $args = array(), array $meta = array() ): int {
		$defaults = array(
			'role'         => 'author',
			'display_name' => 'Test Author',
		);

		$user_id = (int) self::factory()->user->create( array_merge( $defaults, $args ) );

		foreach ( $meta as $key => $value ) {
			$meta_key = str_starts_with( $key, 'pwseo_person_' ) ? $key : 'pwseo_person_' . $key;
			update_user_meta( $user_id, $meta_key, $value );
		}

		return $user_id;
	}

	/**
	 * Assign rich schema types and their field data to a post.
	 *
	 * @param int                                  $post_id Post ID.
	 * @param array<int, string>                   $types   Schema type slugs.
	 * @param array<string, array<string, mixed>>  $data    Per-type field data.
	 * @return void
	 */
	protected function set_schema_types( int $post_id, array $types, array $data = array() ): void {
		update_post_meta( $post_id, '_pwseo_schema_types', $types );
		update_post_meta( $post_id, '_pwseo_schema_data', $data );
	}

	/**
	 * Attach a real featured image to a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int Attachment ID.
	 */
	protected function set_featured_image( int $post_id ): int {
		$attachment_id = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		set_post_thumbnail( $post_id, $attachment_id );

		return $attachment_id;
	}

	/**
	 * Build a FAQ-flagged core/details block (the real FAQ source the plugin
	 * reads via Details_FAQ_Service::collect_items_from_post()).
	 *
	 * @param string $question Question (summary) text.
	 * @param string $answer   Answer body text.
	 * @return string Block markup.
	 */
	protected function faq_details_block( string $question, string $answer ): string {
		$attrs = wp_json_encode(
			array(
				'summary'            => $question,
				'pwseoIsFaqQuestion' => true,
			)
		);

		return '<!-- wp:details ' . $attrs . ' -->'
			. '<details class="wp-block-details"><summary>' . esc_html( $question ) . '</summary>'
			. '<!-- wp:paragraph --><p>' . esc_html( $answer ) . '</p><!-- /wp:paragraph -->'
			. '</details>'
			. '<!-- /wp:details -->';
	}

	/**
	 * Create a post whose content carries FAQ-flagged Details blocks.
	 *
	 * @param array<int, array{question: string, answer: string}> $faqs FAQ items.
	 * @param array<string, mixed>                                 $args Post overrides.
	 * @return int Post ID.
	 */
	protected function make_post_with_faq( array $faqs, array $args = array() ): int {
		$content = '';
		foreach ( $faqs as $faq ) {
			$content .= $this->faq_details_block( $faq['question'], $faq['answer'] ) . "\n\n";
		}

		$args['post_content'] = trim( $content ) . "\n\n" . ( $args['post_content'] ?? '' );

		return $this->make_post( $args );
	}

	/**
	 * Configure the site to represent a person backed by a given user.
	 *
	 * @param int $user_id Person user id.
	 * @return void
	 */
	protected function set_site_person( int $user_id ): void {
		update_option( 'pwseo_schema_site_represents', 'person' );
		update_option( 'pwseo_schema_site_person_user', $user_id );
	}

	/**
	 * Store a single business Location and select it for site schema.
	 *
	 * @param array<string, mixed> $location Location fields (merged over defaults).
	 * @return string Location key.
	 */
	protected function set_location( array $location = array() ): string {
		$defaults = array(
			'internal_name' => 'HQ',
			'name'          => 'Test Business',
			'name_custom'   => true,
			'is_local'      => true,
			'business_type' => 'LocalBusiness',
			'street'        => '1 Test Street',
			'city'          => 'Testville',
			'postal'        => '12345',
			'region'        => 'TS',
			'country'       => 'CH',
		);

		$key       = 'loc_1';
		$locations = array( $key => array_merge( $defaults, $location ) );

		update_option( 'pwseo_locations', $locations );
		update_option( 'pwseo_schema_location', $key );

		return $key;
	}

	/**
	 * Convenience accessor for `Schema_Ids` from scenario suites.
	 *
	 * @return string Class name.
	 */
	protected function ids(): string {
		return Schema_Ids::class;
	}
}
