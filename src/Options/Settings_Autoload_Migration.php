<?php
/**
 * SEO option autoload policy migration.
 *
 * @package PressWOW\SEO
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Options;

use PressWOW\SEO\Services\Route_Manifest;

/**
 * Applies the documented autoload policy without changing option values.
 */
final class Settings_Autoload_Migration {

	public const VERSION_OPTION = 'pwseo_settings_autoload_version';
	public const VERSION        = 2;

	/** @var array<int, string> */
	private const COLD_MARKERS = array(
		'_api_key',
		'_verification_',
		'audiences',
		'locations',
		'llms_txt_content',
		'indexnow_google_',
		'indexnow_bing_',
	);

	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'migrate' ), 1 );
	}

	public function migrate(): void {
		$settings = Settings_Repository::shared();
		$settings->invalidate( self::VERSION_OPTION );
		if ( self::VERSION === $settings->int( self::VERSION_OPTION ) ) {
			return;
		}

		global $wpdb;
		$names  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'pwseo_' ) . '%'
			)
		);
		$policy = array();
		foreach ( $names as $name ) {
			$name = (string) $name;
			if ( self::VERSION_OPTION === $name ) {
				continue;
			}
			$policy[ $name ] = self::should_autoload( $name );
		}

		if ( array() !== $policy ) {
			wp_set_option_autoload_values( $policy );
		}
		Route_Manifest::sync();
		$settings->update( self::VERSION_OPTION, self::VERSION, null, false );
		wp_set_option_autoload_values( array( self::VERSION_OPTION => false ) );
	}

	public static function should_autoload( string $name ): bool {
		foreach ( self::COLD_MARKERS as $marker ) {
			if ( str_contains( $name, $marker ) ) {
				return false;
			}
		}

		return self::VERSION_OPTION !== $name;
	}
}
