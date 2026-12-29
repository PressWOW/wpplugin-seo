<?php
/**
 * Feed Audit AJAX runner integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Feed_Audit\Feed_Audit_Page;
use PressWOW\SEO\Feed_Audit\Feed_Audit_Runner;

final class PWSEO_Feed_Audit_Fake_Fetcher extends Url_Fetcher {

	/**
	 * @param array<string, array{body?: string, status_code?: int, headers?: array<string, string>}> $responses Responses keyed by URL.
	 */
	public function __construct(
		private array $responses,
		private string $default_body,
	) {}

	public function reset(): void {}

	public function fetch( string $url ): array|\WP_Error {
		$response = $this->responses[ $url ] ?? array();

		return array(
			'body'        => (string) ( $response['body'] ?? $this->default_body ),
			'status_code' => (int) ( $response['status_code'] ?? 200 ),
			'headers'     => (array) ( $response['headers'] ?? array( 'content-type' => 'application/rss+xml; charset=UTF-8' ) ),
		);
	}

	public function get_body( string $url ): string {
		return $this->fetch( $url )['body'];
	}

	public function get_status_code( string $url ): int {
		return $this->fetch( $url )['status_code'];
	}

	public function get_headers( string $url ): array {
		return $this->fetch( $url )['headers'];
	}

	public function get_redirect_chain( string $url ): array {
		return array();
	}
}

final class FeedAuditRunnerIntegrationTest extends WP_Ajax_UnitTestCase {

	private const FEED_URL = 'https://example.org/feed.xml';

	private const GOOD_RSS = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:media="http://search.yahoo.com/mrss/"><channel><title>Example Feed</title><link>https://example.org/</link><description>Latest posts</description><language>en-US</language><atom:link rel="self" href="https://example.org/feed.xml" /><item><title>First Article</title><link>https://example.org/first</link><guid>first</guid><pubDate>Mon, 25 May 2026 09:00:00 +0000</pubDate><dc:creator>Jane Editor</dc:creator><category>News</category><description><![CDATA[<p>Summary</p><img src="https://example.org/first.jpg" alt="First">]]></description><media:content url="https://example.org/media.jpg" type="image/jpeg" /></item></channel></rss>';

	public function set_up(): void {
		parent::set_up();

		$this->_setRole( 'editor' );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
	}

