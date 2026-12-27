<?php
/**
 * Sitemap audit check.
 *
 * Discovers and validates all XML sitemaps for the audited site.
 *
 * Sub-tests:
 * 1. Sitemap accessibility (HTTP status)
 * 2. XML syntax errors
 * 3. File size (>10 MB warning)
 * 4. URL count (>10 000 per sitemap)
 * 5. Wrong format (not valid sitemap XML)
 * 6. URLs out of scope (different domain)
 * 7. Noindex pages listed in sitemap (sampled)
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Validates XML sitemaps referenced by the audited site.
 *
 * @phpstan-type SitemapResult array{url: string, status: string, issues: array<int, string>, info: array<int, string>, url_count: int, size: int, children: array<int, string>, sample_urls: array<int, string>, is_index: bool, contains_audited_url: bool}
 * @phpstan-type NoindexResult array{url: string, reason: string}
 */
class Sitemap_Check implements Audit_Check_Interface {

	/**
	 * Max sitemap file size in bytes (10 MB per Google spec).
	 */
	private const MAX_SIZE_BYTES = 10 * 1024 * 1024;

	/**
	 * Max URLs per sitemap (50 000 per spec, but flag at 10 000 as warning).
	 */
	private const WARN_URL_COUNT = 10000;

	/**
	 * Max number of sitemap URLs to sample for noindex checks.
	 */
	private const NOINDEX_SAMPLE_SIZE = 10;

	/**
	 * Max child sitemaps to process from a sitemap index.
	 */
	private const MAX_CHILD_SITEMAPS = 50;

	public function get_id(): string {
		return 'sitemap';
	}

	public function get_category(): string {
		return 'technical';
	}

