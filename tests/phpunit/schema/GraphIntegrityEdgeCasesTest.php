<?php
/**
 * Cross-cutting, first-principles + adversarial JSON-LD @graph integrity tests.
 *
 * Renders REAL combined wp_head output of the fully-booted plugin (every
 * registered graph provider and every filter-contributing feature working
 * together) and stresses the structural invariants of the unified `@graph`
 * across many page types, hostile input (XSS, HTML entities, Unicode, huge and
 * empty strings), degenerate post states (no author, empty title/content,
 * draft/private/password/attachment), referential integrity, and the public
 * `pwseo_schema_graph_nodes` extension filter.
 *
 * Each scenario renders with graph_for() (or assertNoGraph()) and then asserts
 * the full first-principles invariants via assertGraphInvariants(), except the
 * deliberate no-graph cases.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;

/**
 * Adversarial and first-principles end-to-end graph integrity suite.
 */
final class GraphIntegrityEdgeCasesTest extends Schema_Graph_TestCase {

	/**
	 * Reference properties that, when present, MUST point at a node that lives in
	 * the same page graph. Walked explicitly in addition to assertGraphInvariants
	 * so the harness itself is double-checked.
	 *
	 * @var array<int, string>
	 */
	private const IN_PAGE_REFERENCE_KEYS = array(
		'isPartOf',
		'publisher',
		'breadcrumb',
		'mainEntity',
		'mainEntityOfPage',
		'author',
		'image',
		'primaryImageOfPage',
	);

	/* --------------------------------------------------------------------- */
	/* 1. Exactly one JSON-LD block per page type                            */
	/* --------------------------------------------------------------------- */

	/**
	 * Page-type provider for the single-block invariant.
	 *
	 * Each case returns a closure producing the URL (built lazily so factory
	 * fixtures exist) and whether a graph block is required (404 may emit none).
	 *
	 * @return array<string, array{0: callable, 1: bool}>
	 */
	public static function single_block_page_provider(): array {
		return array(
			'front page'      => array(
				static function (): string {
					self::factory()->post->create( array( 'post_status' => 'publish' ) );
					return home_url( '/' );
				},
				true,
			),
			'single post'     => array(
				static function (): string {
					$post_id = self::factory()->post->create(
						array(
							'post_status' => 'publish',
							'post_author' => self::factory()->user->create( array( 'role' => 'author' ) ),
						)
					);
					return (string) get_permalink( $post_id );
				},
				true,
			),
			'category archive' => array(
				static function (): string {
					$cat = self::factory()->category->create( array( 'name' => 'Edge' ) );
					self::factory()->post->create(
						array(
							'post_status'   => 'publish',
							'post_category' => array( $cat ),
						)
					);
					return (string) get_category_link( $cat );
				},
				true,
			),
			'author archive'  => array(
				static function (): string {
					$author = self::factory()->user->create( array( 'role' => 'author' ) );
					self::factory()->post->create(
						array(
							'post_status' => 'publish',
							'post_author' => $author,
						)
					);
					return (string) get_author_posts_url( $author );
				},
				true,
			),
			'404'             => array(
				static fn(): string => home_url( '/?p=99999999' ),
				false,
			),
		);
	}

	/**
	 * @dataProvider single_block_page_provider
	 *
	 * @param callable $make_url      URL factory.
	 * @param bool      $requires_graph Whether a graph block must be present.
	 * @return void
	 */
	public function test_exactly_one_json_ld_block_per_page_type( callable $make_url, bool $requires_graph ): void {
		$url = $make_url();

		$this->last_head = $this->capture_head( $url );
		$blocks          = $this->ld_json_blocks( $this->last_head );

		if ( $requires_graph ) {
			$this->assertCount( 1, $blocks, 'Exactly one JSON-LD block expected on this page type.' );
		} else {
			// A 404 may legitimately emit zero blocks; never more than one.
			$this->assertLessThanOrEqual( 1, count( $blocks ), 'At most one JSON-LD block on a 404.' );
		}

		// Whatever block exists must be valid JSON and invariant-clean.
		foreach ( $blocks as $json ) {
			$decoded = json_decode( $json, true );
			$this->assertIsArray( $decoded, 'JSON-LD block must be valid JSON.' );
			$this->assertSame( 'https://schema.org', $decoded['@context'] ?? null );
			$this->assertArrayHasKey( '@graph', $decoded );
			$this->assertGraphInvariants( $decoded['@graph'] );
		}
	}

