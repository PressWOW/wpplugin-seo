<?php
/**
 * SEO Audit AJAX runner integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Audit_Runner;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

final class PWSEO_Audit_Runner_Fake_Fetcher extends Url_Fetcher {

	public int $reset_count = 0;

	/**
	 * @param array<string, array{body?: string, status_code?: int, headers?: array<string, string>, error?: string}> $responses Responses keyed by URL.
	 */
	public function __construct(
		private array $responses,
		private string $default_body = '<html><head><title>Audit page</title></head><body><h1>Audit page</h1></body></html>',
	) {}

	public function reset(): void {
		++$this->reset_count;
	}

	public function fetch( string $url ): array|\WP_Error {
		$response = $this->responses[ $url ] ?? array();

		if ( isset( $response['error'] ) ) {
			return new WP_Error( 'fetch_failed', (string) $response['error'] );
		}

		return array(
			'body'        => (string) ( $response['body'] ?? $this->default_body ),
			'status_code' => (int) ( $response['status_code'] ?? 200 ),
			'headers'     => (array) ( $response['headers'] ?? array( 'content-type' => 'text/html; charset=UTF-8' ) ),
		);
	}

	public function get_body( string $url ): string {
		$result = $this->fetch( $url );

		return is_wp_error( $result ) ? '' : $result['body'];
	}

	public function get_status_code( string $url ): int {
		$result = $this->fetch( $url );

		return is_wp_error( $result ) ? 0 : $result['status_code'];
	}

	public function get_headers( string $url ): array {
		$result = $this->fetch( $url );

		return is_wp_error( $result ) ? array() : $result['headers'];
	}
}

final class PWSEO_Audit_Runner_Fake_Check implements Audit_Check_Interface {

	public function get_id(): string {
		return 'fake-check';
	}

	public function get_category(): string {
		return 'fake-category';
	}

	public function get_name(): string {
		return 'Fake Check';
	}

	public function get_description(): string {
		return 'Synthetic check for runner integration tests.';
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		return new Audit_Result(
			200 === $fetcher->get_status_code( $url ) ? Audit_Result::STATUS_GREEN : Audit_Result::STATUS_RED,
			'<p>Fake check ran for ' . esc_html( $url ) . '</p>'
		);
	}
}

final class AuditRunnerIntegrationTest extends WP_Ajax_UnitTestCase {

	private const URL = 'https://example.org/audit-page/';