	public function get_name(): string {
		return __( 'Sitemap', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Discovers and validates XML sitemaps for accessibility, syntax, size, URL count, scope, and noindex pages.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$parsed  = wp_parse_url( $url );
		$scheme  = $parsed['scheme'] ?? 'https';
		$host    = $parsed['host'] ?? '';
		$base    = $scheme . '://' . $host;
		$issues  = array();
		$passes  = array();
		$details = array();

		// 1. Discover sitemaps from robots.txt + fallback.
		$sitemap_urls = $this->discover_sitemaps( $fetcher, $base );

		if ( 0 === count( $sitemap_urls ) ) {
			$html  = '<p class="pwseo-sitemap__no-sitemap">';
			$html .= esc_html__( 'No sitemap found. Checked robots.txt and /sitemap.xml.', 'presswow-seo' );
			$html .= '</p>';
			$html .= '<p>' . esc_html__( 'A sitemap helps search engines discover and index your pages efficiently.', 'presswow-seo' ) . '</p>';
			return new Audit_Result( Audit_Result::STATUS_RED, $html );
		}

		// Track all discovered sitemaps (index + children).
		$all_sitemaps = array();

		foreach ( $sitemap_urls as $sitemap_url ) {
			$result         = $this->validate_sitemap( $fetcher, $sitemap_url, $base, $url );
			$all_sitemaps[] = $result;

			// If this is a sitemap index, also validate children (up to limit).
			if ( ! empty( $result['children'] ) ) {
				$child_count = 0;
				foreach ( $result['children'] as $child_url ) {
					if ( $child_count >= self::MAX_CHILD_SITEMAPS ) {
						break;
					}
					$child_result   = $this->validate_sitemap( $fetcher, $child_url, $base, $url );
					$all_sitemaps[] = $child_result;
					++$child_count;
				}
			}
		}

		// 7. Sample URLs from sitemaps for noindex check.
		$noindex_results = $this->check_noindex_urls( $fetcher, $all_sitemaps );

		// Build output HTML.
		$html = $this->render_results( $all_sitemaps, $noindex_results, $base, $url );

		// Determine overall status.
		$status = $this->determine_status( $all_sitemaps, $noindex_results );

		return new Audit_Result( $status, $html );
	}

	/**
	 * Discover sitemap URLs from robots.txt and common fallback location.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $base    Site base URL (scheme://host).
	 * @return array<int, string> Sitemap URLs.
	 */
	private function discover_sitemaps( Url_Fetcher $fetcher, string $base ): array {
		$sitemaps = array();

		// Check robots.txt for Sitemap directives.
		$robots_url  = $base . '/robots.txt';
		$robots_body = $fetcher->get_body( $robots_url );

		if ( '' !== $robots_body ) {
			if ( preg_match_all( '/^Sitemap:\s*(.+)$/im', $robots_body, $matches ) ) {
				foreach ( $matches[1] as $sitemap_url ) {
					$sitemap_url = trim( $sitemap_url );
					if ( '' !== $sitemap_url ) {
						$sitemaps[] = $sitemap_url;
					}
				}
			}
		}

		// Fallback: try /sitemap.xml if not already discovered.
		$default_sitemap = $base . '/sitemap.xml';
		$already_found   = false;

		foreach ( $sitemaps as $s ) {
			if ( strtolower( $s ) === strtolower( $default_sitemap ) ) {
				$already_found = true;
				break;
			}
		}

		if ( ! $already_found ) {
			$status = $fetcher->head_status( $default_sitemap );
			if ( $status >= 200 && $status < 300 ) {
				$sitemaps[] = $default_sitemap;
			}
		}

		return $sitemaps;
	}

	/**
	 * Validate a single sitemap URL.
	 *
	 * @param Url_Fetcher $fetcher     URL fetcher.
	 * @param string      $sitemap_url Sitemap URL.
	 * @param string      $base        Site base URL for scope checks.
	 * @param string      $audited_url The page URL being audited.
	 * @return SitemapResult
	 */
	private function validate_sitemap( Url_Fetcher $fetcher, string $sitemap_url, string $base, string $audited_url = '' ): array {
		$result = array(
			'url'                  => $sitemap_url,
			'status'               => 'green',
			'issues'               => array(),
			'info'                 => array(),
			'url_count'            => 0,
			'size'                 => 0,
			'children'             => array(),
			'sample_urls'          => array(),
			'is_index'             => false,
			'contains_audited_url' => false,
		);

		// Test 1: Accessibility.
		$head = $fetcher->head_headers( $sitemap_url );

		if ( 0 === $head['status'] || $head['status'] >= 400 ) {
			$result['status']   = 'red';
			$result['issues'][] = sprintf(
				/* translators: %d: HTTP status code */
				__( 'Sitemap not accessible (HTTP %d).', 'presswow-seo' ),
				$head['status']
			);
			return $result;
		}

		// Test 3: File size from Content-Length header.
		if ( isset( $head['headers']['content-length'] ) ) {
			$result['size'] = (int) $head['headers']['content-length'];
		}

		// Fetch the body for content-based tests.
		$body = $fetcher->get_body( $sitemap_url );

		if ( '' === $body ) {
			$result['status']   = 'red';
			$result['issues'][] = __( 'Sitemap body is empty.', 'presswow-seo' );
			return $result;
		}

		// Recalculate size from actual body if header was missing.
		if ( 0 === $result['size'] ) {
			$result['size'] = strlen( $body );
		}

		if ( $result['size'] > self::MAX_SIZE_BYTES ) {
			$result['status']   = 'red';
			$result['issues'][] = sprintf(
				/* translators: %s: file size */
				__( 'Sitemap exceeds 10 MB limit (%s).', 'presswow-seo' ),
				$this->format_size( $result['size'] )
			);
		}

		// Test 2 & 5: XML syntax and format validation.
		libxml_use_internal_errors( true );
		$xml        = simplexml_load_string( $body );
		$xml_errors = libxml_get_errors();
		libxml_clear_errors();

		if ( false === $xml ) {
			$result['status'] = 'red';

			// Check if it's HTML instead of XML.
			if ( preg_match( '/<html[\s>]/i', $body ) ) {
				$result['issues'][] = __( 'URL returns HTML instead of XML. This is not a valid sitemap.', 'presswow-seo' );
			} else {
				$error_messages = array();
				foreach ( array_slice( $xml_errors, 0, 3 ) as $error ) {
					$error_messages[] = sprintf(
						/* translators: 1: line number, 2: error message */
						__( 'Line %1$d: %2$s', 'presswow-seo' ),
						$error->line,
						trim( $error->message )
					);
				}
				$result['issues'][] = __( 'XML syntax error(s):', 'presswow-seo' ) . ' ' . implode( '; ', $error_messages );
			}

			return $result;
		}

		// Register namespaces.
		$namespaces = $xml->getNamespaces( true );

		// Determine sitemap type.
		$root_name = $xml->getName();

		if ( 'sitemapindex' === $root_name ) {
			// Sitemap index file.
			$result['is_index'] = true;

			$ns = $namespaces[''] ?? 'http://www.sitemaps.org/schemas/sitemap/0.9';
			$xml->registerXPathNamespace( 'sm', $ns );
			$sitemap_nodes = $xml->xpath( '//sm:sitemap/sm:loc' );
			if ( empty( $sitemap_nodes ) ) {
				$sitemap_nodes = $xml->xpath( '//sitemap/loc' );
			}
			if ( ! is_array( $sitemap_nodes ) ) {
				$sitemap_nodes = array();
			}

			foreach ( $sitemap_nodes as $node ) {
				$result['children'][] = trim( (string) $node );
			}

			$result['url_count'] = count( $result['children'] );
			$result['info'][]    = sprintf(
				/* translators: %d: number of child sitemaps */
				__( 'Sitemap index with %d child sitemap(s).', 'presswow-seo' ),
				$result['url_count']
			);

		} elseif ( 'urlset' === $root_name ) {
			// Regular URL sitemap.
			$ns = $namespaces[''] ?? 'http://www.sitemaps.org/schemas/sitemap/0.9';
			$xml->registerXPathNamespace( 'sm', $ns );
			$url_nodes = $xml->xpath( '//sm:url/sm:loc' );
			if ( empty( $url_nodes ) ) {
				$url_nodes = $xml->xpath( '//url/loc' );
			}
			if ( ! is_array( $url_nodes ) ) {
				$url_nodes = array();
			}

			$urls             = array();
			$out_of_scope     = array();
			$base_host        = strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) );
			$normalised_audit = ( '' !== $audited_url )
			? untrailingslashit( strtolower( $audited_url ) )
			: '';

			foreach ( $url_nodes as $node ) {
				$page_url = trim( (string) $node );
				$urls[]   = $page_url;

				// Check if this sitemap contains the audited URL.
				if ( '' !== $normalised_audit && ! $result['contains_audited_url'] ) {
					if ( untrailingslashit( strtolower( $page_url ) ) === $normalised_audit ) {
						$result['contains_audited_url'] = true;
					}
				}

				$page_host = strtolower( (string) wp_parse_url( $page_url, PHP_URL_HOST ) );

				// Test 6: URLs out of scope.
				if ( '' !== $page_host && $page_host !== $base_host ) {
					// Allow www vs non-www variants.
					$stripped_base = preg_replace( '/^www\./i', '', $base_host ) ?? $base_host;
					$stripped_page = preg_replace( '/^www\./i', '', $page_host ) ?? $page_host;
					if ( $stripped_base !== $stripped_page ) {
						$out_of_scope[] = $page_url;
					}
				}
			}

			$result['url_count'] = count( $urls );

			// Test 4: URL count warning.
			if ( $result['url_count'] > self::WARN_URL_COUNT ) {
				if ( 'green' === $result['status'] ) {
					$result['status'] = 'yellow';
				}
				$result['issues'][] = sprintf(
					/* translators: %s: number of URLs */
					__( 'Sitemap contains %s URLs. Consider splitting into smaller sitemaps (max 50,000 per spec, but 10,000 is recommended).', 'presswow-seo' ),
					number_format( $result['url_count'] )
				);
			}

			// Test 6: Out-of-scope URLs.
			if ( ! empty( $out_of_scope ) ) {
				if ( 'green' === $result['status'] ) {
					$result['status'] = 'yellow';
				}
				$result['issues'][] = sprintf(
					/* translators: %d: number of out-of-scope URLs */
					__( '%d URL(s) point to a different domain than the sitemap\'s site.', 'presswow-seo' ),
					count( $out_of_scope )
				);
				// Show up to 5 examples.
				$examples = array_slice( $out_of_scope, 0, 5 );
				foreach ( $examples as $ex ) {
					$result['issues'][] = '  → ' . $ex;
				}
			}

			// Collect sample URLs for noindex testing.
			if ( ! empty( $urls ) ) {
				if ( count( $urls ) <= self::NOINDEX_SAMPLE_SIZE ) {
					$result['sample_urls'] = $urls;
				} else {
					// Take evenly distributed samples.
					$step = (int) floor( count( $urls ) / self::NOINDEX_SAMPLE_SIZE );
					for ( $i = 0; $i < self::NOINDEX_SAMPLE_SIZE; $i++ ) {
						$result['sample_urls'][] = $urls[ $i * $step ];
					}
				}
			}
		} else {
			// Test 5: Wrong format.
			$result['status']   = 'red';
			$result['issues'][] = sprintf(
				/* translators: %s: root element name */
				__( 'Invalid sitemap format. Root element is <%s>, expected <urlset> or <sitemapindex>.', 'presswow-seo' ),
				$root_name
			);
		}

