<?php
/**
 * Feed delivery audit checks.
 *
 * @package PressWOW\SEO\Feed_Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Evaluates feed transport, status, redirects, media type, and cache headers.
 */
final class Delivery_Check extends Abstract_Feed_Check implements Audit_Check_Interface {

	public const RULE_HTTPS            = 'feed-https';
	public const RULE_HTTP_STATUS      = 'feed-http-status';
	public const RULE_REDIRECTS        = 'feed-redirects';
	public const RULE_CONTENT_TYPE     = 'feed-content-type';
	public const RULE_CACHE_VALIDATORS = 'feed-cache-validators';

	private const RULES = array(
		self::RULE_HTTPS,
		self::RULE_HTTP_STATUS,
		self::RULE_REDIRECTS,
		self::RULE_CONTENT_TYPE,
		self::RULE_CACHE_VALIDATORS,
	);

	/**
	 * Constructor.
	 *
	 * @param string $rule_id Delivery check rule identifier.
	 * @throws \InvalidArgumentException When an unknown rule ID is passed.
	 */
	public function __construct(
		private readonly string $rule_id,
	) {
		if ( ! in_array( $rule_id, self::RULES, true ) ) {
			throw new \InvalidArgumentException( sprintf( 'Unknown delivery check rule: %s', esc_html( $rule_id ) ) );
		}
	}

