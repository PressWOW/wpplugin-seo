<?php
/**
 * Broken links audit check.
 *
 * Extracts all <a href> links from the page and checks each for broken
 * (4xx/5xx), redirected (3xx), or working (200) status.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Checks all links on the page for broken URLs.
 */
class Broken_Links_Check implements Audit_Check_Interface {

	/**
	 * Schemes to skip (non-HTTP resources).
	 */
	private const SKIP_SCHEMES = array( 'mailto', 'tel', 'javascript', 'data', 'blob', 'ftp' );

	/**
	 * Maximum number of unique links checked per page to bound outbound HEAD requests.
	 */
	public const MAX_LINKS_TO_CHECK = 50;

	public function get_id(): string {
		return 'broken-links';
	}

	public function get_category(): string {
		return 'technical';
	}

	public function get_name(): string {
		return __( 'Broken Links', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Checks all links on the page for broken, redirected, or unreachable URLs.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );

		if ( '' === $body ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Could not fetch the page to check links.', 'presswow-seo' ) . '</p>'
			);
		}

		// Extract all <a href="…">…</a> with their text content.
		preg_match_all( '/<a\s[^>]*href=["\']([^"\']*)["\'][^>]*>(.*?)<\/a>/is', $body, $matches );
		$raw_hrefs = $matches[1];
		$raw_texts = $matches[2];

		// Resolve and filter URLs, keeping the first link text per URL.
		$parsed_page = wp_parse_url( $url );
		$origin      = ( $parsed_page['scheme'] ?? 'https' ) . '://' . ( $parsed_page['host'] ?? '' );
		$urls        = array();
		$link_texts  = array();

		foreach ( $raw_hrefs as $i => $href ) {
			$resolved = $this->resolve_href( $href, $url, $origin );
			if ( null === $resolved ) {
				continue;
			}
			$text = trim( wp_strip_all_tags( $raw_texts[ $i ] ) );

			// Skip WordPress email-protection placeholders.
			if ( '[email&#160;protected]' === $text || '[email protected]' === $text ) {
				continue;
			}

			if ( ! isset( $link_texts[ $resolved ] ) ) {
				$link_texts[ $resolved ] = '' !== $text ? $text : $href;
				$urls[]                  = $resolved;
			}
		}

		if ( empty( $urls ) ) {
			return new Audit_Result(
				Audit_Result::STATUS_GREEN,
				'<p>' . esc_html__( 'No links found on this page.', 'presswow-seo' ) . '</p>'
			);
		}

		// Cap outbound HEAD requests per page to bound audit execution time.
		$total_found = count( $urls );
		$urls        = array_slice( $urls, 0, self::MAX_LINKS_TO_CHECK );

		// Check each URL.
		$broken    = array();
		$blocked   = array();
		$redirects = array();
		$ok        = array();
		$errors    = array();

		foreach ( $urls as $link_url ) {
			$status = $fetcher->head_status( $link_url );

			if ( 0 === $status ) {
				$errors[] = $link_url;
			} elseif ( 403 === $status ) {
				$blocked[] = array(
					'url'    => $link_url,
					'status' => $status,
				);
			} elseif ( $status >= 400 ) {
				$broken[] = array(
					'url'    => $link_url,
					'status' => $status,
				);
			} elseif ( $status >= 300 ) {
				$redirects[] = array(
					'url'    => $link_url,
					'status' => $status,
				);
			} else {
				$ok[] = array(
					'url'    => $link_url,
					'status' => $status,
				);
			}
		}

		// Build output.
		$total = count( $urls );
		$html  = '<p>' . sprintf(
			/* translators: 1: total links, 2: working, 3: redirects, 4: broken, 5: unreachable, 6: blocked */
			esc_html__( 'Checked %1$d links: %2$d working, %3$d redirected, %4$d broken, %5$d unreachable, %6$d blocked.', 'presswow-seo' ),
			$total,
			count( $ok ),
			count( $redirects ),
			count( $broken ),
			count( $errors ),
			count( $blocked )
		) . '</p>';

