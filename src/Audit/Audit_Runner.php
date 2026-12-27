<?php
/**
 * Audit runner — registers checks and handles AJAX.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

use PressWOW\SEO\Contracts\Audit_Check_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Orchestrates audit check execution via AJAX.
 */
class Audit_Runner {

	private const TRANSIENT_PREFIX = 'pwseo_audit_';

	/**
	 * Registered audit checks keyed by ID (initialized lazily).
	 *
	 * @var array<string, Audit_Check_Interface>|null
	 */
	private ?array $checks = null;

	/**
	 * URL fetcher instance (initialized lazily).
	 *
	 * @var Url_Fetcher|null
	 */
	private ?Url_Fetcher $fetcher = null;

	/**
	 * Constructor.
	 */
	public function __construct(
		private ?Language_Provider_Interface $language_provider = null,
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_pwseo_audit_init', array( $this, 'handle_audit_init' ) );
		add_action( 'wp_ajax_pwseo_audit_run', array( $this, 'handle_audit_run' ) );
	}

	/**
	 * Lazily return the shared URL fetcher instance.
	 */
	private function get_fetcher(): Url_Fetcher {
		if ( null === $this->fetcher ) {
			$this->fetcher = new Url_Fetcher();
		}

		return $this->fetcher;
	}

	/**
	 * Lazily build and return registered audit checks keyed by ID.
	 *
	 * @return array<string, Audit_Check_Interface>
	 */
	private function get_checks(): array {
		if ( null !== $this->checks ) {
			return $this->checks;
		}

		$this->checks  = array();
		$check_classes = array(
			// Preview checks (shown first).
			Checks\Google_Preview::class,
			Checks\Social_Networks_Preview::class,
			Checks\Messaging_Apps_Preview::class,
			Checks\Oembed_Preview::class,
			// Content SEO checks.
			Checks\Meta_Tags_Check::class,
			Checks\Heading_Structure_Check::class,
			Checks\Image_Check::class,
			// Technical SEO checks.
			Checks\Connection_Check::class,
			Checks\Search_Visibility_Check::class,
			Checks\Language_Check::class,
			Checks\Cache_Headers_Check::class,
			Checks\Mixed_Content_Check::class,
			Checks\Broken_Links_Check::class,
			Checks\Sitemap_Check::class,
			Checks\Robots_Txt_Check::class,
			// Structured Data checks.
			Checks\Json_Ld_Check::class,
			Checks\Open_Graph_Check::class,
			Checks\Twitter_Cards_Check::class,
			// E-E-A-T checks (AI-powered, requires presswow-ai).
			Checks\Eeat_Check::class,
		);

		foreach ( $check_classes as $class ) {
			$check                            = Checks\Language_Check::class === $class
			? new $class( $this->language_provider )
			: new $class();
			$this->checks[ $check->get_id() ] = $check;

			if ( Checks\Twitter_Cards_Check::class === $class ) {
				foreach ( Checks\Google_News_Check::all() as $news_check ) {
					$this->checks[ $news_check->get_id() ] = $news_check;
				}
			}
		}

		return $this->checks;
	}

