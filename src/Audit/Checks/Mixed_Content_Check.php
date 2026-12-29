<?php
/**
 * Mixed content audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;

class Mixed_Content_Check extends Abstract_Audit_Check {

	private const MAX_DISPLAY = 20;

	private const ACTIVE_ATTRS = array(
		'SCRIPT' => array( 'src' ),
		'LINK'   => array( 'href' ),
		'IFRAME' => array( 'src' ),
		'OBJECT' => array( 'data' ),
		'EMBED'  => array( 'src' ),
		'FORM'   => array( 'action' ),
	);

	private const PASSIVE_ATTRS = array(
		'IMG'    => array( 'src', 'srcset' ),
		'SOURCE' => array( 'src', 'srcset' ),
		'VIDEO'  => array( 'src', 'poster' ),
		'AUDIO'  => array( 'src' ),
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
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return $this->single_result( Audit_Result::STATUS_YELLOW, __( 'HTTP', 'presswow-seo' ), esc_html__( 'Page is served over HTTP — mixed content detection only applies to HTTPS pages.', 'presswow-seo' ) );
		}

		$body = $fetcher->get_body( $url );
		if ( '' === $body ) {
			return $this->single_result( Audit_Result::STATUS_YELLOW, __( 'Empty', 'presswow-seo' ), esc_html__( 'No HTML body to analyse.', 'presswow-seo' ) );
		}

		list( $active_items, $passive_items, $css_items ) = $this->scan_html( $body );

		if ( array() === $active_items && array() === $passive_items && array() === $css_items ) {
			return $this->single_result( Audit_Result::STATUS_GREEN, __( 'Secure', 'presswow-seo' ), esc_html__( 'No mixed content detected. All resources are loaded over HTTPS.', 'presswow-seo' ) );
		}

		$sections = array(
			/* translators: %d: number of resources */
			array( $active_items, 'red', __( 'Active mixed content', 'presswow-seo' ), esc_html__( '%d resource(s) blocked by browsers — scripts, stylesheets, iframes, or form actions loaded over HTTP:', 'presswow-seo' ) ),
			/* translators: %d: number of resources */
			array( $passive_items, 'yellow', __( 'Passive mixed content', 'presswow-seo' ), esc_html__( '%d resource(s) loaded with browser warnings — images, video, or audio over HTTP:', 'presswow-seo' ) ),
			/* translators: %d: number of URLs */
			array( $css_items, 'yellow', __( 'CSS references', 'presswow-seo' ), esc_html__( '%d HTTP URL(s) found in inline CSS url() declarations:', 'presswow-seo' ) ),
		);

		$details = array();
		foreach ( $sections as list( $items, $color, $label, $template ) ) {
			if ( array() !== $items ) {
				$details[] = $this->badge_line( $color, $label, sprintf( $template, count( $items ) ) . $this->render_resource_list( $items ) );
			}
		}

		return new Audit_Result( array() !== $active_items ? Audit_Result::STATUS_RED : Audit_Result::STATUS_YELLOW, $this->detail_list( $details ) );
	}

	/**
	 * @return array{0: array<int, array{type: string, url: string}>, 1: array<int, array{type: string, url: string}>, 2: array<int, array{type: string, url: string}>}
	 */
	private function scan_html( string $body ): array {
		$active    = array();
		$passive   = array();
		$css_src   = preg_match_all( '/<style[^>]*>(.*?)<\/style>/is', $body, $style_matches ) ? implode( "\n", $style_matches[1] ) . "\n" : '';
		$processor = new \WP_HTML_Tag_Processor( $body );

		while ( $processor->next_tag() ) {
			$style = $processor->get_attribute( 'style' );
			if ( is_string( $style ) && '' !== $style ) {
				$css_src .= $style . "\n";
			}

			$tag = $processor->get_tag();
			if ( null === $tag ) {
				continue;
			}

			if ( isset( self::ACTIVE_ATTRS[ $tag ] ) ) {
				if ( 'LINK' === $tag ) {
					$rel = $processor->get_attribute( 'rel' );
					if ( ! is_string( $rel ) || ! str_contains( strtolower( $rel ), 'stylesheet' ) ) {
						continue;
					}
				}
				$this->collect_tag_resources( $processor, $tag, self::ACTIVE_ATTRS[ $tag ], $active );
			} elseif ( isset( self::PASSIVE_ATTRS[ $tag ] ) ) {
				$this->collect_tag_resources( $processor, $tag, self::PASSIVE_ATTRS[ $tag ], $passive );
			}
		}

		$css_items = array();
		if ( '' !== $css_src && preg_match_all( '/url\(\s*["\']?(http:\/\/[^"\')\s]+)["\']?\s*\)/i', $css_src, $url_matches ) ) {
			foreach ( $url_matches[1] as $css_url ) {
				$css_items[] = array(
					'type' => 'css url()',
					'url'  => $css_url,
				);
			}
		}

		return array( $active, $passive, $css_items );
	}

	/**
	 * @param array<int, string>                           $attrs
	 * @param array<int, array{type: string, url: string}> $items
	 */
	private function collect_tag_resources( \WP_HTML_Tag_Processor $processor, string $tag, array $attrs, array &$items ): void {
		$tag_lower = strtolower( $tag );
		foreach ( $attrs as $attr ) {
			$raw = $processor->get_attribute( $attr );
			if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
				continue;
			}

			$urls = 'srcset' === $attr ? $this->parse_srcset_urls( $raw ) : array( trim( $raw ) );
			foreach ( $urls as $resource_url ) {
				if ( str_starts_with( strtolower( $resource_url ), 'http://' ) ) {
					$items[] = array(
						'type' => $tag_lower . '[' . $attr . ']',
						'url'  => $resource_url,
					);
				}
			}
		}
	}

	/**
	 * @return array<int, string>
	 */
	private function parse_srcset_urls( string $value ): array {
		$urls = array();
		foreach ( explode( ',', $value ) as $entry ) {
			$parts = preg_split( '/\s+/', trim( $entry ) );
			if ( is_array( $parts ) && '' !== ( $parts[0] ?? '' ) ) {
				$urls[] = $parts[0];
			}
		}
		return $urls;
	}

	/**
	 * @param array<int, array{type: string, url: string}> $items
	 */
	private function render_resource_list( array $items ): string {
		$html = '<ul class="pwseo-audit__sub-list">';
		foreach ( array_slice( $items, 0, self::MAX_DISPLAY ) as $item ) {
			$html .= '<li>' . $this->code( $item['type'] ) . ' ' . $this->code( $this->truncate( $item['url'], 100, '...' ) ) . '</li>';
		}

		$total = count( $items );
		if ( $total > self::MAX_DISPLAY ) {
			/* translators: %d: number of additional items */
			$html .= '<li>' . sprintf( esc_html__( '... and %d more.', 'presswow-seo' ), $total - self::MAX_DISPLAY ) . '</li>';
		}
		return $html . '</ul>';
	}
}