	/* --------------------------------------------------------------------- */
	/* 2. Single @context at the envelope only                               */
	/* --------------------------------------------------------------------- */

	public function test_context_lives_only_on_the_envelope_never_on_nodes(): void {
		$post_id = $this->make_post( array( 'post_title' => 'Envelope Post' ) );

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$decoded = json_decode( $this->last_json, true );
		$this->assertArrayHasKey( '@context', $decoded, 'Envelope must carry @context.' );

		foreach ( $graph as $node ) {
			$this->assertArrayNotHasKey(
				'@context',
				$node,
				'No @graph node may carry its own @context: ' . wp_json_encode( $node['@type'] ?? null )
			);
		}
	}

	/* --------------------------------------------------------------------- */
	/* 3. No duplicate @id even with many providers active                   */
	/* --------------------------------------------------------------------- */

	public function test_no_duplicate_ids_with_many_providers_active(): void {
		$author_id = $this->make_author(
			array( 'display_name' => 'Multi Provider Author' ),
			array(
				'job_title' => 'Editor',
				'same_as'   => "https://example.com/a\nhttps://example.com/b",
			)
		);

		$post_id = $this->make_post_with_faq(
			array(
				array(
					'question' => 'Many providers?',
					'answer'   => 'Yes, all at once.',
				),
			),
			array(
				'post_title'  => 'Everything Post',
				'post_author' => $author_id,
			)
		);
		$this->set_featured_image( $post_id );
		$this->set_schema_types(
			$post_id,
			array( 'Product', 'Event' ),
			array(
				'Product' => array(
					'price'    => '9.99',
					'currency' => 'USD',
				),
				'Event'   => array(
					'startDate' => '2026-10-01T10:00',
				),
			)
		);

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		// Several node families must coexist (proves many providers fired).
		$this->assertNotNull( $this->node_of_type( $graph, 'BlogPosting' ) );
		$this->assertNotNull( $this->node_of_type( $graph, 'Product' ) );
		$this->assertNotNull( $this->node_of_type( $graph, 'FAQPage' ) );
		$this->assertNotNull( $this->node_of_type( $graph, 'ImageObject' ) );

		// Explicit duplicate-id count check on top of the harness invariant.
		$ids = array();
		foreach ( $graph as $node ) {
			$ids[] = (string) ( $node['@id'] ?? '' );
		}
		$this->assertSame(
			count( $ids ),
			count( array_unique( $ids ) ),
			'@id values must be globally unique across the whole graph.'
		);
	}

	/* --------------------------------------------------------------------- */
	/* 4. XSS in post title                                                  */
	/* --------------------------------------------------------------------- */

	public function test_xss_in_post_title_is_script_safe(): void {
		$post_id = $this->make_post(
			array( 'post_title' => 'Hello <script>alert(1)</script> & "quotes"' )
		);

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		// Raw JSON must be </script>-safe and decode cleanly.
		$this->assertStringNotContainsStringIgnoringCase( '</script', $this->last_json );
		$this->assertIsArray( json_decode( $this->last_json, true ) );

		// The WebPage name carries the title in a form that is not a live <script>.
		$webpage = $this->node_of_type( $graph, 'WebPage' );
		$this->assertNotNull( $webpage );
		$this->assertArrayHasKey( 'name', $webpage );
		$this->assertStringNotContainsStringIgnoringCase(
			'<script',
			(string) $webpage['name'],
			'A decoded node name must not contain a live <script> tag.'
		);
	}

