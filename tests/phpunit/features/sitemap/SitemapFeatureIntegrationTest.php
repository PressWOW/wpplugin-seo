<?php
/**
 * Sitemap feature integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Features\Feature_Loader;
use PressWOW\SEO\Features\Sitemap\Feature as Sitemap_Feature;
use PressWOW\SEO\Plugin;

final class SitemapFeatureIntegrationTest extends WP_UnitTestCase {

	private function get_feature(): Sitemap_Feature {
		$loader = Plugin::instance()->get_service( 'feature_loader' );
		$this->assertInstanceOf( Feature_Loader::class, $loader );
		$feature = $loader->get_feature( 'sitemap' );
		$this->assertInstanceOf( Sitemap_Feature::class, $feature );

		return $feature;
	}

	public function test_filter_sitemap_post_types_removes_configured_types(): void {
		update_option( 'pwseo_sitemap_excluded_types', array( 'page' ) );

		$post_types = $this->get_feature()->filter_sitemap_post_types(
			array(
				'post' => get_post_type_object( 'post' ),
				'page' => get_post_type_object( 'page' ),
			)
		);

		$this->assertArrayHasKey( 'post', $post_types );
		$this->assertArrayNotHasKey( 'page', $post_types );
	}

	public function test_add_images_to_entry_uses_featured_image_when_enabled(): void {
		update_option( 'pwseo_sitemap_images', true );

		$post_id       = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$attachment_id = self::factory()->attachment->create_upload_object(
			DIR_TESTDATA . '/images/canola.jpg',
			$post_id
		);
		set_post_thumbnail( $post_id, $attachment_id );
		$post = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );

		$entry = $this->get_feature()->add_images_to_entry( array( 'loc' => get_permalink( $post_id ) ), $post, 'post' );

		$this->assertArrayHasKey( 'images', $entry );
		$this->assertNotEmpty( $entry['images'] );
		$this->assertStringContainsString( 'canola', (string) $entry['images'][0] );
	}

	public function test_exclude_noindex_posts_preserves_existing_meta_query(): void {
		$args = $this->get_feature()->exclude_noindex_posts(
			array(
				'meta_query' => array(
					array(
						'key'   => '_existing',
						'value' => '1',
					),
				),
			),
			'post'
		);

		$this->assertArrayHasKey( 'meta_query', $args );
		$this->assertStringContainsString( '_existing', wp_json_encode( $args['meta_query'] ) );
		$this->assertStringContainsString( '_pwseo_noindex', wp_json_encode( $args['meta_query'] ) );
	}

	public function test_global_noindex_excludes_inherited_posts_but_keeps_explicit_index_override(): void {
		update_option( 'pwseo_robots_global_noindex', true );
		update_option( 'pwseo_robots_post_index', 'global' );

		$inherited_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$override_id  = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $override_id, '_pwseo_noindex', false );

		$args                  = $this->get_feature()->exclude_noindex_posts( array(), 'post' );
		$args['post_type']     = 'post';
		$args['post_status']   = 'publish';
		$args['fields']        = 'ids';
		$args['post__in']      = array( $inherited_id, $override_id );
		$args['orderby']       = 'ID';
		$args['order']         = 'ASC';
		$args['no_found_rows'] = true;

		$query = new WP_Query( $args );

		$this->assertNotContains( $inherited_id, $query->posts );
		$this->assertContains( $override_id, $query->posts );
	}

	public function test_post_type_noindex_excludes_inherited_posts_from_core_sitemap_query(): void {
		update_option( 'pwseo_robots_global_noindex', false );
		update_option( 'pwseo_robots_post_index', 'noindex' );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$args    = $this->get_feature()->exclude_noindex_posts( array(), 'post' );
		$args    = array_merge(
			$args,
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'post__in'       => array( $post_id ),
				'no_found_rows'  => true,
			)
		);

		$this->assertNotContains( $post_id, ( new WP_Query( $args ) )->posts );
	}

	public function test_core_sitemap_supports_hyphenated_post_type_keys(): void {
		register_post_type(
			'team-member',
			array(
				'public' => true,
			)
		);

		try {
			update_option( 'pwseo_robots_team-member_index', 'index' );
			self::factory()->post->create(
				array(
					'post_status' => 'publish',
					'post_type'   => 'team-member',
				)
			);

			$provider = wp_sitemaps_get_server()->registry->get_provider( 'posts' );
			$this->assertInstanceOf( WP_Sitemaps_Posts::class, $provider );
			$this->assertSame( 1, $provider->get_max_num_pages( 'team-member' ) );
		} finally {
			delete_option( 'pwseo_robots_team-member_index' );
			unregister_post_type( 'team-member' );
		}
	}
}
