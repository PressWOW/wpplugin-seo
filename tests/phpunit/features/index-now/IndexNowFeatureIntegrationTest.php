<?php
/**
 * IndexNow feature and file-verification integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\IndexNow {
	if ( ! function_exists( __NAMESPACE__ . '\\header' ) ) {
		function header( string $header, bool $replace = true, int $response_code = 0 ): void {
			if ( isset( $GLOBALS['pwseo_test_indexnow_headers'] ) && is_array( $GLOBALS['pwseo_test_indexnow_headers'] ) ) {
				$GLOBALS['pwseo_test_indexnow_headers'][] = $header;
				return;
			}
			\header( $header, $replace, $response_code );
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\\nocache_headers' ) ) {
		function nocache_headers(): void {
			if ( ! empty( $GLOBALS['pwseo_test_indexnow_stop_on_nocache'] ) ) {
				throw new \RuntimeException( 'stop_before_exit' );
			}
			\nocache_headers();
		}
	}
}

namespace {

	use PressWOW\SEO\Features\IndexNow\Feature as Index_Now_Feature;
	use PressWOW\SEO\Features\IndexNow\File_Verification;
	use PressWOW\SEO\Features\IndexNow\IndexNow_Client;
	use PressWOW\SEO\Services\Route_Manifest;

	final class IndexNowFeatureIntegrationTest extends WP_UnitTestCase {

		private string $original_permalink_structure;

		private const API_KEY         = '1234567890abcdef1234567890abcdef';
		private const GOOGLE_FILENAME = 'google-integration.html';
		private const GOOGLE_CONTENT  = 'google-site-verification: google-integration.html';
		private const BING_CONTENT    = '<?xml version="1.0" encoding="UTF-8"?><users><user>BING_Integration-123</user></users>';

		private const OPTION_KEYS = array(
			'pwseo_indexnow_api_key',
			'pwseo_indexnow_enabled',
			'pwseo_ping_services_enabled',
			'pwseo_google_verification_filename',
			'pwseo_google_verification_content',
			'pwseo_bing_verification_content',
			'pwseo_flush_rewrite_rules',
		);

		private const LIFECYCLE_HOOKS = array(
			array( 'wp_trash_post', 'capture_before_trash', 2 ),
			array( 'pre_post_update', 'capture_before_update', 2 ),
			array( 'transition_post_status', 'handle_status_transition', 3 ),
			array( 'post_updated', 'handle_post_updated', 3 ),
			array( 'before_delete_post', 'handle_before_delete', 2 ),
		);

		public function set_up(): void {
			parent::set_up();

			$this->original_permalink_structure = (string) get_option( 'permalink_structure', '' );
			global $wp_rewrite;
			$wp_rewrite->set_permalink_structure( '/%postname%/' );

			$this->clear_options();
			update_option( 'pwseo_indexnow_api_key', self::API_KEY );
			update_option( 'pwseo_indexnow_enabled', false );
			update_option( 'pwseo_ping_services_enabled', true );
			$GLOBALS['wp_settings_errors']          = array();
			$GLOBALS['pwseo_test_indexnow_headers'] = null;

			unset(
				$wp_rewrite->extra_rules_top[ '^' . self::API_KEY . '\.txt$' ],
				$wp_rewrite->extra_rules_top[ '^' . self::GOOGLE_FILENAME . '$' ],
				$wp_rewrite->extra_rules_top['^BingSiteAuth\.xml$']
			);
			$wp_rewrite->rewritecode = array_values( array_diff( $wp_rewrite->rewritecode, array( '%pwseo_indexnow_key%', '%pwseo_verification_file%' ) ) );
		}

		public function tear_down(): void {
			global $wp_rewrite;
			$wp_rewrite->set_permalink_structure( $this->original_permalink_structure );

			$this->clear_options();
			set_query_var( 'pwseo_verification_file', '' );
			set_query_var( 'pwseo_indexnow_key', 0 );
			$GLOBALS['pwseo_test_indexnow_headers'] = null;
			$GLOBALS['wp_settings_errors']          = array();

			parent::tear_down();
		}

		private function clear_options(): void {
			foreach ( self::OPTION_KEYS as $key ) {
				delete_option( $key );
			}
		}

		private function make_feature(): Index_Now_Feature { return new Index_Now_Feature(); }
		private function make_client(): IndexNow_Client { return new IndexNow_Client(); }

		/** @return array<string, string> */
		private function valid_settings(): array {
			return array(
				'pwseo_indexnow_enabled'             => '1',
				'pwseo_ping_services_enabled'        => '1',
				'pwseo_google_verification_filename' => self::GOOGLE_FILENAME,
				'pwseo_google_verification_content'  => self::GOOGLE_CONTENT,
				'pwseo_bing_verification_content'    => self::BING_CONTENT,
			);
		}

		private function toggle_lifecycle_hooks( Index_Now_Feature $feature, bool $add ): void {
			foreach ( self::LIFECYCLE_HOOKS as list( $hook, $method, $args ) ) {
				if ( $add ) {
					add_action( $hook, array( $feature, $method ), 10, $args );
				} else {
					remove_action( $hook, array( $feature, $method ), 10 );
				}
			}
		}

		private function add_request_recorder( array &$requests ): Closure {
			$recorder = static function ( mixed $preempt, array $args, string $url ) use ( &$requests ): array {
				$requests[] = array( 'args' => $args, 'url' => $url );
				return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 202, 'message' => 'Accepted' ), 'cookies' => array(), 'filename' => null );
			};
			add_filter( 'pre_http_request', $recorder, 10, 3 );
			return $recorder;
		}

		/** @param callable(Index_Now_Feature, array<int, array<string, mixed>>&): void $callback */
		private function with_lifecycle_recorder( callable $callback ): void {
			$feature = $this->make_feature();
			$this->toggle_lifecycle_hooks( $feature, true );
			update_option( 'pwseo_indexnow_enabled', true );

			$requests = array();
			$recorder = $this->add_request_recorder( $requests );
			try {
				$callback( $feature, $requests );
			} finally {
				remove_filter( 'pre_http_request', $recorder, 10 );
				$this->toggle_lifecycle_hooks( $feature, false );
			}
		}

		/** @return array<int, string> */
		private function request_urls( array $request ): array {
			return json_decode( (string) $request['args']['body'], true, 512, JSON_THROW_ON_ERROR )['urlList'];
		}

		public function test_valid_verification_settings_save_and_explicit_clearing_deactivates_each_provider(): void {
			$feature = $this->make_feature();
			$feature->save_settings( $this->valid_settings() );

			$this->assertSame( self::GOOGLE_FILENAME, get_option( 'pwseo_google_verification_filename' ) );
			$this->assertSame( self::GOOGLE_CONTENT, get_option( 'pwseo_google_verification_content' ) );
			$this->assertSame( self::BING_CONTENT, get_option( 'pwseo_bing_verification_content' ) );

			$feature->save_settings( array( 'pwseo_google_verification_filename' => '', 'pwseo_google_verification_content' => '', 'pwseo_bing_verification_content' => self::BING_CONTENT ) );
			$this->assertFalse( get_option( 'pwseo_google_verification_filename', false ) );
			$this->assertFalse( get_option( 'pwseo_google_verification_content', false ) );
			$this->assertSame( self::BING_CONTENT, get_option( 'pwseo_bing_verification_content' ) );

			$feature->save_settings( array( 'pwseo_google_verification_filename' => '', 'pwseo_google_verification_content' => '', 'pwseo_bing_verification_content' => '' ) );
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

		public function test_invalid_or_partial_provider_values_preserve_last_valid_values(): void {
			$feature = $this->make_feature();
			$feature->save_settings( $this->valid_settings() );
			$GLOBALS['wp_settings_errors'] = array();

			$new_bing = '<users><user>BING_New-456</user></users>';
			$feature->save_settings( array( 'pwseo_google_verification_filename' => ' google-invalid.html ', 'pwseo_google_verification_content' => 'wrong', 'pwseo_bing_verification_content' => $new_bing ) );
			$this->assertSame( self::GOOGLE_FILENAME, get_option( 'pwseo_google_verification_filename' ) );
			$this->assertSame( self::GOOGLE_CONTENT, get_option( 'pwseo_google_verification_content' ) );
			$this->assertSame( $new_bing, get_option( 'pwseo_bing_verification_content' ) );
			$this->assertNotEmpty( get_settings_errors( 'pwseo_file_verification' ) );

			$GLOBALS['wp_settings_errors'] = array();
			$feature->save_settings( array( 'pwseo_google_verification_filename' => self::GOOGLE_FILENAME, 'pwseo_google_verification_content' => '', 'pwseo_bing_verification_content' => self::BING_CONTENT ) );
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

		public function test_verification_schedules_rewrite_flush_only_when_public_paths_change(): void {
			$feature = $this->make_feature();

			delete_option( 'pwseo_flush_rewrite_rules' );
			$feature->save_settings( $this->valid_settings() );
			$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );

			delete_option( 'pwseo_flush_rewrite_rules' );
			$same_paths = array_merge(
				$this->valid_settings(),
				array( 'pwseo_google_verification_content' => self::GOOGLE_CONTENT . "\n", 'pwseo_bing_verification_content' => '<users><user>BING_Changed-456</user></users>' )
			);
			$feature->save_settings( $same_paths );
			$this->assertFalse( get_option( 'pwseo_flush_rewrite_rules', false ) );

			$new_filename = 'google-renamed.html';
			$feature->save_settings( array_merge( $same_paths, array( 'pwseo_google_verification_filename' => $new_filename, 'pwseo_google_verification_content' => 'google-site-verification: ' . $new_filename ) ) );
			$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );

			delete_option( 'pwseo_flush_rewrite_rules' );
			$feature->save_settings( array( 'pwseo_google_verification_filename' => '', 'pwseo_google_verification_content' => '', 'pwseo_bing_verification_content' => self::BING_CONTENT ) );
			$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );
		}

		public function test_public_file_verification_and_indexnow_delivery_emit_security_headers_and_404(): void {
			$verification = new File_Verification();
			$feature      = $this->make_feature();
			$feature->save_settings( $this->valid_settings() );

			// Unmatched query vars return early without emitting headers.
			$GLOBALS['pwseo_test_indexnow_headers'] = array();
			set_query_var( 'pwseo_verification_file', '' );
			$verification->serve_file();
			set_query_var( 'pwseo_indexnow_key', 0 );
			$feature->serve_key_file();
			$this->assertSame( array(), $GLOBALS['pwseo_test_indexnow_headers'] );

			$captured_status = null;
			$capture_status  = static function ( string $header, int $code ) use ( &$captured_status ): string {
				$captured_status = $code;
				return $header;
			};
			$serve_verification = function ( string $provider ) use ( $verification, &$captured_status ): void {
				$captured_status                        = null;
				$GLOBALS['pwseo_test_indexnow_headers'] = array();
				set_query_var( 'pwseo_verification_file', $provider );
				try {
					$verification->serve_file();
					$this->fail( 'Expected nocache_headers sentinel.' );
				} catch ( RuntimeException $e ) {
					$this->assertSame( 'stop_before_exit', $e->getMessage() );
				}
			};

			add_filter( 'status_header', $capture_status, 10, 2 );
			$GLOBALS['pwseo_test_indexnow_stop_on_nocache'] = true;

			try {
				$serve_verification( 'google' );
				$this->assertSame( 200, $captured_status );
				$this->assertContains( 'Content-Type: text/html; charset=UTF-8', $GLOBALS['pwseo_test_indexnow_headers'] );
				$this->assertContains( 'X-Robots-Tag: noindex, nofollow', $GLOBALS['pwseo_test_indexnow_headers'] );
				$this->assertContains( 'X-Content-Type-Options: nosniff', $GLOBALS['pwseo_test_indexnow_headers'] );

				$serve_verification( 'bing' );
				$this->assertSame( 200, $captured_status );
				$this->assertContains( 'Content-Type: application/xml; charset=UTF-8', $GLOBALS['pwseo_test_indexnow_headers'] );
				$this->assertContains( 'X-Content-Type-Options: nosniff', $GLOBALS['pwseo_test_indexnow_headers'] );

				update_option( 'pwseo_google_verification_content', '<script>bad</script>' );
				$this->assertNull( $verification->build_response( 'google' ) );
				$this->assertNull( $verification->build_response( 'unknown' ) );
				$serve_verification( 'google' );
				$this->assertSame( 404, $captured_status );
				$this->assertSame( array(), $GLOBALS['pwseo_test_indexnow_headers'] );
			} finally {
				$GLOBALS['pwseo_test_indexnow_stop_on_nocache'] = false;
				remove_filter( 'status_header', $capture_status, 10 );
			}

			// Disabled IndexNow returns 404 without generating or persisting an API key.
			delete_option( 'pwseo_indexnow_enabled' );
			delete_option( 'pwseo_indexnow_api_key' );
			add_filter( 'status_header', $capture_status, 10, 2 );
			$GLOBALS['pwseo_test_indexnow_stop_on_nocache'] = true;
			try {
				$captured_status                        = null;
				$GLOBALS['pwseo_test_indexnow_headers'] = array();
				set_query_var( 'pwseo_indexnow_key', 1 );
				try {
					$feature->serve_key_file();
					$this->fail( 'Expected 404 nocache_headers sentinel when IndexNow is disabled.' );
				} catch ( RuntimeException $e ) {
					$this->assertSame( 'stop_before_exit', $e->getMessage() );
				}
				$this->assertSame( 404, $captured_status );
				$this->assertFalse( get_option( 'pwseo_indexnow_api_key', false ) );
			} finally {
				$GLOBALS['pwseo_test_indexnow_stop_on_nocache'] = false;
				remove_filter( 'status_header', $capture_status, 10 );
			}

			// Enabled IndexNow serves plain text + security headers and emits the stored API key.
			update_option( 'pwseo_indexnow_enabled', '1' );
			update_option( 'pwseo_indexnow_api_key', self::API_KEY );
			$captured_body = '';
			$stop_on_echo  = static function ( string $safe_text ) use ( &$captured_body ): string {
				$captured_body = $safe_text;
				throw new RuntimeException( 'stop_key_exit' );
			};
			add_filter( 'esc_html', $stop_on_echo );
			try {
				$GLOBALS['pwseo_test_indexnow_headers'] = array();
				set_query_var( 'pwseo_indexnow_key', 1 );
				try {
					$feature->serve_key_file();
					$this->fail( 'Expected esc_html sentinel.' );
				} catch ( RuntimeException $e ) {
					$this->assertSame( 'stop_key_exit', $e->getMessage() );
				}
				$this->assertContains( 'Content-Type: text/plain; charset=UTF-8', $GLOBALS['pwseo_test_indexnow_headers'] );
				$this->assertContains( 'X-Robots-Tag: noindex, nofollow', $GLOBALS['pwseo_test_indexnow_headers'] );
				$this->assertContains( 'X-Content-Type-Options: nosniff', $GLOBALS['pwseo_test_indexnow_headers'] );
				$this->assertSame( self::API_KEY, $captured_body );
			} finally {
				remove_filter( 'esc_html', $stop_on_echo );
			}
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

		public function test_indexnow_schedules_rewrite_flush_for_enabled_state_changes_and_first_key_generation(): void {
			$feature = $this->make_feature();

			delete_option( 'pwseo_indexnow_api_key' );
			delete_option( 'pwseo_flush_rewrite_rules' );
			$feature->save_settings( array( 'pwseo_indexnow_enabled' => '1' ) );
			$this->assertMatchesRegularExpression( '/\A[a-f0-9]{32}\z/', (string) get_option( 'pwseo_indexnow_api_key' ) );
			$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );

			delete_option( 'pwseo_flush_rewrite_rules' );
			$feature->save_settings( array( 'pwseo_indexnow_enabled' => '1' ) );
			$this->assertFalse( get_option( 'pwseo_flush_rewrite_rules', false ) );

			$feature->save_settings( array() );
			$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );
		}

		public function test_register_hooks_suppresses_wordpress_ping_services_when_disabled(): void {
			update_option( 'pwseo_ping_services_enabled', false );
			$feature = $this->make_feature();
			$feature->register_hooks();
			try {
				$this->assertSame( '', get_option( 'ping_sites' ) );
			} finally {
				$this->toggle_lifecycle_hooks( $feature, false );
				remove_filter( 'option_ping_sites', array( $feature, 'filter_ping_sites' ) );
			}
		}

		public function test_register_hooks_wires_lifecycle_and_skips_revisions_and_non_public_cpts(): void {
			$feature = $this->make_feature();
			update_option( 'pwseo_indexnow_enabled', true );
			register_post_type( 'pwseo_internal_cpt', array( 'public' => false ) );
			$requests = array();
			$recorder = $this->add_request_recorder( $requests );
			$feature->register_hooks();
			try {
				$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Wired Hook Post' ) );
				$this->assertCount( 1, $requests );
				$this->assertSame( array( get_permalink( $post_id ) ), $this->request_urls( $requests[0] ) );

				wp_save_post_revision( $post_id );
				self::factory()->post->create( array( 'post_type' => 'pwseo_internal_cpt', 'post_status' => 'publish' ) );
				$this->assertCount( 1, $requests, 'Revisions and non-public CPTs must not trigger IndexNow submissions.' );
			} finally {
				remove_filter( 'pre_http_request', $recorder, 10 );
				$this->toggle_lifecycle_hooks( $feature, false );
				remove_action( 'init', array( $feature, 'register_rewrite_rules' ) );
				remove_filter( 'pwmlang_excluded_paths', array( $feature, 'filter_multilanguage_excluded_paths' ) );
				remove_filter( 'option_ping_sites', array( $feature, 'filter_ping_sites' ) );
				unregister_post_type( 'pwseo_internal_cpt' );
			}
		}

		public function test_client_submits_a_normalized_deduplicated_json_batch_non_blocking(): void {
			$requests   = array();
			$recorder   = $this->add_request_recorder( $requests );
			$first_url  = home_url( '/index-now-first/' );
			$second_url = home_url( '/index-now-second/?source=integration' );

			$result = $this->make_client()->submit(
				array( $first_url, $first_url, '', '   ', 'https://example.invalid/not-on-this-site/', 'ftp://example.org/unsupported/', array( 'not-a-url' ), $second_url, $second_url ),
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

			$client              = $this->make_client();
			$invalid_key_result  = $client->submit( array( home_url( '/valid/' ) ), 'invalid_key' );
			$invalid_urls_result = $client->submit( array( '', 'mailto:person@example.org', 'https://example.invalid/not-on-this-site/', array( 'not-a-url' ) ), self::API_KEY );
			$over_limit_result   = $client->submit( array_map( static fn ( int $n ): string => home_url( '/index-now-limit-' . $n . '/' ), range( 1, 10001 ) ), self::API_KEY );
			remove_filter( 'pre_http_request', $recorder );

			$this->assertInstanceOf( WP_Error::class, $invalid_key_result );
			$this->assertInstanceOf( WP_Error::class, $invalid_urls_result );
			$this->assertInstanceOf( WP_Error::class, $over_limit_result );
			$this->assertSame( 0, $requests );
		}

		public function test_client_propagates_transport_and_http_errors(): void {
			$transport_error = new WP_Error( 'indexnow_transport_failure', 'IndexNow is unavailable.' );
			$recorder        = static fn (): WP_Error => $transport_error;
			add_filter( 'pre_http_request', $recorder );
			$result = $this->make_client()->submit( array( home_url( '/transport-error/' ) ), self::API_KEY );
			remove_filter( 'pre_http_request', $recorder );
			$this->assertSame( $transport_error, $result );

			foreach ( array( 400, 500 ) as $status_code ) {
				$http_error = static fn (): array => array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => $status_code, 'message' => 'Failure' ), 'cookies' => array(), 'filename' => null );
				add_filter( 'pre_http_request', $http_error );
				$failed = $this->make_client()->submit( array( home_url( '/http-error-' . $status_code . '/' ) ), self::API_KEY );
				remove_filter( 'pre_http_request', $http_error );

				$this->assertInstanceOf( WP_Error::class, $failed );
				$this->assertStringContainsString( (string) $status_code, $failed->get_error_message() );
			}
		}

		public function test_real_publish_and_update_hooks_use_event_aware_cooldowns(): void {
			$post_id = self::factory()->post->create( array( 'post_status' => 'draft', 'post_title' => 'IndexNow lifecycle' ) );

			$this->with_lifecycle_recorder(
				function ( Index_Now_Feature $feature, array &$requests ) use ( $post_id ): void {
					wp_update_post( array( 'ID' => $post_id, 'post_status' => 'publish' ) );
					$current_url = get_permalink( $post_id );

					$this->assertCount( 1, $requests );
					$this->assertSame( array( $current_url ), $this->request_urls( $requests[0] ) );
					$this->assertNotSame( '', get_post_meta( $post_id, '_pwseo_indexnow_last_ping', true ) );
					$this->assertCount( 1, get_post_meta( $post_id, '_pwseo_indexnow_recent_submissions', true ) );

					wp_update_post( array( 'ID' => $post_id, 'post_content' => 'First update.' ) );
					$this->assertCount( 2, $requests, 'A distinct updated event must not be hidden by the publication cooldown.' );
					$this->assertSame( array( $current_url ), $this->request_urls( $requests[1] ) );

					wp_update_post( array( 'ID' => $post_id, 'post_content' => 'Second update.' ) );
					$this->assertCount( 2, $requests, 'The identical updated event and URL should be cooled down.' );
				}
			);
		}

		public function test_real_slug_change_submits_old_and_new_urls_then_allows_removal(): void {
			$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Moved URL', 'post_name' => 'indexnow-before' ) );
			$old_url = get_permalink( $post_id );

			$this->with_lifecycle_recorder(
				function ( Index_Now_Feature $feature, array &$requests ) use ( $post_id, $old_url ): void {
					wp_update_post( array( 'ID' => $post_id, 'post_name' => 'indexnow-after' ) );
					$new_url = get_permalink( $post_id );

					$this->assertNotSame( $old_url, $new_url );
					$this->assertCount( 1, $requests );
					$this->assertSame( array( $old_url, $new_url ), $this->request_urls( $requests[0] ) );

					wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
					$this->assertCount( 2, $requests, 'Removal must not be hidden by the new-permalink cooldown.' );
					$this->assertSame( array( $new_url ), $this->request_urls( $requests[1] ) );
				}
			);
		}

		public function test_real_hierarchical_parent_change_submits_both_urls(): void {
			$first_parent_id  = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'first-parent' ) );
			$second_parent_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'second-parent' ) );
			$child_id         = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'child', 'post_parent' => $first_parent_id ) );
			$old_url          = get_permalink( $child_id );

			$this->with_lifecycle_recorder(
				function ( Index_Now_Feature $feature, array &$requests ) use ( $child_id, $second_parent_id, $old_url ): void {
					wp_update_post( array( 'ID' => $child_id, 'post_parent' => $second_parent_id ) );
					$this->assertCount( 1, $requests );
					$this->assertSame( array( $old_url, get_permalink( $child_id ) ), $this->request_urls( $requests[0] ) );
				}
			);
		}

		public function test_real_trash_and_direct_delete_hooks_submit_removed_urls_once(): void {
			$trash_id   = self::factory()->post->create( array( 'post_status' => 'publish', 'post_name' => 'trash-me' ) );
			$delete_id  = self::factory()->post->create( array( 'post_status' => 'publish', 'post_name' => 'delete-me' ) );
			$trash_url  = get_permalink( $trash_id );
			$delete_url = get_permalink( $delete_id );

			$this->with_lifecycle_recorder(
				function ( Index_Now_Feature $feature, array &$requests ) use ( $trash_id, $delete_id, $trash_url, $delete_url ): void {
					wp_trash_post( $trash_id );
					wp_delete_post( $trash_id, true );
					wp_delete_post( $delete_id, true );

					$this->assertCount( 2, $requests );
					$this->assertSame( array( $trash_url ), $this->request_urls( $requests[0] ) );
					$this->assertSame( array( $delete_url ), $this->request_urls( $requests[1] ) );
				}
			);
		}

		public function test_failed_dispatch_does_not_create_cooldown_state(): void {
			$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
			$feature = $this->make_feature();
			$this->toggle_lifecycle_hooks( $feature, true );
			update_option( 'pwseo_indexnow_enabled', true );

			$failure = static fn (): WP_Error => new WP_Error( 'transport_failed', 'Unavailable' );
			add_filter( 'pre_http_request', $failure );
			wp_update_post( array( 'ID' => $post_id, 'post_status' => 'publish' ) );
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
			$this->toggle_lifecycle_hooks( $feature, false );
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

			$this->clear_options();
			$manifest = Route_Manifest::sync();
			$this->assertSame( '', $manifest['google_filename'] );
			$this->assertFalse( $manifest['bing_active'] );
			$this->assertFalse( $manifest['indexnow_enabled'] );
			$this->assertSame( '', $manifest['indexnow_key'] );
			$this->assertFalse( get_option( 'pwseo_indexnow_api_key', false ) );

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

		public function test_route_manifest_updates_when_verification_options_change(): void {
			try {
				update_option( 'pwseo_google_verification_filename', self::GOOGLE_FILENAME );
				update_option( 'pwseo_google_verification_content', self::GOOGLE_CONTENT );
				$this->assertSame( self::GOOGLE_FILENAME, Route_Manifest::get()['google_filename'] );

				delete_option( 'pwseo_google_verification_filename' );
				delete_option( 'pwseo_google_verification_content' );
				$this->assertSame( '', Route_Manifest::get()['google_filename'] );

				$rotated_key = strrev( self::API_KEY );
				update_option( 'pwseo_indexnow_enabled', '1' );
				$this->assertTrue( Route_Manifest::get()['indexnow_enabled'] );
				$this->assertSame( self::API_KEY, Route_Manifest::get()['indexnow_key'] );

				update_option( 'pwseo_indexnow_api_key', $rotated_key );
				$this->assertSame( $rotated_key, Route_Manifest::get()['indexnow_key'] );

				update_option( 'pwseo_indexnow_enabled', '0' );
				$this->assertFalse( Route_Manifest::get()['indexnow_enabled'] );
				$this->assertSame( '', Route_Manifest::get()['indexnow_key'] );
			} finally {
				delete_option( 'pwseo_google_verification_filename' );
				delete_option( 'pwseo_google_verification_content' );
				delete_option( 'pwseo_indexnow_enabled' );
				delete_option( 'pwseo_indexnow_api_key' );
				Route_Manifest::sync();
			}
		}
	}
}