	/* --------------------------------------------------------------------- */
	/* 5. XSS/HTML in description meta and excerpt                           */
	/* --------------------------------------------------------------------- */

	public function test_xss_in_description_meta_and_excerpt_is_safe(): void {
		$post_id = $this->make_post(
			array(
				'post_title'   => 'Described Post',
				'post_excerpt' => 'Excerpt with <img src=x onerror=alert(1)> danger',
			)
		);
		update_post_meta(
			$post_id,
			'_pwseo_description',
			'Meta desc </script><script>alert(2)</script> & co'
		);

		$this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$this->assertStringNotContainsStringIgnoringCase( '</script', $this->last_json );
		$this->assertIsArray( json_decode( $this->last_json, true ) );

		// No live script tag survives anywhere in any description value.
		$decoded = json_decode( $this->last_json, true );
		$this->assertStringNotContainsStringIgnoringCase(
			'<script',
			wp_json_encode( $decoded ),
			'No decoded value may contain a live <script> tag.'
		);
	}

	/* --------------------------------------------------------------------- */
	/* 6. XSS in author display name and person meta                         */
	/* --------------------------------------------------------------------- */

	public function test_xss_in_author_name_and_person_meta_is_safe(): void {
		$author_id = $this->make_author(
			array( 'display_name' => 'Eve <script>alert(3)</script>' ),
			array( 'job_title' => 'Chief </script><script>Hacker</script>' )
		);
		$post_id = $this->make_post(
			array(
				'post_title'  => 'Authored Post',
				'post_author' => $author_id,
			)
		);

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$this->assertStringNotContainsStringIgnoringCase( '</script', $this->last_json );
		$this->assertIsArray( json_decode( $this->last_json, true ) );

		$person = $this->node_of_type( $graph, 'Person' );
		$this->assertNotNull( $person );
		$this->assertArrayHasKey( 'name', $person );
		$this->assertStringNotContainsStringIgnoringCase(
			'<script',
			wp_json_encode( $person ),
			'The decoded Person node must not contain a live <script> tag.'
		);
	}

	/* --------------------------------------------------------------------- */
	/* 7. Unicode everywhere                                                 */
	/* --------------------------------------------------------------------- */

	public function test_unicode_round_trips_through_the_graph(): void {
		$title    = 'Crème brûlée 🍮 café — naïve façade';
		$author   = 'José Müller 🚀';
		$question = 'Comment ça va? 😀 Über naïveté?';

		$author_id = $this->make_author( array( 'display_name' => $author ) );
		$post_id   = $this->make_post_with_faq(
			array(
				array(
					'question' => $question,
					'answer'   => 'Très bien 🎉 — voilà.',
				),
			),
			array(
				'post_title'  => $title,
				'post_author' => $author_id,
			)
		);

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		// JSON_UNESCAPED_UNICODE: the literal characters survive in the raw JSON.
		$this->assertStringContainsString( '🍮', $this->last_json );
		$this->assertStringContainsString( 'José Müller', $this->last_json );

		$decoded = json_decode( $this->last_json, true );
		$this->assertIsArray( $decoded );

		$webpage = $this->node_of_type( $graph, 'WebPage' );
		$this->assertNotNull( $webpage );
		$this->assertStringContainsString( 'Crème brûlée', (string) $webpage['name'] );

		$person = $this->node_of_type( $graph, 'Person' );
		$this->assertNotNull( $person );
		$this->assertSame( $author, $person['name'] );
	}

	/* --------------------------------------------------------------------- */
	/* 8. Very long strings                                                   */
	/* --------------------------------------------------------------------- */

