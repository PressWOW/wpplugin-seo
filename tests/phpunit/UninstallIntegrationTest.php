<?php
/**
 * Uninstall and deactivation cleanup integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Services\Route_Manifest;
use PressWOW\SEO\Services\Sitemap_Video;

final class UninstallIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		wp_clear_scheduled_hook( 'pwseo_test_cleanup_cron' );
		wp_clear_scheduled_hook( 'unrelated_plugin_cron_hook' );
		delete_transient( Sitemap_Video::AVAILABILITY_TRANSIENT );
		delete_transient( 'pwseo_uninstall_transient' );
		delete_option( 'unrelated_test_option' );

		parent::tear_down();

		Route_Manifest::sync();
		wp_cache_flush();
	}

	public function test_pwseo_deactivate_clears_plugin_cron_hooks_and_transients(): void {
		$future = time() + 600;
		wp_schedule_single_event( $future, 'pwseo_test_cleanup_cron' );
		wp_schedule_single_event( $future, 'unrelated_plugin_cron_hook' );
		update_option( 'pwseo_flush_rewrite_rules', true );
		set_transient( Sitemap_Video::AVAILABILITY_TRANSIENT, '1', HOUR_IN_SECONDS );

		pwseo_deactivate();

		$this->assertFalse( wp_next_scheduled( 'pwseo_test_cleanup_cron' ) );
		$this->assertNotFalse( wp_next_scheduled( 'unrelated_plugin_cron_hook' ) );
		$this->assertFalse( get_transient( Sitemap_Video::AVAILABILITY_TRANSIENT ) );
		$this->assertFalse( get_option( 'pwseo_flush_rewrite_rules', false ) );
	}

	public function test_uninstall_removes_plugin_options_transients_meta_terms_and_cron_only(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		if ( ! taxonomy_exists( 'pwseo_cornerstone' ) ) {
			register_taxonomy( 'pwseo_cornerstone', array( 'post', 'page' ) );
		}
		$term = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'pwseo_cornerstone',
				'name'     => 'Cornerstone Uninstall Test',
			)
		);
		$this->assertInstanceOf( WP_Term::class, $term );

		update_option( 'pwseo_title_default_pattern', 'Test {post_title}' );
		update_option( 'unrelated_test_option', 'keep-me' );
		set_transient( 'pwseo_uninstall_transient', 'cached', HOUR_IN_SECONDS );
		update_post_meta( $post_id, '_pwseo_title', 'Uninstall Post Title' );
		update_post_meta( $post_id, '_unrelated_meta', 'keep-meta' );
		update_user_meta( $user_id, 'pwseo_person_short_bio', 'Uninstall bio' );
		update_user_meta( $user_id, 'unrelated_user_meta', 'keep-user-meta' );
		wp_schedule_single_event( time() + 600, 'pwseo_test_cleanup_cron' );
		wp_schedule_single_event( time() + 600, 'unrelated_plugin_cron_hook' );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', PWSEO_BASENAME );
		}

		require PWSEO_PATH . 'uninstall.php';
		wp_cache_flush();

		$this->assertFalse( get_option( 'pwseo_title_default_pattern', false ) );
		$this->assertFalse( get_transient( 'pwseo_uninstall_transient' ) );
		$this->assertSame( '', get_post_meta( $post_id, '_pwseo_title', true ) );
		$this->assertSame( '', get_user_meta( $user_id, 'pwseo_person_short_bio', true ) );
		$this->assertNull( get_term( $term->term_id, 'pwseo_cornerstone' ) );
		$this->assertFalse( wp_next_scheduled( 'pwseo_test_cleanup_cron' ) );

		// Unrelated site data must stay untouched.
		$this->assertSame( 'keep-me', get_option( 'unrelated_test_option' ) );
		$this->assertSame( 'keep-meta', get_post_meta( $post_id, '_unrelated_meta', true ) );
		$this->assertSame( 'keep-user-meta', get_user_meta( $user_id, 'unrelated_user_meta', true ) );
		$this->assertNotFalse( wp_next_scheduled( 'unrelated_plugin_cron_hook' ) );
	}
}
