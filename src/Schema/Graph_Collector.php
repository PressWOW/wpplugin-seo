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
 * Request-scoped registry that assembles every provider's nodes into a single
 * `@context` + `@graph` JSON-LD block and prints it once in wp_head.
 *
 * Full nodes are deduplicated by `@id` (first registration wins) so a shared
 * entity (Organization, Person, ImageObject) referenced from several providers
 * is emitted exactly once.
 */
class Graph_Collector {

	/**
	 * Registered providers as { priority, provider } entries.
	 *
	 * @var array<int, array{priority: int, provider: Graph_Node_Provider}>
	 */
	private array $providers = array();

	/**
	 * Constructor.
	 *
	 * @param Language_Provider_Interface $language_provider Language provider.
	 */
	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {}

	/**
	 * Register a node provider.
	 *
	 * @param Graph_Node_Provider $provider Provider instance.
	 * @param int                 $priority Lower numbers are assembled first (display order only).
	 * @return void
	 */
	public function register_provider( Graph_Node_Provider $provider, int $priority = 50 ): void {
		$this->providers[] = array(
			'priority' => $priority,
			'provider' => $provider,
		);
	}

	/**
	 * Hook the single graph block into wp_head.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'wp_head', array( $this, 'output_graph' ), 10 );
	}

	/**
	 * Build, encode and print the unified graph block.
	 *
	 * @return void
	 */
	public function output_graph(): void {
		$context = Schema_Context::for_current_request( $this->language_provider );
		$graph   = $this->build_graph( $context );

		if ( empty( $graph['@graph'] ) ) {
			return;
		}

		$json = wp_json_encode( $graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );

		if ( false === $json ) {
			return;
		}

		printf(
			'<script type="application/ld+json">%s</script>' . "\n",
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode() above uses JSON_HEX_TAG for JSON-LD script safety.
			$json
		);
	}

	/**
	 * Assemble the `@context` + `@graph` array for a context.
	 *
	 * Exposed for testing and reuse; performs no output.
	 *
	 * @param Schema_Context $context Request context.
	 * @return array<string, mixed>
	 */
	public function build_graph( Schema_Context $context ): array {
		$ordered = $this->providers;
		usort(
			$ordered,
			static fn( array $a, array $b ): int => $a['priority'] <=> $b['priority']
		);

		$nodes       = array();
		$index_by_id = array();

		foreach ( $ordered as $entry ) {
			$provided = $entry['provider']->provide_nodes( $context );

			foreach ( $provided as $node ) {
				if ( array() === $node ) {
					continue;
				}

				$id = isset( $node['@id'] ) ? (string) $node['@id'] : '';

				// A second node sharing an @id describes the same entity (e.g. a
				// page-level LocalBusiness that is the site's own business). Merge
				// it into the first node rather than dropping it, so the graph keeps
				// one rich entity carrying the union of both nodes' information.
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
		 * Allows other plugins and themes to add, remove, or modify nodes in the
		 * unified `@graph`. Each node is an associative array; nodes that own an
		 * entity should carry a unique `@id`. References to other nodes use
		 * `array( '@id' => '…' )`.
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
	 * Properties whose values from duplicate nodes are combined into a
	 * de-duplicated list rather than kept from the first node only.
	 *
	 * @var array<int, string>
	 */
	private const COMBINABLE_KEYS = array( 'image', 'sameAs' );

	/**
	 * Merge a duplicate node into the node already registered for its `@id`.
	 *
	 * Keys absent from the base node are added; multi-value keys (image, sameAs)
	 * are combined into a de-duplicated list; for any other conflicting key the
	 * base (first / higher-priority) node's value is kept.
	 *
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
				continue;
			}

			if ( in_array( $key, self::COMBINABLE_KEYS, true ) ) {
				$base[ $key ] = $this->combine_values( $base[ $key ], $value );
			}
		}

		return $base;
	}

	/**
	 * Combine two property values into a single de-duplicated list.
	 *
	 * @param mixed $a First value (scalar, object array, or list).
	 * @param mixed $b Second value.
	 * @return array<int, mixed>
	 */
	private function combine_values( mixed $a, mixed $b ): array {
		$items = array();
		foreach ( array( $a, $b ) as $value ) {
			if ( is_array( $value ) && array_is_list( $value ) ) {
				foreach ( $value as $element ) {
					$items[] = $element;
				}
			} else {
				$items[] = $value;
			}
		}

		$seen   = array();
		$result = array();
		foreach ( $items as $element ) {
			$fingerprint = (string) wp_json_encode( $element );
			if ( isset( $seen[ $fingerprint ] ) ) {
				continue;
			}
			$seen[ $fingerprint ] = true;
			$result[]             = $element;
		}

		return $result;
	}
}
