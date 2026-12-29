<?php
/**
 * JSON-LD @graph flattener and @id reference resolver.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

/**
 * Flattens JSON-LD blocks into a flat item list and resolves intra-graph `@id` references.
 */
final class Schema_Graph_Resolver {

	private const MAX_DEPTH = 10;

	public static function flatten_type( mixed $value ): string {
		return is_array( $value )
		? implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) )
		: (string) $value;
	}

	/**
	 * @param array<int, array<string, mixed>> $blocks Decoded top-level JSON-LD blocks.
	 * @return array<int, array<string, mixed>>
	 */
	public static function flatten_blocks( array $blocks ): array {
		$items = array();
		foreach ( $blocks as $block ) {
			if ( isset( $block['@graph'] ) && is_array( $block['@graph'] ) ) {
				foreach ( $block['@graph'] as $graph_item ) {
					if ( is_array( $graph_item ) ) {
						$items[] = $graph_item;
					}
				}
			} else {
				$items[] = $block;
			}
		}

		$id_map = array();
		foreach ( $items as $item ) {
			$id = $item['@id'] ?? null;
			if ( is_string( $id ) && '' !== $id && ! isset( $id_map[ $id ] ) ) {
				$id_map[ $id ] = $item;
			}
		}

		if ( array() === $id_map ) {
			return $items;
		}

		return array_map(
			static fn( array $item ): array => self::resolve_node( $item, $id_map, 0, array() ),
			$items
		);
	}

	/**
	 * @param array<string, mixed>                $node    Node to resolve.
	 * @param array<string, array<string, mixed>> $id_map  `@id` to node lookup.
	 * @param int                                 $depth   Current recursion depth.
	 * @param array<string, bool>                 $visited `@id`s already expanded on this branch.
	 * @return array<string, mixed>
	 */
	private static function resolve_node( array $node, array $id_map, int $depth, array $visited ): array {
		if ( $depth >= self::MAX_DEPTH ) {
			return $node;
		}

		$node_id = $node['@id'] ?? null;
		if ( is_string( $node_id ) && '' !== $node_id ) {
			$visited[ $node_id ] = true;
		}

		$resolved = array();
		foreach ( $node as $key => $value ) {
			$resolved[ $key ] = self::resolve_value( $value, $id_map, $depth, $visited );
		}
		return $resolved;
	}

	/**
	 * @param array<string, array<string, mixed>> $id_map  `@id` to node lookup.
	 * @param array<string, bool>                 $visited `@id`s already expanded on this branch.
	 */
	private static function resolve_value( mixed $value, array $id_map, int $depth, array $visited ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		if ( 1 === count( $value ) && is_string( $value['@id'] ?? null ) && '' !== $value['@id'] ) {
			$ref_id = $value['@id'];
			if ( isset( $id_map[ $ref_id ] ) && ! isset( $visited[ $ref_id ] ) ) {
				$visited[ $ref_id ] = true;
				return self::resolve_node( $id_map[ $ref_id ], $id_map, $depth + 1, $visited );
			}
		}

		$resolved = array();
		foreach ( $value as $key => $child ) {
			$resolved[ $key ] = self::resolve_value( $child, $id_map, $depth + 1, $visited );
		}
		return $resolved;
	}
}