	public function set_up(): void {
		parent::set_up();

		$this->_setRole( 'editor' );
		$_POST    = array();
		$_REQUEST = array();
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	/**
	 * @param array<string, Audit_Check_Interface>|null $checks Checks keyed by ID.
	 */
	private function runner( ?Url_Fetcher $fetcher = null, ?array $checks = null ): Audit_Runner {
		return new Audit_Runner( null, $fetcher, $checks );
	}

	private function set_ajax_post( array $post ): void {
		$_POST    = array_merge(
			array( '_nonce' => wp_create_nonce( 'pwseo_audit' ) ),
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
		return 'pwseo_audit_' . hash( 'sha256', $user_id . '|' . $session_id . '|' . hash( 'sha256', $url ) );
	}

	public function test_audit_ajax_endpoints_reject_invalid_nonce_and_unauthorized_subscriber(): void {
		$runner = new Audit_Runner();

		// Invalid nonce is blocked on both init and run.
		foreach ( array( 'handle_audit_init', 'handle_audit_run' ) as $handler ) {
			$_POST    = array(
				'_nonce'     => 'invalid-nonce',
				'url'        => self::URL,
				'check_id'   => 'meta-tags',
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

		// Subscriber lacking edit_posts is denied on both init and run.
		$this->_setRole( 'subscriber' );
		$this->set_ajax_post( array( 'url' => self::URL ) );
		$init_denied = $this->capture_ajax_response( array( $runner, 'handle_audit_init' ) );
		$this->assertFalse( $init_denied['success'] );

		$this->set_ajax_post(
			array(
				'check_id'   => 'meta-tags',
				'session_id' => wp_generate_uuid4(),
				'url'        => self::URL,
			)
		);
		$run_denied = $this->capture_ajax_response( array( $runner, 'handle_audit_run' ) );
		$this->assertFalse( $run_denied['success'] );
	}

	public function test_audit_init_returns_check_metadata_session_and_local_edit_url(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_name'   => 'audit-page',
				'post_status' => 'publish',
			)
		);
		$url     = get_permalink( $post_id );
		$check   = new PWSEO_Audit_Runner_Fake_Check();
		$fetcher = new PWSEO_Audit_Runner_Fake_Fetcher( array( $url => array( 'status_code' => 200 ) ) );
		$runner  = $this->runner( $fetcher, array( $check->get_id() => $check ) );

		$this->set_ajax_post( array( 'url' => $url ) );
		$response = $this->capture_ajax_response( array( $runner, 'handle_audit_init' ) );

		$this->assertTrue( $response['success'] );
		$this->assertSame( 200, $response['data']['status_code'] );
		$this->assertTrue( $response['data']['is_local'] );
		$this->assertStringContainsString( 'post.php?post=' . (string) $post_id, $response['data']['edit_url'] );
		$this->assertNotEmpty( $response['data']['session_id'] );
		$this->assertSame( 1, $fetcher->reset_count );
		$this->assertSame( 'fake-check', $response['data']['checks'][0]['id'] );
		$this->assertSame( 'fake-category', $response['data']['checks'][0]['category'] );
	}

	public function test_audit_init_rejects_invalid_url_and_fetch_errors(): void {
		$check  = new PWSEO_Audit_Runner_Fake_Check();
		$runner = $this->runner( null, array( $check->get_id() => $check ) );

		$this->set_ajax_post( array( 'url' => 'not-a-url' ) );
		$invalid = $this->capture_ajax_response( array( $runner, 'handle_audit_init' ) );
		$this->assertFalse( $invalid['success'] );
		$this->assertIsString( $invalid['data'] );
		$this->assertNotSame( '', $invalid['data'] );

		$error_fetcher = new PWSEO_Audit_Runner_Fake_Fetcher( array( self::URL => array( 'error' => 'Connection timed out' ) ) );
		$runner        = $this->runner( $error_fetcher, array( $check->get_id() => $check ) );

		$this->set_ajax_post( array( 'url' => self::URL ) );
		$error = $this->capture_ajax_response( array( $runner, 'handle_audit_init' ) );
		$this->assertFalse( $error['success'] );
		$this->assertStringContainsString( 'Connection timed out', (string) $error['data'] );
	}

	public function test_audit_run_executes_check_from_session_fetcher_and_validates_parameters(): void {
		$session_id = wp_generate_uuid4();
		$user_id    = get_current_user_id();
		$check      = new PWSEO_Audit_Runner_Fake_Check();

		set_transient(
			$this->scoped_transient_key( $user_id, $session_id, self::URL ),
			array(
				'version'    => 1,
				'user_id'    => $user_id,
				'session_id' => $session_id,
				'url_hash'   => hash( 'sha256', self::URL ),
				'fetcher'    => array(
					'cache'               => array(
						self::URL => array(
							'body'        => '<html><head><title>Cached</title></head><body><h1>Cached</h1></body></html>',
							'status_code' => 200,
							'headers'     => array( 'content-type' => 'text/html; charset=UTF-8' ),
						),
					),
					'redirect_chains'     => array(),
					'head_cache'          => array(),
					'head_response_cache' => array(),
				),
			),
			HOUR_IN_SECONDS
		);

		$runner = $this->runner( null, array( $check->get_id() => $check ) );

		$this->set_ajax_post(
			array(
				'check_id'   => 'fake-check',
				'session_id' => $session_id,
				'url'        => self::URL,
			)
		);
		$response = $this->capture_ajax_response( array( $runner, 'handle_audit_run' ) );

		$this->assertTrue( $response['success'] );
		$this->assertSame( 'fake-check', $response['data']['check_id'] );
		$this->assertSame( 'fake-category', $response['data']['category'] );
		$this->assertSame( Audit_Result::STATUS_GREEN, $response['data']['result']['status'] );

		// Missing parameters, unknown check ID, invalid UUID, and invalid URL all fail cleanly.
		$invalid_cases = array(
			array( 'check_id' => '', 'session_id' => '', 'url' => self::URL ),
			array( 'check_id' => 'does-not-exist', 'session_id' => $session_id, 'url' => self::URL ),
			array( 'check_id' => 'fake-check', 'session_id' => 'not-a-uuid', 'url' => self::URL ),
			array( 'check_id' => 'fake-check', 'session_id' => $session_id, 'url' => 'not-a-url' ),
		);
		foreach ( $invalid_cases as $payload ) {
			$this->set_ajax_post( $payload );
			$failed = $this->capture_ajax_response( array( $runner, 'handle_audit_run' ) );
			$this->assertFalse( $failed['success'] );
		}
	}

	public function test_session_stores_plain_array_and_recovers_safely_from_corrupted_transient(): void {
		$fresh_runner = new Audit_Runner();
		$http_status  = 200;
		$http_mock    = static function () use ( &$http_status ): array {
			return array(
				'response' => array(
					'code'    => $http_status,
					'message' => 200 === $http_status ? 'OK' : 'Error',
				),
				'headers'  => array( 'content-type' => 'text/html; charset=UTF-8' ),
				'body'     => '<html><head><title>Live Page</title></head><body><h1>Hello</h1></body></html>',
			);
		};
		add_filter( 'pre_http_request', $http_mock );

		try {
			$this->set_ajax_post( array( 'url' => self::URL ) );
			$init = $this->capture_ajax_response( array( $fresh_runner, 'handle_audit_init' ) );
			$this->assertTrue( $init['success'] );
			$session_id = (string) $init['data']['session_id'];
			$this->assertTrue( wp_is_uuid( $session_id, 4 ) );

			$user_id   = get_current_user_id();
			$transient = get_transient( $this->scoped_transient_key( $user_id, $session_id, self::URL ) );
			$this->assertIsArray( $transient );
			$this->assertSame( 1, $transient['version'] );
			$this->assertSame( $user_id, $transient['user_id'] );
			$this->assertSame( $session_id, $transient['session_id'] );
			$this->assertIsArray( $transient['fetcher'] );
			$this->assertStringNotContainsString( 'O:', serialize( $transient ), 'Session transient must store only plain scalar/array structures.' );

			// Replace transient with an arbitrary object; public handle_audit_run must ignore it and fall back cleanly.
			set_transient( $this->scoped_transient_key( $user_id, $session_id, self::URL ), new stdClass(), HOUR_IN_SECONDS );
			$http_status = 500;

			$check  = new PWSEO_Audit_Runner_Fake_Check();
			$runner = $this->runner( null, array( $check->get_id() => $check ) );
			$this->set_ajax_post(
				array(
					'check_id'   => 'fake-check',
					'session_id' => $session_id,
					'url'        => self::URL,
				)
			);
			$recovered = $this->capture_ajax_response( array( $runner, 'handle_audit_run' ) );
			$this->assertTrue( $recovered['success'] );
			$this->assertSame( Audit_Result::STATUS_RED, $recovered['data']['result']['status'] );
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}
	}

	public function test_audit_run_isolates_cached_session_across_users(): void {
		$editor_a   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$editor_b   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$session_id = wp_generate_uuid4();
		$key        = $this->scoped_transient_key( $editor_a, $session_id, self::URL );

		set_transient( $key, array( 'version' => 1, 'user_id' => $editor_a, 'session_id' => $session_id, 'url_hash' => hash( 'sha256', self::URL ), 'fetcher' => array( 'cache' => array( self::URL => array( 'body' => '<h1>A</h1>', 'status_code' => 200, 'headers' => array() ) ), 'redirect_chains' => array(), 'head_response_cache' => array() ) ), HOUR_IN_SECONDS );

		$live_hits = 0;
		$http_mock = static function () use ( &$live_hits ): array {
			++$live_hits;
			return array( 'response' => array( 'code' => 503, 'message' => 'Unavailable' ), 'headers' => array(), 'body' => '' );
		};
		add_filter( 'pre_http_request', $http_mock );

		try {
			wp_set_current_user( $editor_b );
			$check  = new PWSEO_Audit_Runner_Fake_Check();
			$runner = $this->runner( null, array( $check->get_id() => $check ) );
			$this->set_ajax_post( array( 'check_id' => 'fake-check', 'session_id' => $session_id, 'url' => self::URL ) );
			$res = $this->capture_ajax_response( array( $runner, 'handle_audit_run' ) );

			$this->assertTrue( $res['success'] );
			$this->assertSame( 1, $live_hits, 'Editor B must not read Editor A cached fetcher state.' );
			$this->assertSame( Audit_Result::STATUS_RED, $res['data']['result']['status'] );
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
			delete_transient( $key );
			delete_transient( $this->scoped_transient_key( $editor_b, $session_id, self::URL ) );
		}
	}
}
