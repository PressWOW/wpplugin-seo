<?php
/**
 * Sitemap audit check — discovers and validates XML sitemaps.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Robots_Txt_Parser;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * @phpstan-type SitemapResult array{url: string, status: string, issues: array<int, string>, info: array<int, string>, url_count: int, size: int, children: array<int, string>, sample_urls: array<int, string>, is_index: bool, contains_audited_url: bool}
 * @phpstan-type NoindexResult array{url: string, reason: string}
 */
class Sitemap_Check extends Abstract_Audit_Check {

	private const MAX_SIZE_BYTES      = 10 * 1024 * 1024;
	private const WARN_URL_COUNT      = 10000;
	private const NOINDEX_SAMPLE_SIZE = 10;
	private const MAX_CHILD_SITEMAPS  = 50;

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
		$origin       = $this->url_origin( $url );
		$sitemap_urls = self::discover_sitemaps( $fetcher, $origin );
		if ( array() === $sitemap_urls ) {
			return new Audit_Result( Audit_Result::STATUS_RED, '<p class="pwseo-sitemap__no-sitemap">' . esc_html__( 'No sitemap found. Checked robots.txt and /sitemap.xml.', 'presswow-seo' ) . '</p><p>' . esc_html__( 'A sitemap helps search engines discover and index your pages efficiently.', 'presswow-seo' ) . '</p>' );
		}

		$all_sitemaps = array();
		foreach ( $sitemap_urls as $sitemap_url ) {
			$result         = $this->validate_sitemap( $fetcher, $sitemap_url, $origin, $url );
			$all_sitemaps[] = $result;
			foreach ( array_slice( $result['children'], 0, self::MAX_CHILD_SITEMAPS ) as $child_url ) {
				$all_sitemaps[] = $this->validate_sitemap( $fetcher, $child_url, $origin, $url );
			}
		}

