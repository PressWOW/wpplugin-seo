<?php
/**
 * Search engine visibility audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Robots_Txt_Parser;
use PressWOW\SEO\Audit\Url_Fetcher;

class Search_Visibility_Check extends Abstract_Audit_Check {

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
		$origin  = $this->url_origin( $url );
		$status  = Audit_Result::STATUS_GREEN;
		$details = array();

		// 1. Canonical tag.
		$canonical = $this->extract_canonical( $body );
		if ( null === $canonical || '' === $canonical ) {
			$status    = Audit_Result::STATUS_RED;
			$msg       = null === $canonical
			? esc_html__( 'No canonical URL found. Add a canonical link to prevent duplicate content issues.', 'presswow-seo' )
			: esc_html__( 'Canonical link tag found but the href is empty.', 'presswow-seo' );
			$details[] = $this->badge_line( 'red', 'canonical', $msg );
		} elseif ( untrailingslashit( $url ) === untrailingslashit( $canonical ) ) {
			/* translators: %s: canonical URL */
			$details[] = $this->badge_line( 'green', 'canonical', sprintf( esc_html__( 'Canonical URL: %s', 'presswow-seo' ), $this->code( $canonical ) ) );
		} else {
			$status = Audit_Result::worst( $status, Audit_Result::STATUS_YELLOW );
			/* translators: %s: canonical URL */
			$details[] = $this->badge_line( 'yellow', 'canonical', sprintf( esc_html__( 'Canonical URL differs from audited URL: %s — Search engines will index the canonical instead.', 'presswow-seo' ), $this->code( $canonical ) ) );
		}

		// 2. Meta robots tag.
		if ( preg_match( '/<meta\s+name=["\']robots["\']\s+content=["\']([^"\']*)["\']/', $body, $matches ) ) {
			$content    = strtolower( $matches[1] );
			$directives = array_values( array_filter( array( 'noindex', 'nofollow' ), static fn( string $d ): bool => str_contains( $content, $d ) ) );

			if ( array() !== $directives ) {
				$status = Audit_Result::STATUS_RED;
				/* translators: %s: robots directives */
				$details[] = $this->badge_line( 'red', 'meta robots', sprintf( esc_html__( 'Meta robots tag contains: %s', 'presswow-seo' ), $this->code( implode( ', ', $directives ) ) ) );
			} else {
				/* translators: %s: robots content */
				$details[] = $this->badge_line( 'green', 'meta robots', sprintf( esc_html__( 'Meta robots: %s', 'presswow-seo' ), $this->code( $matches[1] ) ) );
			}
		} else {
			$details[] = $this->badge_line( 'green', 'meta robots', esc_html__( 'No meta robots tag found (defaults to index, follow).', 'presswow-seo' ) );
		}

		// 3. X-Robots-Tag header.
		$x_robots = $headers['x-robots-tag'] ?? '';
		if ( '' !== $x_robots ) {
			$x_lower    = strtolower( $x_robots );
			$is_blocked = str_contains( $x_lower, 'noindex' ) || str_contains( $x_lower, 'nofollow' );
			if ( $is_blocked ) {
				$status = Audit_Result::STATUS_RED;
			}
			/* translators: %s: header value */
			$details[] = $this->badge_line( $is_blocked ? 'red' : 'green', 'X-Robots-Tag', sprintf( esc_html__( 'X-Robots-Tag header: %s', 'presswow-seo' ), $this->code( $x_robots ) ) );
		}

		// 4. Robots.txt analysis.
		$robots_result = $fetcher->fetch( $origin . '/robots.txt' );
		if ( ! is_wp_error( $robots_result ) && 200 === $robots_result['status_code'] ) {
			$url_path = wp_parse_url( $url )['path'] ?? '/';
			if ( ( new Robots_Txt_Parser( $robots_result['body'] ) )->is_blocked( $url_path ) ) {
				$status = Audit_Result::STATUS_RED;
				/* translators: %s: URL path */
				$details[] = $this->badge_line( 'red', 'robots.txt', sprintf( esc_html__( 'This URL path (%s) appears to be blocked by robots.txt.', 'presswow-seo' ), $this->code( $url_path ) ) );
			} else {
				$details[] = $this->badge_line( 'green', 'robots.txt', esc_html__( 'URL is not blocked by robots.txt.', 'presswow-seo' ) );
			}
		} elseif ( ! is_wp_error( $robots_result ) && 404 === $robots_result['status_code'] ) {
			$details[] = $this->badge_line( 'yellow', 'robots.txt', esc_html__( 'No robots.txt found (404). Consider adding one with a sitemap reference.', 'presswow-seo' ) );
		}

		// 5. Sitemap presence — crawl sitemaps for audited URL (and canonical if different).
		$sitemap_urls = Sitemap_Check::discover_sitemaps( $fetcher, $origin, false );
		$urls_to_find = array( $url );
		if ( null !== $canonical && '' !== $canonical && untrailingslashit( $canonical ) !== untrailingslashit( $url ) ) {
			$urls_to_find[] = $canonical;
		}

		$sitemap_result    = $this->find_url_in_sitemaps( $fetcher, $sitemap_urls, $urls_to_find );
		$audited_matches   = $sitemap_result['matches'][ $url ] ?? array();
		$canonical_matches = isset( $urls_to_find[1] ) ? ( $sitemap_result['matches'][ $urls_to_find[1] ] ?? array() ) : array();

		if ( array() !== $audited_matches ) {
			/* translators: 1: single sitemap URL; %d: number of sitemaps */
			$details[] = $this->render_sitemap_match( 'sitemap', $audited_matches, esc_html__( 'Page found in sitemap: %s', 'presswow-seo' ), esc_html__( 'Page found in %d sitemaps:', 'presswow-seo' ) );
		} elseif ( false === $sitemap_result['found_any'] ) {
			$status = Audit_Result::worst( $status, Audit_Result::STATUS_YELLOW );
			/* translators: %d: number of sitemaps checked */
			$details[] = $this->badge_line( 'yellow', 'sitemap', sprintf( esc_html__( 'Page not found in any sitemap (%d checked). Include it so search engines can discover it.', 'presswow-seo' ), $sitemap_result['checked'] ) );
		} elseif ( null === $sitemap_result['found_any'] ) {
			$status    = Audit_Result::worst( $status, Audit_Result::STATUS_YELLOW );
			$details[] = $this->badge_line( 'yellow', 'sitemap', esc_html__( 'No accessible sitemap found. A sitemap helps search engines discover your pages.', 'presswow-seo' ) );
		}

		if ( array() !== $canonical_matches ) {
			/* translators: 1: single sitemap URL; %d: number of sitemaps */
			$details[] = $this->render_sitemap_match( 'sitemap (canonical)', $canonical_matches, esc_html__( 'Canonical URL found in sitemap: %s', 'presswow-seo' ), esc_html__( 'Canonical URL found in %d sitemaps:', 'presswow-seo' ) );
		} elseif ( isset( $urls_to_find[1] ) ) {
			$msg_tpl = array() === $audited_matches
			/* translators: %s: canonical URL */
			? esc_html__( 'Canonical URL (%s) also not found in any sitemap.', 'presswow-seo' )
			/* translators: %s: canonical URL */
			: esc_html__( 'Canonical URL (%s) not found in any sitemap. The canonical should be listed.', 'presswow-seo' );
			$details[] = $this->badge_line( 'yellow', 'sitemap (canonical)', sprintf( $msg_tpl, $this->code( (string) $canonical ) ) );
		}

		$html = $this->detail_list( $details );
		if ( Audit_Result::STATUS_RED === $status ) {
			$html .= '<p>' . esc_html__( 'This page may not appear in search results due to the issues above.', 'presswow-seo' ) . '</p>';
		}

		return new Audit_Result( $status, $html );
	}

	/**
	 * @param array<int, string> $matches
	 */
	private function render_sitemap_match( string $badge, array $matches, string $single_tpl, string $multi_tpl ): string {
		if ( 1 === count( $matches ) ) {
			return $this->badge_line( 'green', $badge, sprintf( $single_tpl, $this->code( $matches[0] ) ) );
		}

		$items = array_map( fn( string $sm ): string => '<li>' . $this->code( $sm ) . '</li>', $matches );
		return $this->badge_line( 'green', $badge, sprintf( $multi_tpl, count( $matches ) ) . '<ul class="pwseo-audit__sub-list">' . implode( '', $items ) . '</ul>' );
	}

	private function extract_canonical( string $body ): ?string {
		if ( preg_match( '/<link\s[^>]*rel=["\']canonical["\'][^>]*>/i', $body, $tag_match )
			&& preg_match( '/href=["\']([^"\']*)["\']/', $tag_match[0], $href_match )
		) {
			return trim( $href_match[1] );
		}
		return null;
	}

	/**
	 * @param array<int, string> $sitemap_urls
	 * @param array<int, string> $target_urls
	 * @return array{found_any: bool|null, matches: array<string, array<int, string>>, checked: int}
	 */
	private function find_url_in_sitemaps( Url_Fetcher $fetcher, array $sitemap_urls, array $target_urls ): array {
		$normalized_targets = array_combine( $target_urls, array_map( 'untrailingslashit', $target_urls ) );
		$matches            = array_fill_keys( $target_urls, array() );
		$queue              = $sitemap_urls;
		$checked            = 0;
		$any_accessible     = false;

		while ( array() !== $queue && $checked < self::MAX_SITEMAP_FETCHES ) {
			$sitemap_url = array_shift( $queue );
			$result      = $fetcher->fetch( $sitemap_url );
			++$checked;

			if ( is_wp_error( $result ) || 200 !== $result['status_code'] ) {
				continue;
			}

			$any_accessible = true;
			$xml_body       = $result['body'];

			if ( str_contains( $xml_body, '<sitemapindex' ) ) {
				if ( preg_match_all( '/<sitemap[^>]*>\s*<loc>\s*(.*?)\s*<\/loc>/is', $xml_body, $loc_matches ) ) {
					foreach ( $loc_matches[1] as $sub_sitemap ) {
						$queue[] = trim( html_entity_decode( $sub_sitemap, ENT_QUOTES, 'UTF-8' ) );
					}
				}
				continue;
			}

			preg_match_all( '/<url[^>]*>\s*<loc>\s*(.*?)\s*<\/loc>/is', $xml_body, $loc_matches );
			foreach ( $loc_matches[1] as $loc ) {
				$loc_norm = untrailingslashit( trim( html_entity_decode( $loc, ENT_QUOTES, 'UTF-8' ) ) );
				foreach ( $normalized_targets as $original => $norm ) {
					if ( $loc_norm === $norm && ! in_array( $sitemap_url, $matches[ $original ], true ) ) {
						$matches[ $original ][] = $sitemap_url;
					}
				}
			}
		}

		return array(
			'found_any' => $any_accessible ? array() !== array_filter( $matches ) : null,
			'matches'   => $matches,
			'checked'   => $checked,
		);
	}
}