	/**
	 * Return all delivery check instances in registration order.
	 *
	 * @return array<int, self>
	 */
	public static function all(): array {
		return array_map(
			static fn( string $rule_id ): self => new self( $rule_id ),
			self::RULES
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return $this->rule_id;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_category(): string {
		return 'delivery';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return match ( $this->rule_id ) {
			self::RULE_HTTPS            => __( 'HTTPS Feed URL', 'presswow-seo' ),
			self::RULE_HTTP_STATUS      => __( 'HTTP Status', 'presswow-seo' ),
			self::RULE_REDIRECTS        => __( 'Redirect Chain', 'presswow-seo' ),
			self::RULE_CONTENT_TYPE     => __( 'Content Type', 'presswow-seo' ),
			self::RULE_CACHE_VALIDATORS => __( 'Cache Validators', 'presswow-seo' ),
			default                     => '',
		};
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description(): string {
		return match ( $this->rule_id ) {
			self::RULE_HTTPS            => __( 'Checks whether the feed URL uses HTTPS.', 'presswow-seo' ),
			self::RULE_HTTP_STATUS      => __( 'Checks whether the feed returns HTTP 200.', 'presswow-seo' ),
			self::RULE_REDIRECTS        => __( 'Checks whether the feed URL redirects before the final response.', 'presswow-seo' ),
			self::RULE_CONTENT_TYPE     => __( 'Checks whether the feed is served with a feed media type.', 'presswow-seo' ),
			self::RULE_CACHE_VALIDATORS => __( 'Checks for ETag or Last-Modified headers.', 'presswow-seo' ),
			default                     => '',
		};
	}

	/**
	 * {@inheritDoc}
	 */
	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		return match ( $this->rule_id ) {
			self::RULE_HTTPS            => $this->run_https( $url ),
			self::RULE_HTTP_STATUS      => $this->run_http_status( $fetcher, $url ),
			self::RULE_REDIRECTS        => $this->run_redirects( $fetcher, $url ),
			self::RULE_CONTENT_TYPE     => $this->run_content_type( $fetcher, $url ),
			self::RULE_CACHE_VALIDATORS => $this->run_cache_validators( $fetcher, $url ),
			default                     => throw new \InvalidArgumentException( sprintf( 'Unknown delivery check rule: %s', esc_html( $this->rule_id ) ) ),
		};
	}

	/**
	 * Check whether the feed URL uses HTTPS.
	 *
	 * @param string $url Feed URL.
	 * @return Audit_Result
	 */
	private function run_https( string $url ): Audit_Result {
		if ( str_starts_with( strtolower( $url ), 'https://' ) ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'HTTPS' ) . esc_html__( 'Feed URL uses HTTPS.', 'presswow-seo' ) ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_YELLOW,
			$this->detail_list(
				array(
					$this->badge( 'yellow', 'HTTP' ) . esc_html__( 'Feed URL is not HTTPS.', 'presswow-seo' )
						. $this->recommendation(
							__( 'Serve feeds over HTTPS and use the HTTPS feed URL in autodiscovery links and integrations.', 'presswow-seo' ),
							'<link rel="alternate" type="application/rss+xml" title="Example Feed" href="https://example.com/feed/" />'
						),
				)
			)
		);
	}

	/**
	 * Check whether the feed returns HTTP 200.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_http_status( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$status_code = $fetcher->get_status_code( $url );
		if ( 200 === $status_code ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'HTTP 200' ) . esc_html__( 'Feed returns a successful response.', 'presswow-seo' ) ) ) );
		}

		$status = $status_code >= 300 && $status_code < 400 ? Audit_Result::STATUS_YELLOW : Audit_Result::STATUS_RED;

		return new Audit_Result(
			$status,
			$this->detail_list(
				array(
					$this->badge( Audit_Result::STATUS_YELLOW === $status ? 'yellow' : 'red', $status_code > 0 ? 'HTTP ' . (string) $status_code : __( 'Unreachable', 'presswow-seo' ) )
						. esc_html__( 'Feed does not return HTTP 200.', 'presswow-seo' )
						. $this->recommendation(
							__( 'Make the feed publicly reachable and return HTTP 200. In WordPress, flush permalinks and check whether security, maintenance, or caching rules block /feed/.', 'presswow-seo' )
						),
				)
			)
		);
	}

	/**
	 * Check whether the feed redirects before the final response.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_redirects( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$fetcher->fetch( $url );
		$chain = $fetcher->get_redirect_chain( $url );
		if ( empty( $chain ) ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', __( 'Redirects', 'presswow-seo' ) ) . esc_html__( 'No redirects detected.', 'presswow-seo' ) ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_YELLOW,
			$this->detail_list(
				array(
					$this->badge( 'yellow', __( 'Redirects', 'presswow-seo' ) ) . sprintf(
						/* translators: %d: redirect hops */
						esc_html__( 'Feed redirects through %d hop(s).', 'presswow-seo' ),
						max( 0, count( $chain ) - 1 )
					) . $this->recommendation(
						__( 'Use the final feed URL in autodiscovery and integrations. If a redirect is required, prefer one 301 redirect from the legacy URL to the final URL.', 'presswow-seo' )
					),
				)
			)
		);
	}

	/**
	 * Check whether the feed is served with a feed media type.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_content_type( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$headers      = $fetcher->get_headers( $url );
		$content_type = strtolower( (string) ( $headers['content-type'] ?? '' ) );
		if ( '' !== $content_type && ( str_contains( $content_type, 'xml' ) || str_contains( $content_type, 'rss' ) || str_contains( $content_type, 'atom' ) || str_contains( $content_type, 'json' ) ) ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'Content-Type' ) . '<code>' . esc_html( $content_type ) . '</code>' ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_YELLOW,
			$this->detail_list(
				array(
					/* translators: %s: content type header value. */
					$this->badge( 'yellow', 'Content-Type' ) . ( '' === $content_type ? esc_html__( 'No Content-Type header found.', 'presswow-seo' ) : sprintf( esc_html__( 'Unexpected content type: %s', 'presswow-seo' ), '<code>' . esc_html( $content_type ) . '</code>' ) )
						. $this->recommendation(
							__( 'Serve feeds with a feed-specific media type. Do not serve feeds as text/html.', 'presswow-seo' ),
							'RSS:  application/rss+xml; charset=UTF-8' . "\n" . 'Atom: application/atom+xml; charset=UTF-8' . "\n" . 'JSON: application/feed+json; charset=UTF-8',
							'https://www.jsonfeed.org/2020/08/07/json-feed-version.html'
						),
				)
			)
		);
	}

	/**
	 * Check for ETag or Last-Modified cache validators.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_cache_validators( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$headers = $fetcher->get_headers( $url );
		if ( ! empty( $headers['etag'] ) || ! empty( $headers['last-modified'] ) ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', __( 'Cache', 'presswow-seo' ) ) . esc_html__( 'ETag or Last-Modified header is present.', 'presswow-seo' ) ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_YELLOW,
			$this->detail_list(
				array(
					$this->badge( 'yellow', __( 'Cache', 'presswow-seo' ) ) . esc_html__( 'No ETag or Last-Modified header found.', 'presswow-seo' )
						. $this->recommendation(
							__( 'Send at least Last-Modified or ETag so feed readers can use conditional requests and avoid unnecessary downloads.', 'presswow-seo' ),
							'Last-Modified: Mon, 18 May 2026 09:00:00 GMT' . "\n" . 'ETag: "feed-20260518-0900"'
						),
				)
			)
		);
	}
}
