<?php
/**
 * IndexNow feature integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Features\IndexNow\Feature as Index_Now_Feature;
use PressWOW\SEO\Features\IndexNow\File_Verification;
use PressWOW\SEO\Features\IndexNow\IndexNow_Client;
use PressWOW\SEO\Services\Public_Route;

final class IndexNowFeatureIntegrationTest extends WP_UnitTestCase {
	private string $original_permalink_structure;

	private const API_KEY = '1234567890abcdef1234567890abcdef';

	private const GOOGLE_FILENAME = 'google-integration.html';

	private const GOOGLE_CONTENT = 'google-site-verification: google-integration.html';

	private const BING_CONTENT = '<?xml version="1.0" encoding="UTF-8"?><users><user>BING_Integration-123</user></users>';

	public function set_up(): void {
		parent::set_up();

		$this->original_permalink_structure = (string) get_option( 'permalink_structure', '' );
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );

		update_option( 'pwseo_indexnow_api_key', self::API_KEY );
		update_option( 'pwseo_indexnow_enabled', false );
		update_option( 'pwseo_ping_services_enabled', true );
		delete_option( 'pwseo_google_verification_filename' );
		delete_option( 'pwseo_google_verification_content' );
		delete_option( 'pwseo_bing_verification_content' );
		delete_option( 'pwseo_flush_rewrite_rules' );
		$GLOBALS['wp_settings_errors'] = array();

		unset( $wp_rewrite->extra_rules_top[ '^' . self::API_KEY . '\.txt$' ] );
		unset( $wp_rewrite->extra_rules_top[ '^' . self::GOOGLE_FILENAME . '$' ] );
		unset( $wp_rewrite->extra_rules_top['^BingSiteAuth\.xml$'] );
		$wp_rewrite->rewritecode = array_values( array_diff( $wp_rewrite->rewritecode, array( '%pwseo_indexnow_key%', '%pwseo_verification_file%' ) ) );
	}

	public function tear_down(): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( $this->original_permalink_structure );

		delete_option( 'pwseo_indexnow_api_key' );
		delete_option( 'pwseo_indexnow_enabled' );
		delete_option( 'pwseo_ping_services_enabled' );
		delete_option( 'pwseo_google_verification_filename' );
		delete_option( 'pwseo_google_verification_content' );
		delete_option( 'pwseo_bing_verification_content' );
		delete_option( 'pwseo_flush_rewrite_rules' );
		remove_filter( 'option_ping_sites', '__return_empty_string' );
		$GLOBALS['wp_settings_errors'] = array();

		parent::tear_down();
	}

	private function make_feature(): Index_Now_Feature {
		return new Index_Now_Feature();
	}

	private function make_client(): IndexNow_Client {
		return new IndexNow_Client();
	}

	private function valid_settings(): array {
		return array(
			'pwseo_indexnow_enabled'             => '1',
			'pwseo_ping_services_enabled'        => '1',
			'pwseo_google_verification_filename' => self::GOOGLE_FILENAME,
			'pwseo_google_verification_content'  => self::GOOGLE_CONTENT,
			'pwseo_bing_verification_content'    => self::BING_CONTENT,
		);
	}

	private function get_private_property( object $object, string $property ): mixed {
		$reflection = new ReflectionProperty( $object, $property );

		return $reflection->getValue( $object );
	}

	private function invoke_private( object $object, string $method, array $args = array() ): mixed {
		$reflection = new ReflectionMethod( $object, $method );

		return $reflection->invokeArgs( $object, $args );
	}

	private function register_lifecycle_hooks( Index_Now_Feature $feature ): void {
		add_action( 'wp_trash_post', array( $feature, 'capture_before_trash' ), 10, 2 );
		add_action( 'pre_post_update', array( $feature, 'capture_before_update' ), 10, 2 );
		add_action( 'transition_post_status', array( $feature, 'handle_status_transition' ), 10, 3 );
		add_action( 'post_updated', array( $feature, 'handle_post_updated' ), 10, 3 );
		add_action( 'before_delete_post', array( $feature, 'handle_before_delete' ), 10, 2 );
	}

	private function remove_lifecycle_hooks( Index_Now_Feature $feature ): void {
		remove_action( 'wp_trash_post', array( $feature, 'capture_before_trash' ), 10 );
		remove_action( 'pre_post_update', array( $feature, 'capture_before_update' ), 10 );
		remove_action( 'transition_post_status', array( $feature, 'handle_status_transition' ), 10 );
		remove_action( 'post_updated', array( $feature, 'handle_post_updated' ), 10 );
		remove_action( 'before_delete_post', array( $feature, 'handle_before_delete' ), 10 );
	}

	private function add_request_recorder( array &$requests ): Closure {
		$recorder = static function ( mixed $preempt, array $args, string $url ) use ( &$requests ): array {
			$requests[] = array(
				'args' => $args,
				'url'  => $url,
			);

			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 202,
					'message' => 'Accepted',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};

		add_filter( 'pre_http_request', $recorder, 10, 3 );

		return $recorder;
	}

	/** @return array<int, string> */
	private function request_urls( array $request ): array {
		$payload = json_decode( (string) $request['args']['body'], true, 512, JSON_THROW_ON_ERROR );

		return $payload['urlList'];
	}

	public function test_feature_name_and_verification_settings_rendering(): void {
		$this->make_feature()->save_settings( $this->valid_settings() );
		$feature = $this->make_feature();

		$this->assertSame( 'Indexing & Site Verification', $feature->get_name() );

		ob_start();
		$feature->render_settings();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'File Verification', $output );
		$this->assertStringContainsString( 'id="pwseo-file-verification-files"', $output );
		$this->assertStringContainsString( 'multiple', $output );
		$this->assertStringContainsString( 'id="pwseo-google-verification-filename"', $output );
		$this->assertStringContainsString( 'id="pwseo-google-verification-content"', $output );
		$this->assertStringContainsString( 'id="pwseo-bing-verification-content"', $output );
		$this->assertStringContainsString( 'BingSiteAuth.xml', $output );
		$this->assertStringContainsString( self::GOOGLE_FILENAME, $output );
		$this->assertStringContainsString( 'BING_Integration-123', $output );
	}

	public function test_valid_verification_settings_save_and_explicit_clearing_deactivates_each_provider(): void {
		$feature = $this->make_feature();
		$feature->save_settings( $this->valid_settings() );

		$this->assertSame( self::GOOGLE_FILENAME, get_option( 'pwseo_google_verification_filename' ) );
		$this->assertSame( self::GOOGLE_CONTENT, get_option( 'pwseo_google_verification_content' ) );
		$this->assertSame( self::BING_CONTENT, get_option( 'pwseo_bing_verification_content' ) );

		$feature->save_settings(
			array(
				'pwseo_google_verification_filename' => '',
				'pwseo_google_verification_content'  => '',
				'pwseo_bing_verification_content'    => self::BING_CONTENT,
			)
		);

		$this->assertFalse( get_option( 'pwseo_google_verification_filename', false ) );
		$this->assertFalse( get_option( 'pwseo_google_verification_content', false ) );
		$this->assertSame( self::BING_CONTENT, get_option( 'pwseo_bing_verification_content' ) );

		$feature->save_settings(
			array(
				'pwseo_google_verification_filename' => '',
				'pwseo_google_verification_content'  => '',
				'pwseo_bing_verification_content'    => '',
			)
		);

		$this->assertFalse( get_option( 'pwseo_bing_verification_content', false ) );
	}

	public function test_browser_encoded_values_preserve_exact_bytes_and_reject_malformed_encoding(): void {
		$feature        = $this->make_feature();
		$google_content = self::GOOGLE_CONTENT . "\n";
		$bing_content   = self::BING_CONTENT . "\n";

		$feature->save_settings(
			array(
				'pwseo_google_verification_filename'       => self::GOOGLE_FILENAME,
				'pwseo_google_verification_content'        => self::GOOGLE_CONTENT . "\r\n",
				'pwseo_google_verification_content_base64' => base64_encode( $google_content ),
				'pwseo_bing_verification_content'          => self::BING_CONTENT . "\r\n",
				'pwseo_bing_verification_content_base64'   => base64_encode( $bing_content ),
			)
		);

		$this->assertSame( $google_content, get_option( 'pwseo_google_verification_content' ) );
		$this->assertSame( $bing_content, get_option( 'pwseo_bing_verification_content' ) );

		$feature->save_settings(
			array(
				'pwseo_google_verification_filename'       => self::GOOGLE_FILENAME,
				'pwseo_google_verification_content'        => 'wrong',
				'pwseo_google_verification_content_base64' => '*not-base64*',
				'pwseo_bing_verification_content'          => self::BING_CONTENT,
			)
		);

		$this->assertSame( $google_content, get_option( 'pwseo_google_verification_content' ) );
		$this->assertNotEmpty( get_settings_errors( 'pwseo_file_verification' ) );
	}

	public function test_invalid_provider_values_preserve_last_valid_values_and_do_not_block_other_provider(): void {
		$feature = $this->make_feature();
		$feature->save_settings( $this->valid_settings() );
		$GLOBALS['wp_settings_errors'] = array();

		$new_bing = '<users><user>BING_New-456</user></users>';
		$feature->save_settings(
			array(
				'pwseo_google_verification_filename' => ' google-invalid.html ',
				'pwseo_google_verification_content'  => 'wrong',
				'pwseo_bing_verification_content'    => $new_bing,
			)
		);

		$this->assertSame( self::GOOGLE_FILENAME, get_option( 'pwseo_google_verification_filename' ) );
		$this->assertSame( self::GOOGLE_CONTENT, get_option( 'pwseo_google_verification_content' ) );
		$this->assertSame( $new_bing, get_option( 'pwseo_bing_verification_content' ) );
		$this->assertNotEmpty( get_settings_errors( 'pwseo_file_verification' ) );
	}

	public function test_partial_google_values_preserve_the_saved_pair(): void {
		$feature = $this->make_feature();
		$feature->save_settings( $this->valid_settings() );
		$GLOBALS['wp_settings_errors'] = array();

		$feature->save_settings(
			array(
				'pwseo_google_verification_filename' => self::GOOGLE_FILENAME,
				'pwseo_google_verification_content'  => '',
				'pwseo_bing_verification_content'    => self::BING_CONTENT,
			)
		);

		$this->assertSame( self::GOOGLE_FILENAME, get_option( 'pwseo_google_verification_filename' ) );
		$this->assertSame( self::GOOGLE_CONTENT, get_option( 'pwseo_google_verification_content' ) );
		$this->assertNotEmpty( get_settings_errors( 'pwseo_file_verification' ) );
	}

	public function test_verification_rewrites_register_only_for_current_valid_values(): void {
		global $wp_rewrite;

		$verification = new File_Verification();
		$this->make_feature()->save_settings( $this->valid_settings() );
		$verification->register_rewrite_rules();

		$google_rule = '^' . preg_quote( self::GOOGLE_FILENAME, '/' ) . '$';
		$this->assertArrayHasKey( $google_rule, $wp_rewrite->extra_rules_top );
		$this->assertArrayHasKey( '^BingSiteAuth\.xml$', $wp_rewrite->extra_rules_top );

		unset( $wp_rewrite->extra_rules_top[ $google_rule ] );
		update_option( 'pwseo_google_verification_content', '<script>bad</script>' );
		$verification->register_rewrite_rules();

		$this->assertArrayNotHasKey( $google_rule, $wp_rewrite->extra_rules_top );
		$this->assertArrayHasKey( '^BingSiteAuth\.xml$', $wp_rewrite->extra_rules_top );
	}

	public function test_canonical_redirect_is_suppressed_only_for_verification_requests(): void {
		global $wp_query;

		$verification = new File_Verification();
		$route        = $this->get_private_property( $verification, 'public_route' );
		$this->assertInstanceOf( Public_Route::class, $route );
		$wp_query->set( 'pwseo_verification_file', 'google' );
		$this->assertFalse( $route->prevent_canonical_redirect( 'https://example.org/google/' ) );

		$wp_query->set( 'pwseo_verification_file', '' );
		$this->assertSame(
			'https://example.org/unchanged/',
			$route->prevent_canonical_redirect( 'https://example.org/unchanged/' )
		);
	}

	public function test_public_file_renderers_use_the_shared_delivery_priority(): void {
		$feature      = $this->make_feature();
		$verification = $this->get_private_property( $feature, 'file_verification' );
		$this->assertInstanceOf( File_Verification::class, $verification );

		$feature->register_hooks();

		$this->assertSame( Public_Route::DELIVERY_PRIORITY, has_action( 'template_redirect', array( $verification, 'serve_file' ) ) );
		$this->assertSame( Public_Route::DELIVERY_PRIORITY, has_action( 'template_redirect', array( $feature, 'serve_key_file' ) ) );

		$route = $this->get_private_property( $feature, 'public_route' );
		$this->assertInstanceOf( Public_Route::class, $route );
		set_query_var( 'pwseo_indexnow_key', 1 );
		$this->assertFalse( $route->prevent_canonical_redirect( 'https://example.org/key.txt/' ) );
	}

	public function test_verification_schedules_rewrite_flush_only_when_public_paths_change(): void {
		$feature = $this->make_feature();

		delete_option( 'pwseo_flush_rewrite_rules' );
		$feature->save_settings( $this->valid_settings() );
		$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );

		delete_option( 'pwseo_flush_rewrite_rules' );
		$same_paths                                      = $this->valid_settings();
		$same_paths['pwseo_google_verification_content'] = self::GOOGLE_CONTENT . "\n";
		$same_paths['pwseo_bing_verification_content']   = '<users><user>BING_Changed-456</user></users>';
		$feature->save_settings( $same_paths );
		$this->assertFalse( get_option( 'pwseo_flush_rewrite_rules', false ) );

		$new_filename                                  = 'google-renamed.html';
		$renamed                                       = $same_paths;
		$renamed['pwseo_google_verification_filename'] = $new_filename;
		$renamed['pwseo_google_verification_content']  = 'google-site-verification: ' . $new_filename;
		$feature->save_settings( $renamed );
		$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );

		delete_option( 'pwseo_flush_rewrite_rules' );
		$feature->save_settings(
			array(
				'pwseo_google_verification_filename' => '',
				'pwseo_google_verification_content'  => '',
				'pwseo_bing_verification_content'    => '',
			)
		);
		$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );
	}

	public function test_verification_provider_switch_changes_registered_paths(): void {
		$feature = $this->make_feature();
		$feature->save_settings(
			array(
				'pwseo_google_verification_filename' => self::GOOGLE_FILENAME,
				'pwseo_google_verification_content'  => self::GOOGLE_CONTENT,
				'pwseo_bing_verification_content'    => '',
			)
		);

		delete_option( 'pwseo_flush_rewrite_rules' );
		$feature->save_settings(
			array(
				'pwseo_google_verification_filename' => '',
				'pwseo_google_verification_content'  => '',
				'pwseo_bing_verification_content'    => self::BING_CONTENT,
			)
		);

		$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );
	}

	public function test_response_builder_revalidates_stored_content(): void {
		$verification = new File_Verification();
		$this->make_feature()->save_settings( $this->valid_settings() );

		$this->assertSame(
			array(
				'content_type' => 'text/html; charset=UTF-8',
				'body'         => self::GOOGLE_CONTENT,
			),
			$verification->build_response( 'google' )
		);
		$this->assertSame(
			array(
				'content_type' => 'application/xml; charset=UTF-8',
				'body'         => self::BING_CONTENT,
			),
			$verification->build_response( 'bing' )
		);

		update_option( 'pwseo_google_verification_content', '<script>bad</script>' );
		update_option( 'pwseo_bing_verification_content', '<users><user><![CDATA[bad]]></user></users>' );

		$this->assertNull( $verification->build_response( 'google' ) );
		$this->assertNull( $verification->build_response( 'bing' ) );
		$this->assertNull( $verification->build_response( 'unknown' ) );
	}

	public function test_registers_key_file_rewrite_only_when_enabled(): void {
		global $wp_rewrite;

		$feature = $this->make_feature();

		update_option( 'pwseo_indexnow_enabled', false );
		$feature->register_rewrite_rules();
		$this->assertNotContains( '%pwseo_indexnow_key%', $wp_rewrite->rewritecode );

		update_option( 'pwseo_indexnow_enabled', true );
		$feature->register_rewrite_rules();

		$this->assertContains( '%pwseo_indexnow_key%', $wp_rewrite->rewritecode );
		$this->assertArrayHasKey( '^' . self::API_KEY . '\.txt$', $wp_rewrite->extra_rules_top );
	}

	public function test_indexnow_schedules_rewrite_flush_for_enabled_state_changes_only(): void {
		$feature = $this->make_feature();

		delete_option( 'pwseo_flush_rewrite_rules' );
		$feature->save_settings( array( 'pwseo_indexnow_enabled' => '1' ) );
		$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );

		delete_option( 'pwseo_flush_rewrite_rules' );
		$feature->save_settings( array( 'pwseo_indexnow_enabled' => '1' ) );
		$this->assertFalse( get_option( 'pwseo_flush_rewrite_rules', false ) );

		$feature->save_settings( array() );
		$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );
	}

	public function test_first_indexnow_key_generation_schedules_rewrite_flush(): void {
		delete_option( 'pwseo_indexnow_api_key' );
		delete_option( 'pwseo_flush_rewrite_rules' );

		$key = $this->invoke_private( $this->make_feature(), 'get_api_key' );

		$this->assertMatchesRegularExpression( '/\A[a-f0-9]{32}\z/', $key );
		$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );
	}

	public function test_register_hooks_suppresses_wordpress_ping_services_when_disabled(): void {
		update_option( 'pwseo_ping_services_enabled', false );

		$feature = $this->make_feature();
		$feature->register_hooks();

		$this->assertSame( '', get_option( 'ping_sites' ) );
	}

	public function test_client_submits_a_normalized_deduplicated_json_batch_non_blocking(): void {
		$requests = array();
		$recorder = static function ( mixed $preempt, array $args, string $url ) use ( &$requests ): array {
			$requests[] = array(
				'args' => $args,
				'url'  => $url,
			);

			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 202,
					'message' => 'Accepted',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		add_filter( 'pre_http_request', $recorder, 10, 3 );

		$first_url  = home_url( '/index-now-first/' );
		$second_url = home_url( '/index-now-second/?source=integration' );
		$result     = $this->make_client()->submit(
			array(
				$first_url,
				$first_url,
				'',
				'   ',
				'https://example.invalid/not-on-this-site/',
				'ftp://example.org/unsupported/',
				array( 'not-a-url' ),
				$second_url,
				$second_url,
			),
			self::API_KEY
		);

		remove_filter( 'pre_http_request', $recorder, 10 );

		$this->assertTrue( $result );
		$this->assertCount( 1, $requests );
		$this->assertSame( 'https://api.indexnow.org/indexnow', $requests[0]['url'] );
		$this->assertSame( 'POST', $requests[0]['args']['method'] );
		$this->assertFalse( $requests[0]['args']['blocking'] );
		$this->assertSame( 5, $requests[0]['args']['timeout'] );
		$this->assertTrue( $requests[0]['args']['sslverify'] );
		$this->assertSame( 'application/json; charset=utf-8', $requests[0]['args']['headers']['Content-Type'] );

		$payload = json_decode( $requests[0]['args']['body'], true, 512, JSON_THROW_ON_ERROR );
		$this->assertSame(
			array(
				'host'        => wp_parse_url( home_url(), PHP_URL_HOST ),
				'key'         => self::API_KEY,
				'keyLocation' => home_url( '/' . self::API_KEY . '.txt' ),
				'urlList'     => array( $first_url, $second_url ),
			),
			$payload
		);
	}

	public function test_client_rejects_invalid_keys_and_empty_or_invalid_url_lists_without_requesting(): void {
		$requests = 0;
		$recorder = static function () use ( &$requests ): array {
			++$requests;

			return array();
		};
		add_filter( 'pre_http_request', $recorder );

		$invalid_key_result  = $this->make_client()->submit( array( home_url( '/valid/' ) ), 'invalid_key' );
		$invalid_urls_result = $this->make_client()->submit(
			array( '', 'mailto:person@example.org', 'https://example.invalid/not-on-this-site/', array( 'not-a-url' ) ),
			self::API_KEY
		);
		$over_limit_result   = $this->make_client()->submit(
			array_map(
				static fn( int $number ): string => home_url( '/index-now-limit-' . $number . '/' ),
				range( 1, 10001 )
			),
			self::API_KEY
		);

		remove_filter( 'pre_http_request', $recorder );

		$this->assertInstanceOf( WP_Error::class, $invalid_key_result );
		$this->assertInstanceOf( WP_Error::class, $invalid_urls_result );
		$this->assertInstanceOf( WP_Error::class, $over_limit_result );
		$this->assertSame( 0, $requests );
	}

	public function test_client_propagates_transport_error_unchanged(): void {
		$transport_error = new WP_Error( 'indexnow_transport_failure', 'IndexNow is unavailable.' );
		$recorder        = static function () use ( $transport_error ): WP_Error {
			return $transport_error;
		};
		add_filter( 'pre_http_request', $recorder );

		$result = $this->make_client()->submit( array( home_url( '/transport-error/' ) ), self::API_KEY );

		remove_filter( 'pre_http_request', $recorder );

		$this->assertSame( $transport_error, $result );
	}

	public function test_client_returns_error_for_immediately_observable_http_failures(): void {
		foreach ( array( 400, 500 ) as $status_code ) {
			$recorder = static function () use ( $status_code ): array {
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => $status_code,
						'message' => 'Failure',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			};
			add_filter( 'pre_http_request', $recorder );

			$result = $this->make_client()->submit( array( home_url( '/http-error-' . $status_code . '/' ) ), self::API_KEY );

			remove_filter( 'pre_http_request', $recorder );

			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertStringContainsString( (string) $status_code, $result->get_error_message() );
		}
	}

	public function test_real_publish_and_update_hooks_use_event_aware_cooldowns(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => 'IndexNow lifecycle',
			)
		);
		$feature = $this->make_feature();
		$this->register_lifecycle_hooks( $feature );
		update_option( 'pwseo_indexnow_enabled', true );

		$requests = array();
		$recorder = $this->add_request_recorder( $requests );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		$current_url = get_permalink( $post_id );

		$this->assertCount( 1, $requests );
		$this->assertSame( array( $current_url ), $this->request_urls( $requests[0] ) );
		$this->assertNotSame( '', get_post_meta( $post_id, '_pwseo_indexnow_last_ping', true ) );
		$this->assertCount( 1, get_post_meta( $post_id, '_pwseo_indexnow_recent_submissions', true ) );

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => 'First update.',
			)
		);
		$this->assertCount( 2, $requests, 'A distinct updated event must not be hidden by the publication cooldown.' );
		$this->assertSame( array( $current_url ), $this->request_urls( $requests[1] ) );

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => 'Second update.',
			)
		);
		$this->assertCount( 2, $requests, 'The identical updated event and URL should be cooled down.' );

		remove_filter( 'pre_http_request', $recorder, 10 );
		$this->remove_lifecycle_hooks( $feature );
	}

	public function test_real_slug_change_submits_old_and_new_urls_then_allows_removal(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Moved URL',
				'post_name'   => 'indexnow-before',
			)
		);
		$old_url = get_permalink( $post_id );
		$feature = $this->make_feature();
		$this->register_lifecycle_hooks( $feature );
		update_option( 'pwseo_indexnow_enabled', true );

		$requests = array();
		$recorder = $this->add_request_recorder( $requests );

		wp_update_post(
			array(
				'ID'        => $post_id,
				'post_name' => 'indexnow-after',
			)
		);
		$new_url = get_permalink( $post_id );

		$this->assertNotSame( $old_url, $new_url );
		$this->assertCount( 1, $requests );
		$this->assertSame( array( $old_url, $new_url ), $this->request_urls( $requests[0] ) );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		$this->assertCount( 2, $requests, 'Removal must not be hidden by the new-permalink cooldown.' );
		$this->assertSame( array( $new_url ), $this->request_urls( $requests[1] ) );

		remove_filter( 'pre_http_request', $recorder, 10 );
		$this->remove_lifecycle_hooks( $feature );
	}

	public function test_real_hierarchical_parent_change_submits_both_urls(): void {
		$first_parent_id  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'first-parent',
			)
		);
		$second_parent_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'second-parent',
			)
		);
		$child_id         = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'child',
				'post_parent' => $first_parent_id,
			)
		);
		$old_url          = get_permalink( $child_id );
		$feature          = $this->make_feature();
		$this->register_lifecycle_hooks( $feature );
		update_option( 'pwseo_indexnow_enabled', true );

		$requests = array();
		$recorder = $this->add_request_recorder( $requests );
		wp_update_post(
			array(
				'ID'          => $child_id,
				'post_parent' => $second_parent_id,
			)
		);
		$new_url = get_permalink( $child_id );

		$this->assertCount( 1, $requests );
		$this->assertSame( array( $old_url, $new_url ), $this->request_urls( $requests[0] ) );

		remove_filter( 'pre_http_request', $recorder, 10 );
		$this->remove_lifecycle_hooks( $feature );
	}

	public function test_real_trash_and_direct_delete_hooks_submit_removed_urls_once(): void {
		$trash_id   = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_name'   => 'trash-me',
			)
		);
		$delete_id  = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_name'   => 'delete-me',
			)
		);
		$trash_url  = get_permalink( $trash_id );
		$delete_url = get_permalink( $delete_id );
		$feature    = $this->make_feature();
		$this->register_lifecycle_hooks( $feature );
		update_option( 'pwseo_indexnow_enabled', true );

		$requests = array();
		$recorder = $this->add_request_recorder( $requests );

		wp_trash_post( $trash_id );
		wp_delete_post( $trash_id, true );
		wp_delete_post( $delete_id, true );

		$this->assertCount( 2, $requests );
		$this->assertSame( array( $trash_url ), $this->request_urls( $requests[0] ) );
		$this->assertSame( array( $delete_url ), $this->request_urls( $requests[1] ) );

		remove_filter( 'pre_http_request', $recorder, 10 );
		$this->remove_lifecycle_hooks( $feature );
	}

	public function test_failed_dispatch_does_not_create_cooldown_state(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$feature = $this->make_feature();
		$this->register_lifecycle_hooks( $feature );
		update_option( 'pwseo_indexnow_enabled', true );

		$failure = static fn(): WP_Error => new WP_Error( 'transport_failed', 'Unavailable' );
		add_filter( 'pre_http_request', $failure );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		remove_filter( 'pre_http_request', $failure );

		$this->assertSame( '', get_post_meta( $post_id, '_pwseo_indexnow_last_ping', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_pwseo_indexnow_recent_submissions', true ) );

		$requests = array();
		$recorder = $this->add_request_recorder( $requests );
		$post     = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );
		$feature->handle_status_transition( 'publish', 'draft', $post );

		$this->assertCount( 1, $requests );

		remove_filter( 'pre_http_request', $recorder, 10 );
		$this->remove_lifecycle_hooks( $feature );
	}

	public function test_multilanguage_excluded_paths_filter_exposes_verification_and_indexnow_key(): void {
		$feature = $this->make_feature();
		add_filter( 'pwmlang_excluded_paths', array( $feature, 'filter_multilanguage_excluded_paths' ) );

		try {
			update_option( 'pwseo_google_verification_filename', 'googleabc123.html' );
			update_option( 'pwseo_indexnow_enabled', true );
			update_option( 'pwseo_indexnow_api_key', self::API_KEY );

			$excluded = apply_filters( 'pwmlang_excluded_paths', array(), 'BingSiteAuth.xml', '/BingSiteAuth.xml' );

			$this->assertContains( '/BingSiteAuth.xml', $excluded );
			$this->assertContains( '#^google[a-z0-9]+\.html$#i', $excluded );
			$this->assertContains( '/googleabc123.html', $excluded );
			$this->assertContains( '/' . self::API_KEY . '.txt', $excluded );
		} finally {
			remove_filter( 'pwmlang_excluded_paths', array( $feature, 'filter_multilanguage_excluded_paths' ) );
		}
	}

	public function test_cold_init_uses_route_manifest_with_zero_queries_and_no_key_generation(): void {
		global $wpdb;

		delete_option( 'pwseo_indexnow_api_key' );
		delete_option( 'pwseo_indexnow_enabled' );
		delete_option( 'pwseo_google_verification_filename' );
		delete_option( 'pwseo_google_verification_content' );
		delete_option( 'pwseo_bing_verification_content' );
		delete_option( 'pwseo_flush_rewrite_rules' );

		$manifest = \PressWOW\SEO\Services\Route_Manifest::sync();
		$this->assertSame( '', $manifest['google_filename'] );
		$this->assertFalse( $manifest['bing_active'] );
		$this->assertFalse( $manifest['indexnow_enabled'] );
		$this->assertSame( '', $manifest['indexnow_key'] );
		$this->assertFalse( get_option( 'pwseo_indexnow_api_key', false ) );

		// Ensure autoloaded cache includes the synced manifest.
		wp_load_alloptions();

		$verification   = new File_Verification();
		$feature        = $this->make_feature();
		$queries_before = $wpdb->num_queries;

		$verification->register_rewrite_rules();
		$feature->register_rewrite_rules();
		pwseo_maybe_flush_rewrite_rules();

		$this->assertSame( $queries_before, $wpdb->num_queries );
		$this->assertFalse( get_option( 'pwseo_indexnow_api_key', false ) );
	}

	public function test_route_manifest_updates_when_verification_or_indexnow_options_change(): void {
		$this->assertNotFalse(
			has_action( 'updated_option', array( \PressWOW\SEO\Services\Route_Manifest::class, 'handle_option_change' ) )
		);

		try {
			update_option( 'pwseo_google_verification_filename', self::GOOGLE_FILENAME );
			update_option( 'pwseo_google_verification_content', self::GOOGLE_CONTENT );

			$manifest = \PressWOW\SEO\Services\Route_Manifest::get();
			$this->assertSame( self::GOOGLE_FILENAME, $manifest['google_filename'] );

			delete_option( 'pwseo_google_verification_filename' );
			delete_option( 'pwseo_google_verification_content' );

			$manifest_after_delete = \PressWOW\SEO\Services\Route_Manifest::get();
			$this->assertSame( '', $manifest_after_delete['google_filename'] );
		} finally {
			delete_option( 'pwseo_google_verification_filename' );
			delete_option( 'pwseo_google_verification_content' );
			\PressWOW\SEO\Services\Route_Manifest::sync();
		}
	}
}