		$noindex = $this->check_noindex_urls( $fetcher, $all_sitemaps );
		$status  = array_reduce( $all_sitemaps, static fn( string $acc, array $s ): string => Audit_Result::worst( $acc, $s['status'] ), array() !== $noindex ? Audit_Result::STATUS_YELLOW : Audit_Result::STATUS_GREEN );
		return new Audit_Result( $status, $this->render_results( $all_sitemaps, $noindex, $url ) );
	}

	/** @return array<int, string> */
	public static function discover_sitemaps( Url_Fetcher $fetcher, string $origin, bool $probe_default = true ): array {
		$robots   = $fetcher->fetch( $origin . '/robots.txt' );
		$sitemaps = ( ! is_wp_error( $robots ) && 200 === $robots['status_code'] && '' !== $robots['body'] ) ? ( new Robots_Txt_Parser( $robots['body'] ) )->get_sitemaps() : array();
		$default  = $origin . '/sitemap.xml';
		if ( ! $probe_default ) {
			return array() !== $sitemaps ? $sitemaps : array( $default );
		}
		if ( ! in_array( strtolower( $default ), array_map( 'strtolower', $sitemaps ), true ) ) {
			$head = $fetcher->head_status( $default );
			if ( $head >= 200 && $head < 300 ) {
				$sitemaps[] = $default;
			}
		}
		return $sitemaps;
	}

	/** @return SitemapResult */
	private function validate_sitemap( Url_Fetcher $fetcher, string $sitemap_url, string $origin, string $audited_url = '' ): array {
		$response = $fetcher->fetch( $sitemap_url );
		if ( is_wp_error( $response ) || 0 === $response['status_code'] || $response['status_code'] >= 400 ) {
			/* translators: %d: HTTP status code */
			return $this->make_result( $sitemap_url, Audit_Result::STATUS_RED, array( sprintf( __( 'Sitemap not accessible (HTTP %d).', 'presswow-seo' ), is_wp_error( $response ) ? 0 : $response['status_code'] ) ) );
		}
		$body = $response['body'];
		if ( '' === $body ) {
			return $this->make_result( $sitemap_url, Audit_Result::STATUS_RED, array( __( 'Sitemap body is empty.', 'presswow-seo' ) ) );
		}

		$content_length = (int) ( $response['headers']['content-length'] ?? 0 );
		$size           = $content_length > 0 ? $content_length : strlen( $body );
		$status         = Audit_Result::STATUS_GREEN;
		$issues         = array();
		if ( $size > self::MAX_SIZE_BYTES ) {
			$status = Audit_Result::STATUS_RED;
			/* translators: %s: file size */
			$issues[] = sprintf( __( 'Sitemap exceeds 10 MB limit (%s).', 'presswow-seo' ), $this->format_size( $size ) );
		}

		$parsed = self::parse_xml( $body );
		$xml    = $parsed['xml'];
		if ( false === $xml ) {
			/* translators: 1: line number, 2: error message */
			$msgs     = array_map( static fn( \LibXMLError $e ): string => sprintf( __( 'Line %1$d: %2$s', 'presswow-seo' ), $e->line, trim( $e->message ) ), array_slice( $parsed['errors'], 0, 3 ) );
			$issues[] = 1 === preg_match( '/<html[\s>]/i', $body ) ? __( 'URL returns HTML instead of XML. This is not a valid sitemap.', 'presswow-seo' ) : __( 'XML syntax error(s):', 'presswow-seo' ) . ' ' . implode( '; ', $msgs );
			return $this->make_result( $sitemap_url, Audit_Result::STATUS_RED, $issues, $size );
		}

		$namespaces = $xml->getNamespaces( true );
		$root_name  = $xml->getName();
		if ( 'sitemapindex' === $root_name ) {
			$children = array_map( static fn( \SimpleXMLElement $n ): string => trim( (string) $n ), $this->xpath_locs( $xml, $namespaces, 'sitemap' ) );
			/* translators: %d: number of child sitemaps */
			return $this->make_result( $sitemap_url, $status, $issues, $size, array( sprintf( __( 'Sitemap index with %d child sitemap(s).', 'presswow-seo' ), count( $children ) ) ), count( $children ), $children, array(), true );
		}
		if ( 'urlset' !== $root_name ) {
			/* translators: %s: root element name */
			$issues[] = sprintf( __( 'Invalid sitemap format. Root element is <%s>, expected <urlset> or <sitemapindex>.', 'presswow-seo' ), $root_name );
			return $this->make_result( $sitemap_url, Audit_Result::STATUS_RED, $issues, $size );
		}

		$raw_host         = strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) );
		$base_host        = str_starts_with( $raw_host, 'www.' ) ? substr( $raw_host, 4 ) : $raw_host;
		$origin_prefix    = $origin . '/';
		$normalised_audit = '' !== $audited_url ? untrailingslashit( strtolower( $audited_url ) ) : '';
		$audit_len        = strlen( $normalised_audit );
		$contains_audit   = false;
		$urls             = array();
		$out_of_scope     = array();
		foreach ( $this->xpath_locs( $xml, $namespaces, 'url' ) as $node ) {
			$page_url = trim( (string) $node );
			$urls[]   = $page_url;
			if ( $audit_len > 0 && ! $contains_audit && strlen( $page_url ) >= $audit_len && strlen( $page_url ) <= $audit_len + 1 && untrailingslashit( strtolower( $page_url ) ) === $normalised_audit ) {
				$contains_audit = true;
			}
			if ( ! str_starts_with( $page_url, $origin_prefix ) && $page_url !== $origin ) {
				$host = strtolower( (string) wp_parse_url( $page_url, PHP_URL_HOST ) );
				if ( '' !== $host && ( str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host ) !== $base_host ) {
					$out_of_scope[] = $page_url;
				}
			}
		}

		$count = count( $urls );
		if ( $count > self::WARN_URL_COUNT ) {
			$status = Audit_Result::worst( $status, Audit_Result::STATUS_YELLOW );
			/* translators: %s: number of URLs */
			$issues[] = sprintf( __( 'Sitemap contains %s URLs. Consider splitting into smaller sitemaps (max 50,000 per spec, but 10,000 is recommended).', 'presswow-seo' ), number_format( $count ) );
		}
		if ( array() !== $out_of_scope ) {
			$status = Audit_Result::worst( $status, Audit_Result::STATUS_YELLOW );
			/* translators: %d: number of out-of-scope URLs */
			$issues[] = sprintf( __( '%d URL(s) point to a different domain than the sitemap\'s site.', 'presswow-seo' ), count( $out_of_scope ) );
			foreach ( array_slice( $out_of_scope, 0, 5 ) as $ex ) {
				$issues[] = '  → ' . $ex;
			}
		}
		$step   = max( 1, intdiv( $count, self::NOINDEX_SAMPLE_SIZE ) );
		$sample = $count <= self::NOINDEX_SAMPLE_SIZE ? $urls : array_map( static fn( int $i ): string => $urls[ $i * $step ], range( 0, self::NOINDEX_SAMPLE_SIZE - 1 ) );
		return $this->make_result( $sitemap_url, $status, $issues, $size, array(), $count, array(), $sample, false, $contains_audit );
	}

	/**
	 * @param array<int, string> $issues
	 * @param array<int, string> $info
	 * @param array<int, string> $children
	 * @param array<int, string> $sample_urls
	 * @return SitemapResult
	 */
	private function make_result( string $url, string $status, array $issues = array(), int $size = 0, array $info = array(), int $url_count = 0, array $children = array(), array $sample_urls = array(), bool $is_index = false, bool $contains_audited_url = false ): array {
		return array(
			'url'                  => $url,
			'status'               => $status,
			'issues'               => $issues,
			'info'                 => $info,
			'url_count'            => $url_count,
			'size'                 => $size,
			'children'             => $children,
			'sample_urls'          => $sample_urls,
			'is_index'             => $is_index,
			'contains_audited_url' => $contains_audited_url,
		);
	}

	/**
	 * @param array<string, string> $namespaces
	 * @return array<int, \SimpleXMLElement>
	 */
	private function xpath_locs( \SimpleXMLElement $xml, array $namespaces, string $tag ): array {
		$xml->registerXPathNamespace( 'sm', $namespaces[''] ?? 'http://www.sitemaps.org/schemas/sitemap/0.9' );
		$nodes = $xml->xpath( '//sm:' . $tag . '/sm:loc' );
		$nodes = empty( $nodes ) ? $xml->xpath( '//' . $tag . '/loc' ) : $nodes;
		return is_array( $nodes ) ? $nodes : array();
	}

	/**
	 * @param array<int, SitemapResult> $all_sitemaps
	 * @return array<int, NoindexResult>
	 */
	private function check_noindex_urls( Url_Fetcher $fetcher, array $all_sitemaps ): array {
		$noindex = array();
		$checked = 0;
		foreach ( $all_sitemaps as $sitemap ) {
			foreach ( $sitemap['sample_urls'] as $page_url ) {
				if ( $checked >= self::NOINDEX_SAMPLE_SIZE ) {
					return $noindex;
				}
				++$checked;
				$response = $fetcher->fetch( $page_url );
				if ( is_wp_error( $response ) ) {
					continue;
				}
				$x_robots = $response['headers']['x-robots-tag'] ?? '';
				$reason   = '' !== $x_robots && str_contains( strtolower( $x_robots ), 'noindex' ) ? 'X-Robots-Tag: ' . $x_robots : '';
				if ( '' === $reason && '' !== $response['body'] ) {
					$processor = new \WP_HTML_Tag_Processor( $response['body'] );
					while ( $processor->next_tag( 'META' ) ) {
						$name    = $processor->get_attribute( 'name' );
						$content = $processor->get_attribute( 'content' );
						if ( is_string( $name ) && 'robots' === strtolower( trim( $name ) ) && is_string( $content ) && str_contains( strtolower( $content ), 'noindex' ) ) {
							$reason = 'meta robots: ' . $content;
							break;
						}
					}
				}
				if ( '' !== $reason ) {
					$noindex[] = array(
						'url'    => $page_url,
						'reason' => $reason,
					);
				}
			}
		}
		return $noindex;
	}

	/**
	 * @param array<int, SitemapResult> $all_sitemaps
	 * @param array<int, NoindexResult> $noindex_results
	 */
	private function render_results( array $all_sitemaps, array $noindex_results, string $audited_url = '' ): string {
		$total_urls = array_sum( array_map( static fn( array $s ): int => $s['is_index'] ? 0 : $s['url_count'], $all_sitemaps ) );
		/* translators: 1: number of sitemaps, 2: total URLs */
		$html = '<div class="pwseo-sitemap-summary"><strong>' . esc_html( sprintf( __( '%1$d sitemap(s) found, %2$s URL(s) total', 'presswow-seo' ), count( $all_sitemaps ), number_format( $total_urls ) ) ) . '</strong></div>';

		if ( '' !== $audited_url ) {
			$matched  = array_values( array_filter( $all_sitemaps, static fn( array $s ): bool => $s['contains_audited_url'] ) );
			$found_in = array() !== $matched ? basename( (string) wp_parse_url( $matched[0]['url'], PHP_URL_PATH ) ) : '';
			$html    .= '<div class="pwseo-sitemap-audit-url">' . ( '' !== $found_in
				/* translators: %s: sitemap filename */
				? '<span class="pwseo-sitemap-badge pwseo-sitemap-badge--green">&#10003;</span> ' . esc_html( sprintf( __( 'This page is listed in %s', 'presswow-seo' ), $found_in ) )
				: '<span class="pwseo-sitemap-badge pwseo-sitemap-badge--yellow">&#9888;</span> ' . esc_html__( 'This page was not found in any sitemap', 'presswow-seo' )
			) . '</div>';
		}

		foreach ( $all_sitemaps as $s ) {
			list( $badge_class, $icon ) = match ( $s['status'] ) {
				Audit_Result::STATUS_RED    => array( 'pwseo-sitemap-badge--red', '✗' ),
				Audit_Result::STATUS_YELLOW => array( 'pwseo-sitemap-badge--yellow', '⚠' ),
				default                     => array( 'pwseo-sitemap-badge--green', '✓' ),
			};
			/* translators: %s: number of entries */
			$meta  = array_filter( array( esc_html( $s['is_index'] ? __( 'Sitemap Index', 'presswow-seo' ) : __( 'URL Sitemap', 'presswow-seo' ) ), $s['url_count'] > 0 ? esc_html( sprintf( __( '%s entries', 'presswow-seo' ), number_format( $s['url_count'] ) ) ) : '', $s['size'] > 0 ? esc_html( $this->format_size( $s['size'] ) ) : '' ) );
			$items = array() !== $s['issues'] ? $s['issues'] : $s['info'];
			$list  = array() !== $items ? '<ul class="' . ( array() !== $s['issues'] ? 'pwseo-sitemap-row__issues' : 'pwseo-sitemap-row__info' ) . '"><li>' . implode( '</li><li>', array_map( 'esc_html', $items ) ) . '</li></ul>' : '';
			$html .= '<div class="pwseo-sitemap-row"><div class="pwseo-sitemap-row__header"><span class="pwseo-sitemap-badge ' . $badge_class . '">' . $icon . '</span> <a href="' . esc_url( $s['url'] ) . '" target="_blank" rel="noopener" class="pwseo-sitemap-row__url">' . esc_html( $s['url'] ) . '</a></div><div class="pwseo-sitemap-row__meta">' . implode( ' · ', $meta ) . '</div>' . $list . '</div>';
		}

		if ( array() !== $noindex_results ) {
			$rows  = array_map( static fn( array $ni ): string => '<tr><td class="pwseo-sitemap-table__url">' . esc_html( $ni['url'] ) . '</td><td><span class="pwseo-sitemap-badge pwseo-sitemap-badge--yellow">' . esc_html( $ni['reason'] ) . '</span></td></tr>', $noindex_results );
			$html .= '<div class="pwseo-sitemap-section pwseo-sitemap-section--noindex"><h4 class="pwseo-sitemap-section__title"><span class="pwseo-sitemap-badge pwseo-sitemap-badge--yellow">⚠</span> '
			/* translators: %d: number of noindex pages */
			. esc_html( sprintf( __( '%d noindex page(s) found in sitemap', 'presswow-seo' ), count( $noindex_results ) ) ) . '</h4><p class="pwseo-sitemap-note">' . esc_html__( 'Pages with noindex directives should not be listed in the sitemap. This sends conflicting signals to search engines.', 'presswow-seo' ) . '</p><table class="pwseo-sitemap-table"><thead><tr><th>' . esc_html__( 'URL', 'presswow-seo' ) . '</th><th>' . esc_html__( 'Reason', 'presswow-seo' ) . '</th></tr></thead><tbody>' . implode( '', $rows ) . '</tbody></table></div>';
		}

		/* translators: %d: sample size */
		return $html . '<p class="pwseo-sitemap-note"><em>' . esc_html( sprintf( __( 'Note: Noindex check sampled up to %d URLs across all sitemaps.', 'presswow-seo' ), self::NOINDEX_SAMPLE_SIZE ) ) . '</em></p>';
	}
}
