<?php
/**
 * JSON-LD @graph flattener and @id reference resolver.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

/**
 * Flattens JSON-LD blocks into a flat item list and resolves intra-graph
 * `@id` references into the data of the node they point at.
 *
 * Modern JSON-LD output (including this plugin's own unified `@graph`) links
 * entities by `@id`: an Article node carries `author => array( '@id' => '…#person' )`
 * while the real Person node lives elsewhere in the same `@graph`. Audit
 * consumers (validator, checks, presenter) expect inline data, so a bare
 * `array( '@id' => '…' )` reference would otherwise look like a missing or
 * empty field. This resolver inlines the referenced node's data so downstream
 * code sees the full author / publisher / image / etc.
 *
 * Behaviour is backward compatible: old-style inline objects pass through
 * untouched, and references whose target is not present in the graph (external
 * pages, cross-document links) are left as-is.
 */
final class Schema_Graph_Resolver {

	/**
	 * Maximum reference-resolution depth.
	 *
	 * Guards against runaway recursion on cyclic graphs (e.g. WebPage → Article
	 * → WebPage). Ten levels is far deeper than any real Schema.org graph nests.
	 */
	private const MAX_DEPTH = 10;

	/**
	 * Flatten one or more decoded JSON-LD blocks into a flat item list with
	 * intra-graph `@id` references resolved to inline node data.
	 *
	 * @param array<int, array<string, mixed>> $blocks Decoded top-level JSON-LD blocks.
	 *
	 * @return array<int, array<string, mixed>> Flat, reference-resolved items.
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

		$id_map = self::build_id_map( $items );

		if ( array() === $id_map ) {
			return $items;
		}

		$resolved = array();
		foreach ( $items as $item ) {
			$resolved[] = self::resolve_node( $item, $id_map, 0, array() );
		}

		return $resolved;
	}

	/**
	 * Build a map of `@id` to node for every node that owns an `@id`.
	 *
	 * First occurrence wins, mirroring the graph collector's dedupe rule.
	 *
	 * @param array<int, array<string, mixed>> $items Flat node list.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function build_id_map( array $items ): array {
		$map = array();

		foreach ( $items as $item ) {
			if ( ! isset( $item['@id'] ) || ! is_string( $item['@id'] ) || '' === $item['@id'] ) {
				continue;
			}
			if ( ! isset( $map[ $item['@id'] ] ) ) {
				$map[ $item['@id'] ] = $item;
			}
		}

		return $map;
	}

	/**
	 * Recursively resolve `@id` references inside a node.
	 *
	 * @param array<string, mixed>                $node    Node to resolve.
	 * @param array<string, array<string, mixed>> $id_map  `@id` to node lookup.
	 * @param int                                 $depth   Current recursion depth.
	 * @param array<string, bool>                 $visited `@id`s already expanded on this branch (cycle guard).
	 *
	 * @return array<string, mixed> Resolved node.
	 */
	private static function resolve_node( array $node, array $id_map, int $depth, array $visited ): array {
		if ( $depth >= self::MAX_DEPTH ) {
			return $node;
		}

		// Mark this node as visited on the current branch BEFORE resolving its
		// children, so a child that references back to it (a cycle) is left as a
		// bare `@id` stub instead of being re-expanded one level deeper.
		if ( isset( $node['@id'] ) && is_string( $node['@id'] ) && '' !== $node['@id'] ) {
			$visited[ $node['@id'] ] = true;
		}

		$resolved = array();

		foreach ( $node as $key => $value ) {
			$resolved[ $key ] = self::resolve_value( $value, $id_map, $depth, $visited );
		}

		return $resolved;
	}

	/**
	 * Resolve a single value, which may be a reference, an object, or a list.
	 *
	 * @param mixed                               $value   Value to resolve.
	 * @param array<string, array<string, mixed>> $id_map  `@id` to node lookup.
	 * @param int                                 $depth   Current recursion depth.
	 * @param array<string, bool>                 $visited `@id`s already expanded on this branch.
	 *
	 * @return mixed Resolved value.
	 */
	private static function resolve_value( mixed $value, array $id_map, int $depth, array $visited ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		// A pure reference: array( '@id' => '…' ) and nothing else.
		$ref_id = self::pure_reference_id( $value );
		if ( null !== $ref_id && isset( $id_map[ $ref_id ] ) && ! isset( $visited[ $ref_id ] ) ) {
			$visited[ $ref_id ] = true;

			return self::resolve_node( $id_map[ $ref_id ], $id_map, $depth + 1, $visited );
		}

		// Otherwise descend into nested arrays / objects (preserve list shape).
		$resolved = array();
		foreach ( $value as $key => $child ) {
			$resolved[ $key ] = self::resolve_value( $child, $id_map, $depth + 1, $visited );
		}

		return $resolved;
	}

	/**
	 * Return the referenced `@id` when the value is a pure reference stub.
	 *
	 * A pure reference is an associative array whose only meaningful key is a
	 * string `@id` (e.g. `array( '@id' => '…' )`). Objects that carry an `@id`
	 * alongside their own data are real inline nodes, not references, and are
	 * left in place.
	 *
	 * @param array<string, mixed> $value Candidate value.
	 *
	 * @return string|null The referenced id, or null when not a pure reference.
	 */
	private static function pure_reference_id( array $value ): ?string {
		if ( 1 !== count( $value ) ) {
			return null;
		}
		if ( ! isset( $value['@id'] ) || ! is_string( $value['@id'] ) || '' === $value['@id'] ) {
			return null;
		}

		return $value['@id'];
	}
}
