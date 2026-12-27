<?php
/**
 * URL discovery integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Audit\Url_Discovery;

final class UrlDiscoveryIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		if ( post_type_exists( 'pwseo_book' ) ) {
			unregister_post_type( 'pwseo_book' );
		}

		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', 0 );
		update_option( 'page_for_posts', 0 );

		parent::tear_down();
	}

	public function test_discovers_homepage_top_level_pages_blog_page_and_public_archives(): void {
		register_post_type(
			'pwseo_book',
			array(
				'public'      => true,
				'has_archive' => true,
				'label'       => 'Books',
			)
		);

		$front_page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Front',
			)
		);
		$blog_page  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Journal',
			)
		);
		$about_page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'About',
			)
		);
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Child Page',
				'post_parent' => $about_page,
			)
		);

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front_page );
		update_option( 'page_for_posts', $blog_page );

		$urls   = ( new Url_Discovery() )->get_urls();
		$labels = wp_list_pluck( $urls, 'label' );
		$types  = wp_list_pluck( $urls, 'type', 'label' );

		$this->assertContains( 'Homepage', $labels );
		$this->assertContains( 'About', $labels );
		$this->assertContains( 'Blog Page', $labels );
		$this->assertContains( 'Books Archive', $labels );
		$this->assertNotContains( 'Front', $labels );
		$this->assertNotContains( 'Child Page', $labels );
		$this->assertSame( 'homepage', $types['Homepage'] );
		$this->assertSame( 'page', $types['About'] );
		$this->assertSame( 'standard', $types['Blog Page'] );
		$this->assertSame( 'archive', $types['Books Archive'] );
	}
}
