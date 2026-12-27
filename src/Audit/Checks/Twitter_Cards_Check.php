<?php
/**
 * Twitter Cards meta tags audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Checks for Twitter Card meta tags.
 */
class Twitter_Cards_Check implements Audit_Check_Interface {

	/**
	 * Essential Twitter Card properties.
	 */
	private const REQUIRED_PROPERTIES = array(
		'twitter:card',
		'twitter:title',
		'twitter:description',
	);

	public function get_id(): string {
		return 'twitter-cards';
	}

	public function get_category(): string {
		return 'structured-data';
	}

	public function get_name(): string {
		return __( 'Twitter Cards', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Checks for Twitter Card meta tags used for rich link previews.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );

		if ( '' === $body ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Could not fetch the page to check Twitter Card tags.', 'presswow-seo' ) . '</p>'
			);
		}

		// Extract all twitter: meta tags.
		preg_match_all( '/<meta\s+(?:property|name)=["\']twitter:([^"\']+)["\']\s+content=["\'](.*?)["\']/is', $body, $matches, PREG_SET_ORDER );
		preg_match_all( '/<meta\s+content=["\'](.*?)["\']\s+(?:property|name)=["\']twitter:([^"\']+)["\']/is', $body, $matches2, PREG_SET_ORDER );

		$twitter_tags = array();
		foreach ( $matches as $match ) {
			$twitter_tags[ 'twitter:' . $match[1] ] = $match[2];
		}
		foreach ( $matches2 as $match ) {
			$twitter_tags[ 'twitter:' . $match[2] ] = $match[1];
		}

		if ( empty( $twitter_tags ) ) {
			// Twitter can fall back to OG tags, so this is a yellow — not red.
			return new Audit_Result(
				Audit_Result::STATUS_YELLOW,
				'<p>' . esc_html__( 'No Twitter Card tags found. Twitter may fall back to Open Graph tags, but explicit Twitter Cards provide better control.', 'presswow-seo' ) . '</p>'
			);
		}

		$missing = array();
		$found   = array();

		foreach ( self::REQUIRED_PROPERTIES as $prop ) {
			if ( isset( $twitter_tags[ $prop ] ) && '' !== $twitter_tags[ $prop ] ) {
				$found[] = $prop;
			} else {
				$missing[] = $prop;
			}
		}

		$html = '<p>' . esc_html__( 'Twitter Card tags found:', 'presswow-seo' ) . '</p><ul>';
		foreach ( $found as $prop ) {
			$value   = $twitter_tags[ $prop ];
			$preview = mb_strlen( $value ) > 60 ? mb_substr( $value, 0, 60 ) . '…' : $value;
			$html   .= '<li>✅ <code>' . esc_html( $prop ) . '</code>: ' . esc_html( $preview ) . '</li>';
		}
		foreach ( $missing as $prop ) {
			$html .= '<li>❌ <code>' . esc_html( $prop ) . '</code>: ' . esc_html__( 'missing', 'presswow-seo' ) . '</li>';
		}
		$html .= '</ul>';

		if ( empty( $missing ) ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $html );
		}

		return new Audit_Result( Audit_Result::STATUS_YELLOW, $html );
	}
}
