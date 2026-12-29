<?php
/**
 * Shared base class for AJAX audit runners.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Provides AJAX authorization, URL/session validation, and scoped session persistence.
 */
abstract class Abstract_Audit_Runner {

	protected const AJAX_PREFIX      = '';
	protected const TRANSIENT_PREFIX = '';

	/** @var array<string, Audit_Check_Interface>|null */
	protected ?array $checks = null;

	protected ?Url_Fetcher $fetcher = null;

	/** @var array<string, mixed> */
	protected array $init_extra_session = array();

	/** @var array<string, mixed>|null */
	protected ?array $current_session_payload = null;

	/**
	 * @param Url_Fetcher|null                        $fetcher Optional fetcher override.
	 * @param array<string, Audit_Check_Interface>|null $checks  Optional check registry override.
	 */
	public function __construct( ?Url_Fetcher $fetcher = null, ?array $checks = null ) {
		$this->fetcher = $fetcher;
		$this->checks  = $checks;
	}

	public function register_hooks(): void {
		add_action( 'wp_ajax_' . static::AJAX_PREFIX . '_init', array( $this, 'handle_audit_init' ) );
		add_action( 'wp_ajax_' . static::AJAX_PREFIX . '_run', array( $this, 'handle_audit_run' ) );
	}

	/** @return array{invalid_url: string, fetch_error: string} */
	abstract protected function runner_messages(): array;

	/** @return array<string, Audit_Check_Interface> */
	abstract protected function build_checks(): array;

	protected function get_fetcher(): Url_Fetcher {
		return $this->fetcher ??= new Url_Fetcher();
	}

	/** @return array<string, Audit_Check_Interface> */
	protected function get_checks(): array {
		return $this->checks ??= $this->build_checks();
	}

	public function handle_audit_init(): void {
		$user_id  = $this->authorize_ajax();
		$messages = $this->runner_messages();
		$url      = $this->read_post_url();
		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			wp_send_json_error( $messages['invalid_url'], 400 );
		}

		$fetcher = $this->get_fetcher();
		$fetcher->reset();
		$result = $fetcher->fetch( $url );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( sprintf( $messages['fetch_error'], $result->get_error_message() ), 502 );
		}

		$session_id               = wp_generate_uuid4();
		$this->init_extra_session = array();
		$response_data            = $this->build_init_response_data( $url, $result, $fetcher, $session_id );
		$this->save_session_state( $user_id, $session_id, $url, $fetcher, $this->init_extra_session );
		$this->init_extra_session = array();
		wp_send_json_success( $response_data );
	}

	public function handle_audit_run(): void {
		$user_id = $this->authorize_ajax();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified in authorize_ajax().
		$check_id   = is_string( $_POST['check_id'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['check_id'] ) ) : '';
		$session_id = is_string( $_POST['session_id'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$url   = $this->read_post_url();
		$error = match ( true ) {
			'' === $check_id || '' === $session_id || '' === $url => __( 'Missing parameters.', 'presswow-seo' ),
			! $this->is_valid_check_id( $check_id )               => __( 'Unknown check ID.', 'presswow-seo' ),
			! wp_http_validate_url( $url )                        => $this->runner_messages()['invalid_url'],
			! wp_is_uuid( $session_id, 4 )                        => __( 'Invalid session ID.', 'presswow-seo' ),
			default                                               => null,
		};
		if ( null !== $error ) {
			wp_send_json_error( $error, 400 );
		}

		$payload                       = $this->load_session_payload( $user_id, $session_id, $url );
		$fetcher                       = null !== $payload ? Url_Fetcher::from_state( $payload['fetcher'] ) : new Url_Fetcher();
		$this->current_session_payload = $payload;
		try {
			$execution = $this->execute_check( $check_id, $fetcher, $url );
		} finally {
			$this->current_session_payload = null;
		}
		if ( $fetcher->is_dirty() ) {
			$this->save_session_state( $user_id, $session_id, $url, $fetcher, is_array( $payload['extra'] ?? null ) ? $payload['extra'] : array() );
		}

		wp_send_json_success(
			array(
				'check_id' => $check_id,
				'category' => $execution['category'],
				'name'     => $execution['name'],
				'result'   => $execution['result']->to_array(),
			)
		);
	}

	/**
	 * @param array{body: string, headers: array<string, string>, status_code: int} $fetch_result Initial fetch result.
	 * @return array<string, mixed>
	 */
	protected function build_init_response_data( string $url, array $fetch_result, Url_Fetcher $fetcher, string $session_id ): array {
		return array(
			'session_id'  => $session_id,
			'checks'      => array_values(
				array_map(
					static fn( Audit_Check_Interface $c ): array => array(
						'id'          => $c->get_id(),
						'category'    => $c->get_category(),
						'name'        => $c->get_name(),
						'description' => $c->get_description(),
					),
					$this->get_checks()
				)
			),
			'status_code' => $fetch_result['status_code'],
		);
	}

	protected function is_valid_check_id( string $check_id ): bool {
		return isset( $this->get_checks()[ $check_id ] );
	}

	/** @return array{category: string, name: string, result: Audit_Result} */
	protected function execute_check( string $check_id, Url_Fetcher $fetcher, string $url ): array {
		$check = $this->get_checks()[ $check_id ];
		return array(
			'category' => $check->get_category(),
			'name'     => $check->get_name(),
			'result'   => $check->run( $fetcher, $url ),
		);
	}

	protected function authorize_ajax(): int {
		check_ajax_referer( static::AJAX_PREFIX, '_nonce' );
		$user_id = get_current_user_id();
		if ( ! current_user_can( 'edit_posts' ) || $user_id <= 0 ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'presswow-seo' ), 403 );
		}
		return $user_id;
	}

	protected function read_post_url(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Callers verify nonce via authorize_ajax().
		return is_string( $_POST['url'] ?? null ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
	}

	protected function get_session_transient_key( int $user_id, string $session_id, string $url ): string {
		return static::TRANSIENT_PREFIX . hash( 'sha256', $user_id . '|' . $session_id . '|' . hash( 'sha256', $url ) );
	}

	/** @param array<string, mixed> $extra Optional extra plain-array data. */
	protected function save_session_state( int $user_id, string $session_id, string $url, Url_Fetcher $fetcher, array $extra = array() ): void {
		$payload = array(
			'version'    => 1,
			'user_id'    => $user_id,
			'session_id' => $session_id,
			'url_hash'   => hash( 'sha256', $url ),
			'fetcher'    => $fetcher->export_state(),
		) + ( array() !== $extra ? array( 'extra' => $extra ) : array() );
		set_transient( $this->get_session_transient_key( $user_id, $session_id, $url ), $payload, HOUR_IN_SECONDS );
	}

	/** @return array{version: int, user_id: int, session_id: string, url_hash: string, fetcher: array<mixed>, extra?: array<string, mixed>}|null */
	protected function load_session_payload( int $user_id, string $session_id, string $url ): ?array {
		$p = get_transient( $this->get_session_transient_key( $user_id, $session_id, $url ) );
		return is_array( $p )
		&& 1 === ( $p['version'] ?? 0 )
		&& ( $p['user_id'] ?? null ) === $user_id
		&& is_string( $p['session_id'] ?? null ) && hash_equals( $session_id, $p['session_id'] )
		&& is_string( $p['url_hash'] ?? null ) && hash_equals( hash( 'sha256', $url ), $p['url_hash'] )
		&& is_array( $p['fetcher'] ?? null ) ? $p : null;
	}
}
