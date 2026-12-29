<?php
/**
 * LLMs.txt feature integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\LlmsTxt {
	if ( ! function_exists( __NAMESPACE__ . '\\header' ) ) {
		/**
		 * Intercept raw header() calls only while a delivery test explicitly records them.
		 */
		function header( string $header, bool $replace = true, int $response_code = 0 ): void {
			if ( isset( $GLOBALS['pwseo_test_llms_headers'] ) && is_array( $GLOBALS['pwseo_test_llms_headers'] ) ) {
				$GLOBALS['pwseo_test_llms_headers'][] = $header;
				return;
			}

			\header( $header, $replace, $response_code );
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\\nocache_headers' ) ) {
		function nocache_headers(): void {
			if ( ! empty( $GLOBALS['pwseo_test_llms_stop_on_nocache'] ) ) {
				throw new \RuntimeException( 'stop_llms_exit' );
			}

			\nocache_headers();
		}
	}
}

namespace {

	use PressWOW\SEO\Features\LlmsTxt\Feature as Llms_Txt_Feature;
	use PressWOW\SEO\Language\Null_Provider;

	final class LlmsTxtFeatureIntegrationTest extends WP_Ajax_UnitTestCase {

		public function set_up(): void {
			parent::set_up();

			$this->_setRole( 'administrator' );
			delete_option( 'pwseo_llms_txt_enabled' );
			delete_option( 'pwseo_llms_txt_content' );
			delete_option( 'pwseo_flush_rewrite_rules' );
			$GLOBALS['pwseo_test_llms_headers'] = null;
			$_POST                              = array();
			$_REQUEST                           = array();
		}

		public function tear_down(): void {
			delete_option( 'pwseo_llms_txt_enabled' );
			delete_option( 'pwseo_llms_txt_content' );
			delete_option( 'pwseo_flush_rewrite_rules' );
			set_query_var( 'pwseo_llms_txt', 0 );
			$GLOBALS['pwseo_test_llms_headers'] = null;
			$_POST                              = array();
			$_REQUEST                           = array();

			parent::tear_down();
		}

		private function register_cornerstone_taxonomy(): void {
			if ( taxonomy_exists( 'pwseo_cornerstone' ) ) {
				return;
			}

			register_taxonomy(
				'pwseo_cornerstone',
				array( 'post', 'page' ),
				array(
					'public'       => true,
					'hierarchical' => true,
				)
			);
		}

		/**
		 * @param callable(): void $callback AJAX callback.
		 * @return array<string, mixed>
		 */
		private function capture_ajax_json( callable $callback ): array {
			$this->_last_response = '';
			$buffer_level         = ob_get_level();
			ob_start();

			try {
				$callback();
			} catch ( WPAjaxDieContinueException ) {
				// Expected for wp_send_json_* responses.
			} finally {
				if ( ob_get_level() > $buffer_level ) {
					$buffer = (string) ob_get_clean();
					if ( '' !== $buffer ) {
						$this->_last_response .= $buffer;
					}
				}
			}

			$decoded = json_decode( $this->_last_response, true );
			$this->assertIsArray( $decoded, $this->_last_response );

			return $decoded;
		}

		public function test_llms_txt_registers_rewrite_and_advertises_in_robots_txt(): void {
			global $wp_rewrite;

			update_option( 'pwseo_llms_txt_enabled', '1' );
			update_option( 'pwseo_llms_txt_content', "# Test Site\n\n> Useful public summary." );

			$feature = new Llms_Txt_Feature( new Null_Provider() );
			$feature->register_rewrite_rules();

			$this->assertContains( '%pwseo_llms_txt%', $wp_rewrite->rewritecode );
			$this->assertStringContainsString( 'Llms-txt: ' . home_url( '/llms.txt' ), $feature->add_to_robots_txt( 'User-agent: *', true ) );
			$this->assertSame( 'User-agent: *', $feature->add_to_robots_txt( 'User-agent: *', false ) );
		}

