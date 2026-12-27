<?php
/**
 * Plugin Name: PressWOW SEO
 * Plugin URI: https://presswow.com/seo
 * Update URI: https://console.presswow.com/plugins/presswow-seo
 * Description: Modular SEO toolkit for WordPress with feature-based architecture.
 * Version: 5.2.0
 * Requires at least: 7.2
 * Requires PHP: 8.5
 * Author: PressWOW
 * Author URI: https://presswow.com
 * License: MIT
 * Copyright: Copyright (c) 2026 Stefanie Hetjens
 * Text Domain: presswow-seo
 * Domain Path: /languages
 *
 * @package PressWOW\SEO
 */

declare( strict_types=1 );

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Plugin constants.
define( 'PWSEO_VERSION', '5.2.0' );
define( 'PWSEO_FILE', __FILE__ );
define( 'PWSEO_PATH', plugin_dir_path( __FILE__ ) );
define( 'PWSEO_URL', plugin_dir_url( __FILE__ ) );
define( 'PWSEO_BASENAME', plugin_basename( __FILE__ ) );

require_once PWSEO_PATH . 'src/Generated/Plugin_Kernel.php';

/**
 * Check plugin requirements.
 *
 * @return bool True if requirements are met.
 */
function pwseo_check_requirements(): bool {
	return \PressWOW\SEO\Generated\Plugin_Kernel::check_requirements();
}

/**
 * Load Composer autoloader.
 *
 * @return bool True if autoloader loaded successfully.
 */
function pwseo_load_autoloader(): bool {
	return \PressWOW\SEO\Generated\Plugin_Kernel::load_autoloader();
}

/**
 * Initialize the plugin.
 *
 * @return void
 */
function pwseo_init(): void {
	\PressWOW\SEO\Generated\Plugin_Kernel::boot();
}
add_action( 'plugins_loaded', 'pwseo_init' );

/**
 * Initialize the native PressWOW Console update client.
 *
 * The client reads PW_CONSOLE_USER and PW_CONSOLE_LICENSE from wp-config.php
 * only when it makes an authenticated Console request.
 *
 * @return void
 */
function pwseo_init_update_checker(): void {
	\PressWOW\SEO\Generated\Plugin_Kernel::init_update_checker();
}
add_action( 'init', 'pwseo_init_update_checker' );

/**
 * Flush rewrite rules when flagged.
 *
 * Runs on `init` at priority 99, after all rewrite rules have been
 * registered, so the flush captures every custom endpoint. The flag
 * is set on activation and by route owners when their registered public
 * paths change.
 *
 * @return void
 */
function pwseo_maybe_flush_rewrite_rules(): void {
	if (
		function_exists( 'wp_load_alloptions' )
		&& ( ! function_exists( 'has_filter' ) || ! has_filter( 'pre_option_pwseo_flush_rewrite_rules' ) )
	) {
		$alloptions = wp_load_alloptions();
		if ( ! is_array( $alloptions ) || ! array_key_exists( 'pwseo_flush_rewrite_rules', $alloptions ) ) {
			return;
		}
	}

	if ( ! class_exists( \PressWOW\SEO\Options\Settings_Repository::class ) ) {
		return;
	}

	if ( \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_flush_rewrite_rules' ) ) {
		flush_rewrite_rules();
		\PressWOW\SEO\Options\Settings_Repository::shared()->delete( 'pwseo_flush_rewrite_rules' );
	}
}
add_action( 'init', 'pwseo_maybe_flush_rewrite_rules', 99 );

/**
 * Plugin activation hook.
 *
 * Schedules a rewrite flush on the next request (when all `init`
 * callbacks have registered their rewrite rules).
 *
 * @return void
 */
function pwseo_activate(): void {
	\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_flush_rewrite_rules', true, null, true );
	if ( class_exists( \PressWOW\SEO\Services\Route_Manifest::class ) ) {
		\PressWOW\SEO\Services\Route_Manifest::sync();
	}
}

/**
 * Plugin deactivation hook.
 *
 * Clears rewrite flags, transient caches, and any scheduled plugin cron events,
 * and flushes rewrite rules immediately so custom endpoints are removed.
 *
 * @return void
 */
function pwseo_deactivate(): void {
	\PressWOW\SEO\Options\Settings_Repository::shared()->delete( 'pwseo_flush_rewrite_rules' );
	delete_transient( 'pwseo_video_sitemap_available' );

	if ( function_exists( '_get_cron_array' ) && function_exists( 'wp_clear_scheduled_hook' ) ) {
		$cron = _get_cron_array();
		if ( is_array( $cron ) ) {
			$hooks = array();
			foreach ( $cron as $timestamp => $entries ) {
				if ( ! is_numeric( $timestamp ) || ! is_array( $entries ) ) {
					continue;
				}
				foreach ( array_keys( $entries ) as $hook ) {
					if ( is_string( $hook ) && str_starts_with( $hook, 'pwseo_' ) ) {
						$hooks[ $hook ] = true;
					}
				}
			}
			foreach ( array_keys( $hooks ) as $hook ) {
				wp_clear_scheduled_hook( $hook );
			}
		}
	}

	flush_rewrite_rules();
}

\PressWOW\SEO\Generated\Plugin_Kernel::register_lifecycle_hooks( 'pwseo_activate', 'pwseo_deactivate', false, false, true, true );
