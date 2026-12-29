<?php
/**
 * Shared delivery policy for plugin-owned virtual files.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

use PressWOW\SEO\Options\Settings_Repository;

/**
 * Registers early renderers and suppresses canonical redirects for recognized requests.
 */
final class Public_Route {

	public const DELIVERY_PRIORITY = 0;

	/** @var array<int, string> */
	private array $recognized_values;

	/**
	 * @param string            $query_var         WordPress query variable identifying the route.
	 * @param array<int, mixed> $recognized_values Values owned by the route renderer.
	 */
	public function __construct(
		private string $query_var,
		array $recognized_values,
	) {
		if ( '' === $this->query_var || empty( $recognized_values ) ) {
			throw new \InvalidArgumentException( 'Public routes require a query variable and at least one recognized value.' );
		}

		$validated = array();
		foreach ( $recognized_values as $value ) {
			if ( ! is_string( $value ) || '' === $value ) {
				throw new \InvalidArgumentException( 'Public route values must be non-empty strings.' );
			}
			$validated[] = $value;
		}

		$this->recognized_values = array_values( array_unique( $validated ) );
	}

	public function register_renderer( callable $renderer ): void {
		add_action( 'template_redirect', $renderer, self::DELIVERY_PRIORITY );
		add_filter( 'redirect_canonical', array( $this, 'prevent_canonical_redirect' ) );
	}

	public function prevent_canonical_redirect( mixed $redirect_url ): mixed {
		$value = (string) get_query_var( $this->query_var, '' );

		return in_array( $value, $this->recognized_values, true ) ? false : $redirect_url;
	}

	public static function schedule_rewrite_flush(): void {
		Settings_Repository::shared()->update( 'pwseo_flush_rewrite_rules', true, null, true );
	}
}
