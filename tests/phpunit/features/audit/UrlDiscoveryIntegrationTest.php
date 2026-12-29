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
		$child_page = self::factory()->post->create(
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

		$urls       = ( new Url_Discovery() )->get_urls();
		$by_url     = wp_list_pluck( $urls, 'type', 'url' );
		$home_url   = home_url( '/' );
		$about_url  = (string) get_permalink( $about_page );
		$blog_url   = (string) get_permalink( $blog_page );
		$books_url  = (string) get_post_type_archive_link( 'pwseo_book' );
		$child_url  = (string) get_permalink( $child_page );

		$this->assertSame( 'homepage', $by_url[ $home_url ] ?? null );
		$this->assertSame( 'page', $by_url[ $about_url ] ?? null );
		$this->assertSame( 'standard', $by_url[ $blog_url ] ?? null );
		$this->assertSame( 'archive', $by_url[ $books_url ] ?? null );
		$this->assertArrayNotHasKey( $child_url, $by_url );
	}
}
