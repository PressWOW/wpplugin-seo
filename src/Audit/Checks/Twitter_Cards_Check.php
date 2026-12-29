<?php
/**
 * Twitter Cards meta tags audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Meta_Extractor;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Checks for Twitter Card meta tags.
 */
class Twitter_Cards_Check extends Abstract_Audit_Check {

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
			return $this->fetch_failed( __( 'Could not fetch the page to check Twitter Card tags.', 'presswow-seo' ) );
		}

		$meta = new Meta_Extractor( $body, $url );
		if ( array() === $meta->get_all_twitter() ) {
			return new Audit_Result(
				Audit_Result::STATUS_YELLOW,
				'<p>' . esc_html__( 'No Twitter Card tags found. Twitter may fall back to Open Graph tags, but explicit Twitter Cards provide better control.', 'presswow-seo' ) . '</p>'
			);
		}

		$found   = array();
		$missing = array();

		foreach ( self::REQUIRED_PROPERTIES as $prop ) {
			$value = $meta->get_twitter( $prop );
			if ( '' !== $value ) {
				$found[ $prop ] = $value;
			} else {
				$missing[] = $prop;
			}
		}

		$html   = $this->render_tag_checklist( __( 'Twitter Card tags found:', 'presswow-seo' ), $found, $missing );
		$status = array() === $missing ? Audit_Result::STATUS_GREEN : Audit_Result::STATUS_YELLOW;

		return new Audit_Result( $status, $html );
	}
}
