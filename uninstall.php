<?php
/**
 * Plugin uninstall handler.
 *
 * @package PressWOW\SEO
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! function_exists( 'pwseo_uninstall_site' ) ) {
	/** Delete all plugin options, transients, post meta, cornerstone terms, and cron hooks for the current site. */
	function pwseo_uninstall_site(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerating dynamically keyed plugin options for deletion via Options API.
		$option_names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( 'pwseo_' ) . '%',
				$wpdb->esc_like( '_transient_pwseo_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_pwseo_' ) . '%'
			)
		);
		foreach ( is_array( $option_names ) ? $option_names : array() as $option_name ) {
			if ( is_string( $option_name ) && '' !== $option_name ) {
				delete_option( $option_name );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerating plugin post-meta keys for deletion via Metadata API.
		$post_meta_keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
				$wpdb->esc_like( '_pwseo_' ) . '%'
			)
		);
		foreach ( is_array( $post_meta_keys ) ? $post_meta_keys : array() as $meta_key ) {
			if ( is_string( $meta_key ) && '' !== $meta_key ) {
				delete_post_meta_by_key( $meta_key );
			}
		}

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
		foreach ( is_array( $term_ids ) ? $term_ids : array() as $term_id ) {
			if ( is_numeric( $term_id ) ) {
				wp_delete_term( (int) $term_id, 'pwseo_cornerstone' );
			}
		}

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

		if ( is_multisite() ) {
			delete_option( 'rewrite_rules' );
		} else {
			flush_rewrite_rules();
		}
	}
}

if ( ! function_exists( 'pwseo_uninstall_network_data' ) ) {
	/** Delete network-wide user meta and multisite network options/transients. */
	function pwseo_uninstall_network_data(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerating plugin user-meta keys for deletion via Metadata API.
		$user_meta_keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
				$wpdb->esc_like( 'pwseo_person_' ) . '%'
			)
		);
		foreach ( is_array( $user_meta_keys ) ? $user_meta_keys : array() as $meta_key ) {
			if ( is_string( $meta_key ) && '' !== $meta_key ) {
				delete_metadata( 'user', 0, $meta_key, '', true );
			}
		}

		if ( ! is_multisite() ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerating plugin network options for deletion via Options API.
		$site_option_keys = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s OR meta_key LIKE %s",
				$wpdb->esc_like( 'pwseo_' ) . '%',
				$wpdb->esc_like( '_site_transient_pwseo_' ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_pwseo_' ) . '%'
			)
		);
		foreach ( is_array( $site_option_keys ) ? $site_option_keys : array() as $site_option_key ) {
			if ( is_string( $site_option_key ) && '' !== $site_option_key ) {
				delete_site_option( $site_option_key );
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
