<?php
/**
 * Unit tests for the JSON-LD @graph @id reference resolver.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Audit\Schema_Graph_Resolver;

final class Schema_Graph_Resolver_Test extends TestCase {

	/**
	 * @param array<int, array<string, mixed>> $items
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

	public function test_resolves_id_references_to_sibling_nodes_while_retaining_siblings(): void {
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
					array( '@type' => 'Person', '@id' => 'https://site/author/jane/#person', 'name' => 'Jane Doe', 'url' => 'https://site/author/jane/' ),
					array( '@type' => 'Organization', '@id' => 'https://site/#organization', 'name' => 'Example Org' ),
					array( '@type' => 'ImageObject', '@id' => 'https://site/post/#primaryimage', 'url' => 'https://site/img.jpg' ),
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
		$this->assertNotNull( $this->find( $items, 'Person' ) );
		$this->assertNotNull( $this->find( $items, 'ImageObject' ) );
	}

	/**
	 * @dataProvider passthrough_provider
	 *
	 * @param array<int, array<string, mixed>> $blocks
	 * @param mixed                            $expected_author
	 */
	public function test_preserves_inline_hybrid_missing_and_external_author_nodes( array $blocks, mixed $expected_author ): void {
		$article = $this->find( Schema_Graph_Resolver::flatten_blocks( $blocks ), 'Article' );

		$this->assertNotNull( $article );
		$this->assertSame( $expected_author, $article['author'] );
	}

	/** @return array<string, array{array<int, array<string, mixed>>, mixed}> */
	public function passthrough_provider(): array {
		return array(
			'inline object'      => array(
				array( array( '@type' => 'Article', 'author' => array( '@type' => 'Person', 'name' => 'Inline Author' ) ) ),
				array( '@type' => 'Person', 'name' => 'Inline Author' ),
			),
			'hybrid node with id' => array(
				array(
					array(
						'@graph' => array(
							array( '@type' => 'Article', '@id' => 'https://site/#article', 'author' => array( '@id' => 'https://site/#author', '@type' => 'Person', 'name' => 'Hybrid Author' ) ),
							array( '@type' => 'Person', '@id' => 'https://site/#author', 'name' => 'Should Not Win' ),
						),
					),
				),
				array( '@id' => 'https://site/#author', '@type' => 'Person', 'name' => 'Hybrid Author' ),
			),
			'missing target ref' => array(
				array( array( '@graph' => array( array( '@type' => 'Article', '@id' => 'https://site/#article', 'author' => array( '@id' => 'https://site/#nonexistent' ) ) ) ) ),
				array( '@id' => 'https://site/#nonexistent' ),
			),
			'external ref'       => array(
				array( array( '@type' => 'Article', '@id' => 'https://site/#article', 'author' => array( '@id' => 'https://external.example/#person' ) ) ),
				array( '@id' => 'https://external.example/#person' ),
			),
		);
	}

	public function test_mutual_cycle_stops_at_back_reference_without_infinite_recursion(): void {
		$blocks = array(
			array(
				'@graph' => array(
					array( '@type' => 'WebPage', '@id' => 'https://site/#webpage', 'mainItem' => array( '@id' => 'https://site/#article' ) ),
					array( '@type' => 'Article', '@id' => 'https://site/#article', 'isPartOf' => array( '@id' => 'https://site/#webpage' ) ),
				),
			),
		);

		$items   = Schema_Graph_Resolver::flatten_blocks( $blocks );
		$webpage = $this->find( $items, 'WebPage' );

		$this->assertNotNull( $webpage );
		$this->assertNotNull( $this->find( $items, 'Article' ) );
		$this->assertSame( 'Article', $webpage['mainItem']['@type'] );
		$this->assertSame( array( '@id' => 'https://site/#webpage' ), $webpage['mainItem']['isPartOf'] );
	}

	public function test_self_reference_chain_terminates_at_depth_limit(): void {
		$blocks = array(
			array(
				'@graph' => array(
					array( '@type' => 'Thing', '@id' => 'https://site/#self', 'next' => array( '@id' => 'https://site/#self' ) ),
				),
			),
		);

		$thing = $this->find( Schema_Graph_Resolver::flatten_blocks( $blocks ), 'Thing' );
		$this->assertNotNull( $thing );

		$depth = 0;
		$node  = $thing;
		while ( isset( $node['next']['@type'] ) && $depth < 50 ) {
			$node = $node['next'];
			++$depth;
		}

		$this->assertLessThan( 50, $depth );
		$this->assertSame( array( '@id' => 'https://site/#self' ), $node['next'] );
	}

	public function test_non_graph_blocks_without_ids_pass_through_unchanged(): void {
		$items = Schema_Graph_Resolver::flatten_blocks(
			array(
				array( '@context' => 'https://schema.org', '@type' => 'Recipe', 'name' => 'Soup' ),
				array( '@context' => 'https://schema.org', '@type' => 'Organization', 'name' => 'Plain Org' ),
			)
		);

		$this->assertCount( 2, $items );
		$this->assertSame( 'Soup', $items[0]['name'] );
		$this->assertSame( 'Plain Org', $items[1]['name'] );
	}
}