		if ( ! empty( $broken ) ) {
			$html .= '<div class="pwseo-audit__link-group">';
			$html .= '<strong>' . esc_html__( 'Broken links', 'presswow-seo' ) . '</strong>';
			$html .= '<ul class="pwseo-audit__link-list">';
			foreach ( $broken as $item ) {
				$text  = $link_texts[ $item['url'] ] ?? '';
				$label = '' !== $text ? $this->truncate_text( $text, 50 ) : '';
				$html .= '<li>';
				$html .= '<span class="pwseo-audit__badge pwseo-audit__badge--red">HTTP ' . $item['status'] . '</span> ';
				if ( '' !== $label ) {
					$html .= '"<strong>' . esc_html( $label ) . '</strong>" → ';
				}
				$html .= '<code>' . esc_html( $this->truncate_url( $item['url'] ) ) . '</code>';
				$html .= '</li>';
			}
			$html .= '</ul></div>';
		}

		if ( ! empty( $blocked ) ) {
			$html .= '<div class="pwseo-audit__link-group">';
			$html .= '<strong>' . esc_html__( 'Blocked links', 'presswow-seo' ) . '</strong>';
			$html .= '<ul class="pwseo-audit__link-list">';
			foreach ( $blocked as $item ) {
				$text  = $link_texts[ $item['url'] ] ?? '';
				$label = '' !== $text ? $this->truncate_text( $text, 50 ) : '';
				$html .= '<li>';
				$html .= '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">' . esc_html__( 'HTTP 403 (blocked)', 'presswow-seo' ) . '</span> ';
				if ( '' !== $label ) {
					$html .= '"<strong>' . esc_html( $label ) . '</strong>" → ';
				}
				$html .= '<code>' . esc_html( $this->truncate_url( $item['url'] ) ) . '</code>';
				$html .= '</li>';
			}
			$html .= '</ul>';
			$html .= '<p><em>' . esc_html__( 'Some websites block automated requests. These links may still be accessible in a browser.', 'presswow-seo' ) . '</em></p>';
			$html .= '</div>';
		}

		if ( ! empty( $errors ) ) {
			$html .= '<div class="pwseo-audit__link-group">';
			$html .= '<strong>' . esc_html__( 'Unreachable links', 'presswow-seo' ) . '</strong>';
			$html .= '<ul class="pwseo-audit__link-list">';
			foreach ( $errors as $error_url ) {
				$text  = $link_texts[ $error_url ] ?? '';
				$label = '' !== $text ? $this->truncate_text( $text, 50 ) : '';
				$html .= '<li>';
				$html .= '<span class="pwseo-audit__badge pwseo-audit__badge--red">' . esc_html__( 'Error', 'presswow-seo' ) . '</span> ';
				if ( '' !== $label ) {
					$html .= '"<strong>' . esc_html( $label ) . '</strong>" → ';
				}
				$html .= '<code>' . esc_html( $this->truncate_url( $error_url ) ) . '</code>';
				$html .= '</li>';
			}
			$html .= '</ul></div>';
		}

		if ( ! empty( $redirects ) ) {
			$html .= '<div class="pwseo-audit__link-group">';
			$html .= '<strong>' . esc_html__( 'Redirected links', 'presswow-seo' ) . '</strong>';
			$html .= '<ul class="pwseo-audit__link-list">';
			foreach ( $redirects as $item ) {
				$text  = $link_texts[ $item['url'] ] ?? '';
				$label = '' !== $text ? $this->truncate_text( $text, 50 ) : '';
				$html .= '<li>';
				$html .= '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">HTTP ' . $item['status'] . '</span> ';
				if ( '' !== $label ) {
					$html .= '"<strong>' . esc_html( $label ) . '</strong>" → ';
				}
				$html .= '<code>' . esc_html( $this->truncate_url( $item['url'] ) ) . '</code>';
				$html .= '</li>';
			}
			$html .= '</ul></div>';
		}

