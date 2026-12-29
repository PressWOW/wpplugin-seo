<?php
/**
 * Feed delivery audit checks.
 *
 * @package PressWOW\SEO\Feed_Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Checks\Multi_Rule_Check_Trait;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Evaluates feed transport, status, redirects, media type, and cache headers.
 */
final class Delivery_Check extends Abstract_Feed_Check {

	use Multi_Rule_Check_Trait;

	public const RULE_HTTPS            = 'feed-https';
	public const RULE_HTTP_STATUS      = 'feed-http-status';
	public const RULE_REDIRECTS        = 'feed-redirects';
	public const RULE_CONTENT_TYPE     = 'feed-content-type';
	public const RULE_CACHE_VALIDATORS = 'feed-cache-validators';

	protected static function rule_definitions(): array {
		return array(
			self::RULE_HTTPS            => array( __( 'HTTPS Feed URL', 'presswow-seo' ), __( 'Checks whether the feed URL uses HTTPS.', 'presswow-seo' ) ),
			self::RULE_HTTP_STATUS      => array( __( 'HTTP Status', 'presswow-seo' ), __( 'Checks whether the feed returns HTTP 200.', 'presswow-seo' ) ),
			self::RULE_REDIRECTS        => array( __( 'Redirect Chain', 'presswow-seo' ), __( 'Checks whether the feed URL redirects before the final response.', 'presswow-seo' ) ),
			self::RULE_CONTENT_TYPE     => array( __( 'Content Type', 'presswow-seo' ), __( 'Checks whether the feed is served with a feed media type.', 'presswow-seo' ) ),
			self::RULE_CACHE_VALIDATORS => array( __( 'Cache Validators', 'presswow-seo' ), __( 'Checks for ETag or Last-Modified headers.', 'presswow-seo' ) ),
		);
	}

	public function get_category(): string {
		return 'delivery';
	}

	protected function run_rule( string $rule_id, Url_Fetcher $fetcher, string $url ): Audit_Result {
		if ( self::RULE_HTTPS === $rule_id ) {
			return str_starts_with( strtolower( $url ), 'https://' )
			? $this->single_result( Audit_Result::STATUS_GREEN, 'HTTPS', esc_html__( 'Feed URL uses HTTPS.', 'presswow-seo' ) )
			: $this->single_result( Audit_Result::STATUS_YELLOW, 'HTTP', esc_html__( 'Feed URL is not HTTPS.', 'presswow-seo' ) . $this->recommendation( __( 'Serve feeds over HTTPS and use the HTTPS feed URL in autodiscovery links and integrations.', 'presswow-seo' ), '<link rel="alternate" type="application/rss+xml" title="Example Feed" href="https://example.com/feed/" />' ) );
		}

		if ( self::RULE_HTTP_STATUS === $rule_id ) {
			$code = $fetcher->get_status_code( $url );
			return 200 === $code
			? $this->single_result( Audit_Result::STATUS_GREEN, 'HTTP 200', esc_html__( 'Feed returns a successful response.', 'presswow-seo' ) )
			: $this->single_result( $code >= 300 && $code < 400 ? Audit_Result::STATUS_YELLOW : Audit_Result::STATUS_RED, $code > 0 ? 'HTTP ' . $code : __( 'Unreachable', 'presswow-seo' ), esc_html__( 'Feed does not return HTTP 200.', 'presswow-seo' ) . $this->recommendation( __( 'Make the feed publicly reachable and return HTTP 200. In WordPress, flush permalinks and check whether security, maintenance, or caching rules block /feed/.', 'presswow-seo' ) ) );
		}

		if ( self::RULE_REDIRECTS === $rule_id ) {
			$fetcher->fetch( $url );
			$chain = $fetcher->get_redirect_chain( $url );
			return array() === $chain
			? $this->single_result( Audit_Result::STATUS_GREEN, __( 'Redirects', 'presswow-seo' ), esc_html__( 'No redirects detected.', 'presswow-seo' ) )
			/* translators: %d: redirect hops */
			: $this->single_result( Audit_Result::STATUS_YELLOW, __( 'Redirects', 'presswow-seo' ), sprintf( esc_html__( 'Feed redirects through %d hop(s).', 'presswow-seo' ), max( 0, count( $chain ) - 1 ) ) . $this->recommendation( __( 'Use the final feed URL in autodiscovery and integrations. If a redirect is required, prefer one 301 redirect from the legacy URL to the final URL.', 'presswow-seo' ) ) );
		}

		$headers = $fetcher->get_headers( $url );
		if ( self::RULE_CONTENT_TYPE === $rule_id ) {
			$type = strtolower( (string) ( $headers['content-type'] ?? '' ) );
			if ( '' !== $type && 1 === preg_match( '/xml|rss|atom|json/', $type ) ) {
				return $this->single_result( Audit_Result::STATUS_GREEN, 'Content-Type', $this->code( $type ) );
			}
			/* translators: %s: content type header value. */
			$msg = '' === $type ? esc_html__( 'No Content-Type header found.', 'presswow-seo' ) : sprintf( esc_html__( 'Unexpected content type: %s', 'presswow-seo' ), $this->code( $type ) );
			return $this->single_result( Audit_Result::STATUS_YELLOW, 'Content-Type', $msg . $this->recommendation( __( 'Serve feeds with a feed-specific media type. Do not serve feeds as text/html.', 'presswow-seo' ), "RSS:  application/rss+xml; charset=UTF-8\nAtom: application/atom+xml; charset=UTF-8\nJSON: application/feed+json; charset=UTF-8", 'https://www.jsonfeed.org/2020/08/07/json-feed-version.html' ) );
		}

		if ( self::RULE_CACHE_VALIDATORS === $rule_id ) {
			return ! empty( $headers['etag'] ) || ! empty( $headers['last-modified'] )
			? $this->single_result( Audit_Result::STATUS_GREEN, __( 'Cache', 'presswow-seo' ), esc_html__( 'ETag or Last-Modified header is present.', 'presswow-seo' ) )
			: $this->single_result( Audit_Result::STATUS_YELLOW, __( 'Cache', 'presswow-seo' ), esc_html__( 'No ETag or Last-Modified header found.', 'presswow-seo' ) . $this->recommendation( __( 'Send at least Last-Modified or ETag so feed readers can use conditional requests and avoid unnecessary downloads.', 'presswow-seo' ), "Last-Modified: Mon, 18 May 2026 09:00:00 GMT\nETag: \"feed-20260518-0900\"" ) );
		}

		throw new \InvalidArgumentException( sprintf( 'Unknown delivery check rule: %s', esc_html( $rule_id ) ) );
	}
}