	public function test_very_long_strings_stay_a_single_valid_block(): void {
		$long_title = str_repeat( 'Word ', 1000 ); // 5000 chars.
		$long_desc  = str_repeat( 'x', 5000 );

		$post_id = $this->make_post( array( 'post_title' => trim( $long_title ) ) );
		update_post_meta( $post_id, '_pwseo_description', $long_desc );

		$this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$decoded = json_decode( $this->last_json, true );
		$this->assertIsArray( $decoded, 'Long strings must not break JSON encoding.' );
	}

	/* --------------------------------------------------------------------- */
	/* 9. Empty title                                                        */
	/* --------------------------------------------------------------------- */

	public function test_empty_title_never_emits_an_empty_name(): void {
		$post_id = $this->make_post( array( 'post_title' => '' ) );

		$this->graph_for( (string) get_permalink( $post_id ) );

		// assertGraphInvariants enforces "no empty string anywhere", so an empty
		// WebPage.name (or any blank value) would fail here rather than slip through.
		$this->assertGraphInvariants();
	}

	/* --------------------------------------------------------------------- */
	/* 10. Empty content and no excerpt                                      */
	/* --------------------------------------------------------------------- */

	public function test_empty_content_omits_description_and_word_count(): void {
		$post_id = $this->make_post(
			array(
				'post_title'   => 'Hollow Post',
				'post_content' => '',
				'post_excerpt' => '',
			)
		);

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$article = $this->node_of_type( $graph, 'BlogPosting' );
		$this->assertNotNull( $article );

		// Empty values are omitted rather than emitted as blanks/zeros.
		$this->assertArrayNotHasKey( 'description', $article, 'No description key for empty content/excerpt.' );
		$this->assertArrayNotHasKey( 'wordCount', $article, 'No wordCount key for empty content.' );
	}

	/* --------------------------------------------------------------------- */
	/* 11. Post with no author (post_author = 0)                             */
	/* --------------------------------------------------------------------- */

	public function test_post_with_no_author_has_no_author_key_or_person_node(): void {
		$post_id = wp_insert_post(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Orphaned Post',
				'post_content' => 'Some words for this orphaned post body.',
				'post_author'  => 0,
			)
		);
		$this->assertIsInt( $post_id );
		$this->assertGreaterThan( 0, $post_id );

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$article = $this->node_of_type( $graph, 'BlogPosting' );
		$this->assertNotNull( $article );

		// Author 0 is not a person: no author key, no dangling Person reference.
		$this->assertArrayNotHasKey( 'author', $article, 'A post with author 0 must not claim an author.' );