		public function test_llms_txt_builds_unescaped_markdown_with_cornerstone_sections_and_delivery_headers(): void {
			$this->register_cornerstone_taxonomy();

			update_option( 'pwseo_llms_txt_enabled', '1' );
			update_option( 'pwseo_llms_txt_content', "# Test Site\n\n> Editorial summary." );

			$term = self::factory()->term->create_and_get(
				array(
					'taxonomy' => 'pwseo_cornerstone',
					'name'     => 'Strategic Guides',
				)
			);
			$this->assertInstanceOf( WP_Term::class, $term );

			$alpha = self::factory()->post->create(
				array(
					'post_status' => 'publish',
					'post_title'  => 'Alpha Guide',
				)
			);
			$beta  = self::factory()->post->create(
				array(
					'post_status' => 'publish',
					'post_title'  => 'Beta Guide',
				)
			);

			wp_set_object_terms( $alpha, array( $term->term_id ), 'pwseo_cornerstone' );
			wp_set_object_terms( $beta, array( $term->term_id ), 'pwseo_cornerstone' );
			clean_term_cache( array( $term->term_id ), 'pwseo_cornerstone' );

			$feature = new Llms_Txt_Feature( new Null_Provider() );
			$output  = $feature->build_output();

			$this->assertStringContainsString( '# Test Site', $output );
			$this->assertStringContainsString( '## Strategic Guides', $output );
			$this->assertStringContainsString( '- [Alpha Guide](', $output );
			$this->assertStringContainsString( '- [Beta Guide](', $output );
			$this->assertStringContainsString( get_permalink( $alpha ), $output );

			// Regression: served as text/plain, so Markdown ">" must survive verbatim.
			$this->assertStringContainsString( '> Editorial summary.', $output );
			$this->assertStringNotContainsString( '&gt;', $output );
			$this->assertStringNotContainsString( '&amp;', $output );

			// Verify real render() delivery headers and exact Content-Length.
			$GLOBALS['pwseo_test_llms_stop_on_nocache'] = true;
			try {
				$GLOBALS['pwseo_test_llms_headers'] = array();
				set_query_var( 'pwseo_llms_txt', 1 );
				try {
					$feature->render();
					$this->fail( 'Expected nocache_headers sentinel.' );
				} catch ( RuntimeException $e ) {
					$this->assertSame( 'stop_llms_exit', $e->getMessage() );
				}
				$this->assertContains( 'Content-Type: text/plain; charset=UTF-8', $GLOBALS['pwseo_test_llms_headers'] );
				$this->assertContains( 'X-Robots-Tag: noindex', $GLOBALS['pwseo_test_llms_headers'] );
				$this->assertContains( 'Content-Length: ' . strlen( $output ), $GLOBALS['pwseo_test_llms_headers'] );
			} finally {
				$GLOBALS['pwseo_test_llms_stop_on_nocache'] = false;
			}

			// Cornerstone-only content still advertises in robots.txt when static textarea is empty.
			update_option( 'pwseo_llms_txt_content', '' );
			$this->assertStringContainsString( 'Llms-txt: ' . home_url( '/llms.txt' ), $feature->add_to_robots_txt( 'User-agent: *', true ) );
		}

		public function test_llms_txt_schedules_rewrite_flush_only_when_enabled_state_changes(): void {
			$feature = new Llms_Txt_Feature( new Null_Provider() );

			delete_option( 'pwseo_flush_rewrite_rules' );
			$feature->save_settings(
				array(
					'pwseo_llms_txt_enabled' => '1',
					'pwseo_llms_txt_content' => 'First body',
				)
			);
			$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );

			delete_option( 'pwseo_flush_rewrite_rules' );
			$feature->save_settings(
				array(
					'pwseo_llms_txt_enabled' => '1',
					'pwseo_llms_txt_content' => 'Changed body',
				)
			);
			$this->assertFalse( get_option( 'pwseo_flush_rewrite_rules', false ) );

			$feature->save_settings( array( 'pwseo_llms_txt_content' => 'Disabled body' ) );
			$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );
		}

		public function test_ajax_generate_enforces_nonce_capability_and_reports_unavailable_ai(): void {
			$feature = new Llms_Txt_Feature( new Null_Provider() );

			// Invalid nonce is rejected immediately.
			$_POST    = array( 'nonce' => 'invalid-nonce' );
			$_REQUEST = $_POST;
			$level    = ob_get_level();
			ob_start();
			try {
				$feature->ajax_generate();
				$this->fail( 'Expected invalid nonce to terminate ajax_generate.' );
			} catch ( WPAjaxDieStopException $e ) {
				$this->assertSame( '-1', $e->getMessage() );
			} finally {
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
			}

			// Subscriber lacking manage_options is denied.
			$this->_setRole( 'subscriber' );
			$_POST    = array( 'nonce' => wp_create_nonce( 'pwseo_generate_llms_txt' ) );
			$_REQUEST = $_POST;
			$denied   = $this->capture_ajax_json( array( $feature, 'ajax_generate' ) );
			$this->assertFalse( $denied['success'] );

			// Administrator without PressWOW AI active receives a structured JSON error.
			$this->_setRole( 'administrator' );
			$_POST       = array( 'nonce' => wp_create_nonce( 'pwseo_generate_llms_txt' ) );
			$_REQUEST    = $_POST;
			$unavailable = $this->capture_ajax_json( array( $feature, 'ajax_generate' ) );
			$this->assertFalse( $unavailable['success'] );
		}
	}
}
