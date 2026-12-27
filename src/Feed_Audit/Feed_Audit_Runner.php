<?php
/**
 * Feed Audit runner.
 *
 * @package PressWOW\SEO\Feed_Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit;

use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Orchestrates Feed Audit checks via AJAX.
 */
class Feed_Audit_Runner {

	private const TRANSIENT_PREFIX = 'pwseo_feed_audit_';

	/**
	 * Registered feed audit checks (initialized lazily).
	 *
	 * @var array<string, Audit_Check_Interface>|null
	 */
	private ?array $checks = null;

	/**
	 * URL fetcher (initialized lazily).
	 */
	private ?Url_Fetcher $fetcher = null;

	/**
	 * Constructor.
	 */
	public function __construct() {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'wp_ajax_pwseo_feed_audit_init', array( $this, 'handle_audit_init' ) );
		add_action( 'wp_ajax_pwseo_feed_audit_run', array( $this, 'handle_audit_run' ) );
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
	 * Lazily build and return default Feed Audit checks.
	 *
	 * @return array<string, Audit_Check_Interface>
	 */
	private function get_checks(): array {
		if ( null !== $this->checks ) {
			return $this->checks;
		}

		$this->checks = array();
		$checks       = array_merge(
			Checks\Delivery_Check::all(),
			Checks\Feed_Details_Check::all(),
			Checks\Feed_Items_Check::all(),
			Checks\Item_Html_Check::all()
		);

		foreach ( $checks as $check ) {
			$this->checks[ $check->get_id() ] = $check;
		}

		return $this->checks;
	}

	/**
	 * AJAX handler: initialize feed audit.
	 *
	 * @return void
	 */
	public function handle_audit_init(): void {
		check_ajax_referer( 'pwseo_feed_audit', '_nonce' );

		$user_id = get_current_user_id();
		if ( ! current_user_can( 'edit_posts' ) || $user_id <= 0 ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'presswow-seo' ), 403 );
		}

		$raw_url = $_POST['url'] ?? '';
		$url     = is_string( $raw_url ) ? esc_url_raw( wp_unslash( $raw_url ) ) : '';

		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			wp_send_json_error( __( 'Please provide a valid feed URL.', 'presswow-seo' ), 400 );
		}

		$fetcher = $this->get_fetcher();
		$fetcher->reset();

		$result = $fetcher->fetch( $url );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				sprintf(
					/* translators: %s: error message */
					__( 'Could not fetch feed: %s', 'presswow-seo' ),
					$result->get_error_message()
				),
				502
			);
		}

		$session_id = wp_generate_uuid4();
		$this->save_session_fetcher( $user_id, $session_id, $url, $fetcher );

		$checks = array();
		foreach ( $this->get_checks() as $check ) {
			$checks[] = array(
				'id'          => $check->get_id(),
				'category'    => $check->get_category(),
				'name'        => $check->get_name(),
				'description' => $check->get_description(),
			);
		}

		$checks = array_merge( $checks, $this->get_item_checks( $url, $fetcher ) );

		wp_send_json_success(
			array(
				'session_id'  => $session_id,
				'checks'      => $checks,
				'status_code' => $result['status_code'],
			)
		);
	}

	/**
	 * AJAX handler: run a feed audit check.
	 *
	 * @return void
	 */
	public function handle_audit_run(): void {
		check_ajax_referer( 'pwseo_feed_audit', '_nonce' );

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

		$checks     = $this->get_checks();
		$is_dynamic = 1 === preg_match( '/^feed-item-(\d+)$/', $check_id, $matches );
		if ( ! $is_dynamic && ! isset( $checks[ $check_id ] ) ) {
			wp_send_json_error( __( 'Unknown check ID.', 'presswow-seo' ), 400 );
		}

		if ( ! wp_http_validate_url( $url ) ) {
			wp_send_json_error( __( 'Please provide a valid feed URL.', 'presswow-seo' ), 400 );
		}

		if ( ! wp_is_uuid( $session_id, 4 ) ) {
			wp_send_json_error( __( 'Invalid session ID.', 'presswow-seo' ), 400 );
		}

		$fetcher = $this->restore_session_fetcher( $user_id, $session_id, $url );

		if ( $is_dynamic ) {
			$result   = ( new Checks\Item_Details_Check() )->run_item( $fetcher, $url, max( 0, absint( $matches[1] ) - 1 ) );
			$category = 'linked-articles';
			$name     = __( 'Linked Article', 'presswow-seo' );
		} else {
			$check    = $checks[ $check_id ];
			$result   = $check->run( $fetcher, $url );
			$category = $check->get_category();
			$name     = $check->get_name();
		}

		$this->save_session_fetcher( $user_id, $session_id, $url, $fetcher );

		wp_send_json_success(
			array(
				'check_id' => $check_id,
				'category' => $category,
				'name'     => $name,
				'result'   => $result->to_array(),
			)
		);
	}

	/**
	 * Build dynamic per-item checks after the feed has been fetched.
	 *
	 * @param string      $url     Feed URL.
	 * @param Url_Fetcher $fetcher URL fetcher instance.
	 * @return array<int, array<string, string>>
	 */
	private function get_item_checks( string $url, Url_Fetcher $fetcher ): array {
		$parser = new Feed_Parser();
		$feed   = $parser->parse( $fetcher->get_body( $url ), $url );
		$checks = array();
		$items  = array_slice( $feed['items'], 0, 50 );

		foreach ( $items as $index => $item ) {
			$title = trim( (string) ( $item['title'] ?? '' ) );
			$link  = trim( (string) ( $item['link'] ?? '' ) );
			$date  = trim( (string) ( $item['date'] ?? '' ) );

			$description_parts = array();
			if ( '' !== $date ) {
				$description_parts[] = $date;
			}
			if ( '' !== $link ) {
				$description_parts[] = $link;
			}

			$checks[] = array(
				'id'          => 'feed-item-' . (string) ( $index + 1 ),
				'category'    => 'linked-articles',
				/* translators: %d: one-based feed item number. */
				'name'        => '' !== $title ? $title : sprintf( __( 'Feed item %d', 'presswow-seo' ), $index + 1 ),
				'description' => implode( ' | ', $description_parts ),
			);
		}

		return $checks;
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
