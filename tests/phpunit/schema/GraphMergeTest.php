<?php
/**
 * Graph_Collector same-@id merge tests.
 *
 * Two nodes sharing an @id describe one entity and must merge into a single
 * node (union of fields; image/sameAs combined; first node wins scalar
 * conflicts) rather than the second being dropped or duplicated.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Contracts\Graph_Node_Provider;
use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;

final class GraphMergeTest extends WP_UnitTestCase {

	/**
	 * Build a provider that returns a fixed node list.
	 *
	 * @param array<int, array<string, mixed>> $nodes Nodes to return.
	 * @return Graph_Node_Provider
	 */
	private function provider( array $nodes ): Graph_Node_Provider {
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

	public function test_same_id_nodes_merge_union_and_combine(): void {
		$lang      = new Null_Provider();
		$collector = new Graph_Collector( $lang );
		$id        = 'https://example.org/#organization';

		$collector->register_provider(
			$this->provider(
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
			$this->provider(
				array(
					array(
						'@type'            => 'Organization',
						'@id'              => $id,
						'name'             => 'Other Co',
						'sameAs'           => array( 'https://b.test' ),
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

		// First (higher-priority) node wins on scalar conflicts.
		$this->assertSame( 'Base Co', $org['name'] );
		// Missing keys are added from the second node.
		$this->assertSame( '+41 00 000', $org['telephone'] );
		$this->assertSame( array( '@id' => 'https://example.org/#webpage' ), $org['mainEntityOfPage'] );
		// Multi-value keys are combined and de-duplicated.
		$this->assertContains( 'https://a.test', $org['sameAs'] );
		$this->assertContains( 'https://b.test', $org['sameAs'] );
		$this->assertContains( array( '@id' => 'https://example.org/#logo' ), $org['image'] );
		$this->assertContains( 'https://example.org/team.jpg', $org['image'] );
	}

	public function test_distinct_ids_are_not_merged(): void {
		$lang      = new Null_Provider();
		$collector = new Graph_Collector( $lang );

		$collector->register_provider(
			$this->provider( array( array( '@type' => 'Organization', '@id' => 'https://example.org/#organization', 'name' => 'A' ) ) ),
			10
		);
		$collector->register_provider(
			$this->provider( array( array( '@type' => 'LocalBusiness', '@id' => 'https://example.org/page/#localbusiness', 'name' => 'B' ) ) ),
			60
		);

		$this->go_to( '/' );
		$graph = $collector->build_graph( Schema_Context::for_current_request( $lang ) );

		$ids = array_column( $graph['@graph'], '@id' );
		$this->assertContains( 'https://example.org/#organization', $ids );
		$this->assertContains( 'https://example.org/page/#localbusiness', $ids );
	}
}
