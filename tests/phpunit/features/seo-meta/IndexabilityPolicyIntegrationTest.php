<?php
/**
 * Central indexability policy integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Plugin;
use PressWOW\SEO\Services\Indexability_Policy;

final class IndexabilityPolicyIntegrationTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		update_option( 'pwseo_robots_global_noindex', false );
		update_option( 'pwseo_robots_global_nofollow', false );
		update_option( 'pwseo_robots_post_index', 'global' );
		update_option( 'pwseo_robots_page_index', 'global' );
		update_option( 'pwseo_robots_post_follow', 'global' );
		update_option( 'pwseo_robots_page_follow', 'global' );
	}

	private function get_policy(): Indexability_Policy {
		$policy = Plugin::instance()->get_service( 'indexability_policy' );
		$this->assertInstanceOf( Indexability_Policy::class, $policy );

		return $policy;
	}

	public function test_object_resolution_preserves_explicit_override_precedence(): void {
		$policy  = $this->get_policy();
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$this->assertTrue( $policy->is_indexable( $post_id ) );

		update_option( 'pwseo_robots_global_noindex', true );
		$this->assertFalse( $policy->is_indexable( $post_id ) );

		update_option( 'pwseo_robots_post_index', 'index' );
		$this->assertTrue( $policy->is_indexable( $post_id ) );

		update_post_meta( $post_id, '_pwseo_noindex', true );
		$this->assertFalse( $policy->is_indexable( $post_id ) );

		update_post_meta( $post_id, '_pwseo_noindex', false );
		$this->assertTrue( metadata_exists( 'post', $post_id, '_pwseo_noindex' ) );
		$this->assertTrue( $policy->is_indexable( $post_id ) );
	}

	public function test_post_type_resolution_falls_back_to_global_default(): void {
		$policy = $this->get_policy();

		update_option( 'pwseo_robots_global_noindex', true );
		$this->assertFalse( $policy->is_post_type_indexable( 'post' ) );

		update_option( 'pwseo_robots_post_index', 'index' );
		$this->assertTrue( $policy->is_post_type_indexable( 'post' ) );

		update_option( 'pwseo_robots_post_index', 'noindex' );
		$this->assertFalse( $policy->is_post_type_indexable( 'post' ) );
	}

	public function test_nofollow_resolution_preserves_explicit_override_precedence_and_post_type_default(): void {
		$policy  = $this->get_policy();
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$this->assertFalse( $policy->is_nofollow( $post_id ) );
		$this->assertFalse( $policy->is_post_type_nofollow( 'post' ) );

		update_option( 'pwseo_robots_global_nofollow', true );
		$this->assertTrue( $policy->is_post_type_nofollow( 'post' ) );
		$this->assertTrue( $policy->is_nofollow( $post_id ) );

		update_option( 'pwseo_robots_post_follow', 'follow' );
		$this->assertFalse( $policy->is_post_type_nofollow( 'post' ) );
		$this->assertFalse( $policy->is_nofollow( $post_id ) );

		update_option( 'pwseo_robots_post_follow', 'nofollow' );
		$this->assertTrue( $policy->is_post_type_nofollow( 'post' ) );

		update_post_meta( $post_id, '_pwseo_nofollow', '0' );
		$this->assertTrue( metadata_exists( 'post', $post_id, '_pwseo_nofollow' ) );
		$this->assertFalse( $policy->is_nofollow( $post_id ) );

		update_post_meta( $post_id, '_pwseo_nofollow', '1' );
		$this->assertTrue( $policy->is_nofollow( $post_id ) );
	}
}