		if ( ! empty( $ok ) ) {
			$html .= '<div class="pwseo-audit__link-group">';
			$html .= '<strong>' . esc_html__( 'Working links', 'presswow-seo' ) . '</strong>';
			$html .= '<ul class="pwseo-audit__link-list">';
			foreach ( $ok as $item ) {
				$text  = $link_texts[ $item['url'] ] ?? '';
				$label = '' !== $text ? $this->truncate_text( $text, 50 ) : '';
				$html .= '<li>';
				$html .= '<span class="pwseo-audit__badge pwseo-audit__badge--green">HTTP ' . $item['status'] . '</span> ';
				if ( '' !== $label ) {
					$html .= '"<strong>' . esc_html( $label ) . '</strong>" → ';
				}
				$html .= '<code>' . esc_html( $this->truncate_url( $item['url'] ) ) . '</code>';
				$html .= '</li>';
			}
			$html .= '</ul></div>';
		}

		if ( $total_found > $total ) {
			$html .= '<p><em>' . sprintf(
				/* translators: 1: checked link count, 2: total unique links found */
				esc_html__( 'Checked the first %1$d of %2$d unique links on this page.', 'presswow-seo' ),
				$total,
				$total_found
			) . '</em></p>';
		}

		// Determine status.
		if ( ! empty( $broken ) || ! empty( $errors ) ) {
			return new Audit_Result( Audit_Result::STATUS_RED, $html );
		}

		if ( ! empty( $redirects ) || ! empty( $blocked ) ) {
			return new Audit_Result( Audit_Result::STATUS_YELLOW, $html );
		}

		return new Audit_Result( Audit_Result::STATUS_GREEN, $html );
	}

	/**
	 * Resolve an href value to an absolute URL, or null if it should be skipped.
	 *
	 * @param string $href   Raw href attribute value.
	 * @param string $page   The page URL (for relative resolution).
	 * @param string $origin Scheme + host of the page.
	 * @return string|null Absolute URL or null to skip.
	 */
	private function resolve_href( string $href, string $page, string $origin ): ?string {
		$href = trim( $href );

		// Skip empty, fragment-only, and non-HTTP schemes.
		if ( '' === $href || '#' === $href[0] ) {
			return null;
		}

		foreach ( self::SKIP_SCHEMES as $scheme ) {
			if ( str_starts_with( $href, $scheme . ':' ) ) {
				return null;
			}
		}

		// Protocol-relative URL.
		if ( str_starts_with( $href, '//' ) ) {
			$parsed_scheme = wp_parse_url( $page, PHP_URL_SCHEME );
			$page_scheme   = is_string( $parsed_scheme ) ? $parsed_scheme : 'https';
			return $page_scheme . ':' . $href;
		}

		// Absolute URL.
		if ( preg_match( '#^https?://#i', $href ) ) {
			return $href;
		}

		// Root-relative URL.
		if ( '/' === $href[0] ) {
			return $origin . $href;
		}

		// Relative URL — resolve against the page path.
		$base = preg_replace( '#/[^/]*$#', '/', $page );
		return ( is_string( $base ) ? $base : trailingslashit( $origin ) ) . $href;
	}

	/**
	 * Truncate a URL for display.
	 *
	 * @param string $url URL to truncate.
	 * @return string Truncated URL.
	 */
	private function truncate_url( string $url ): string {
		if ( mb_strlen( $url ) <= 80 ) {
			return $url;
		}
		return mb_substr( $url, 0, 77 ) . '…';
	}

	/**
	 * Truncate text for display.
	 *
	 * @param string $text   Text to truncate.
	 * @param int    $length Max length.
	 * @return string Truncated text.
	 */
	private function truncate_text( string $text, int $length = 50 ): string {
		$collapsed = preg_replace( '/\s+/', ' ', $text );
		$text      = is_string( $collapsed ) ? $collapsed : $text;
		if ( mb_strlen( $text ) <= $length ) {
			return $text;
		}
		return mb_substr( $text, 0, $length - 1 ) . '…';
	}
}
