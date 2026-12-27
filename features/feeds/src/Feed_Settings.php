<?php
/**
 * Feed family settings.
 *
 * @package PressWOW\SEO
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\Feeds;

use PressWOW\SEO\Options\Settings_Repository;

/**
 * Persists the disabled feed-family set.
 */
final class Feed_Settings {

	public const OPTION_NAME = 'pwseo_disabled_feed_families';

	public function __construct( private Settings_Repository $settings ) {}

	/**
	 * Return well-formed disabled identifiers from storage.
	 *
	 * @return array<int, string>
	 */
	public function get_disabled(): array {
		$value = $this->settings->get( self::OPTION_NAME, array() );

		return is_array( $value ) ? $this->normalize_identifiers( $value ) : array();
	}

	/**
	 * Determine whether one family is disabled.
	 */
	public function is_disabled( string $identifier ): bool {
		return in_array( $identifier, $this->get_disabled(), true );
	}

	/**
	 * Save enabled visible families while retaining unavailable dynamic IDs.
	 *
	 * @param array<int, mixed> $visible Visible family identifiers.
	 */
	public function save_enabled( array $visible, mixed $submitted ): void {
		$visible   = $this->normalize_identifiers( $visible );
		$submitted = is_array( $submitted ) ? $this->normalize_identifiers( $submitted ) : array();
		$enabled   = array_values( array_intersect( $submitted, $visible ) );
		$disabled  = array_values( array_diff( $visible, $enabled ) );
		$preserved = array_values( array_diff( $this->get_disabled(), $visible ) );
		$result    = $this->normalize_identifiers( array_merge( $preserved, $disabled ) );

		$this->settings->update( self::OPTION_NAME, $result );
	}

	/**
	 * @param array<mixed> $identifiers Candidate identifiers.
	 * @return array<int, string>
	 */
	private function normalize_identifiers( array $identifiers ): array {
		$normalized = array();

		foreach ( $identifiers as $identifier ) {
			if ( is_string( $identifier ) && Feed_Family_Registry::is_storable_identifier( $identifier ) ) {
				$normalized[] = $identifier;
			}
		}

		$normalized = array_values( array_unique( $normalized ) );
		sort( $normalized, SORT_STRING );

		return $normalized;
	}
}
