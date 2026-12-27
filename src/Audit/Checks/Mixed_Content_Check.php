<?php
/**
 * Mixed content audit check.
 *
 * Detects HTTP resources loaded on an HTTPS page, which trigger browser
 * warnings (passive mixed content) or are blocked entirely (active mixed content).
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Checks for HTTP resources on HTTPS pages (mixed content).
 */
class Mixed_Content_Check implements Audit_Check_Interface {

	/**
	 * Maximum number of mixed-content items to display per category.
	 */
	private const MAX_DISPLAY = 20;

	/**
	 * HTML attributes that reference external resources, grouped by risk level.
	 *
	 * Active: blocked by browsers, can modify the page or exfiltrate data.
	 * Passive: allowed with warnings, cannot alter the DOM.
	 */
	private const ACTIVE_PATTERNS = array(
		'script[src]'  => '/<script\s[^>]*src=["\']([^"\']+)["\'][^>]*>/i',
		'link[href]'   => '/<link\s[^>]*href=["\']([^"\']+)["\'][^>]*>/i',
		'iframe[src]'  => '/<iframe\s[^>]*src=["\']([^"\']+)["\'][^>]*>/i',
		'object[data]' => '/<object\s[^>]*data=["\']([^"\']+)["\'][^>]*>/i',
		'embed[src]'   => '/<embed\s[^>]*src=["\']([^"\']+)["\'][^>]*>/i',
		'form[action]' => '/<form\s[^>]*action=["\']([^"\']+)["\'][^>]*>/i',
	);

	private const PASSIVE_PATTERNS = array(
		'img[src]'       => '/<img\s[^>]*src=["\']([^"\']+)["\'][^>]*>/i',
		'img[srcset]'    => '/<img\s[^>]*srcset=["\']([^"\']+)["\'][^>]*>/i',
		'source[src]'    => '/<source\s[^>]*src=["\']([^"\']+)["\'][^>]*>/i',
		'source[srcset]' => '/<source\s[^>]*srcset=["\']([^"\']+)["\'][^>]*>/i',
		'video[src]'     => '/<video\s[^>]*src=["\']([^"\']+)["\'][^>]*>/i',
		'video[poster]'  => '/<video\s[^>]*poster=["\']([^"\']+)["\'][^>]*>/i',
		'audio[src]'     => '/<audio\s[^>]*src=["\']([^"\']+)["\'][^>]*>/i',
	);

	public function get_id(): string {
		return 'mixed-content';
	}

	public function get_category(): string {
		return 'technical';
	}

