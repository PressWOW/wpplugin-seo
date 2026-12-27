<?php
/**
 * Cache headers audit check.
 *
 * Checks caching-related HTTP headers for SEO and performance best practices.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Checks Cache-Control, ETag, Last-Modified, and Expires headers.
 */
class Cache_Headers_Check implements Audit_Check_Interface {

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
		$headers = $fetcher->get_headers( $url );
		$issues  = array();
		$details = array();

		// 1. Cache-Control header.
		$cache_control = $headers['cache-control'] ?? '';

		if ( '' !== $cache_control ) {
			$cc_lower = strtolower( $cache_control );

			if ( str_contains( $cc_lower, 'no-store' ) || str_contains( $cc_lower, 'no-cache' ) ) {
				$issues[]  = 'no-cache';
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">Cache-Control</span> '
				. sprintf(
						/* translators: %s: header value */
					esc_html__( '%s — Caching is restricted. Search engines must re-fetch this page every time.', 'presswow-seo' ),
					'<code>' . esc_html( $cache_control ) . '</code>'
				);
			} elseif ( str_contains( $cc_lower, 'private' ) ) {
				$issues[]  = 'private';
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">Cache-Control</span> '
				. sprintf(
						/* translators: %s: header value */
					esc_html__( '%s — Marked as private. CDNs and shared caches cannot store this response.', 'presswow-seo' ),
					'<code>' . esc_html( $cache_control ) . '</code>'
				);
			} else {
				// Extract max-age if present.
				$max_age_info = '';
				if ( preg_match( '/max-age=(\d+)/i', $cache_control, $ma_match ) ) {
					$max_age      = (int) $ma_match[1];
					$max_age_info = ' (' . $this->format_duration( $max_age ) . ')';
				}

				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">Cache-Control</span> '
				. '<code>' . esc_html( $cache_control ) . '</code>' . esc_html( $max_age_info );
			}
		} else {
			$issues[]  = 'no-cache-control';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">Cache-Control</span> '
			. esc_html__( 'No Cache-Control header found. Adding one helps search engine crawlers and CDNs cache your page efficiently.', 'presswow-seo' );
		}

		// 2. ETag header.
		$etag = $headers['etag'] ?? '';

		if ( '' !== $etag ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">ETag</span> '
			. sprintf(
					/* translators: %s: ETag value */
				esc_html__( 'ETag present: %s — Enables conditional requests (304 Not Modified).', 'presswow-seo' ),
				'<code>' . esc_html( mb_substr( $etag, 0, 40 ) ) . '</code>'
			);
		}

		// 3. Last-Modified header.
		$last_modified = $headers['last-modified'] ?? '';

		if ( '' !== $last_modified ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">Last-Modified</span> '
			. sprintf(
					/* translators: %s: date value */
				esc_html__( 'Last-Modified: %s — Helps crawlers determine page freshness.', 'presswow-seo' ),
				'<code>' . esc_html( $last_modified ) . '</code>'
			);
		}

		// 4. Expires header.
		$expires = $headers['expires'] ?? '';

		if ( '' !== $expires ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">Expires</span> '
			. '<code>' . esc_html( $expires ) . '</code>';
		}

		// Check if we have at least one validation mechanism.
		if ( '' === $etag && '' === $last_modified ) {
			$issues[]  = 'no-validation';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">' . esc_html__( 'Validation', 'presswow-seo' ) . '</span> '
			. esc_html__( 'Neither ETag nor Last-Modified header found. These enable conditional requests (304 responses), which reduces crawl bandwidth and speeds up re-crawling.', 'presswow-seo' );
		}

		// Build output HTML.
		$html = '<ul class="pwseo-audit__detail-list">';
		foreach ( $details as $detail ) {
			$html .= '<li>' . $detail . '</li>';
		}
		$html .= '</ul>';

		// Determine status.
		$has_cache_control = '' !== $cache_control && ! in_array( 'no-cache', $issues, true );
		$has_validation    = '' !== $etag || '' !== $last_modified;

		if ( $has_cache_control && $has_validation ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $html );
		}

		if ( $has_cache_control || $has_validation ) {
			return new Audit_Result( Audit_Result::STATUS_YELLOW, $html );
		}

		return new Audit_Result( Audit_Result::STATUS_YELLOW, $html );
	}

	/**
	 * Format a duration in seconds as a human-readable string.
	 *
	 * @param int $seconds Duration in seconds.
	 * @return string Formatted duration.
	 */
	private function format_duration( int $seconds ): string {
		if ( $seconds >= 86400 ) {
			$days = (int) floor( $seconds / 86400 );
			return sprintf(
				/* translators: %d: number of days */
				_n( '%d day', '%d days', $days, 'presswow-seo' ),
				$days
			);
		}

		if ( $seconds >= 3600 ) {
			$hours = (int) floor( $seconds / 3600 );
			return sprintf(
				/* translators: %d: number of hours */
				_n( '%d hour', '%d hours', $hours, 'presswow-seo' ),
				$hours
			);
		}

		if ( $seconds >= 60 ) {
			$minutes = (int) floor( $seconds / 60 );
			return sprintf(
				/* translators: %d: number of minutes */
				_n( '%d minute', '%d minutes', $minutes, 'presswow-seo' ),
				$minutes
			);
		}

		return sprintf(
			/* translators: %d: number of seconds */
			_n( '%d second', '%d seconds', $seconds, 'presswow-seo' ),
			$seconds
		);
	}
}
