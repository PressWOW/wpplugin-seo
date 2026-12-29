<?php
/**
 * Graph_Collector same-@id merge and LocalBusiness de-duplication tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Contracts\Graph_Node_Provider;
use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;

final class GraphMergeAndDedupTest extends Schema_Graph_TestCase {

	/**
	 * @param array<int, array<string, mixed>> $nodes Nodes to return.
	 */
	private function fixed_provider( array $nodes ): Graph_Node_Provider {
		return new class( $nodes ) implements Graph_Node_Provider {
			/**
			 * @param array<int, array<string, mixed>> $nodes Nodes.
			 */
			public function __construct( private array $nodes ) {}

			public function provide_nodes( Schema_Context $context ): array {
				return $this->nodes;
			}
		};
	}

	/**
	 * @return array<string, mixed>
	 */
	private function location_record( string $name ): array {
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

	public function test_same_id_nodes_merge_with_priority_and_deduplicated_lists(): void {
		$lang      = new Null_Provider();
		$collector = new Graph_Collector( $lang );
		$id        = 'https://example.org/#organization';

		$collector->register_provider(
			$this->fixed_provider(
				array(
					array(
						'@type'  => 'Organization',
						'@id'    => $id,
						'name'   => 'Base Co',
						'sameAs' => array( 'https://a.test' ),
						'image'  => array( '@id' => 'https://example.org/#logo' ),
					),
				)
			),
			10
		);
		$collector->register_provider(
			$this->fixed_provider(
				array(
					array(
						'@type'            => 'Organization',
						'@id'              => $id,
						'name'             => 'Other Co',
						'sameAs'           => array( 'https://a.test', 'https://b.test' ),
						'image'            => 'https://example.org/team.jpg',
						'telephone'        => '+41 00 000',
						'mainEntityOfPage' => array( '@id' => 'https://example.org/#webpage' ),
					),
				)
			),
			60
		);

		$this->go_to( '/' );
		$graph = $collector->build_graph( Schema_Context::for_current_request( $lang ) );

		$orgs = array_values( array_filter( $graph['@graph'], static fn( array $n ): bool => ( $n['@id'] ?? '' ) === $id ) );
		$this->assertCount( 1, $orgs, 'Nodes sharing an @id must merge into one.' );
		$org = $orgs[0];

		$this->assertSame( 'Base Co', $org['name'], 'Higher-priority node wins scalar conflicts.' );
		$this->assertSame( '+41 00 000', $org['telephone'] );
		$this->assertSame( array( '@id' => 'https://example.org/#webpage' ), $org['mainEntityOfPage'] );
		$this->assertSame( array( 'https://a.test', 'https://b.test' ), array_values( $org['sameAs'] ) );
		$this->assertContains( array( '@id' => 'https://example.org/#logo' ), $org['image'] );
		$this->assertContains( 'https://example.org/team.jpg', $org['image'] );
	}

	public function test_distinct_ids_stay_separate(): void {
		$lang      = new Null_Provider();
		$collector = new Graph_Collector( $lang );

		$collector->register_provider(
			$this->fixed_provider( array( array( '@type' => 'Organization', '@id' => 'https://example.org/#organization', 'name' => 'A' ) ) ),
			10
		);
		$collector->register_provider(
			$this->fixed_provider( array( array( '@type' => 'LocalBusiness', '@id' => 'https://example.org/page/#localbusiness', 'name' => 'B' ) ) ),
			60
		);

		$this->go_to( '/' );
		$graph = $collector->build_graph( Schema_Context::for_current_request( $lang ) );
		$ids   = array_column( $graph['@graph'], '@id' );

		$this->assertContains( 'https://example.org/#organization', $ids );
		$this->assertContains( 'https://example.org/page/#localbusiness', $ids );
	}

	public function test_site_location_localbusiness_merges_into_organization(): void {
		update_option( 'pwseo_locations', array( 'loc_1' => $this->location_record( 'HQ' ) ) );
		update_option( 'pwseo_schema_location', 'loc_1' );

		$post_id = $this->make_post( array( 'post_type' => 'page', 'post_title' => 'Our Services' ) );
		$this->set_schema_types( $post_id, array( 'LocalBusiness' ), array( 'LocalBusiness' => array( '_location_id' => 'loc_1' ) ) );
		$this->set_featured_image( $post_id );

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$home = home_url( '/' );
		$page = (string) get_permalink( $post_id );

		$org = $this->node_by_id( $graph, Schema_Ids::organization( $home ) );
		$this->assertNotNull( $org );
		$this->assertNull( $this->node_by_id( $graph, Schema_Ids::node( $page, 'localbusiness' ) ) );
		$this->assertCount( 1, $this->nodes_of_type( $graph, 'LocalBusiness' ) );

		$this->assertArrayHasKey( 'image', $org, 'Page featured image should fold into #organization.' );
		$this->assertStringContainsString( 'canola', (string) wp_json_encode( $org['image'] ) );
		$this->assertArrayNotHasKey( 'mainEntityOfPage', $org );
	}

	public function test_non_site_location_localbusiness_emits_separate_node(): void {
		update_option(
			'pwseo_locations',
			array(
				'loc_1' => $this->location_record( 'HQ' ),
				'loc_2' => $this->location_record( 'Partner' ),
			)
		);
		update_option( 'pwseo_schema_location', 'loc_1' );

		$post_id = $this->make_post( array( 'post_type' => 'page', 'post_title' => 'Partner Listing' ) );
		$this->set_schema_types( $post_id, array( 'LocalBusiness' ), array( 'LocalBusiness' => array( '_location_id' => 'loc_2' ) ) );

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::organization( home_url( '/' ) ) ) );
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::node( (string) get_permalink( $post_id ), 'localbusiness' ) ) );
		$this->assertCount( 2, $this->nodes_of_type( $graph, 'LocalBusiness' ) );
	}
}
