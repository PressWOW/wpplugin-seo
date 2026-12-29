<?php
/**
 * Cache headers audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;

class Cache_Headers_Check extends Abstract_Audit_Check {

	public function get_id(): string {
		return 'cache-headers';
	}

	public function get_category(): string {
		return 'technical';
	}

	public function get_name(): string {
		return __( 'Cache Headers', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Checks caching headers (Cache-Control, ETag, Last-Modified) for crawl efficiency and performance.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$headers       = $fetcher->get_headers( $url );
		$status        = Audit_Result::STATUS_GREEN;
		$details       = array();
		$cache_control = $headers['cache-control'] ?? '';

		// 1. Cache-Control header.
		if ( '' === $cache_control ) {
			$status    = Audit_Result::STATUS_YELLOW;
			$details[] = $this->badge_line( 'yellow', 'Cache-Control', esc_html__( 'No Cache-Control header found. Adding one helps search engine crawlers and CDNs cache your page efficiently.', 'presswow-seo' ) );
		} else {
			$cc_lower = strtolower( $cache_control );
			if ( str_contains( $cc_lower, 'no-store' ) || str_contains( $cc_lower, 'no-cache' ) ) {
				$status = Audit_Result::STATUS_YELLOW;
				/* translators: %s: header value */
				$details[] = $this->badge_line( 'yellow', 'Cache-Control', sprintf( esc_html__( '%s — Caching is restricted. Search engines must re-fetch this page every time.', 'presswow-seo' ), $this->code( $cache_control ) ) );
			} elseif ( str_contains( $cc_lower, 'private' ) ) {
				$status = Audit_Result::STATUS_YELLOW;
				/* translators: %s: header value */
				$details[] = $this->badge_line( 'yellow', 'Cache-Control', sprintf( esc_html__( '%s — Marked as private. CDNs and shared caches cannot store this response.', 'presswow-seo' ), $this->code( $cache_control ) ) );
			} else {
				$max_age   = preg_match( '/max-age=(\d+)/i', $cache_control, $m ) ? ' (' . $this->format_duration( (int) $m[1] ) . ')' : '';
				$details[] = $this->badge_line( 'green', 'Cache-Control', $this->code( $cache_control ) . esc_html( $max_age ) );
			}
		}

		// 2. ETag, Last-Modified, and Expires headers.
		$etag = $headers['etag'] ?? '';
		if ( '' !== $etag ) {
			/* translators: %s: ETag value */
			$details[] = $this->badge_line( 'green', 'ETag', sprintf( esc_html__( 'ETag present: %s — Enables conditional requests (304 Not Modified).', 'presswow-seo' ), $this->code( mb_substr( $etag, 0, 40 ) ) ) );
		}

		$last_modified = $headers['last-modified'] ?? '';
		if ( '' !== $last_modified ) {
			/* translators: %s: date value */
			$details[] = $this->badge_line( 'green', 'Last-Modified', sprintf( esc_html__( 'Last-Modified: %s — Helps crawlers determine page freshness.', 'presswow-seo' ), $this->code( $last_modified ) ) );
		}

		$expires = $headers['expires'] ?? '';
		if ( '' !== $expires ) {
			$details[] = $this->badge_line( 'green', 'Expires', $this->code( $expires ) );
		}

		// 3. Validation mechanism check.
		if ( '' === $etag && '' === $last_modified ) {
			$status    = Audit_Result::STATUS_YELLOW;
			$details[] = $this->badge_line( 'yellow', __( 'Validation', 'presswow-seo' ), esc_html__( 'Neither ETag nor Last-Modified header found. These enable conditional requests (304 responses), which reduces crawl bandwidth and speeds up re-crawling.', 'presswow-seo' ) );
		}

		return new Audit_Result( $status, $this->detail_list( $details ) );
	}

	private function format_duration( int $seconds ): string {
		if ( $seconds >= 86400 ) {
			$n = intdiv( $seconds, 86400 );
			/* translators: %d: number of days */
			return sprintf( _n( '%d day', '%d days', $n, 'presswow-seo' ), $n );
		}
		if ( $seconds >= 3600 ) {
			$n = intdiv( $seconds, 3600 );
			/* translators: %d: number of hours */
			return sprintf( _n( '%d hour', '%d hours', $n, 'presswow-seo' ), $n );
		}
		if ( $seconds >= 60 ) {
			$n = intdiv( $seconds, 60 );
			/* translators: %d: number of minutes */
			return sprintf( _n( '%d minute', '%d minutes', $n, 'presswow-seo' ), $n );
		}
		/* translators: %d: number of seconds */
		return sprintf( _n( '%d second', '%d seconds', $seconds, 'presswow-seo' ), $seconds );
	}
}
