<?php
/**
 * Graph node provider contract.
 *
 * @package PressWOW\SEO\Contracts
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Contracts;

use PressWOW\SEO\Schema\Schema_Context;

/**
 * Contract for objects that contribute nodes to the unified JSON-LD @graph.
 *
 * Implementations return the full nodes they own for the current request.
 * References to nodes owned by other providers must be written inline as
 * `array( '@id' => '…' )` stubs, never as duplicate full nodes.
 */
interface Graph_Node_Provider {

	/**
	 * Provide the full graph nodes this provider owns for the current request.
	 *
	 * @param Schema_Context $context Current request context.
	 * @return array<int, array<string, mixed>> List of node arrays; each owned node SHOULD carry an `@id`.
	 */
	public function provide_nodes( Schema_Context $context ): array;
}
