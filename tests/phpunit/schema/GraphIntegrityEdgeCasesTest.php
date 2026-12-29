<?php
/**
 * Cross-cutting adversarial and integrity tests for the unified JSON-LD @graph.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Schema\Schema_Ids;

final class GraphIntegrityEdgeCasesTest extends Schema_Graph_TestCase {

	public function test_context_envelope_only_and_kitchen_sink_unique_ids(): void {
		$author_id = $this->make_author(
			array( 'display_name' => 'Multi Provider Author' ),
			array( 'job_title' => 'Editor', 'same_as' => "https://example.com/a\nhttps://example.com/b" )
		);
		$post_id = $this->make_post_with_faq(
			array( array( 'question' => 'Many providers?', 'answer' => 'Yes, all at once.' ) ),
			array( 'post_title' => 'Everything Post', 'post_author' => $author_id )
		);
		$this->set_featured_image( $post_id );
		$this->set_schema_types(
			$post_id,
			array( 'Product', 'Event' ),
			array(
				'Product' => array( 'price' => '9.99', 'currency' => 'USD' ),
				'Event'   => array( 'startDate' => '2026-10-01T10:00' ),
			)
		);

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$decoded = json_decode( $this->last_json, true );
		$this->assertArrayHasKey( '@context', $decoded );
		foreach ( $graph as $node ) {
			$this->assertArrayNotHasKey( '@context', $node );
		}

		foreach ( array( 'BlogPosting', 'Product', 'Event', 'FAQPage', 'ImageObject', 'Person', 'BreadcrumbList' ) as $type ) {
			$this->assertNotNull( $this->node_of_type( $graph, $type ), "Expected {$type} in kitchen-sink graph." );
		}

		$ids = array_column( $graph, '@id' );
		$this->assertSame( count( $ids ), count( array_unique( $ids ) ) );
	}

	/**
	 * @return array<string, array{0: callable}>
	 */
	public static function hostile_input_provider(): array {
		return array(
			'xss post title'       => array(
				static fn( self $t ): string => (string) get_permalink(
					$t->make_post( array( 'post_title' => 'Hello <script>alert(1)</script> & "quotes"' ) )
				),
			),
			'xss meta & excerpt'   => array(
				static function ( self $t ): string {
					$post_id = $t->make_post( array( 'post_excerpt' => 'Excerpt <img src=x onerror=alert(1)> danger' ) );
					update_post_meta( $post_id, '_pwseo_description', 'Meta </script><script>alert(2)</script> & co' );
					return (string) get_permalink( $post_id );
				},
			),
			'xss author & meta'    => array(
				static function ( self $t ): string {
					$author = $t->make_author(
						array( 'display_name' => 'Eve <script>alert(3)</script>' ),
						array( 'job_title' => 'Chief </script><script>Hacker</script>' )
					);
					return (string) get_permalink( $t->make_post( array( 'post_author' => $author ) ) );
				},
			),
			'html entities site'   => array(
				static function ( self $t ): string {
					update_option( 'blogname', 'Tom & Jerry\'s "Site"' );
					$t->make_post();
					return home_url( '/' );
				},
			),
			'xss custom org name'  => array(
				static function ( self $t ): string {
					update_option( 'pwseo_schema_org_name_custom', true );
					update_option( 'pwseo_schema_org_name_en', 'Schema </script> Organization' );
					$t->make_post();
					return home_url( '/' );
				},
			),
		);
	}

	/**
	 * @dataProvider hostile_input_provider
	 */
	public function test_hostile_inputs_stay_valid_and_script_safe( callable $setup_url ): void {
		$url   = (string) $setup_url( $this );
		$graph = $this->graph_for( $url );
		$this->assertGraphInvariants();

		$this->assertStringNotContainsStringIgnoringCase( '</script', $this->last_json );
		$decoded = json_decode( $this->last_json, true );
		$this->assertIsArray( $decoded );

		// Custom org name case must HEX_TAG-escape angle brackets rather than emit raw tags.
		if ( get_option( 'pwseo_schema_org_name_custom' ) ) {
			$this->assertStringContainsString( 'Schema \\u003C', $this->last_json );
			$this->assertStringNotContainsString( 'Schema </script> Organization', $this->last_json );
		} else {
			$this->assertStringNotContainsStringIgnoringCase( '<script', (string) wp_json_encode( $graph ) );
			if ( str_contains( (string) get_option( 'blogname' ), 'Tom' ) ) {
				$website = $this->node_by_id( $graph, Schema_Ids::website( home_url( '/' ) ) );
				$this->assertStringContainsString( 'Tom', (string) ( $website['name'] ?? '' ) );
			}
		}
	}

	public function test_unicode_and_very_long_strings_round_trip(): void {
		$author  = 'José Müller 🚀';
		$post_id = $this->make_post_with_faq(
			array( array( 'question' => 'Comment ça va? 😀 Über naïveté?', 'answer' => 'Très bien 🎉 — voilà.' ) ),
			array(
				'post_title'  => 'Crème brûlée 🍮 café — naïve façade ' . str_repeat( 'Word ', 1000 ),
				'post_author' => $this->make_author( array( 'display_name' => $author ) ),
			)
		);
		update_post_meta( $post_id, '_pwseo_description', str_repeat( 'x', 5000 ) );

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$this->assertStringContainsString( '🍮', $this->last_json );
		$this->assertStringContainsString( 'José Müller', $this->last_json );
		$this->assertStringContainsString( 'Crème brûlée', (string) ( $this->node_of_type( $graph, 'WebPage' )['name'] ?? '' ) );
		$this->assertSame( $author, $this->node_of_type( $graph, 'Person' )['name'] ?? null );
	}

	public function test_empty_title_missing_author_and_empty_tagline(): void {
		update_option( 'blogdescription', '' );

		$post_id = wp_insert_post(
			array(
				'post_status'  => 'publish',
				'post_title'   => '',
				'post_content' => 'Body words for orphaned post.',
				'post_author'  => 0,
			)
		);
		$this->assertIsInt( $post_id );

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$article = $this->node_of_type( $graph, 'BlogPosting' );
		$this->assertNotNull( $article );
		$this->assertArrayNotHasKey( 'author', $article );
		$this->assertNull( $this->node_by_id( $graph, Schema_Ids::person_author( get_author_posts_url( 0 ) ) ) );

		$website = $this->node_by_id( $graph, Schema_Ids::website( home_url( '/' ) ) );
		$this->assertNotNull( $website );
		$this->assertArrayNotHasKey( 'description', $website );
	}

	public function test_draft_password_protected_and_attachment_contexts(): void {
		// Draft hidden from anonymous visitors.
		wp_set_current_user( 0 );
		$draft_id        = $this->make_post( array( 'post_status' => 'draft', 'post_title' => 'Unpublished Draft' ) );
		$this->last_head = $this->capture_head( (string) get_permalink( $draft_id ) );
		foreach ( $this->ld_json_blocks( $this->last_head ) as $json ) {
			$graph = json_decode( $json, true )['@graph'] ?? array();
			$this->assertGraphInvariants( $graph );
			$this->assertNull( $this->node_of_type( $graph, 'BlogPosting' ) );
		}

		// Password-protected post still describes its WebPage.
		$secret_id    = $this->make_post( array( 'post_title' => 'Secret', 'post_password' => 'hunter2' ) );
		$secret_graph = $this->graph_for( (string) get_permalink( $secret_id ) );
		$this->assertGraphInvariants();
		$this->assertNotNull( $this->node_of_type( $secret_graph, 'WebPage' ) );

		// Attachment singular emits a WebPage.
		$host_id        = $this->make_post( array( 'post_title' => 'Host Post' ) );
		$attachment_id  = $this->set_featured_image( $host_id );
		$attachment_url = (string) get_permalink( $attachment_id );
		$att_graph      = $this->graph_for( $attachment_url );
		$this->assertTrue( is_attachment() );
		$this->assertGraphInvariants();
		$this->assertNotNull( $this->node_of_type( $att_graph, 'WebPage' ) );
	}

	public function test_pwseo_schema_graph_nodes_filter_append_modify_and_remove(): void {
		$post_id    = $this->make_post( array( 'post_title' => 'Filtered' ) );
		$page       = (string) get_permalink( $post_id );
		$home       = home_url( '/' );
		$org_id     = Schema_Ids::organization( $home );
		$website_id = Schema_Ids::website( $home );
		$custom_id  = $page . '#custom-append';

		$append_and_modify = static function ( array $nodes ) use ( $page, $org_id, $custom_id ): array {
			foreach ( $nodes as &$node ) {
				if ( ( $node['@id'] ?? null ) === $org_id ) {
					$node['slogan'] = 'Filter Was Here';
				}
			}
			unset( $node );
			$nodes[] = array(
				'@type'            => 'SpecialAnnouncement',
				'@id'              => $custom_id,
				'name'             => 'Injected Node',
				'mainEntityOfPage' => array( '@id' => Schema_Ids::webpage( $page ) ),
			);
			return $nodes;
		};
		add_filter( 'pwseo_schema_graph_nodes', $append_and_modify );
		try {
			$graph = $this->graph_for( $page );
			$this->assertGraphInvariants();
			$this->assertSame( 'Injected Node', $this->node_by_id( $graph, $custom_id )['name'] ?? null );
			$this->assertSame( 'Filter Was Here', $this->node_by_id( $graph, $org_id )['slogan'] ?? null );
		} finally {
			remove_filter( 'pwseo_schema_graph_nodes', $append_and_modify );
		}

		$remove = static fn( array $nodes ): array => array_values(
			array_filter( $nodes, static fn( array $n ): bool => ( $n['@id'] ?? null ) !== $website_id )
		);
		add_filter( 'pwseo_schema_graph_nodes', $remove );
		try {
			$blocks = $this->ld_json_blocks( $this->capture_head( $home ) );
			$this->assertCount( 1, $blocks );
			$raw_graph = json_decode( $blocks[0], true )['@graph'];
			$this->assertNull( $this->node_by_id( $raw_graph, $website_id ) );
		} finally {
			remove_filter( 'pwseo_schema_graph_nodes', $remove );
		}
	}

	public function test_sequential_renders_do_not_leak_state(): void {
		$first_url  = (string) get_permalink( $this->make_post( array( 'post_title' => 'First Render' ) ) );
		$second_url = (string) get_permalink( $this->make_post( array( 'post_title' => 'Second Render' ) ) );

		$first_graph = $this->graph_for( $first_url );
		$this->assertGraphInvariants();
		$this->assertNotNull( $this->node_by_id( $first_graph, Schema_Ids::webpage( $first_url ) ) );
		$this->assertNull( $this->node_by_id( $first_graph, Schema_Ids::webpage( $second_url ) ) );

		$second_graph = $this->graph_for( $second_url );
		$this->assertGraphInvariants();
		$this->assertNotNull( $this->node_by_id( $second_graph, Schema_Ids::webpage( $second_url ) ) );
		$this->assertNull( $this->node_by_id( $second_graph, Schema_Ids::webpage( $first_url ) ) );
	}
}
