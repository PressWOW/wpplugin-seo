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
	 * @param array<string, array{body?: string, status_code?: int, headers?: array<string, string>}> $responses Responses keyed by URL.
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

	private function set_private_property( object $object, string $property, mixed $value ): void {
		$reflection = new ReflectionProperty( $object, $property );
		$reflection->setValue( $object, $value );
	}

	/**
	 * @param array<string, Audit_Check_Interface>|null $checks Checks keyed by ID.
	 */
	private function runner( ?Url_Fetcher $fetcher = null, ?array $checks = null ): Audit_Runner {
		$runner = new Audit_Runner();

		if ( null !== $fetcher ) {
			$this->set_private_property( $runner, 'fetcher', $fetcher );
		}

		if ( null !== $checks ) {
			$this->set_private_property( $runner, 'checks', $checks );
		}

		return $runner;
	}

	private function set_ajax_post( array $post ): void {
		$_POST    = array_merge(
			array(
				'_nonce' => wp_create_nonce( 'pwseo_audit' ),
			),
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

		$buffer_level = ob_get_level();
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

	public function test_register_hooks_adds_ajax_callbacks(): void {
		$runner = new Audit_Runner();

		$runner->register_hooks();

		$this->assertNotFalse( has_action( 'wp_ajax_pwseo_audit_init', array( $runner, 'handle_audit_init' ) ) );
		$this->assertNotFalse( has_action( 'wp_ajax_pwseo_audit_run', array( $runner, 'handle_audit_run' ) ) );

		remove_action( 'wp_ajax_pwseo_audit_init', array( $runner, 'handle_audit_init' ) );
		remove_action( 'wp_ajax_pwseo_audit_run', array( $runner, 'handle_audit_run' ) );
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
		$fetcher = new PWSEO_Audit_Runner_Fake_Fetcher(
			array(
				$url => array(
					'status_code' => 200,
				),
			)
		);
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
		$this->assertSame( 'Please provide a valid URL.', $invalid['data'] );

		$error_fetcher = new PWSEO_Audit_Runner_Fake_Fetcher(
			array(
				self::URL => array(
					'error' => 'Connection timed out',
				),
			)
		);
		$runner        = $this->runner( $error_fetcher, array( $check->get_id() => $check ) );

		$this->set_ajax_post( array( 'url' => self::URL ) );
		$error = $this->capture_ajax_response( array( $runner, 'handle_audit_init' ) );

		$this->assertFalse( $error['success'] );
		$this->assertStringContainsString( 'Could not fetch URL: Connection timed out', $error['data'] );
	}

	private function scoped_transient_key( int $user_id, string $session_id, string $url ): string {
		$url_hash = hash( 'sha256', $url );

		return 'pwseo_audit_' . hash( 'sha256', $user_id . '|' . $session_id . '|' . $url_hash );
	}

	public function test_audit_run_executes_check_from_session_fetcher(): void {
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
		$this->assertStringContainsString( 'Fake check ran', $response['data']['result']['html'] );
	}

	public function test_audit_run_reports_missing_and_unknown_parameters(): void {
		$check  = new PWSEO_Audit_Runner_Fake_Check();
		$runner = $this->runner( null, array( $check->get_id() => $check ) );

		$this->set_ajax_post(
			array(
				'check_id'   => '',
				'session_id' => '',
				'url'        => self::URL,
			)
		);
		$missing = $this->capture_ajax_response( array( $runner, 'handle_audit_run' ) );

		$this->assertFalse( $missing['success'] );
		$this->assertSame( 'Missing parameters.', $missing['data'] );

		$this->set_ajax_post(
			array(
				'check_id'   => 'does-not-exist',
				'session_id' => 'session',
				'url'        => self::URL,
			)
		);
		$unknown = $this->capture_ajax_response( array( $runner, 'handle_audit_run' ) );

		$this->assertFalse( $unknown['success'] );
		$this->assertSame( 'Unknown check ID.', $unknown['data'] );
	}

	public function test_audit_runner_defers_dependencies_stores_plain_array_and_enforces_scope_and_validation(): void {
		$fresh_runner = new Audit_Runner();
		$checks_prop  = new ReflectionProperty( Audit_Runner::class, 'checks' );
		$fetcher_prop = new ReflectionProperty( Audit_Runner::class, 'fetcher' );
		$this->assertNull( $checks_prop->getValue( $fresh_runner ) );
		$this->assertNull( $fetcher_prop->getValue( $fresh_runner ) );

		$http_mock = static fn (): array => array(
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'headers'  => array( 'content-type' => 'text/html; charset=UTF-8' ),
			'body'     => '<html><head><title>Live Page</title></head><body><h1>Hello</h1></body></html>',
		);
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

			$check  = new PWSEO_Audit_Runner_Fake_Check();
			$runner = $this->runner( null, array( $check->get_id() => $check ) );

			// Invalid UUID rejected.
			$this->set_ajax_post(
				array(
					'check_id'   => 'fake-check',
					'session_id' => 'not-a-uuid',
					'url'        => self::URL,
				)
			);
			$bad_uuid = $this->capture_ajax_response( array( $runner, 'handle_audit_run' ) );
			$this->assertFalse( $bad_uuid['success'] );
			$this->assertSame( 'Invalid session ID.', $bad_uuid['data'] );

			// Invalid URL rejected.
			$this->set_ajax_post(
				array(
					'check_id'   => 'fake-check',
					'session_id' => $session_id,
					'url'        => 'not-a-url',
				)
			);
			$bad_url = $this->capture_ajax_response( array( $runner, 'handle_audit_run' ) );
			$this->assertFalse( $bad_url['success'] );
			$this->assertSame( 'Please provide a valid URL.', $bad_url['data'] );

			// Cross-user isolation & rejection of serialized object payloads: store a serialized object under another user and current user legacy key.
			$other_user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
			set_transient(
				$this->scoped_transient_key( $other_user_id, $session_id, self::URL ),
				new PWSEO_Audit_Runner_Fake_Fetcher( array() ),
				HOUR_IN_SECONDS
			);
			set_transient(
				$this->scoped_transient_key( $user_id, $session_id, self::URL ),
				new stdClass(),
				HOUR_IN_SECONDS
			);

			// Restore_session_fetcher must ignore arbitrary object and fall back safely to empty Url_Fetcher (no TypeError / unserialize risk).
			$restorer = new ReflectionMethod( Audit_Runner::class, 'restore_session_fetcher' );
			$restored = $restorer->invoke( $runner, $user_id, $session_id, self::URL );
			$this->assertInstanceOf( Url_Fetcher::class, $restored );
			$this->assertSame( array(), $restored->export_state()['cache'] );
		} finally {
			remove_filter( 'pre_http_request', $http_mock );
		}
	}
}