		// And no author Person node anchored to a user-0 archive should appear.
		$this->assertNull(
			$this->node_by_id( $graph, Schema_Ids::person_author( get_author_posts_url( 0 ) ) ),
			'No Person node should be emitted for the non-existent user 0.'
		);
	}

	/* --------------------------------------------------------------------- */
	/* 12. Draft post for an anonymous request                               */
	/* --------------------------------------------------------------------- */

	public function test_draft_post_does_not_emit_an_article_node_for_anonymous(): void {
		wp_set_current_user( 0 );

		$post_id = $this->make_post(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Unpublished Draft',
			)
		);

		$this->last_head = $this->capture_head( (string) get_permalink( $post_id ) );
		$blocks          = $this->ld_json_blocks( $this->last_head );

		// A draft is not a public singular: the page should 404 / not be singular,
		// so no Article node must describe it. Be robust about how WP routes it.
		foreach ( $blocks as $json ) {
			$decoded = json_decode( $json, true );
			$this->assertIsArray( $decoded );
			$graph = $decoded['@graph'] ?? array();
			$this->assertGraphInvariants( $graph );
			$this->assertNull(
				$this->node_of_type( $graph, 'BlogPosting' ),
				'A draft post must not surface an Article node to anonymous visitors.'
			);
		}
	}

	/* --------------------------------------------------------------------- */
	/* 13. Password-protected post                                           */
	/* --------------------------------------------------------------------- */

	public function test_password_protected_post_still_describes_the_page(): void {
		$post_id = $this->make_post(
			array(
				'post_title'    => 'Secret Post',
				'post_password' => 'hunter2',
				'post_content'  => 'Gated body content with several words.',
			)
		);

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		// Schema still describes the (singular) page even though content is gated.
		$this->assertNotNull( $this->node_of_type( $graph, 'WebPage' ) );
	}

	/* --------------------------------------------------------------------- */
	/* 14. Attachment page                                                    */
	/* --------------------------------------------------------------------- */

	public function test_attachment_page_emits_a_webpage_node(): void {
		$post_id       = $this->make_post( array( 'post_title' => 'Host Post' ) );
		$attachment_id = $this->set_featured_image( $post_id );

		$attachment_url = (string) get_permalink( $attachment_id );
		$this->assertNotEmpty( $attachment_url, 'Attachment must have a permalink.' );

		$this->go_to( $attachment_url );
		$this->assertTrue( is_attachment(), 'URL must resolve to an attachment singular.' );

		$graph = $this->graph_for( $attachment_url );
		$this->assertGraphInvariants();

		$this->assertNotNull(
			$this->node_of_type( $graph, 'WebPage' ),
			'An attachment singular must emit a WebPage node.'
		);
	}

	/* --------------------------------------------------------------------- */
	/* 15. Empty tagline and no logo                                         */
	/* --------------------------------------------------------------------- */

	public function test_empty_tagline_and_no_logo_omit_those_keys(): void {
		update_option( 'blogdescription', '' );

		$this->make_post();
		$graph = $this->graph_for( home_url( '/' ) );
		$this->assertGraphInvariants();

		$home    = home_url( '/' );
		$website = $this->node_by_id( $graph, Schema_Ids::website( $home ) );
		$this->assertNotNull( $website );
		$this->assertArrayNotHasKey( 'description', $website, 'Empty tagline must omit WebSite.description.' );

		$organization = $this->node_by_id( $graph, Schema_Ids::organization( $home ) );
		$this->assertNotNull( $organization );
		$this->assertArrayNotHasKey( 'logo', $organization, 'No logo configured must omit Organization.logo.' );
	}

	/* --------------------------------------------------------------------- */
	/* 16. HTML entities in site name                                        */
	/* --------------------------------------------------------------------- */

	public function test_html_entities_in_site_name_are_safe(): void {
		update_option( 'blogname', 'Tom & Jerry\'s "Site"' );

		$this->make_post();
		$graph = $this->graph_for( home_url( '/' ) );
		$this->assertGraphInvariants();

		$this->assertStringNotContainsStringIgnoringCase( '</script', $this->last_json );
		$this->assertIsArray( json_decode( $this->last_json, true ) );

		$home    = home_url( '/' );
		$website = $this->node_by_id( $graph, Schema_Ids::website( $home ) );
		$this->assertNotNull( $website );
		$this->assertArrayHasKey( 'name', $website );

		// The ampersand round-trips literally (decoded), not as a raw script tag.
		$this->assertStringContainsString( 'Tom', (string) $website['name'] );
		$this->assertStringNotContainsStringIgnoringCase( '<script', wp_json_encode( $website ) );
	}

	/* --------------------------------------------------------------------- */
	/* 17. Real referential integrity walk                                   */
	/* --------------------------------------------------------------------- */

	public function test_every_inline_reference_resolves_to_a_real_node(): void {
		$author_id = $this->make_author( array( 'display_name' => 'Ref Author' ) );
		$category  = self::factory()->category->create( array( 'name' => 'Refs' ) );
		$post_id   = $this->make_post(
			array(
				'post_title'    => 'Reference Post',
				'post_author'   => $author_id,
				'post_category' => array( $category ),
			)
		);
		$this->set_featured_image( $post_id );

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$present = array();
		foreach ( $graph as $node ) {
			$present[ (string) ( $node['@id'] ?? '' ) ] = true;
		}

		// Independently walk the high-value reference keys and assert each
		// referenced @id exists in the same graph (double-checks the harness).
		foreach ( $graph as $node ) {
			foreach ( self::IN_PAGE_REFERENCE_KEYS as $key ) {
				if ( ! isset( $node[ $key ] ) ) {
					continue;
				}
				$this->assert_reference_value_resolves( $node[ $key ], $key, $present );
			}

			// Breadcrumb item lists also carry @id references that must resolve
			// to real targets, but breadcrumb item URLs are not nodes themselves;
			// only the nested pure { @id } reference stubs are validated here.
			if ( 'BreadcrumbList' === ( $node['@type'] ?? null ) && isset( $node['itemListElement'] ) ) {
				$this->assertNotEmpty( $node['itemListElement'] );
			}
		}
	}

	/**
	 * Assert a reference value (an `@id` stub, a list of stubs, or an inline node
	 * that carries an `@id`) resolves to a node present in the graph.
	 *
	 * @param mixed               $value   Reference value.
	 * @param string              $key     Property name (diagnostics).
	 * @param array<string, bool> $present Set of present `@id`s.
	 * @return void
	 */
	private function assert_reference_value_resolves( mixed $value, string $key, array $present ): void {
		if ( ! is_array( $value ) ) {
			return;
		}

		// A list of references.
		if ( array_is_list( $value ) ) {
			foreach ( $value as $item ) {
				$this->assert_reference_value_resolves( $item, $key, $present );
			}
			return;
		}

		// A pure reference stub OR an inline node carrying an @id; either way the
		// @id must name a node that exists in the graph.
		if ( isset( $value['@id'] ) && is_string( $value['@id'] ) ) {
			$this->assertArrayHasKey(
				$value['@id'],
				$present,
				"Reference under '{$key}' points at a missing node: " . $value['@id']
			);
		}
	}

	/* --------------------------------------------------------------------- */
	/* 18. Public pwseo_schema_graph_nodes filter                            */
	/* --------------------------------------------------------------------- */

	public function test_filter_can_append_a_custom_node(): void {
		$post_id  = $this->make_post( array( 'post_title' => 'Filtered Append' ) );
		$page     = (string) get_permalink( $post_id );
		$custom_id = $page . '#custom-append';

		$filter = static function ( array $nodes ) use ( $page, $custom_id ): array {
			$nodes[] = array(
				'@type'            => 'SpecialAnnouncement',
				'@id'              => $custom_id,
				'name'             => 'Injected Node',
				'mainEntityOfPage' => array( '@id' => Schema_Ids::webpage( $page ) ),
			);
			return $nodes;
		};
		add_filter( 'pwseo_schema_graph_nodes', $filter );

		try {
			$graph = $this->graph_for( $page );
			$this->assertGraphInvariants();

			$injected = $this->node_by_id( $graph, $custom_id );
			$this->assertNotNull( $injected, 'Appended node must appear in the graph.' );
			$this->assertSame( 'Injected Node', $injected['name'] );
		} finally {
			remove_filter( 'pwseo_schema_graph_nodes', $filter );
		}
	}

	public function test_filter_can_modify_an_existing_node(): void {
		$this->make_post();
		$home   = home_url( '/' );
		$org_id = Schema_Ids::organization( $home );

		$filter = static function ( array $nodes ) use ( $org_id ): array {
			foreach ( $nodes as &$node ) {
				if ( ( $node['@id'] ?? null ) === $org_id ) {
					$node['slogan'] = 'Filter Was Here';
				}
			}
			unset( $node );
			return $nodes;
		};
		add_filter( 'pwseo_schema_graph_nodes', $filter );

		try {
			$graph = $this->graph_for( $home );
			$this->assertGraphInvariants();

			$organization = $this->node_by_id( $graph, $org_id );
			$this->assertNotNull( $organization );
			$this->assertSame( 'Filter Was Here', $organization['slogan'] ?? null );
		} finally {
			remove_filter( 'pwseo_schema_graph_nodes', $filter );
		}
	}

	public function test_filter_can_remove_a_node(): void {
		$this->make_post();
		$home       = home_url( '/' );
		$website_id = Schema_Ids::website( $home );

		$filter = static function ( array $nodes ) use ( $website_id ): array {
			return array_values(
				array_filter(
					$nodes,
					static fn( array $node ): bool => ( $node['@id'] ?? null ) !== $website_id
				)
			);
		};
		add_filter( 'pwseo_schema_graph_nodes', $filter );

		try {
			// Removing WebSite leaves WebPage.isPartOf dangling, so the harness'
			// referential-integrity invariant would fail. Inspect the raw graph
			// directly instead of asserting full invariants here.
			$this->last_head = $this->capture_head( $home );
			$blocks          = $this->ld_json_blocks( $this->last_head );
			$this->assertCount( 1, $blocks );
			$graph = json_decode( $blocks[0], true )['@graph'];

			$this->assertNull(
				$this->node_by_id( $graph, $website_id ),
				'Filtered-out WebSite node must be absent from the graph.'
			);
		} finally {
			remove_filter( 'pwseo_schema_graph_nodes', $filter );
		}
	}

	/* --------------------------------------------------------------------- */
	/* 19. Two posts in sequence: no leakage between renders                 */
	/* --------------------------------------------------------------------- */

	public function test_two_sequential_renders_do_not_leak_between_each_other(): void {
		$first_id  = $this->make_post( array( 'post_title' => 'First Render' ) );
		$second_id = $this->make_post( array( 'post_title' => 'Second Render' ) );

		$first_url  = (string) get_permalink( $first_id );
		$second_url = (string) get_permalink( $second_id );

		$first_graph = $this->graph_for( $first_url );
		$this->assertGraphInvariants();
		$this->assertNotNull( $this->node_by_id( $first_graph, Schema_Ids::webpage( $first_url ) ) );
		$this->assertNull( $this->node_by_id( $first_graph, Schema_Ids::webpage( $second_url ) ) );

		$second_graph = $this->graph_for( $second_url );
		$this->assertGraphInvariants();
		$this->assertNotNull( $this->node_by_id( $second_graph, Schema_Ids::webpage( $second_url ) ) );
		$this->assertNull(
			$this->node_by_id( $second_graph, Schema_Ids::webpage( $first_url ) ),
			'The second render must not leak the first page WebPage @id.'
		);
	}

	/* --------------------------------------------------------------------- */
	/* 20. White-box Schema_Context on a paginated archive                   */
	/* --------------------------------------------------------------------- */

	public function test_schema_context_reflects_page_two_of_a_paginated_archive(): void {
		$category = self::factory()->category->create( array( 'name' => 'Paged' ) );

		// Enough posts to guarantee a second page at the default per-page setting.
		update_option( 'posts_per_page', 2 );
		for ( $i = 0; $i < 6; $i++ ) {
			self::factory()->post->create(
				array(
					'post_status'   => 'publish',
					'post_category' => array( $category ),
				)
			);
		}

		// Rewrite-independent ?paged=2 form reliably produces a paginated view.
		$this->go_to( add_query_arg( 'paged', 2, get_category_link( $category ) ) );

		$this->assertTrue( is_paged(), 'go_to must land on a paginated view.' );

		$context = Schema_Context::for_current_request( new Null_Provider() );

		$this->assertTrue( $context->is_paged(), 'Context must report a paged view.' );
		$this->assertSame( 2, $context->get_page_number(), 'Context page number must be 2.' );

		$canonical = $context->get_canonical_url();
		$this->assertTrue(
			str_contains( $canonical, 'page/2' ) || str_contains( $canonical, 'paged=2' ),
			'Canonical URL must reflect the page-2 archive URL: ' . $canonical
		);
	}
}
