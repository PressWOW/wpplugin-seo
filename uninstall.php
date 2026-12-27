<?php
/**
 * Plugin uninstall handler.
 *
 * Cleans up all plugin options, transients, post meta, user meta, taxonomy terms,
 * scheduled cron events, and rewrite rules when deleted through the WordPress admin.
 *
 * @package PressWOW\SEO
 */

declare( strict_types=1 );

// Exit if not called by WordPress.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! function_exists( 'pwseo_uninstall_site' ) ) {
	/**
	 * Delete all plugin data, options, transients, meta, terms, and cron hooks for the current site.
	 *
	 * @return void
	 */
	function pwseo_uninstall_site(): void {
		global $wpdb;

		$like_prefix            = $wpdb->esc_like( 'pwseo_' ) . '%';
		$like_transient         = $wpdb->esc_like( '_transient_pwseo_' ) . '%';
		$like_transient_timeout = $wpdb->esc_like( '_transient_timeout_pwseo_' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerating dynamically keyed plugin options for deletion via Options API.
		$option_names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$like_prefix,
				$like_transient,
				$like_transient_timeout
			)
		);

		if ( is_array( $option_names ) ) {
			foreach ( $option_names as $option_name ) {
				if ( is_string( $option_name ) && '' !== $option_name ) {
					delete_option( $option_name );
				}
			}
		}

		$like_post_meta = $wpdb->esc_like( '_pwseo_' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerating plugin post-meta keys for deletion via Metadata API.
		$post_meta_keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
				$like_post_meta
			)
		);

		if ( is_array( $post_meta_keys ) ) {
			foreach ( $post_meta_keys as $meta_key ) {
				if ( is_string( $meta_key ) && '' !== $meta_key ) {
					delete_post_meta_by_key( $meta_key );
				}
			}
		}

		// Register the taxonomy minimally so terms can be enumerated and removed during uninstall.
		if ( ! taxonomy_exists( 'pwseo_cornerstone' ) ) {
			register_taxonomy( 'pwseo_cornerstone', array( 'post', 'page' ) );
		}

		$term_ids = get_terms(
			array(
				'taxonomy'   => 'pwseo_cornerstone',
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);

		if ( is_array( $term_ids ) ) {
			foreach ( $term_ids as $term_id ) {
				if ( is_numeric( $term_id ) ) {
					wp_delete_term( (int) $term_id, 'pwseo_cornerstone' );
				}
			}
		}

		// Unschedule any plugin cron events.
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
}

if ( ! function_exists( 'pwseo_uninstall_network_data' ) ) {
	/**
	 * Delete network-wide user meta and multisite network options/transients.
	 *
	 * @return void
	 */
	function pwseo_uninstall_network_data(): void {
		global $wpdb;

		$like_user_meta = $wpdb->esc_like( 'pwseo_person_' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerating plugin user-meta keys for deletion via Metadata API.
		$user_meta_keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
				$like_user_meta
			)
		);

		if ( is_array( $user_meta_keys ) ) {
			foreach ( $user_meta_keys as $meta_key ) {
				if ( is_string( $meta_key ) && '' !== $meta_key ) {
					delete_metadata( 'user', 0, $meta_key, '', true );
				}
			}
		}

		if ( is_multisite() ) {
			$like_site_prefix            = $wpdb->esc_like( 'pwseo_' ) . '%';
			$like_site_transient         = $wpdb->esc_like( '_site_transient_pwseo_' ) . '%';
			$like_site_transient_timeout = $wpdb->esc_like( '_site_transient_timeout_pwseo_' ) . '%';

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerating plugin network options for deletion via Options API.
			$site_option_keys = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s",
					$like_site_prefix,
					$like_site_transient,
					$like_site_transient_timeout
				)
			);

			if ( is_array( $site_option_keys ) ) {
				foreach ( $site_option_keys as $site_option_key ) {
					if ( is_string( $site_option_key ) && '' !== $site_option_key ) {
						delete_site_option( $site_option_key );
					}
				}
			}
		}
	}
}

if ( is_multisite() ) {
	$pwseo_offset = 0;

	do {
		$pwseo_site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $pwseo_offset,
			)
		);

		if ( ! is_array( $pwseo_site_ids ) || array() === $pwseo_site_ids ) {
			break;
		}

		foreach ( $pwseo_site_ids as $pwseo_site_id ) {
			if ( ! is_numeric( $pwseo_site_id ) ) {
				continue;
			}
			switch_to_blog( (int) $pwseo_site_id );
			try {
				pwseo_uninstall_site();
			} finally {
				restore_current_blog();
			}
		}

		$pwseo_site_count = count( $pwseo_site_ids );
		$pwseo_offset    += $pwseo_site_count;
	} while ( 100 === $pwseo_site_count );
} else {
	pwseo_uninstall_site();
}

pwseo_uninstall_network_data();