	public function get_name(): string {
		return __( 'Mixed Content', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Detects insecure HTTP resources on HTTPS pages that trigger browser warnings or get blocked.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$parsed = wp_parse_url( $url );
		$scheme = $parsed['scheme'] ?? 'http';

		// Only relevant for HTTPS pages.
		if ( 'https' !== $scheme ) {
			return new Audit_Result(
				Audit_Result::STATUS_YELLOW,
				'<ul class="pwseo-audit__detail-list"><li>'
				. '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">' . esc_html__( 'HTTP', 'presswow-seo' ) . '</span> '
				. esc_html__( 'Page is served over HTTP — mixed content detection only applies to HTTPS pages.', 'presswow-seo' )
				. '</li></ul>'
			);
		}

		$body = $fetcher->get_body( $url );

		if ( '' === $body ) {
			return new Audit_Result(
				Audit_Result::STATUS_YELLOW,
				'<ul class="pwseo-audit__detail-list"><li>'
				. '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">' . esc_html__( 'Empty', 'presswow-seo' ) . '</span> '
				. esc_html__( 'No HTML body to analyse.', 'presswow-seo' )
				. '</li></ul>'
			);
		}

		$active_items  = $this->find_http_resources( $body, self::ACTIVE_PATTERNS );
		$passive_items = $this->find_http_resources( $body, self::PASSIVE_PATTERNS );

		// Filter link[href] to only stylesheet references (not canonical, preload, etc.).
		$active_items = $this->filter_link_stylesheets( $body, $active_items );

		$details = array();

		// Active mixed content.
		if ( ! empty( $active_items ) ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">'
			. esc_html__( 'Active mixed content', 'presswow-seo' ) . '</span> '
			. sprintf(
					/* translators: %d: number of resources */
				esc_html__( '%d resource(s) blocked by browsers — scripts, stylesheets, iframes, or form actions loaded over HTTP:', 'presswow-seo' ),
				count( $active_items )
			)
			. $this->render_resource_list( $active_items );
		}

		// Passive mixed content.
		if ( ! empty( $passive_items ) ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">'
			. esc_html__( 'Passive mixed content', 'presswow-seo' ) . '</span> '
			. sprintf(
					/* translators: %d: number of resources */
				esc_html__( '%d resource(s) loaded with browser warnings — images, video, or audio over HTTP:', 'presswow-seo' ),
				count( $passive_items )
			)
			. $this->render_resource_list( $passive_items );
		}

		// Inline CSS url() references.
		$css_items = $this->find_css_url_references( $body );

		if ( ! empty( $css_items ) ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">'
			. esc_html__( 'CSS references', 'presswow-seo' ) . '</span> '
			. sprintf(
					/* translators: %d: number of URLs */
				esc_html__( '%d HTTP URL(s) found in inline CSS url() declarations:', 'presswow-seo' ),
				count( $css_items )
			)
			. $this->render_resource_list( $css_items );
		}

		// All clear.
		if ( empty( $active_items ) && empty( $passive_items ) && empty( $css_items ) ) {
			return new Audit_Result(
				Audit_Result::STATUS_GREEN,
				'<ul class="pwseo-audit__detail-list"><li>'
				. '<span class="pwseo-audit__badge pwseo-audit__badge--green">' . esc_html__( 'Secure', 'presswow-seo' ) . '</span> '
				. esc_html__( 'No mixed content detected. All resources are loaded over HTTPS.', 'presswow-seo' )
				. '</li></ul>'
			);
		}

		// Build output.
		$html = '<ul class="pwseo-audit__detail-list">';
		foreach ( $details as $detail ) {
			$html .= '<li>' . $detail . '</li>';
		}
		$html .= '</ul>';

		// Active mixed content is critical — browsers block it entirely.
		if ( ! empty( $active_items ) ) {
			return new Audit_Result( Audit_Result::STATUS_RED, $html );
		}

		return new Audit_Result( Audit_Result::STATUS_YELLOW, $html );
	}

	/**
	 * Find HTTP resource URLs in HTML using the given patterns.
	 *
	 * @param string               $body     HTML body.
	 * @param array<string,string> $patterns Patterns keyed by label.
	 * @return array<array{type: string, url: string}> Found HTTP resources.
	 */
	private function find_http_resources( string $body, array $patterns ): array {
		$items = array();

		foreach ( $patterns as $label => $pattern ) {
			if ( ! preg_match_all( $pattern, $body, $matches, PREG_SET_ORDER ) ) {
				continue;
			}

			foreach ( $matches as $match ) {
				$urls = $this->extract_urls_from_value( $match[1] );

				foreach ( $urls as $resource_url ) {
					if ( $this->is_http_url( $resource_url ) ) {
						$items[] = array(
							'type' => $label,
							'url'  => $resource_url,
						);
					}
				}
			}
		}

		return $items;
	}

	/**
	 * Extract individual URLs from an attribute value.
	 *
	 * Handles srcset which contains comma-separated URL + descriptor pairs.
	 *
	 * @param string $value Attribute value.
	 * @return array<string> URLs found.
	 */
	private function extract_urls_from_value( string $value ): array {
		$value = trim( $value );

		// srcset: "url 1x, url 2x" or "url 300w, url 600w".
		if ( str_contains( $value, ',' ) && preg_match( '/\d[wx]/', $value ) ) {
			$urls    = array();
			$entries = explode( ',', $value );
			foreach ( $entries as $entry ) {
				$parts = preg_split( '/\s+/', trim( $entry ) );
				if ( ! empty( $parts[0] ) ) {
					$urls[] = $parts[0];
				}
			}
			return $urls;
		}

		return array( $value );
	}

	/**
	 * Filter link[href] results to only include stylesheets.
	 *
	 * <link> tags are used for many purposes (canonical, preload, icon, etc.)
	 * — only rel="stylesheet" constitutes active mixed content.
	 *
	 * @param string                              $body  HTML body.
	 * @param array<array{type: string, url: string}> $items Found resources.
	 * @return array<array{type: string, url: string}> Filtered resources.
	 */
	private function filter_link_stylesheets( string $body, array $items ): array {
		return array_values(
			array_filter(
				$items,
				function ( array $item ) use ( $body ): bool {
					if ( 'link[href]' !== $item['type'] ) {
						return true;
					}

					// Find the <link> tag containing this URL and check for rel="stylesheet".
					$escaped_url = preg_quote( $item['url'], '/' );
					if ( preg_match( '/<link\s[^>]*href=["\']' . $escaped_url . '["\'][^>]*>/i', $body, $tag_match ) ) {
						return (bool) preg_match( '/rel=["\'][^"\']*stylesheet[^"\']*["\']/', $tag_match[0] );
					}

					return false;
				}
			)
		);
	}

	/**
	 * Find HTTP URLs in inline CSS url() declarations.
	 *
	 * Scans <style> blocks and style="" attributes.
	 *
	 * @param string $body HTML body.
	 * @return array<array{type: string, url: string}> Found HTTP URLs.
	 */
	private function find_css_url_references( string $body ): array {
		$items   = array();
		$css_src = '';

		// Collect inline <style> content.
		if ( preg_match_all( '/<style[^>]*>(.*?)<\/style>/is', $body, $style_matches ) ) {
			foreach ( $style_matches[1] as $css ) {
				$css_src .= $css . "\n";
			}
		}

		// Collect style="" attribute values.
		if ( preg_match_all( '/style=["\']([^"\']+)["\']/', $body, $attr_matches ) ) {
			foreach ( $attr_matches[1] as $css ) {
				$css_src .= $css . "\n";
			}
		}

		if ( '' === $css_src ) {
			return $items;
		}

		// Match url() references.
		if ( preg_match_all( '/url\(\s*["\']?(http:\/\/[^"\')\s]+)["\']?\s*\)/i', $css_src, $url_matches ) ) {
			foreach ( $url_matches[1] as $css_url ) {
				$items[] = array(
					'type' => 'css url()',
					'url'  => $css_url,
				);
			}
		}

		return $items;
	}

	/**
	 * Check whether a URL uses the insecure HTTP scheme.
	 *
	 * @param string $url URL to check.
	 * @return bool True if the URL starts with http://.
	 */
	private function is_http_url( string $url ): bool {
		return str_starts_with( strtolower( trim( $url ) ), 'http://' );
	}

	/**
	 * Render a truncated list of resources.
	 *
	 * @param array<array{type: string, url: string}> $items Resources to display.
	 * @return string HTML list.
	 */
	private function render_resource_list( array $items ): string {
		$total = count( $items );
		$show  = array_slice( $items, 0, self::MAX_DISPLAY );
		$html  = '<ul class="pwseo-audit__sub-list">';

		foreach ( $show as $item ) {
			$html .= '<li><code>' . esc_html( $item['type'] ) . '</code> ';

			$truncated_url = mb_strlen( $item['url'] ) > 100
			? mb_substr( $item['url'], 0, 97 ) . '...'
			: $item['url'];

			$html .= '<code>' . esc_html( $truncated_url ) . '</code></li>';
		}

		if ( $total > self::MAX_DISPLAY ) {
			$html .= '<li>' . sprintf(
				/* translators: %d: number of additional items */
				esc_html__( '... and %d more.', 'presswow-seo' ),
				$total - self::MAX_DISPLAY
			) . '</li>';
		}

		$html .= '</ul>';

		return $html;
	}
}
