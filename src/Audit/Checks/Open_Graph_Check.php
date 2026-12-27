<?php
/**
 * Open Graph meta tags audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Meta_Extractor;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Checks for Open Graph meta tags.
 */
class Open_Graph_Check implements Audit_Check_Interface {

	/**
	 * Essential OG properties.
	 */
	private const REQUIRED_PROPERTIES = array(
		'og:title',
		'og:description',
		'og:image',
		'og:url',
		'og:type',
	);

	public function get_id(): string {
		return 'open-graph';
	}

	public function get_category(): string {
		return 'structured-data';
	}

	public function get_name(): string {
		return __( 'Open Graph Tags', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Checks for essential Open Graph meta tags used by social media platforms.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );

		if ( '' === $body ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Could not fetch the page to check Open Graph tags.', 'presswow-seo' ) . '</p>'
			);
		}

		$meta = new Meta_Extractor( $body, $url );

		// Check each required OG property via Meta_Extractor.
		$missing = array();
		$found   = array();

		foreach ( self::REQUIRED_PROPERTIES as $prop ) {
			$value = $meta->get_og( $prop );

			if ( '' !== $value ) {
				$found[ $prop ] = $value;
			} else {
				$missing[] = $prop;
			}
		}

		if ( empty( $found ) ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'No Open Graph tags found. These are important for social media sharing.', 'presswow-seo' ) . '</p>'
			);
		}

		$html = '<p>' . esc_html__( 'Open Graph tags found:', 'presswow-seo' ) . '</p><ul>';
		foreach ( $found as $prop => $value ) {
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

		if ( count( $missing ) <= 2 ) {
			return new Audit_Result( Audit_Result::STATUS_YELLOW, $html );
		}

		return new Audit_Result( Audit_Result::STATUS_RED, $html );
	}
}
