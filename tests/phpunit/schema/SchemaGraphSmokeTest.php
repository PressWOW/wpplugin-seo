<?php
/**
 * Smoke + harness-validation tests for the unified JSON-LD @graph.
 *
 * Renders real pages through the fully-booted plugin (all providers combined)
 * and asserts the structural first-principles invariants plus presence of the
 * expected nodes for representative scenarios.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Schema\Schema_Ids;

final class SchemaGraphSmokeTest extends Schema_Graph_TestCase {

	public function test_single_blog_post_combines_all_core_nodes(): void {
		$author_id = $this->make_author(
			array( 'display_name' => 'Dana Writer' ),
			array(
				'given_name' => 'Dana',
				'job_title'  => 'Journalist',
				'same_as'    => "https://example.com/dana\nhttps://github.com/dana",
			)
		);

		$category = self::factory()->category->create( array( 'name' => 'Reports' ) );
		$post_id  = $this->make_post(
			array(
				'post_title'    => 'A Combined Post',
				'post_author'   => $author_id,
				'post_category' => array( $category ),
			)
		);
		$this->set_featured_image( $post_id );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$home = home_url( '/' );
		$page = get_permalink( $post_id );

		// Every core node is present and combined into one graph.
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::organization( $home ) ) );
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::website( $home ) ) );
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::webpage( $page ) ) );
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::breadcrumb( $page ) ) );
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::primary_image( $page ) ) );
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::person_author( get_author_posts_url( $author_id ) ) ) );

		$article = $this->node_of_type( $graph, 'BlogPosting' );
		$this->assertNotNull( $article );

		// Cross-node wiring resolves to the real nodes.
		$this->assertSame( Schema_Ids::webpage( $page ), $article['mainEntityOfPage']['@id'] );
		$this->assertSame( Schema_Ids::organization( $home ), $article['publisher']['@id'] );
		$this->assertSame(
			Schema_Ids::person_author( get_author_posts_url( $author_id ) ),
			$article['author']['@id']
		);
	}

	public function test_post_with_multiple_rich_types_and_faq(): void {
		$post_id = $this->make_post_with_faq(
			array(
				array(
					'question' => 'Is it tested?',
					'answer'   => 'Yes, extensively.',
				),
			),
			array( 'post_title' => 'Bundle Post' )
		);

		$this->set_schema_types(
			$post_id,
			array( 'Product', 'Event' ),
			array(
				'Product' => array(
					'price'    => '19.99',
					'currency' => 'USD',
				),
				'Event'   => array(
					'startDate' => '2026-09-01T10:00',
				),
			)
		);

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		// BlogPosting (post-type default) coexists with Product, Event and FAQPage.
		$this->assertNotNull( $this->node_of_type( $graph, 'BlogPosting' ) );
		$this->assertNotNull( $this->node_of_type( $graph, 'Product' ) );
		$this->assertNotNull( $this->node_of_type( $graph, 'Event' ) );
		$this->assertNotNull( $this->node_of_type( $graph, 'FAQPage' ) );

		$page = get_permalink( $post_id );
		foreach ( array( 'Product', 'Event', 'FAQPage' ) as $type ) {
			$node = $this->node_of_type( $graph, $type );
			$this->assertSame( Schema_Ids::webpage( $page ), $node['mainEntityOfPage']['@id'], "{$type} must link the WebPage." );
		}
	}

	public function test_blog_index_front_page_emits_collection_and_blog(): void {
		$this->make_post( array( 'post_title' => 'Indexed Post' ) );

		$graph = $this->graph_for( home_url( '/' ) );
		$this->assertGraphInvariants();

		$home = home_url( '/' );
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::organization( $home ) ) );
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::website( $home ) ) );
		$this->assertNotNull( $this->node_of_type( $graph, 'CollectionPage' ) );
		$this->assertNotNull( $this->node_of_type( $graph, 'Blog' ) );
	}

	public function test_site_represents_person_routes_publisher(): void {
		$owner = $this->make_author( array( 'role' => 'administrator', 'display_name' => 'Site Owner' ) );
		$this->set_site_person( $owner );

		$post_id = $this->make_post( array( 'post_title' => 'Owned Post' ) );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$home    = home_url( '/' );
		$website = $this->node_by_id( $graph, Schema_Ids::website( $home ) );
		$this->assertNotNull( $website );

		// Publisher routes to the site Person node, which exists in the graph.
		$this->assertSame( Schema_Ids::site_person( $home ), $website['publisher']['@id'] );
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::site_person( $home ) ) );
	}

	public function test_404_graph_has_no_dangling_references(): void {
		$graph = $this->graph_for( home_url( '/?p=99999999' ) );

		// Whatever is emitted on a 404 must still satisfy referential integrity.
		$this->assertGraphInvariants();
		$this->assertNull( $this->node_of_type( $graph, 'WebPage' ) );
	}
}
