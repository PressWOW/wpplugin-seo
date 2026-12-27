<?php
/**
 * Autoloaded route manifest for IndexNow and search-engine verification files.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

use PressWOW\SEO\Features\IndexNow\File_Verification;
use PressWOW\SEO\Options\Settings_Repository;

/**
 * Maintains a compact autoloaded manifest of active verification and IndexNow routes
 * so unconfigured sites avoid cold non-autoloaded option reads on every `init`.
 */
final class Route_Manifest {

	public const OPTION_NAME = 'pwseo_route_manifest';

	public const VERSION = 1;

	/**
	 * Option keys reflected in the manifest.
	 *
	 * @var array<int, string>
	 */
	private const SOURCE_OPTIONS = array(
		'pwseo_google_verification_filename',
		'pwseo_google_verification_content',
		'pwseo_bing_verification_content',
		'pwseo_indexnow_enabled',
		'pwseo_indexnow_api_key',
	);

	private static bool $syncing = false;

	/**
	 * Register option-mutation listeners so direct option writes keep the manifest synced.
	 *
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'added_option', array( self::class, 'handle_option_change' ), 10, 1 );
		add_action( 'updated_option', array( self::class, 'handle_option_change' ), 10, 1 );
		add_action( 'deleted_option', array( self::class, 'handle_option_change' ), 10, 1 );
	}

	/**
	 * Sync the manifest when one of the tracked source options changes.
	 *
	 * @param mixed $option Changed option name.
	 * @return void
	 */
	public static function handle_option_change( mixed $option ): void {
		if ( self::$syncing || ! is_string( $option ) ) {
			return;
		}

		if ( ! in_array( $option, self::SOURCE_OPTIONS, true ) ) {
			return;
		}

		self::sync();
	}

	/**
	 * Return the active route manifest without cold DB queries when autoloaded.
	 *
	 * @return array{v: int, google_filename: string, bing_active: bool, indexnow_enabled: bool, indexnow_key: string}
	 */
	public static function get(): array {
		if (
			function_exists( 'wp_load_alloptions' )
			&& ( ! function_exists( 'has_filter' ) || ! has_filter( 'pre_option_' . self::OPTION_NAME ) )
		) {
			$alloptions = wp_load_alloptions();
			if ( is_array( $alloptions ) && array_key_exists( self::OPTION_NAME, $alloptions ) ) {
				$stored = Settings_Repository::shared()->array( self::OPTION_NAME );
				if ( self::VERSION === ( $stored['v'] ?? 0 ) ) {
					return self::normalize( $stored );
				}
			}
		}

		$stored = Settings_Repository::shared()->get( self::OPTION_NAME, null );
		if ( is_array( $stored ) && self::VERSION === ( $stored['v'] ?? 0 ) ) {
			return self::normalize( $stored );
		}

		$manifest = self::compute();

		if ( function_exists( 'is_admin' ) && is_admin() ) {
			self::persist( $manifest );
		}

		return $manifest;
	}

	/**
	 * Recompute and persist the route manifest from current settings.
	 *
	 * @return array{v: int, google_filename: string, bing_active: bool, indexnow_enabled: bool, indexnow_key: string}
	 */
	public static function sync(): array {
		$manifest = self::compute();
		self::persist( $manifest );

		return $manifest;
	}

	/**
	 * Compute the manifest from the tracked source options without generating missing keys.
	 *
	 * @return array{v: int, google_filename: string, bing_active: bool, indexnow_enabled: bool, indexnow_key: string}
	 */
	private static function compute(): array {
		$settings = Settings_Repository::shared();
		$settings->prime( self::SOURCE_OPTIONS );

		$verification    = new File_Verification();
		$google_filename = $settings->string( 'pwseo_google_verification_filename' );
		$google_content  = $settings->string( 'pwseo_google_verification_content' );
		if ( '' !== $google_filename && '' === $verification->validate_google( $google_filename, $google_content ) ) {
			$valid_google_filename = $google_filename;
		} else {
			$valid_google_filename = '';
		}

		$bing_content = $settings->string( 'pwseo_bing_verification_content' );
		$bing_active  = '' !== $bing_content && '' === $verification->validate_bing( $bing_content );

		$indexnow_enabled = $settings->bool( 'pwseo_indexnow_enabled' );
		$indexnow_key     = $indexnow_enabled ? $settings->string( 'pwseo_indexnow_api_key' ) : '';

		return array(
			'v'                => self::VERSION,
			'google_filename'  => $valid_google_filename,
			'bing_active'      => $bing_active,
			'indexnow_enabled' => $indexnow_enabled,
			'indexnow_key'     => $indexnow_key,
		);
	}

	/**
	 * Persist the manifest with autoload enabled.
	 *
	 * @param array{v: int, google_filename: string, bing_active: bool, indexnow_enabled: bool, indexnow_key: string} $manifest Manifest data.
	 * @return void
	 */
	private static function persist( array $manifest ): void {
		if ( ! function_exists( 'update_option' ) ) {
			return;
		}

		self::$syncing = true;
		try {
			Settings_Repository::shared()->update( self::OPTION_NAME, $manifest, null, true );
		} finally {
			self::$syncing = false;
		}
	}

	/**
	 * Normalize a raw stored manifest payload.
	 *
	 * @param array<mixed> $raw Stored value.
	 * @return array{v: int, google_filename: string, bing_active: bool, indexnow_enabled: bool, indexnow_key: string}
	 */
	private static function normalize( array $raw ): array {
		return array(
			'v'                => self::VERSION,
			'google_filename'  => is_string( $raw['google_filename'] ?? null ) ? $raw['google_filename'] : '',
			'bing_active'      => ! empty( $raw['bing_active'] ),
			'indexnow_enabled' => ! empty( $raw['indexnow_enabled'] ),
			'indexnow_key'     => is_string( $raw['indexnow_key'] ?? null ) ? $raw['indexnow_key'] : '',
		);
	}
}
