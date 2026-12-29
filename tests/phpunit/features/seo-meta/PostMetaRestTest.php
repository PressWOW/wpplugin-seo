<?php
/**
 * SEO post meta REST integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Features\Feature_Loader;
use PressWOW\SEO\Plugin;

final class PostMetaRestTest extends WP_UnitTestCase {

	/** @var array<int, string> */
	private const META_KEYS = array(
		'_pwseo_title',
		'_pwseo_keywords',
		'_pwseo_description',
		'_pwseo_noindex',
		'_pwseo_nofollow',
		'_pwseo_audiences',
		'_pwseo_audience_awareness',
		'_pwseo_schema_types',
		'_pwseo_schema_data',
		'_pwseo_schema_author_source',
		'_pwseo_schema_author_name',
		'_pwseo_schema_author_url',
		'_pwseo_schema_author_image',
	);

	private ?WP_REST_Server $server = null;

	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;

		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;

		$this->register_seo_meta();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		global $wp_rest_server;

		if ( post_type_exists( 'pwseo_rest_book' ) ) {
			unregister_post_type( 'pwseo_rest_book' );
		}
		delete_option( 'pwseo_audiences' );
		$wp_rest_server = null;
		$this->server   = null;

		parent::tear_down();
	}

	private function register_seo_meta(): void {
		$loader = Plugin::instance()->get_service( 'feature_loader' );

		if ( ! $loader instanceof Feature_Loader ) {
			return;
		}

		$features = $loader->get_features();

		foreach ( array( 'seo-meta', 'schema-post' ) as $slug ) {
			$feature = $features[ $slug ] ?? null;

			if ( is_object( $feature ) && method_exists( $feature, 'register_meta' ) ) {
				$feature->register_meta();
			}
		}
	}

	public function test_seo_meta_keys_are_registered_for_rest(): void {
		$registered = get_registered_meta_keys( 'post' );

		foreach ( self::META_KEYS as $meta_key ) {
			$this->assertArrayHasKey( $meta_key, $registered );
			$this->assertNotEmpty( $registered[ $meta_key ]['show_in_rest'] );
		}

		$this->assertTrue( post_type_supports( 'post', 'custom-fields' ) );
	}

	public function test_cpt_registered_at_init_priority_10_gets_custom_fields_and_rest_meta(): void {
		$loader   = Plugin::instance()->get_service( 'feature_loader' );
		$seo_meta = $loader instanceof Feature_Loader ? $loader->get_feature( 'seo-meta' ) : null;
		$this->assertIsObject( $seo_meta );

		$priority = has_action( 'init', array( $seo_meta, 'register_meta' ) );
		$this->assertIsInt( $priority );
		$this->assertGreaterThan( 10, $priority );

		register_post_type(
			'pwseo_rest_book',
			array(
				'public'       => true,
				'show_in_rest' => true,
				'rest_base'    => 'pwseo_rest_books',
				'supports'     => array( 'title', 'editor' ),
			)
		);
		$this->assertFalse( post_type_supports( 'pwseo_rest_book', 'custom-fields' ) );

		$seo_meta->register_meta();
		$this->assertTrue( post_type_supports( 'pwseo_rest_book', 'custom-fields' ) );

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		$book_id = self::factory()->post->create(
			array(
				'post_type'   => 'pwseo_rest_book',
				'post_status' => 'publish',
				'post_title'  => 'Book Title',
			)
		);

		$request = new WP_REST_Request( 'PUT', '/wp/v2/pwseo_rest_books/' . $book_id );
		$request->set_body_params( array( 'meta' => array( '_pwseo_title' => 'Book SEO Title' ) ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'Book SEO Title', get_post_meta( $book_id, '_pwseo_title', true ) );
	}

	public function test_rest_update_saves_and_sanitizes_seo_meta(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => 'SEO REST Contract',
			)
		);

		$request = new WP_REST_Request( 'PUT', '/wp/v2/posts/' . $post_id );
		$request->set_body_params(
			array(
				'meta' => array(
					'_pwseo_title'                => 'REST SEO Title',
					'_pwseo_keywords'             => "alpha, <b>beta</b>\ngamma",
					'_pwseo_description'          => "REST <b>Description</b>\nSecond line",
					'_pwseo_noindex'              => true,
					'_pwseo_nofollow'             => false,
					'_pwseo_audiences'            => array( 'aud_1', 'aud_2', 'aud_1', 'missing' ),
					'_pwseo_audience_awareness'   => array( 'problem-aware', 'product-aware', 'invalid-level' ),
					'_pwseo_schema_types'         => array( 'Product', 'InvalidSchema' ),
					'_pwseo_schema_data'          => array(
						'Product'       => array(
							'price'        => '29.99<script>',
							'currency'     => 'USD',
							'availability' => 'InStock',
							'unknown'      => 'removed',
						),
						'UnknownSchema' => array(
							'price' => '1.00',
						),
					),
					'_pwseo_schema_author_source' => 'custom',
					'_pwseo_schema_author_name'   => 'Schema Author',
					'_pwseo_schema_author_url'    => 'https://example.org/author/',
					'_pwseo_schema_author_image'  => 'https://example.org/author.jpg',
				),
			)
		);

		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'REST SEO Title', get_post_meta( $post_id, '_pwseo_title', true ) );
		$this->assertSame( "alpha, beta\ngamma", get_post_meta( $post_id, '_pwseo_keywords', true ) );
		$this->assertSame( "REST Description\nSecond line", get_post_meta( $post_id, '_pwseo_description', true ) );
		$this->assertTrue( (bool) get_post_meta( $post_id, '_pwseo_noindex', true ) );
		$this->assertFalse( (bool) get_post_meta( $post_id, '_pwseo_nofollow', true ) );
		$this->assertSame( array(), get_post_meta( $post_id, '_pwseo_audiences', true ) );
		$this->assertSame( array( 'problem-aware', 'product-aware' ), get_post_meta( $post_id, '_pwseo_audience_awareness', true ) );
		$this->assertSame( array( 'Product' ), get_post_meta( $post_id, '_pwseo_schema_types', true ) );
		$this->assertSame(
			array(
				'Product' => array(
					'price'        => '29.99',
					'currency'     => 'USD',
					'availability' => 'InStock',
				),
			),
			get_post_meta( $post_id, '_pwseo_schema_data', true )
		);
		$this->assertSame( 'custom', get_post_meta( $post_id, '_pwseo_schema_author_source', true ) );
		$this->assertSame( 'Schema Author', get_post_meta( $post_id, '_pwseo_schema_author_name', true ) );
		$this->assertSame( 'https://example.org/author/', get_post_meta( $post_id, '_pwseo_schema_author_url', true ) );
		$this->assertSame( 'https://example.org/author.jpg', get_post_meta( $post_id, '_pwseo_schema_author_image', true ) );
	}

	public function test_rest_update_saves_known_audience_assignments(): void {
		update_option(
			'pwseo_audiences',
			array(
				'aud_1' => array( 'name' => 'Editors' ),
				'aud_2' => array( 'name' => 'Buyers' ),
			)
		);

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$request = new WP_REST_Request( 'PUT', '/wp/v2/posts/' . $post_id );
		$request->set_body_params(
			array(
				'meta' => array(
					'_pwseo_audiences' => array( 'aud_1', 'aud_2', 'aud_1', 'missing' ),
				),
			)
		);

		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'aud_1', 'aud_2' ), get_post_meta( $post_id, '_pwseo_audiences', true ) );
	}

	public function test_all_post_meta_auth_callbacks_enforce_per_post_edit_capability(): void {
		$registered    = get_registered_meta_keys( 'post' );
		$author_a_id   = self::factory()->user->create( array( 'role' => 'author' ) );
		$author_b_id   = self::factory()->user->create( array( 'role' => 'author' ) );
		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$post_a_id = self::factory()->post->create(
			array(
				'post_author' => $author_a_id,
				'post_status' => 'publish',
			)
		);
		$post_b_id = self::factory()->post->create(
			array(
				'post_author' => $author_b_id,
				'post_status' => 'publish',
			)
		);

		$this->assertCount( 13, self::META_KEYS );

		foreach ( self::META_KEYS as $meta_key ) {
			$this->assertArrayHasKey( $meta_key, $registered );
			$auth_callback = $registered[ $meta_key ]['auth_callback'] ?? null;
			$this->assertIsCallable( $auth_callback, $meta_key );

			wp_set_current_user( $author_a_id );
			$this->assertTrue( current_user_can( 'edit_post_meta', $post_a_id, $meta_key ), $meta_key );
			$this->assertFalse( current_user_can( 'edit_post_meta', $post_b_id, $meta_key ), $meta_key );
			$this->assertTrue( (bool) $auth_callback( true, $meta_key, 0 ), $meta_key );

			wp_set_current_user( $subscriber_id );
			$this->assertFalse( current_user_can( 'edit_post_meta', $post_a_id, $meta_key ), $meta_key );
			$this->assertFalse( (bool) $auth_callback( true, $meta_key, 0 ), $meta_key );
		}
	}
}
