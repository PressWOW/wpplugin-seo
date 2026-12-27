<?php
/**
 * Search engine visibility audit check.
 *
 * Combines canonical tag, robots meta tags, X-Robots-Tag header, robots.txt,
 * and sitemap presence analysis.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Checks whether the page is visible to search engines.
 */
class Search_Visibility_Check implements Audit_Check_Interface {

	/**
	 * Maximum number of sub-sitemaps to fetch when searching for the URL.
	 */
	private const MAX_SITEMAP_FETCHES = 20;

	public function get_id(): string {
		return 'search-visibility';
	}

	public function get_category(): string {
		return 'technical';
	}

	public function get_name(): string {
		return __( 'Search Engine Visibility', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Checks canonical tag, meta robots, X-Robots-Tag, robots.txt, and sitemap presence.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body    = $fetcher->get_body( $url );
		$headers = $fetcher->get_headers( $url );
		$parsed  = wp_parse_url( $url );
		$origin  = ( $parsed['scheme'] ?? 'https' ) . '://' . ( $parsed['host'] ?? '' );
		$issues  = array();
		$details = array();

		// 1. Canonical tag.
		$canonical = $this->extract_canonical( $body );

		if ( null === $canonical ) {
			$issues[]  = 'no-canonical';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">canonical</span> '
			. esc_html__( 'No canonical URL found. Add a canonical link to prevent duplicate content issues.', 'presswow-seo' );
		} elseif ( '' === $canonical ) {
			$issues[]  = 'empty-canonical';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">canonical</span> '
			. esc_html__( 'Canonical link tag found but the href is empty.', 'presswow-seo' );
		} else {
			$normalized_url       = untrailingslashit( $url );
			$normalized_canonical = untrailingslashit( $canonical );

			if ( $normalized_url === $normalized_canonical ) {
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">canonical</span> '
				. sprintf(
						/* translators: %s: canonical URL */
					esc_html__( 'Canonical URL: %s', 'presswow-seo' ),
					'<code>' . esc_html( $canonical ) . '</code>'
				);
			} else {
				$issues[]  = 'canonical-mismatch';
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">canonical</span> '
				. sprintf(
						/* translators: %s: canonical URL */
					esc_html__( 'Canonical URL differs from audited URL: %s — Search engines will index the canonical instead.', 'presswow-seo' ),
					'<code>' . esc_html( $canonical ) . '</code>'
				);
			}
		}

		// 2. Meta robots tag.
		if ( preg_match( '/<meta\s+name=["\']robots["\']\s+content=["\']([^"\']*)["\']/', $body, $matches ) ) {
			$content = strtolower( $matches[1] );

			$has_noindex  = str_contains( $content, 'noindex' );
			$has_nofollow = str_contains( $content, 'nofollow' );

			if ( $has_noindex || $has_nofollow ) {
				$directives = array();
				if ( $has_noindex ) {
					$directives[] = 'noindex';
				}
				if ( $has_nofollow ) {
					$directives[] = 'nofollow';
				}

				$issues[]  = 'meta-robots';
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">meta robots</span> '
				. sprintf(
						/* translators: %s: robots directives */
					esc_html__( 'Meta robots tag contains: %s', 'presswow-seo' ),
					'<code>' . esc_html( implode( ', ', $directives ) ) . '</code>'
				);
			} else {
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">meta robots</span> '
				. sprintf(
						/* translators: %s: robots content */
					esc_html__( 'Meta robots: %s', 'presswow-seo' ),
					'<code>' . esc_html( $matches[1] ) . '</code>'
				);
			}
		} else {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">meta robots</span> '
			. esc_html__( 'No meta robots tag found (defaults to index, follow).', 'presswow-seo' );
		}

		// 3. X-Robots-Tag header.
		$x_robots = $headers['x-robots-tag'] ?? '';

		if ( '' !== $x_robots ) {
			$x_robots_lower = strtolower( $x_robots );

			if ( str_contains( $x_robots_lower, 'noindex' ) || str_contains( $x_robots_lower, 'nofollow' ) ) {
				$issues[]  = 'x-robots';
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">X-Robots-Tag</span> '
				. sprintf(
						/* translators: %s: header value */
					esc_html__( 'X-Robots-Tag header: %s', 'presswow-seo' ),
					'<code>' . esc_html( $x_robots ) . '</code>'
				);
			} else {
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">X-Robots-Tag</span> '
				. sprintf(
						/* translators: %s: header value */
					esc_html__( 'X-Robots-Tag header: %s', 'presswow-seo' ),
					'<code>' . esc_html( $x_robots ) . '</code>'
				);
			}
		}

		// 4. Robots.txt analysis.
		$robots_url    = $origin . '/robots.txt';
		$robots_result = $fetcher->fetch( $robots_url );
		$sitemap_urls  = array();

		if ( ! is_wp_error( $robots_result ) && 200 === $robots_result['status_code'] ) {
			$robots_body = $robots_result['body'];
			$url_path    = $parsed['path'] ?? '/';

			$blocked = $this->is_blocked_by_robots_txt( $robots_body, $url_path );

			if ( $blocked ) {
				$issues[]  = 'robots-txt';
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">robots.txt</span> '
				. sprintf(
						/* translators: %s: URL path */
					esc_html__( 'This URL path (%s) appears to be blocked by robots.txt.', 'presswow-seo' ),
					'<code>' . esc_html( $url_path ) . '</code>'
				);
			} else {
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">robots.txt</span> '
				. esc_html__( 'URL is not blocked by robots.txt.', 'presswow-seo' );
			}

			// Collect sitemap URLs declared in robots.txt.
			if ( preg_match_all( '/^Sitemap:\s*(.+)$/im', $robots_body, $sitemap_matches ) ) {
				$sitemap_urls = array_map( 'trim', $sitemap_matches[1] );
			}
		} elseif ( ! is_wp_error( $robots_result ) && 404 === $robots_result['status_code'] ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">robots.txt</span> '
			. esc_html__( 'No robots.txt found (404). Consider adding one with a sitemap reference.', 'presswow-seo' );
		}

		// Fall back to default sitemap location if none declared.
		if ( empty( $sitemap_urls ) ) {
			$sitemap_urls = array( $origin . '/sitemap.xml' );
		}

		// 5. Sitemap presence — crawl sitemaps to find the audited URL (and canonical if different).
		$urls_to_find = array( $url );
		if ( null !== $canonical && '' !== $canonical && untrailingslashit( $canonical ) !== untrailingslashit( $url ) ) {
			$urls_to_find[] = $canonical;
		}

		$sitemap_result = $this->find_url_in_sitemaps( $fetcher, $sitemap_urls, $urls_to_find );

		$audited_matches   = $sitemap_result['matches'][ $url ] ?? array();
		$canonical_matches = array();
		if ( isset( $urls_to_find[1] ) ) {
			$canonical_matches = $sitemap_result['matches'][ $urls_to_find[1] ] ?? array();
		}

		if ( ! empty( $audited_matches ) ) {
			if ( 1 === count( $audited_matches ) ) {
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">sitemap</span> '
				. sprintf(
						/* translators: %s: sitemap URL */
					esc_html__( 'Page found in sitemap: %s', 'presswow-seo' ),
					'<code>' . esc_html( $audited_matches[0] ) . '</code>'
				);
			} else {
				$list = '';
				foreach ( $audited_matches as $sm ) {
					$list .= '<li><code>' . esc_html( $sm ) . '</code></li>';
				}
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">sitemap</span> '
				. sprintf(
						/* translators: %d: number of sitemaps */
					esc_html__( 'Page found in %d sitemaps:', 'presswow-seo' ),
					count( $audited_matches )
				)
				. '<ul class="pwseo-audit__sub-list">' . $list . '</ul>';
			}
		} elseif ( false === $sitemap_result['found_any'] ) {
			$issues[]  = 'not-in-sitemap';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">sitemap</span> '
			. sprintf(
					/* translators: %d: number of sitemaps checked */
				esc_html__( 'Page not found in any sitemap (%d checked). Include it so search engines can discover it.', 'presswow-seo' ),
				$sitemap_result['checked']
			);
		} elseif ( null === $sitemap_result['found_any'] ) {
			$issues[]  = 'no-sitemap';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">sitemap</span> '
			. esc_html__( 'No accessible sitemap found. A sitemap helps search engines discover your pages.', 'presswow-seo' );
		}

		// Canonical URL sitemap presence (only when canonical differs).
		if ( ! empty( $canonical_matches ) ) {
			if ( 1 === count( $canonical_matches ) ) {
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">sitemap (canonical)</span> '
				. sprintf(
						/* translators: %s: sitemap URL */
					esc_html__( 'Canonical URL found in sitemap: %s', 'presswow-seo' ),
					'<code>' . esc_html( $canonical_matches[0] ) . '</code>'
				);
			} else {
				$list = '';
				foreach ( $canonical_matches as $sm ) {
					$list .= '<li><code>' . esc_html( $sm ) . '</code></li>';
				}
				$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">sitemap (canonical)</span> '
				. sprintf(
						/* translators: %d: number of sitemaps */
					esc_html__( 'Canonical URL found in %d sitemaps:', 'presswow-seo' ),
					count( $canonical_matches )
				)
				. '<ul class="pwseo-audit__sub-list">' . $list . '</ul>';
			}
		} elseif ( isset( $urls_to_find[1] ) && empty( $audited_matches ) ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">sitemap (canonical)</span> '
			. sprintf(
					/* translators: %s: canonical URL */
				esc_html__( 'Canonical URL (%s) also not found in any sitemap.', 'presswow-seo' ),
				'<code>' . esc_html( $canonical ) . '</code>'
			);
		} elseif ( isset( $urls_to_find[1] ) ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">sitemap (canonical)</span> '
			. sprintf(
					/* translators: %s: canonical URL */
				esc_html__( 'Canonical URL (%s) not found in any sitemap. The canonical should be listed.', 'presswow-seo' ),
				'<code>' . esc_html( $canonical ) . '</code>'
			);
		}

		// Build output HTML.
		$html = '<ul class="pwseo-audit__detail-list">';
		foreach ( $details as $detail ) {
			$html .= '<li>' . $detail . '</li>';
		}
		$html .= '</ul>';

		// Determine status — critical blockers first.
		$has_blocker = in_array( 'meta-robots', $issues, true )
		|| in_array( 'x-robots', $issues, true )
		|| in_array( 'robots-txt', $issues, true )
		|| in_array( 'no-canonical', $issues, true )
		|| in_array( 'empty-canonical', $issues, true );

		if ( $has_blocker ) {
			$html .= '<p>' . esc_html__( 'This page may not appear in search results due to the issues above.', 'presswow-seo' ) . '</p>';
			return new Audit_Result( Audit_Result::STATUS_RED, $html );
		}

		if ( ! empty( $issues ) ) {
			return new Audit_Result( Audit_Result::STATUS_YELLOW, $html );
		}

		return new Audit_Result( Audit_Result::STATUS_GREEN, $html );
	}

	/**
	 * Extract the canonical URL from HTML.
	 *
	 * @param string $body HTML body.
	 * @return string|null Canonical URL, empty string if tag exists but empty, null if absent.
	 */
	private function extract_canonical( string $body ): ?string {
		// Find <link> tag with rel="canonical" and extract href — attribute order independent.
		if ( preg_match( '/<link\s[^>]*rel=["\']canonical["\'][^>]*>/i', $body, $tag_match ) ) {
			if ( preg_match( '/href=["\']([^"\']*)["\']/', $tag_match[0], $href_match ) ) {
				return trim( $href_match[1] );
			}
		}

		return null;
	}

	/**
	 * Search for one or more URLs across sitemaps, following sitemap index files.
	 *
	 * Returns all sitemaps in which each target URL appears.
	 *
	 * @param Url_Fetcher    $fetcher      URL fetcher.
	 * @param array<string>  $sitemap_urls Root sitemap URLs to start from.
	 * @param array<string>  $target_urls  The URLs to search for.
	 * @return array{found_any: bool|null, matches: array<string, array<string>>, checked: int}
	 */
	private function find_url_in_sitemaps( Url_Fetcher $fetcher, array $sitemap_urls, array $target_urls ): array {
		// Normalize targets for comparison.
		$normalized_targets = array();
		foreach ( $target_urls as $t ) {
			$normalized_targets[ $t ] = untrailingslashit( $t );
		}

		$matches        = array_fill_keys( $target_urls, array() );
		$queue          = $sitemap_urls;
		$checked        = 0;
		$any_accessible = false;

		while ( ! empty( $queue ) && $checked < self::MAX_SITEMAP_FETCHES ) {
			$sitemap_url = array_shift( $queue );
			$result      = $fetcher->fetch( $sitemap_url );
			++$checked;

			if ( is_wp_error( $result ) || 200 !== $result['status_code'] ) {
				continue;
			}

			$any_accessible = true;
			$xml_body       = $result['body'];

			// Sitemap index → queue child sitemaps.
			if ( str_contains( $xml_body, '<sitemapindex' ) ) {
				preg_match_all( '/<sitemap[^>]*>\s*<loc>\s*(.*?)\s*<\/loc>/is', $xml_body, $loc_matches );

				if ( ! empty( $loc_matches[1] ) ) {
					foreach ( $loc_matches[1] as $sub_sitemap ) {
						$queue[] = trim( html_entity_decode( $sub_sitemap, ENT_QUOTES, 'UTF-8' ) );
					}
				}
				continue;
			}

			// Regular sitemap — check all <url><loc> entries.
			preg_match_all( '/<url[^>]*>\s*<loc>\s*(.*?)\s*<\/loc>/is', $xml_body, $loc_matches );

			foreach ( $loc_matches[1] as $loc ) {
				$loc_normalized = untrailingslashit( trim( html_entity_decode( $loc, ENT_QUOTES, 'UTF-8' ) ) );

				foreach ( $normalized_targets as $original => $norm ) {
					if ( $loc_normalized === $norm ) {
						// Only add each sitemap once per target.
						if ( ! in_array( $sitemap_url, $matches[ $original ], true ) ) {
							$matches[ $original ][] = $sitemap_url;
						}
					}
				}
			}
		}

		return array(
			'found_any' => $any_accessible ? ! empty( array_filter( $matches ) ) : null,
			'matches'   => $matches,
			'checked'   => $checked,
		);
	}

	/**
	 * Simple robots.txt parser — checks if a URL path is blocked for common user-agents.
	 *
	 * @param string $robots_txt Full robots.txt content.
	 * @param string $path       URL path to check.
	 * @return bool True if the path is disallowed.
	 */
	private function is_blocked_by_robots_txt( string $robots_txt, string $path ): bool {
		$lines         = explode( "\n", $robots_txt );
		$applies       = false;
		$is_disallowed = false;
		$is_allowed    = false;

		foreach ( $lines as $line ) {
			$line = trim( $line );

			// Strip comments.
			$comment_pos = strpos( $line, '#' );
			if ( false !== $comment_pos ) {
				$line = trim( substr( $line, 0, $comment_pos ) );
			}

			if ( '' === $line ) {
				continue;
			}

			if ( preg_match( '/^User-agent:\s*(.+)$/i', $line, $ua_match ) ) {
				$agent   = trim( $ua_match[1] );
				$applies = ( '*' === $agent || 'Googlebot' === $agent );
				continue;
			}

			if ( ! $applies ) {
				continue;
			}

			if ( preg_match( '/^Disallow:\s*(.+)$/i', $line, $d_match ) ) {
				$pattern = trim( $d_match[1] );
				if ( '' !== $pattern && str_starts_with( $path, $pattern ) ) {
					$is_disallowed = true;
				}
			}

			if ( preg_match( '/^Allow:\s*(.+)$/i', $line, $a_match ) ) {
				$pattern = trim( $a_match[1] );
				if ( '' !== $pattern && str_starts_with( $path, $pattern ) ) {
					$is_allowed = true;
				}
			}
		}

		// Allow takes precedence over Disallow when both match.
		if ( $is_allowed ) {
			return false;
		}

		return $is_disallowed;
	}
}
