<?php
/**
 * Unified JSON-LD @graph collector.
 *
 * @package PressWOW\SEO\Schema
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Schema;

use PressWOW\SEO\Contracts\Graph_Node_Provider;
use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Assembles every provider's nodes into one `@context` + `@graph` JSON-LD block.
 */
class Graph_Collector {

	/** @var array<int, string> */
	private const COMBINABLE_KEYS = array( 'image', 'sameAs' );

	/** @var array<int, array{priority: int, provider: Graph_Node_Provider}> */
	private array $providers = array();

	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {}

	public function register_provider( Graph_Node_Provider $provider, int $priority = 50 ): void {
		$this->providers[] = array(
			'priority' => $priority,
			'provider' => $provider,
		);
	}

	public function register_hooks(): void {
		add_action( 'wp_head', array( $this, 'output_graph' ), 10 );
	}

	public function output_graph(): void {
		$graph = $this->build_graph( Schema_Context::for_current_request( $this->language_provider ) );
		if ( empty( $graph['@graph'] ) ) {
			return;
		}

		$json = wp_json_encode( $graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );
		if ( false !== $json ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode() above uses JSON_HEX_TAG for JSON-LD script safety.
			printf( '<script type="application/ld+json">%s</script>' . "\n", $json );
		}
	}

	/** @return array<string, mixed> */
	public function build_graph( Schema_Context $context ): array {
		$ordered = $this->providers;
		usort( $ordered, static fn( array $a, array $b ): int => $a['priority'] <=> $b['priority'] );

		$nodes       = array();
		$index_by_id = array();

		foreach ( $ordered as $entry ) {
			foreach ( $entry['provider']->provide_nodes( $context ) as $node ) {
				if ( array() === $node ) {
					continue;
				}

				$id = isset( $node['@id'] ) ? (string) $node['@id'] : '';
				if ( '' !== $id && isset( $index_by_id[ $id ] ) ) {
					$nodes[ $index_by_id[ $id ] ] = $this->merge_nodes( $nodes[ $index_by_id[ $id ] ], $node );
					continue;
				}

				$nodes[] = $node;
				if ( '' !== $id ) {
					$index_by_id[ $id ] = array_key_last( $nodes );
				}
			}
		}

		/**
		 * Filter the assembled JSON-LD graph nodes before output.
		 *
		 * @param array<int, array<string, mixed>> $nodes   Graph nodes.
		 * @param Schema_Context                    $context Current request context.
		 */
		$nodes = (array) apply_filters( 'pwseo_schema_graph_nodes', $nodes, $context );

		return array(
			'@context' => 'https://schema.org',
			'@graph'   => array_values( $nodes ),
		);
	}

	/**
	 * @param array<string, mixed> $base  Node already in the graph.
	 * @param array<string, mixed> $extra Duplicate node to fold in.
	 * @return array<string, mixed>
	 */
	private function merge_nodes( array $base, array $extra ): array {
		foreach ( $extra as $key => $value ) {
			if ( '@id' === $key ) {
				continue;
			}
			if ( ! array_key_exists( $key, $base ) ) {
				$base[ $key ] = $value;
			} elseif ( in_array( $key, self::COMBINABLE_KEYS, true ) ) {
				$base[ $key ] = $this->combine_values( $base[ $key ], $value );
			}
		}

		return $base;
	}

	/** @return array<int, mixed> */
	private function combine_values( mixed $a, mixed $b ): array {
		$items = array();
		foreach ( array( $a, $b ) as $value ) {
			if ( is_array( $value ) && array_is_list( $value ) ) {
				array_push( $items, ...$value );
			} else {
				$items[] = $value;
			}
		}

		$seen   = array();
		$result = array();
		foreach ( $items as $element ) {
			$fingerprint = is_scalar( $element ) || null === $element
			? gettype( $element ) . ':' . (string) $element
			: 'json:' . (string) wp_json_encode( $element );

			if ( ! isset( $seen[ $fingerprint ] ) ) {
				$seen[ $fingerprint ] = true;
				$result[]             = $element;
			}
		}

		return $result;
	}
}
