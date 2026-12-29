<?php
/**
 * Base test case for end-to-end JSON-LD @graph integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

/**
 * Shared harness rendering real combined wp_head JSON-LD output and verifying invariants.
 */
abstract class Schema_Graph_TestCase extends WP_UnitTestCase {

	/**
	 * Reference properties whose `@id` targets live on other pages.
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

	public function set_up(): void {
		parent::set_up();

		$_GET  = array();
		$_POST = array();

		$this->set_permalink_structure( '/%postname%/' );
		\PressWOW\SEO\Schema\Schema_Nodes::reset_cache();

		update_option( 'pwseo_schema_site_represents', 'organization' );
		delete_option( 'pwseo_schema_site_person_user' );
		delete_option( 'pwseo_locations' );
		delete_option( 'pwseo_schema_location' );
		update_option( 'pwseo_schema_website_enabled', true );

		delete_option( 'pwseo_schema_author_default' );
		delete_option( 'pwseo_schema_author_custom_name' );
		delete_option( 'pwseo_schema_author_custom_url' );
		delete_option( 'pwseo_schema_author_custom_image' );

		update_option(
			'pwseo_schema_post_enabled',
			array( 'Product', 'Event', 'Recipe', 'VideoObject', 'JobPosting', 'Course', 'SoftwareApplication', 'LocalBusiness', 'Movie', 'Service' )
		);
	}

	protected function capture_head( string $url ): string {
		$this->go_to( $url );
		$collector = \PressWOW\SEO\Plugin::instance()->get_service( 'graph_collector' );
		if ( $collector instanceof \PressWOW\SEO\Schema\Graph_Collector && ! has_action( 'wp_head', array( $collector, 'output_graph' ) ) ) {
			$collector->register_hooks();
		}

		ob_start();
		do_action( 'wp_head' );

		return (string) ob_get_clean();
	}

	/**
	 * @return array<int, string>
	 */
	protected function ld_json_blocks( string $head ): array {
		preg_match_all( '#<script type="application/ld\+json">(.*?)</script>#s', $head, $matches );

		return $matches[1];
	}

	/**
	 * Render a URL and return its single JSON-LD `@graph` node list.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function graph_for( string $url ): array {
		$this->last_head = $this->capture_head( $url );
		$blocks          = $this->ld_json_blocks( $this->last_head );

		$this->assertCount( 1, $blocks, 'Exactly one <script type="application/ld+json"> block is expected per page.' );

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
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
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
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @return array<string, mixed>|null
	 */
	protected function node_of_type( array $graph, string $type ): ?array {
		return $this->nodes_of_type( $graph, $type )[0] ?? null;
	}

	/**
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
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

	/**
	 * Assert full structural, referential, non-empty, and script-safety invariants.
	 *
	 * @param array<int, array<string, mixed>>|null $graph Graph (defaults to last render).
	 */
	protected function assertGraphInvariants( ?array $graph = null ): void {
		$graph = $graph ?? $this->last_graph;
		$this->assertNotEmpty( $graph, 'Graph must contain at least one node.' );

		$ids = array();
		foreach ( $graph as $node ) {
			$this->assertArrayHasKey( '@type', $node, 'Every node must declare @type.' );
			$this->assertArrayHasKey( '@id', $node, 'Every owned node must declare @id: ' . wp_json_encode( $node['@type'] ?? null ) );
			$this->assertArrayNotHasKey( '@context', $node, '@context must live on the envelope only.' );

			$id = (string) $node['@id'];
			$this->assertArrayNotHasKey( $id, $ids, 'Duplicate full-node @id: ' . $id );
			$ids[ $id ] = true;

			$this->assert_no_empty_values( $node, $id );
		}

		$this->assert_in_page_references_resolve( $graph, $ids );
		$this->assert_script_safe();
	}

	/**
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @param array<string, bool>              $ids   Present `@id`s.
	 */
	protected function assert_in_page_references_resolve( array $graph, array $ids ): void {
		foreach ( $graph as $node ) {
			$this->walk_references( $node, '', $ids );
		}
	}

	/**
	 * @param array<string, bool> $ids Present `@id`s.
	 */
	private function walk_references( mixed $value, string $context_key, array $ids ): void {
		if ( ! is_array( $value ) ) {
			return;
		}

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
			$this->walk_references( $sub, is_string( $key ) ? $key : $context_key, $ids );
		}
	}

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

	protected function assert_script_safe(): void {
		$this->assertStringNotContainsStringIgnoringCase(
			'</script',
			$this->last_json,
			'JSON-LD body must HEX_TAG-escape angle brackets (no raw </script>).'
		);
	}

	/**
	 * @param array<string, mixed> $args Overrides for wp_insert_post args.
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
	 * @param array<string, mixed> $args User args.
	 * @param array<string, mixed> $meta Person meta (pwseo_person_* keys, unprefixed allowed).
	 */
	protected function make_author( array $args = array(), array $meta = array() ): int {
		$user_id = (int) self::factory()->user->create(
			array_merge(
				array(
					'role'         => 'author',
					'display_name' => 'Test Author',
				),
				$args
			)
		);

		foreach ( $meta as $key => $value ) {
			$meta_key = str_starts_with( $key, 'pwseo_person_' ) ? $key : 'pwseo_person_' . $key;
			update_user_meta( $user_id, $meta_key, $value );
		}

		return $user_id;
	}

	/**
	 * @param array<int, string>                  $types Schema type slugs.
	 * @param array<string, array<string, mixed>> $data  Per-type field data.
	 */
	protected function set_schema_types( int $post_id, array $types, array $data = array() ): void {
		update_post_meta( $post_id, '_pwseo_schema_types', $types );
		update_post_meta( $post_id, '_pwseo_schema_data', $data );
	}

	protected function set_featured_image( int $post_id ): int {
		$attachment_id = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		set_post_thumbnail( $post_id, $attachment_id );

		return $attachment_id;
	}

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
	 * @param array<int, array{question: string, answer: string}> $faqs FAQ items.
	 * @param array<string, mixed>                                $args Post overrides.
	 */
	protected function make_post_with_faq( array $faqs, array $args = array() ): int {
		$content = '';
		foreach ( $faqs as $faq ) {
			$content .= $this->faq_details_block( $faq['question'], $faq['answer'] ) . "\n\n";
		}

		$args['post_content'] = trim( $content ) . "\n\n" . ( $args['post_content'] ?? '' );

		return $this->make_post( $args );
	}

	protected function set_site_person( int $user_id ): void {
		update_option( 'pwseo_schema_site_represents', 'person' );
		update_option( 'pwseo_schema_site_person_user', $user_id );
	}

	/**
	 * @param array<string, mixed> $location Location fields merged over defaults.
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

		$key = 'loc_1';
		update_option( 'pwseo_locations', array( $key => array_merge( $defaults, $location ) ) );
		update_option( 'pwseo_schema_location', $key );

		return $key;
	}
}
