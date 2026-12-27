<?php
/**
 * Unit tests for the JSON-LD @graph @id reference resolver.
 *
 * Covers reference resolution, backward compatibility with inline objects and
 * non-@id pages, the missing-target graceful path, and the cycle / depth-limit
 * guards.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Audit\Schema_Graph_Resolver;

final class SchemaGraphResolverTest extends WP_UnitTestCase {

	/**
	 * Find the first item of a given @type.
	 *
	 * @param array<int, array<string, mixed>> $items Items.
	 * @param string                           $type  Schema @type.
	 * @return array<string, mixed>|null
	 */
	private function find( array $items, string $type ): ?array {
		foreach ( $items as $item ) {
			if ( ( $item['@type'] ?? '' ) === $type ) {
				return $item;
			}
		}

		return null;
	}

	public function test_resolves_id_reference_to_sibling_node(): void {
		$blocks = array(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => array(
					array(
						'@type'     => 'Article',
						'@id'       => 'https://site/post/#article',
						'headline'  => 'Hello',
						'author'    => array( '@id' => 'https://site/author/jane/#person' ),
						'publisher' => array( '@id' => 'https://site/#organization' ),
						'image'     => array( '@id' => 'https://site/post/#primaryimage' ),
					),
					array(
						'@type' => 'Person',
						'@id'   => 'https://site/author/jane/#person',
						'name'  => 'Jane Doe',
						'url'   => 'https://site/author/jane/',
					),
					array(
						'@type' => 'Organization',
						'@id'   => 'https://site/#organization',
						'name'  => 'Example Org',
					),
					array(
						'@type' => 'ImageObject',
						'@id'   => 'https://site/post/#primaryimage',
						'url'   => 'https://site/img.jpg',
					),
				),
			),
		);

		$items   = Schema_Graph_Resolver::flatten_blocks( $blocks );
		$article = $this->find( $items, 'Article' );

		$this->assertNotNull( $article );
		$this->assertSame( 'Person', $article['author']['@type'] );
		$this->assertSame( 'Jane Doe', $article['author']['name'] );
		$this->assertSame( 'Example Org', $article['publisher']['name'] );
		$this->assertSame( 'https://site/img.jpg', $article['image']['url'] );

		// The standalone sibling nodes are still present in the flat list.
		$this->assertNotNull( $this->find( $items, 'Person' ) );
		$this->assertNotNull( $this->find( $items, 'ImageObject' ) );
	}

	public function test_inline_objects_pass_through_unchanged(): void {
		$blocks = array(
			array(
				'@type'  => 'Article',
				'author' => array(
					'@type' => 'Person',
					'name'  => 'Inline Author',
				),
			),
		);

		$items = Schema_Graph_Resolver::flatten_blocks( $blocks );

		$this->assertCount( 1, $items );
		$this->assertSame( 'Inline Author', $items[0]['author']['name'] );
	}

	public function test_node_with_id_and_own_data_is_not_treated_as_reference(): void {
		// An object that carries @id alongside its own data is a real inline node,
		// not a pure reference — it must be left in place verbatim.
		$blocks = array(
			array(
				'@graph' => array(
					array(
						'@type'  => 'Article',
						'@id'    => 'https://site/#article',
						'author' => array(
							'@id'   => 'https://site/#author',
							'@type' => 'Person',
							'name'  => 'Hybrid Author',
						),
					),
					array(
						'@type' => 'Person',
						'@id'   => 'https://site/#author',
						'name'  => 'Should Not Win',
					),
				),
			),
		);

		$items   = Schema_Graph_Resolver::flatten_blocks( $blocks );
		$article = $this->find( $items, 'Article' );

		$this->assertSame( 'Hybrid Author', $article['author']['name'] );
	}

	public function test_missing_target_reference_is_left_as_is_and_does_not_crash(): void {
		$blocks = array(
			array(
				'@graph' => array(
					array(
						'@type'  => 'Article',
						'@id'    => 'https://site/#article',
						'author' => array( '@id' => 'https://site/#nonexistent' ),
					),
				),
			),
		);

		$items   = Schema_Graph_Resolver::flatten_blocks( $blocks );
		$article = $this->find( $items, 'Article' );

		$this->assertNotNull( $article );
		// The reference target is absent, so the stub stays untouched.
		$this->assertSame( array( '@id' => 'https://site/#nonexistent' ), $article['author'] );
	}

	public function test_external_reference_to_other_document_is_preserved(): void {
		$blocks = array(
			array(
				'@type'  => 'Article',
				'@id'    => 'https://site/#article',
				'author' => array( '@id' => 'https://external.example/#person' ),
			),
		);

		$items = Schema_Graph_Resolver::flatten_blocks( $blocks );

		$this->assertSame( array( '@id' => 'https://external.example/#person' ), $items[0]['author'] );
	}

	public function test_cycle_between_nodes_is_handled_without_infinite_recursion(): void {
		$blocks = array(
			array(
				'@graph' => array(
					array(
						'@type'    => 'WebPage',
						'@id'      => 'https://site/#webpage',
						'mainItem' => array( '@id' => 'https://site/#article' ),
					),
					array(
						'@type'    => 'Article',
						'@id'      => 'https://site/#article',
						'isPartOf' => array( '@id' => 'https://site/#webpage' ),
					),
				),
			),
		);

		$items   = Schema_Graph_Resolver::flatten_blocks( $blocks );
		$webpage = $this->find( $items, 'WebPage' );
		$article = $this->find( $items, 'Article' );

		$this->assertNotNull( $webpage );
		$this->assertNotNull( $article );

		// WebPage.mainItem resolves to the Article; the Article's back-reference to
		// the WebPage is NOT re-expanded (cycle guard) and stays as a stub.
		$this->assertSame( 'Article', $webpage['mainItem']['@type'] );
		$this->assertSame(
			array( '@id' => 'https://site/#webpage' ),
			$webpage['mainItem']['isPartOf']
		);
	}

	public function test_deep_self_reference_chain_terminates_at_depth_limit(): void {
		// A node that references itself would recurse forever without a depth cap.
		// The resolver must terminate and never exceed the depth guard.
		$blocks = array(
			array(
				'@graph' => array(
					array(
						'@type' => 'Thing',
						'@id'   => 'https://site/#self',
						'next'  => array( '@id' => 'https://site/#self' ),
					),
				),
			),
		);

		$items = Schema_Graph_Resolver::flatten_blocks( $blocks );
		$thing = $this->find( $items, 'Thing' );

		$this->assertNotNull( $thing );

		// Walk the resolved chain; it must bottom out (cycle guard leaves a stub),
		// proving no infinite recursion occurred.
		$depth = 0;
		$node  = $thing;
		while ( isset( $node['next'] ) && isset( $node['next']['@type'] ) && $depth < 50 ) {
			$node = $node['next'];
			++$depth;
		}

		$this->assertLessThan( 50, $depth, 'Resolution must terminate well before 50 levels.' );
		// The final unresolved link remains a bare @id stub.
		$this->assertSame( array( '@id' => 'https://site/#self' ), $node['next'] );
	}

	public function test_non_graph_page_without_ids_is_untouched(): void {
		$blocks = array(
			array(
				'@context' => 'https://schema.org',
				'@type'    => 'Recipe',
				'name'     => 'Soup',
			),
			array(
				'@context' => 'https://schema.org',
				'@type'    => 'Organization',
				'name'     => 'Plain Org',
			),
		);

		$items = Schema_Graph_Resolver::flatten_blocks( $blocks );

		$this->assertCount( 2, $items );
		$this->assertSame( 'Soup', $items[0]['name'] );
		$this->assertSame( 'Plain Org', $items[1]['name'] );
	}
}
