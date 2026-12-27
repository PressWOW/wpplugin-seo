<?php
/**
 * PressWOW AI placeholder integration.
 *
 * Registers SEO-owned placeholder callbacks for the AI prompt pipeline.
 *
 * @package PressWOW\SEO\Integrations
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Integrations;

use PressWOW\SEO\Services\Title_Resolver;

/**
 * Registers SEO placeholders for PressWOW AI prompts.
 */
final class AI_Placeholders {

	/**
	 * Constructor.
	 *
	 * @param Title_Resolver $title_resolver Shared title resolver.
	 */
	public function __construct(
		private readonly Title_Resolver $title_resolver,
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_filter( 'pwai_register_placeholders', array( $this, 'register_placeholders' ) );
	}

	/**
	 * Register SEO-owned placeholder callbacks.
	 *
	 * @param mixed $placeholders Registered placeholder callbacks.
	 * @return array<string, callable>
	 */
	public function register_placeholders( mixed $placeholders ): array {
		$placeholders                    = is_array( $placeholders ) ? $placeholders : array();
		$placeholders['title_separator'] = array( $this, 'resolve_title_separator' );
		$placeholders['separator']       = array( $this, 'resolve_title_separator' );

		return $placeholders;
	}

	/**
	 * Resolve the active SEO title separator.
	 *
	 * @param mixed $request Placeholder request data.
	 * @return string
	 */
	public function resolve_title_separator( mixed $request = array() ): string {
		unset( $request );
		return $this->title_resolver->get_title_separator();
	}
}