	/**
	 * AJAX handler: initialize audit — fetch URL and return check list.
	 *
	 * @return void
	 */
	public function handle_audit_init(): void {
		check_ajax_referer( 'pwseo_audit', '_nonce' );

		$user_id = get_current_user_id();
		if ( ! current_user_can( 'edit_posts' ) || $user_id <= 0 ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'presswow-seo' ), 403 );
		}

		$raw_url = $_POST['url'] ?? '';
		$url     = is_string( $raw_url ) ? esc_url_raw( wp_unslash( $raw_url ) ) : '';

		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			wp_send_json_error( __( 'Please provide a valid URL.', 'presswow-seo' ), 400 );
		}

		$fetcher = $this->get_fetcher();

		// Reset cache for new audit session.
		$fetcher->reset();

		// Pre-fetch the URL so it's cached for all checks.
		$result = $fetcher->fetch( $url );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				sprintf(
					/* translators: %s: error message */
					__( 'Could not fetch URL: %s', 'presswow-seo' ),
					$result->get_error_message()
				),
				502
			);
		}

		// Store plain-array session state scoped to user, session UUID, and URL hash.
		$session_id = wp_generate_uuid4();
		$this->save_session_fetcher( $user_id, $session_id, $url, $fetcher );

		// Build check list grouped by category.
		$checks = array();
		foreach ( $this->get_checks() as $check ) {
			$checks[] = array(
				'id'          => $check->get_id(),
				'category'    => $check->get_category(),
				'name'        => $check->get_name(),
				'description' => $check->get_description(),
			);
		}

		wp_send_json_success(
			array(
				'session_id'  => $session_id,
				'checks'      => $checks,
				'status_code' => $result['status_code'],
				'is_local'    => $fetcher->is_local_url( $url ),
				'edit_url'    => $this->get_edit_url( $url, $fetcher ),
			)
		);
	}

	/**
	 * Resolve a local URL to its post edit link, if any.
	 *
	 * @param string      $url     Front-end URL.
	 * @param Url_Fetcher $fetcher URL fetcher instance.
	 * @return string Edit URL or empty string.
	 */
	private function get_edit_url( string $url, Url_Fetcher $fetcher ): string {
		if ( ! $fetcher->is_local_url( $url ) ) {
			return '';
		}

		$post_id = url_to_postid( $url );

		if ( 0 === $post_id ) {
			return '';
		}

		return (string) get_edit_post_link( $post_id, 'raw' );
	}

	/**
	 * AJAX handler: run a single audit check.
	 *
	 * @return void
	 */
	public function handle_audit_run(): void {
		check_ajax_referer( 'pwseo_audit', '_nonce' );

		$user_id = get_current_user_id();
		if ( ! current_user_can( 'edit_posts' ) || $user_id <= 0 ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'presswow-seo' ), 403 );
		}

		$raw_check_id   = $_POST['check_id'] ?? '';
		$raw_session_id = $_POST['session_id'] ?? '';
		$raw_url        = $_POST['url'] ?? '';

		$check_id   = is_string( $raw_check_id ) ? sanitize_text_field( wp_unslash( $raw_check_id ) ) : '';
		$session_id = is_string( $raw_session_id ) ? sanitize_text_field( wp_unslash( $raw_session_id ) ) : '';
		$url        = is_string( $raw_url ) ? esc_url_raw( wp_unslash( $raw_url ) ) : '';

		if ( '' === $check_id || '' === $session_id || '' === $url ) {
			wp_send_json_error( __( 'Missing parameters.', 'presswow-seo' ), 400 );
		}

		$checks = $this->get_checks();
		if ( ! isset( $checks[ $check_id ] ) ) {
			wp_send_json_error( __( 'Unknown check ID.', 'presswow-seo' ), 400 );
		}

		if ( ! wp_http_validate_url( $url ) ) {
			wp_send_json_error( __( 'Please provide a valid URL.', 'presswow-seo' ), 400 );
		}

		if ( ! wp_is_uuid( $session_id, 4 ) ) {
			wp_send_json_error( __( 'Invalid session ID.', 'presswow-seo' ), 400 );
		}

		$fetcher = $this->restore_session_fetcher( $user_id, $session_id, $url );
		$check   = $checks[ $check_id ];
		$result  = $check->run( $fetcher, $url );

		$this->save_session_fetcher( $user_id, $session_id, $url, $fetcher );

		wp_send_json_success(
			array(
				'check_id' => $check_id,
				'category' => $check->get_category(),
				'name'     => $check->get_name(),
				'result'   => $result->to_array(),
			)
		);
	}

	/**
	 * Build a user-, session-, and URL-scoped transient key.
	 */
	private function get_session_transient_key( int $user_id, string $session_id, string $url ): string {
		$url_hash = hash( 'sha256', $url );

		return self::TRANSIENT_PREFIX . hash( 'sha256', $user_id . '|' . $session_id . '|' . $url_hash );
	}

	/**
	 * Persist validated plain-array URL fetcher cache state.
	 */
	private function save_session_fetcher( int $user_id, string $session_id, string $url, Url_Fetcher $fetcher ): void {
		set_transient(
			$this->get_session_transient_key( $user_id, $session_id, $url ),
			array(
				'version'    => 1,
				'user_id'    => $user_id,
				'session_id' => $session_id,
				'url_hash'   => hash( 'sha256', $url ),
				'fetcher'    => $fetcher->export_state(),
			),
			HOUR_IN_SECONDS
		);
	}

	/**
	 * Restore session fetcher only from validated plain-array state matching user, session, and URL.
	 */
	private function restore_session_fetcher( int $user_id, string $session_id, string $url ): Url_Fetcher {
		$payload  = get_transient( $this->get_session_transient_key( $user_id, $session_id, $url ) );
		$url_hash = hash( 'sha256', $url );

		if (
			! is_array( $payload )
			|| 1 !== ( $payload['version'] ?? 0 )
			|| ! is_int( $payload['user_id'] ?? null )
			|| $payload['user_id'] !== $user_id
			|| ! is_string( $payload['session_id'] ?? null )
			|| ! hash_equals( $session_id, $payload['session_id'] )
			|| ! is_string( $payload['url_hash'] ?? null )
			|| ! hash_equals( $url_hash, $payload['url_hash'] )
			|| ! is_array( $payload['fetcher'] ?? null )
		) {
			return new Url_Fetcher();
		}

		return Url_Fetcher::from_state( $payload['fetcher'] );
	}
}
