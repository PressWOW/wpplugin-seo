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
 * Persists the disabled feed-family set with memoized flip-map lookups.
 */
final class Feed_Settings {

	public const OPTION_NAME = 'pwseo_disabled_feed_families';

	private bool $has_cache = false;

	private mixed $cached_raw = null;

	/** @var array<int, string> */
	private array $cached_disabled = array();

	/** @var array<string, true> */
	private array $cached_disabled_map = array();

	public function __construct( private Settings_Repository $settings ) {}

	/**
	 * Return well-formed disabled identifiers from storage.
	 *
	 * @return array<int, string>
	 */
	public function get_disabled(): array {
		$this->sync_cache();

		return $this->cached_disabled;
	}

	/**
	 * Return disabled identifiers as an O(1) lookup map.
	 *
	 * @return array<string, true>
	 */
	public function get_disabled_map(): array {
		$this->sync_cache();

		return $this->cached_disabled_map;
	}

	/**
	 * Determine whether one family is disabled.
	 */
	public function is_disabled( string $identifier ): bool {
		$this->sync_cache();

		return isset( $this->cached_disabled_map[ $identifier ] );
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
		$this->has_cache = false;
	}

	private function sync_cache(): void {
		$raw = $this->settings->get( self::OPTION_NAME, array() );
		if ( $this->has_cache && $raw === $this->cached_raw ) {
			return;
		}

		$this->cached_raw          = $raw;
		$this->cached_disabled     = is_array( $raw ) ? $this->normalize_identifiers( $raw ) : array();
		$this->cached_disabled_map = array_fill_keys( $this->cached_disabled, true );
		$this->has_cache           = true;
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
