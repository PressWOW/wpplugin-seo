<?php
/**
 * Language audit check.
 *
 * Combines HTML lang attribute, Content-Language header, and hreflang tags.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Checks HTML lang attribute, Content-Language header, and hreflang tags.
 */
class Language_Check implements Audit_Check_Interface {

	public function __construct(
		private ?Language_Provider_Interface $language_provider = null,
	) {}

	public function get_id(): string {
		return 'language';
	}

	public function get_category(): string {
		return 'technical';
	}

	public function get_name(): string {
		return __( 'Language Configuration', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Checks HTML lang attribute, Content-Language header, and hreflang tags.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body    = $fetcher->get_body( $url );
		$headers = $fetcher->get_headers( $url );
		$issues  = array();
		$details = array();

		if ( '' === $body ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Could not fetch the page to check language configuration.', 'presswow-seo' ) . '</p>'
			);
		}

		// 1. HTML lang attribute.
		$html_lang = '';
		if ( preg_match( '/<html[^>]*\slang=["\']([^"\']*)["\']/', $body, $matches ) ) {
			$html_lang = trim( $matches[1] );
		}

		if ( '' !== $html_lang ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">lang</span> '
			. sprintf(
					/* translators: %s: language code */
				esc_html__( 'HTML lang attribute: %s', 'presswow-seo' ),
				'<code>' . esc_html( $html_lang ) . '</code>'
			);
		} else {
			$issues[]  = 'no-lang';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">lang</span> '
			. esc_html__( 'No lang attribute found on the HTML element. This helps search engines and screen readers determine the page language.', 'presswow-seo' );
		}

		// 2. Content-Language header.
		$content_lang = $headers['content-language'] ?? '';

		if ( '' !== $content_lang ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">Content-Language</span> '
			. sprintf(
					/* translators: %s: language code */
				esc_html__( 'Content-Language header: %s', 'presswow-seo' ),
				'<code>' . esc_html( $content_lang ) . '</code>'
			);

			// Check consistency between HTML lang and Content-Language header.
			if ( '' !== $html_lang ) {
				$html_lang_primary    = strtolower( explode( '-', $html_lang )[0] );
				$content_lang_primary = strtolower( explode( '-', trim( explode( ',', $content_lang )[0] ) )[0] );

				if ( $html_lang_primary !== $content_lang_primary ) {
					$issues[]  = 'lang-mismatch';
					$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">' . esc_html__( 'Mismatch', 'presswow-seo' ) . '</span> '
					. sprintf(
							/* translators: 1: HTML lang value, 2: Content-Language value */
						esc_html__( 'HTML lang attribute (%1$s) does not match Content-Language header (%2$s).', 'presswow-seo' ),
						'<code>' . esc_html( $html_lang ) . '</code>',
						'<code>' . esc_html( $content_lang ) . '</code>'
					);
				}
			}
		}

		// 3. Hreflang tags — find <link> tags with both hreflang and href attributes.
		$hreflangs = array();
		preg_match_all( '/<link\s[^>]*hreflang=[^>]*>/i', $body, $link_tags );

		foreach ( $link_tags[0] as $tag ) {
			if ( preg_match( '/hreflang=["\']([^"\']*)["\']/', $tag, $lang_match )
				&& preg_match( '/href=["\']([^"\']*)["\']/', $tag, $href_match )
			) {
				$lang = $lang_match[1];
				if ( ! isset( $hreflangs[ $lang ] ) ) {
					$hreflangs[ $lang ] = $href_match[1];
				}
			}
		}

		$is_multilingual = null !== $this->language_provider && $this->language_provider->is_multilingual();

		if ( ! empty( $hreflangs ) ) {
			$hreflang_html = sprintf(
				/* translators: %d: number of hreflang tags */
				esc_html__( 'Found %d hreflang tag(s):', 'presswow-seo' ),
				count( $hreflangs )
			) . '<ul>';

			$has_x_default = false;

			foreach ( $hreflangs as $lang => $href ) {
				if ( 'x-default' === $lang ) {
					$has_x_default = true;
				}
				$hreflang_html .= '<li><code>' . esc_html( $lang ) . '</code> → ' . esc_html( $href ) . '</li>';
			}
			$hreflang_html .= '</ul>';

			if ( ! $has_x_default && $is_multilingual ) {
				$issues[]       = 'no-x-default';
				$hreflang_html .= '<p>' . esc_html__( 'Consider adding an x-default hreflang tag for the default language.', 'presswow-seo' ) . '</p>';
			}

			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">hreflang</span> ' . $hreflang_html;
		} elseif ( $is_multilingual ) {
			$issues[]  = 'missing-hreflang';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">hreflang</span> '
			. esc_html__( 'No hreflang tags found. This is a multilingual site — hreflang tags are important for proper language targeting.', 'presswow-seo' );
		} else {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">hreflang</span> '
			. esc_html__( 'No hreflang tags found. This is expected for a single-language site.', 'presswow-seo' );
		}

		// Build output HTML.
		$html = '<ul class="pwseo-audit__detail-list">';
		foreach ( $details as $detail ) {
			$html .= '<li>' . $detail . '</li>';
		}
		$html .= '</ul>';

		// Determine overall status.
		if ( in_array( 'no-lang', $issues, true ) || in_array( 'missing-hreflang', $issues, true ) ) {
			return new Audit_Result( Audit_Result::STATUS_RED, $html );
		}

		if ( ! empty( $issues ) ) {
			return new Audit_Result( Audit_Result::STATUS_YELLOW, $html );
		}

		return new Audit_Result( Audit_Result::STATUS_GREEN, $html );
	}
}
