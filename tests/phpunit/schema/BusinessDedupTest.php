<?php
/**
 * Business-node de-duplication integration tests.
 *
 * A page-level LocalBusiness backed by the site's own configured Location is the
 * same entity as the site Organization, so it must merge into the canonical
 * #organization node (one business, enriched) instead of emitting a duplicate.
 * A LocalBusiness backed by a different Location is a distinct business and
 * keeps its own node.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Schema\Schema_Ids;

final class BusinessDedupTest extends Schema_Graph_TestCase {

	/**
	 * A valid Location record for tests.
	 *
	 * @param string $name City label to vary identity.
	 * @return array<string, mixed>
	 */
	private function location( string $name ): array {
		return array(
			'internal_name' => $name,
			'name'          => $name,
			'name_custom'   => true,
			'is_local'      => true,
			'business_type' => 'LocalBusiness',
			'street'        => '1 ' . $name . ' Street',
			'city'          => $name,
			'postal'        => '0000',
			'region'        => 'XX',
			'country'       => 'CH',
		);
	}

	public function test_site_business_localbusiness_merges_into_organization(): void {
		update_option( 'pwseo_locations', array( 'loc_1' => $this->location( 'HQ' ) ) );
		update_option( 'pwseo_schema_location', 'loc_1' );

		$post_id = $this->make_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'Our Services',
			)
		);
		$this->set_schema_types( $post_id, array( 'LocalBusiness' ), array( 'LocalBusiness' => array( '_location_id' => 'loc_1' ) ) );
		$this->set_featured_image( $post_id );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$home = home_url( '/' );
		$page = get_permalink( $post_id );

		// The canonical business node exists; there is NO separate page-level one.
		$org = $this->node_by_id( $graph, Schema_Ids::organization( $home ) );
		$this->assertNotNull( $org );
		$this->assertNull( $this->node_by_id( $graph, Schema_Ids::node( $page, 'localbusiness' ) ) );

		// Exactly one business (LocalBusiness) node in the whole graph.
		$this->assertCount( 1, $this->nodes_of_type( $graph, 'LocalBusiness' ) );

		// The page's unique data (its featured image) was merged into #organization.
		$this->assertArrayHasKey( 'image', $org, 'The page-level business image should be folded into #organization.' );
		$this->assertStringContainsString( 'canola', (string) wp_json_encode( $org['image'] ) );

		// A non-front page does not turn the business into the page's main entity.
		$this->assertArrayNotHasKey( 'mainEntityOfPage', $org );
	}

	public function test_localbusiness_with_a_different_location_stays_separate(): void {
		update_option(
			'pwseo_locations',
			array(
				'loc_1' => $this->location( 'HQ' ),
				'loc_2' => $this->location( 'Partner' ),
			)
		);
		update_option( 'pwseo_schema_location', 'loc_1' );

		$post_id = $this->make_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'Partner Listing',
			)
		);
		$this->set_schema_types( $post_id, array( 'LocalBusiness' ), array( 'LocalBusiness' => array( '_location_id' => 'loc_2' ) ) );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$home = home_url( '/' );
		$page = get_permalink( $post_id );

		// The site business and the different-location business are separate nodes.
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::organization( $home ) ) );
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::node( $page, 'localbusiness' ) ) );
		$this->assertCount( 2, $this->nodes_of_type( $graph, 'LocalBusiness' ) );
	}
}