		return $result;
	}

	/**
	 * Sample URLs from sitemaps and check for noindex directives.
	 *
	 * @param Url_Fetcher $fetcher      URL fetcher.
	 * @param array<int, SitemapResult> $all_sitemaps All validated sitemap results.
	 * @return array<int, NoindexResult> Noindex pages found.
	 */
	private function check_noindex_urls( Url_Fetcher $fetcher, array $all_sitemaps ): array {
		$noindex = array();
		$checked = 0;

		foreach ( $all_sitemaps as $sitemap ) {
			if ( empty( $sitemap['sample_urls'] ) ) {
				continue;
			}

			foreach ( $sitemap['sample_urls'] as $page_url ) {
				if ( $checked >= self::NOINDEX_SAMPLE_SIZE ) {
					break 2;
				}

				$head = $fetcher->head_headers( $page_url );

				// Check X-Robots-Tag header.
				if ( isset( $head['headers']['x-robots-tag'] ) ) {
					$x_robots = strtolower( $head['headers']['x-robots-tag'] );
					if ( str_contains( $x_robots, 'noindex' ) ) {
						$noindex[] = array(
							'url'    => $page_url,
							'reason' => 'X-Robots-Tag: ' . $head['headers']['x-robots-tag'],
						);
						++$checked;
						continue;
					}
				}

				// Fetch the page body to check meta robots.
				$body = $fetcher->get_body( $page_url );
				if ( '' !== $body ) {
					if ( preg_match( '/<meta\s+name=["\']robots["\']\s+content=["\']([^"\']*)["\'][\s\/]*>/is', $body, $m ) ) {
						$content = strtolower( $m[1] );
						if ( str_contains( $content, 'noindex' ) ) {
							$noindex[] = array(
								'url'    => $page_url,
								'reason' => 'meta robots: ' . $m[1],
							);
						}
					}
				}

				++$checked;
			}
		}

		return $noindex;
	}

	/**
	 * Determine overall check status.
	 *
	 * @param array<int, SitemapResult> $all_sitemaps    Validated sitemap results.
	 * @param array<int, NoindexResult> $noindex_results Noindex pages found.
	 * @return string Status constant.
	 */
	private function determine_status( array $all_sitemaps, array $noindex_results ): string {
		$has_red    = false;
		$has_yellow = false;

		foreach ( $all_sitemaps as $sitemap ) {
			if ( 'red' === $sitemap['status'] ) {
				$has_red = true;
			} elseif ( 'yellow' === $sitemap['status'] ) {
				$has_yellow = true;
			}
		}

		if ( ! empty( $noindex_results ) ) {
			$has_yellow = true;
		}

		if ( $has_red ) {
			return Audit_Result::STATUS_RED;
		}
		if ( $has_yellow ) {
			return Audit_Result::STATUS_YELLOW;
		}
		return Audit_Result::STATUS_GREEN;
	}

	/**
	 * Render the full results HTML.
	 *
	 * @param array<int, SitemapResult> $all_sitemaps    Validated sitemap results.
	 * @param array<int, NoindexResult> $noindex_results Noindex pages found.
	 * @param string $base            Site base URL.
	 * @param string $audited_url     The page URL being audited.
	 * @return string HTML.
	 */
	private function render_results( array $all_sitemaps, array $noindex_results, string $base, string $audited_url = '' ): string {
		$html = '';

		// Summary.
		$total_urls     = 0;
		$total_sitemaps = 0;
		$index_count    = 0;

		foreach ( $all_sitemaps as $sitemap ) {
			++$total_sitemaps;
			if ( $sitemap['is_index'] ) {
				++$index_count;
			} else {
				$total_urls += $sitemap['url_count'];
			}
		}

		$html .= '<div class="pwseo-sitemap-summary">';
		$html .= '<strong>' . esc_html(
			sprintf(
			/* translators: 1: number of sitemaps, 2: total URLs */
				__( '%1$d sitemap(s) found, %2$s URL(s) total', 'presswow-seo' ),
				$total_sitemaps,
				number_format( $total_urls )
			)
		) . '</strong>';
		$html .= '</div>';

		// Audited URL presence check.
		if ( '' !== $audited_url ) {
			$found_in_sitemap = '';

			foreach ( $all_sitemaps as $sitemap ) {
				if ( ! empty( $sitemap['contains_audited_url'] ) ) {
					$found_in_sitemap = basename( (string) wp_parse_url( $sitemap['url'], PHP_URL_PATH ) );
					break;
				}
			}

			$html .= '<div class="pwseo-sitemap-audit-url">';
			if ( '' !== $found_in_sitemap ) {
				$html .= '<span class="pwseo-sitemap-badge pwseo-sitemap-badge--green">&#10003;</span> ';
				$html .= esc_html(
					sprintf(
					/* translators: %s: sitemap filename */
						__( 'This page is listed in %s', 'presswow-seo' ),
						$found_in_sitemap
					)
				);
			} else {
				$html .= '<span class="pwseo-sitemap-badge pwseo-sitemap-badge--yellow">&#9888;</span> ';
				$html .= esc_html__( 'This page was not found in any sitemap', 'presswow-seo' );
			}
			$html .= '</div>';
		}

		// Per-sitemap details.
		foreach ( $all_sitemaps as $sitemap ) {
			$html .= $this->render_sitemap_row( $sitemap );
		}

		// Noindex results.
		if ( ! empty( $noindex_results ) ) {
			$html .= '<div class="pwseo-sitemap-section pwseo-sitemap-section--noindex">';
			$html .= '<h4 class="pwseo-sitemap-section__title">';
			$html .= '<span class="pwseo-sitemap-badge pwseo-sitemap-badge--yellow">⚠</span> ';
			$html .= esc_html(
				sprintf(
				/* translators: %d: number of noindex pages */
					__( '%d noindex page(s) found in sitemap', 'presswow-seo' ),
					count( $noindex_results )
				)
			);
			$html .= '</h4>';
			$html .= '<p class="pwseo-sitemap-note">';
			$html .= esc_html__( 'Pages with noindex directives should not be listed in the sitemap. This sends conflicting signals to search engines.', 'presswow-seo' );
			$html .= '</p>';
			$html .= '<table class="pwseo-sitemap-table">';
			$html .= '<thead><tr><th>' . esc_html__( 'URL', 'presswow-seo' ) . '</th><th>' . esc_html__( 'Reason', 'presswow-seo' ) . '</th></tr></thead>';
			$html .= '<tbody>';
			foreach ( $noindex_results as $ni ) {
				$html .= '<tr>';
				$html .= '<td class="pwseo-sitemap-table__url">' . esc_html( $ni['url'] ) . '</td>';
				$html .= '<td><span class="pwseo-sitemap-badge pwseo-sitemap-badge--yellow">' . esc_html( $ni['reason'] ) . '</span></td>';
				$html .= '</tr>';
			}
			$html .= '</tbody></table>';
			$html .= '</div>';
		}

		// Sampling note.
		$html .= '<p class="pwseo-sitemap-note"><em>';
		$html .= esc_html(
			sprintf(
			/* translators: %d: sample size */
				__( 'Note: Noindex check sampled up to %d URLs across all sitemaps.', 'presswow-seo' ),
				self::NOINDEX_SAMPLE_SIZE
			)
		);
		$html .= '</em></p>';

		return $html;
	}

	/**
	 * Render a single sitemap result row.
	 *
	 * @param SitemapResult $sitemap Validated sitemap data.
	 * @return string HTML.
	 */
	private function render_sitemap_row( array $sitemap ): string {
		$badge_class = match ( $sitemap['status'] ) {
			'red'    => 'pwseo-sitemap-badge--red',
			'yellow' => 'pwseo-sitemap-badge--yellow',
			default  => 'pwseo-sitemap-badge--green',
		};

		$icon = match ( $sitemap['status'] ) {
			'red'    => '✗',
			'yellow' => '⚠',
			default  => '✓',
		};

		$type_label = $sitemap['is_index']
		? __( 'Sitemap Index', 'presswow-seo' )
		: __( 'URL Sitemap', 'presswow-seo' );

		$html  = '<div class="pwseo-sitemap-row">';
		$html .= '<div class="pwseo-sitemap-row__header">';
		$html .= '<span class="pwseo-sitemap-badge ' . esc_attr( $badge_class ) . '">' . $icon . '</span> ';
		$html .= '<a href="' . esc_url( $sitemap['url'] ) . '" target="_blank" rel="noopener" class="pwseo-sitemap-row__url">';
		$html .= esc_html( $sitemap['url'] );
		$html .= '</a>';
		$html .= '</div>';

		// Meta line.
		$meta_parts   = array();
		$meta_parts[] = esc_html( $type_label );

		if ( $sitemap['url_count'] > 0 ) {
			$meta_parts[] = esc_html(
				sprintf(
				/* translators: %s: number of entries */
					__( '%s entries', 'presswow-seo' ),
					number_format( $sitemap['url_count'] )
				)
			);
		}

		if ( $sitemap['size'] > 0 ) {
			$meta_parts[] = esc_html( $this->format_size( $sitemap['size'] ) );
		}

		$html .= '<div class="pwseo-sitemap-row__meta">' . implode( ' · ', $meta_parts ) . '</div>';

		// Issues.
		if ( ! empty( $sitemap['issues'] ) ) {
			$html .= '<ul class="pwseo-sitemap-row__issues">';
			foreach ( $sitemap['issues'] as $issue ) {
				$html .= '<li>' . esc_html( $issue ) . '</li>';
			}
			$html .= '</ul>';
		}

		// Info.
		if ( ! empty( $sitemap['info'] ) && empty( $sitemap['issues'] ) ) {
			$html .= '<ul class="pwseo-sitemap-row__info">';
			foreach ( $sitemap['info'] as $info ) {
				$html .= '<li>' . esc_html( $info ) . '</li>';
			}
			$html .= '</ul>';
		}

		$html .= '</div>';

		return $html;
	}

	/**
	 * Format file size for display.
	 *
	 * @param int $bytes File size in bytes.
	 * @return string Human-readable size.
	 */
	private function format_size( int $bytes ): string {
		if ( 0 === $bytes ) {
			return '—';
		}

		if ( $bytes >= 1024 * 1024 ) {
			return number_format( $bytes / ( 1024 * 1024 ), 1 ) . "\xc2\xa0MB";
		}

		return number_format( $bytes / 1024, 1 ) . "\xc2\xa0KB";
	}
}