	public function tear_down(): void {
		wp_dequeue_style( 'pwseo-audit-page' );
		wp_deregister_style( 'pwseo-audit-page' );
		wp_dequeue_script( 'pwseo-audit-page' );
		wp_deregister_script( 'pwseo-audit-page' );
		wp_dequeue_script( 'pwseo-feed-audit-page' );
		wp_deregister_script( 'pwseo-feed-audit-page' );
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	private function runner( ?Url_Fetcher $fetcher = null ): Feed_Audit_Runner {
		return new Feed_Audit_Runner( $fetcher );
	}

	private function set_ajax_post( array $post ): void {
		$_POST    = array_merge(
			array( '_nonce' => wp_create_nonce( 'pwseo_feed_audit' ) ),
			$post
		);
		$_REQUEST = $_POST;
	}

	/**
	 * @param callable(): void $callback AJAX callback.
	 * @return array<string, mixed>
	 */
	private function capture_ajax_response( callable $callback ): array {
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

	private function scoped_transient_key( int $user_id, string $session_id, string $url ): string {
		return 'pwseo_feed_audit_' . hash( 'sha256', $user_id . '|' . $session_id . '|' . hash( 'sha256', $url ) );
	}

	public function test_feed_audit_ajax_rejects_invalid_nonce_and_unauthorized_subscriber(): void {
		$runner = new Feed_Audit_Runner();

		foreach ( array( 'handle_audit_init', 'handle_audit_run' ) as $handler ) {
			$_POST    = array(
				'_nonce'     => 'invalid-nonce',
				'url'        => self::FEED_URL,
				'check_id'   => 'feed-http-status',
				'session_id' => wp_generate_uuid4(),
			);
			$_REQUEST = $_POST;
			$level    = ob_get_level();
			ob_start();
			try {
				$runner->$handler();
				$this->fail( 'Expected invalid nonce to terminate ' . $handler );
			} catch ( WPAjaxDieStopException $e ) {
				$this->assertSame( '-1', $e->getMessage() );
			} finally {
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
			}
		}

		$this->_setRole( 'subscriber' );
		$this->set_ajax_post( array( 'url' => self::FEED_URL ) );
		$this->assertFalse( $this->capture_ajax_response( array( $runner, 'handle_audit_init' ) )['success'] );

		$this->set_ajax_post(
			array(
				'check_id'   => 'feed-http-status',
				'session_id' => wp_generate_uuid4(),
				'url'        => self::FEED_URL,
			)
		);
		$this->assertFalse( $this->capture_ajax_response( array( $runner, 'handle_audit_run' ) )['success'] );
	}

	public function test_audit_init_returns_static_and_dynamic_checks(): void {
		$runner = $this->runner(
			new PWSEO_Feed_Audit_Fake_Fetcher(
				array(
					self::FEED_URL => array(
						'body'        => self::GOOD_RSS,
						'status_code' => 200,
					),
				),
				self::GOOD_RSS
			)
		);

		$this->set_ajax_post( array( 'url' => self::FEED_URL ) );
		$response = $this->capture_ajax_response( array( $runner, 'handle_audit_init' ) );

		$this->assertTrue( $response['success'] );
		$this->assertSame( 200, $response['data']['status_code'] );
		$this->assertNotEmpty( $response['data']['session_id'] );

		$check_ids = wp_list_pluck( $response['data']['checks'], 'id' );
		$this->assertContains( 'feed-http-status', $check_ids );
		$this->assertContains( 'feed-item-1', $check_ids );
	}

	public function test_audit_run_executes_static_and_per_item_checks_and_validates_inputs(): void {
		$session_id = wp_generate_uuid4();
		$user_id    = get_current_user_id();
		set_transient(
			$this->scoped_transient_key( $user_id, $session_id, self::FEED_URL ),
			array(
				'version'    => 1,
				'user_id'    => $user_id,
				'session_id' => $session_id,
				'url_hash'   => hash( 'sha256', self::FEED_URL ),
				'fetcher'    => array(
					'cache'               => array(
						self::FEED_URL => array(
							'body'        => self::GOOD_RSS,
							'status_code' => 200,
							'headers'     => array( 'content-type' => 'application/rss+xml; charset=UTF-8' ),
						),
					),
					'redirect_chains'     => array(),
					'head_cache'          => array(),
					'head_response_cache' => array(),
				),
			),
			HOUR_IN_SECONDS
		);

		$runner = $this->runner();

		$this->set_ajax_post(
			array(
				'check_id'   => 'feed-http-status',
				'session_id' => $session_id,
				'url'        => self::FEED_URL,
			)
		);
		$static_response = $this->capture_ajax_response( array( $runner, 'handle_audit_run' ) );
		$this->assertTrue( $static_response['success'] );
		$this->assertSame( 'feed-http-status', $static_response['data']['check_id'] );
		$this->assertSame( Audit_Result::STATUS_GREEN, $static_response['data']['result']['status'] );

		$this->set_ajax_post(
			array(
				'check_id'   => 'feed-item-1',
				'session_id' => $session_id,
				'url'        => self::FEED_URL,
			)
		);
		$item_response = $this->capture_ajax_response( array( $runner, 'handle_audit_run' ) );
		$this->assertTrue( $item_response['success'] );
		$this->assertSame( 'linked-articles', $item_response['data']['category'] );
		$this->assertSame( Audit_Result::STATUS_GREEN, $item_response['data']['result']['status'] );
		$this->assertStringContainsString( 'page=pwseo-audit', $item_response['data']['result']['html'] );

		$invalid_cases = array(
			array( 'check_id' => '', 'session_id' => '', 'url' => self::FEED_URL ),
			array( 'check_id' => 'nope', 'session_id' => $session_id, 'url' => self::FEED_URL ),
			array( 'check_id' => 'feed-http-status', 'session_id' => 'bad-uuid', 'url' => self::FEED_URL ),
			array( 'check_id' => 'feed-http-status', 'session_id' => $session_id, 'url' => 'not-a-url' ),
		);
		foreach ( $invalid_cases as $payload ) {
			$this->set_ajax_post( $payload );
			$this->assertFalse( $this->capture_ajax_response( array( $runner, 'handle_audit_run' ) )['success'] );
		}
	}

	public function test_page_enqueues_shared_vanilla_audit_script_only_for_feed_audit_screen(): void {
		$page = new Feed_Audit_Page();

		$page->enqueue_assets( 'tools_page_other' );
		$this->assertFalse( wp_script_is( 'pwseo-audit-page', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'pwseo-feed-audit-page', 'enqueued' ) );

		$_GET['url'] = self::FEED_URL;
		$page->enqueue_assets( 'tools_page_pwseo-feed-audit' );

		$this->assertTrue( wp_style_is( 'pwseo-audit-page', 'enqueued' ) );

		$handle = wp_script_is( 'pwseo-audit-page', 'enqueued' ) ? 'pwseo-audit-page' : 'pwseo-feed-audit-page';
		$this->assertTrue( wp_script_is( $handle, 'enqueued' ) );

		$script = wp_scripts()->registered[ $handle ] ?? null;
		$this->assertInstanceOf( _WP_Dependency::class, $script );
		$this->assertStringEndsWith( 'assets/js/audit-page.js', (string) $script->src );
		$this->assertNotContains( 'jquery', $script->deps );

		$localized_data = wp_scripts()->get_data( $handle, 'data' );
		$this->assertIsString( $localized_data );
		$this->assertStringContainsString( self::FEED_URL, $localized_data );
		$this->assertStringContainsString( 'pwseoFeedAudit', $localized_data );
	}

	public function test_session_stores_plain_array_enforces_user_isolation_and_ignores_corrupted_transient(): void {
		$fresh_runner = new Feed_Audit_Runner();
		$http_status  = 200;
		$http_mock    = static function () use ( &$http_status ): array {
			return array(
				'response' => array(
					'code'    => $http_status,
					'message' => 200 === $http_status ? 'OK' : 'Error',
				),
				'headers'  => array( 'content-type' => 'application/rss+xml; charset=UTF-8' ),
				'body'     => 200 === $http_status ? self::GOOD_RSS : '',
			);
		};
		add_filter( 'pre_http_request', $http_mock );

		try {
			$this->set_ajax_post( array( 'url' => self::FEED_URL ) );
			$init = $this->capture_ajax_response( array( $fresh_runner, 'handle_audit_init' ) );
			$this->assertTrue( $init['success'] );
			$session_id = (string) $init['data']['session_id'];
			$this->assertTrue( wp_is_uuid( $session_id, 4 ) );

			$owner_id  = get_current_user_id();
			$transient = get_transient( $this->scoped_transient_key( $owner_id, $session_id, self::FEED_URL ) );
			$this->assertIsArray( $transient );
			$this->assertSame( 1, $transient['version'] );
			$this->assertSame( $owner_id, $transient['user_id'] );
			$this->assertStringNotContainsString( 'O:', serialize( $transient ) );

			// Another editor cannot read the first user's cached 200 session transient.
			$other_editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
			wp_set_current_user( $other_editor_id );
			$http_status = 500;
			$this->set_ajax_post(
				array(
					'check_id'   => 'feed-http-status',
					'session_id' => $session_id,
					'url'        => self::FEED_URL,
				)
			);
			$other_response = $this->capture_ajax_response( array( $fresh_runner, 'handle_audit_run' ) );
			$this->assertTrue( $other_response['success'] );
			$this->assertSame( Audit_Result::STATUS_RED, $other_response['data']['result']['status'] );

			// Corrupted object transient for owner falls back safely without TypeError.
			wp_set_current_user( $owner_id );
			set_transient( $this->scoped_transient_key( $owner_id, $session_id, self::FEED_URL ), new stdClass(), HOUR_IN_SECONDS );
			$this->set_ajax_post(
				array(
					'check_id'   => 'feed-http-status',
					'session_id' => $session_id,
					'url'        => self::FEED_URL,
				)
			);
			$corrupted_response = $this->capture_ajax_response( array( $fresh_runner, 'handle_audit_run' ) );
			$this->assertTrue( $corrupted_response['success'] );
			$this->assertSame( Audit_Result::STATUS_RED, $corrupted_response['data']['result']['status'] );
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}
	}
}
