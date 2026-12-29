<?php
/**
 * Language audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Language_Provider_Interface;

class Language_Check extends Abstract_Audit_Check {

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
		$body = $fetcher->get_body( $url );
		if ( '' === $body ) {
			return $this->fetch_failed( __( 'Could not fetch the page to check language configuration.', 'presswow-seo' ) );
		}

		$headers   = $fetcher->get_headers( $url );
		$status    = Audit_Result::STATUS_GREEN;
		$details   = array();
		$html_lang = '';
		$hreflangs = array();
		$processor = new \WP_HTML_Tag_Processor( $body );

		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();
			if ( 'HTML' === $tag && '' === $html_lang ) {
				$lang_attr = $processor->get_attribute( 'lang' );
				if ( is_string( $lang_attr ) ) {
					$html_lang = trim( $lang_attr );
				}
			} elseif ( 'LINK' === $tag ) {
				$hl   = $processor->get_attribute( 'hreflang' );
				$href = $processor->get_attribute( 'href' );
				if ( is_string( $hl ) && is_string( $href ) && ! isset( $hreflangs[ $hl ] ) ) {
					$hreflangs[ $hl ] = $href;
				}
			}
		}

		// 1. HTML lang attribute.
		if ( '' !== $html_lang ) {
			/* translators: %s: language code */
			$details[] = $this->badge_line( 'green', 'lang', sprintf( esc_html__( 'HTML lang attribute: %s', 'presswow-seo' ), $this->code( $html_lang ) ) );
		} else {
			$status    = Audit_Result::STATUS_RED;
			$details[] = $this->badge_line( 'red', 'lang', esc_html__( 'No lang attribute found on the HTML element. This helps search engines and screen readers determine the page language.', 'presswow-seo' ) );
		}

		// 2. Content-Language header.
		$content_lang = $headers['content-language'] ?? '';
		if ( '' !== $content_lang ) {
			/* translators: %s: language code */
			$details[] = $this->badge_line( 'green', 'Content-Language', sprintf( esc_html__( 'Content-Language header: %s', 'presswow-seo' ), $this->code( $content_lang ) ) );

			if ( '' !== $html_lang ) {
				$html_primary    = strtolower( explode( '-', $html_lang )[0] );
				$content_primary = strtolower( explode( '-', trim( explode( ',', $content_lang )[0] ) )[0] );
				if ( $html_primary !== $content_primary ) {
					$status = Audit_Result::worst( $status, Audit_Result::STATUS_YELLOW );
					/* translators: 1: HTML lang value, 2: Content-Language value */
					$details[] = $this->badge_line( 'yellow', __( 'Mismatch', 'presswow-seo' ), sprintf( esc_html__( 'HTML lang attribute (%1$s) does not match Content-Language header (%2$s).', 'presswow-seo' ), $this->code( $html_lang ), $this->code( $content_lang ) ) );
				}
			}
		}

		// 3. Hreflang tags.
		$is_multilingual = null !== $this->language_provider && $this->language_provider->is_multilingual();
		if ( array() !== $hreflangs ) {
			$items = array();
			foreach ( $hreflangs as $lang => $href ) {
				$items[] = '<li>' . $this->code( $lang ) . ' → ' . esc_html( $href ) . '</li>';
			}
			/* translators: %d: number of hreflang tags */
			$hreflang_html = sprintf( esc_html__( 'Found %d hreflang tag(s):', 'presswow-seo' ), count( $hreflangs ) ) . '<ul>' . implode( '', $items ) . '</ul>';
			if ( ! isset( $hreflangs['x-default'] ) && $is_multilingual ) {
				$status         = Audit_Result::worst( $status, Audit_Result::STATUS_YELLOW );
				$hreflang_html .= '<p>' . esc_html__( 'Consider adding an x-default hreflang tag for the default language.', 'presswow-seo' ) . '</p>';
			}
			$details[] = $this->badge_line( 'green', 'hreflang', $hreflang_html );
		} elseif ( $is_multilingual ) {
			$status    = Audit_Result::STATUS_RED;
			$details[] = $this->badge_line( 'red', 'hreflang', esc_html__( 'No hreflang tags found. This is a multilingual site — hreflang tags are important for proper language targeting.', 'presswow-seo' ) );
		} else {
			$details[] = $this->badge_line( 'green', 'hreflang', esc_html__( 'No hreflang tags found. This is expected for a single-language site.', 'presswow-seo' ) );
		}

		return new Audit_Result( $status, $this->detail_list( $details ) );
	}
}
