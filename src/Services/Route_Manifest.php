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
 * Maintains an autoloaded manifest of verification and IndexNow routes to avoid cold option reads on `init`.
 *
 * @phpstan-type Manifest array{v: int, google_filename: string, google_excluded_filename: string, bing_active: bool, indexnow_enabled: bool, indexnow_key: string}
 */
final class Route_Manifest {

	public const OPTION_NAME = 'pwseo_route_manifest';
	public const VERSION     = 2;

	/** @var array<int, string> */
	private const SOURCE_OPTIONS = array(
		'pwseo_google_verification_filename',
		'pwseo_google_verification_content',
		'pwseo_bing_verification_content',
		'pwseo_indexnow_enabled',
		'pwseo_indexnow_api_key',
	);

	private static bool $syncing = false;

	/** @var Manifest|null */
	private static ?array $cached = null;

	public static function register_hooks(): void {
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, array( self::class, 'handle_option_change' ), 10, 1 );
		}
		add_action( 'switch_blog', array( self::class, 'reset_cache' ), 10, 0 );
	}

	public static function handle_option_change( mixed $option ): void {
		if ( self::$syncing || ! is_string( $option ) ) {
			return;
		}
		if ( self::OPTION_NAME === $option ) {
			self::$cached = null;
		} elseif ( in_array( $option, self::SOURCE_OPTIONS, true ) ) {
			self::sync();
		}
	}

	public static function reset_cache(): void {
		self::$cached = null;
	}

	/** @param callable(): void $callback Option mutation callback. */
	public static function without_auto_sync( callable $callback ): void {
		$was_syncing   = self::$syncing;
		self::$syncing = true;

		try {
			$callback();
		} finally {
			self::$syncing = $was_syncing;
			self::$cached  = null;
			if ( ! $was_syncing ) {
				self::sync();
			}
		}
	}

	/** @return Manifest */
	public static function get(): array {
		if ( ! has_action( 'switch_blog', array( self::class, 'reset_cache' ) ) ) {
			self::register_hooks();
		}

		$has_pre_filter = (bool) has_filter( 'pre_option_' . self::OPTION_NAME );
		if ( null !== self::$cached && ! $has_pre_filter ) {
			return self::$cached;
		}

		$stored = Settings_Repository::shared()->get( self::OPTION_NAME, null );
		if ( is_array( $stored ) && self::VERSION === ( $stored['v'] ?? 0 ) ) {
			$manifest = self::normalize( $stored );
			if ( ! $has_pre_filter ) {
				self::$cached = $manifest;
			}
			return $manifest;
		}

		$manifest = self::compute();
		if ( is_admin() ) {
			self::persist( $manifest );
		} elseif ( ! $has_pre_filter ) {
			self::$cached = $manifest;
		}

		return $manifest;
	}

	/** @return Manifest */
	public static function sync(): array {
		$manifest = self::compute();
		self::persist( $manifest );

		return $manifest;
	}

	/** @return Manifest */
	private static function compute(): array {
		$settings = Settings_Repository::shared();
		$settings->prime( self::SOURCE_OPTIONS );

		$google_filename  = $settings->string( 'pwseo_google_verification_filename' );
		$google_content   = $settings->string( 'pwseo_google_verification_content' );
		$valid_google     = ( '' !== $google_filename && '' === File_Verification::validate_google( $google_filename, $google_content ) ) ? $google_filename : '';
		$bing_content     = $settings->string( 'pwseo_bing_verification_content' );
		$indexnow_enabled = $settings->bool( 'pwseo_indexnow_enabled' );

		return array(
			'v'                        => self::VERSION,
			'google_filename'          => $valid_google,
			'google_excluded_filename' => $google_filename,
			'bing_active'              => '' !== $bing_content && '' === File_Verification::validate_bing( $bing_content ),
			'indexnow_enabled'         => $indexnow_enabled,
			'indexnow_key'             => $indexnow_enabled ? $settings->string( 'pwseo_indexnow_api_key' ) : '',
		);
	}

	/** @param Manifest $manifest */
	private static function persist( array $manifest ): void {
		self::$syncing = true;
		try {
			Settings_Repository::shared()->update( self::OPTION_NAME, $manifest, null, true );
			self::$cached = $manifest;
		} finally {
			self::$syncing = false;
		}
	}

	/**
	 * @param array<mixed> $raw Stored value.
	 * @return Manifest
	 */
	private static function normalize( array $raw ): array {
		return array(
			'v'                        => self::VERSION,
			'google_filename'          => is_string( $raw['google_filename'] ?? null ) ? $raw['google_filename'] : '',
			'google_excluded_filename' => is_string( $raw['google_excluded_filename'] ?? null ) ? $raw['google_excluded_filename'] : '',
			'bing_active'              => ! empty( $raw['bing_active'] ),
			'indexnow_enabled'         => ! empty( $raw['indexnow_enabled'] ),
			'indexnow_key'             => is_string( $raw['indexnow_key'] ?? null ) ? $raw['indexnow_key'] : '',
		);
	}
}
