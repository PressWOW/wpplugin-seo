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

/**
 * Checks for Open Graph meta tags.
 */
class Open_Graph_Check extends Abstract_Audit_Check {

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
			return $this->fetch_failed( __( 'Could not fetch the page to check Open Graph tags.', 'presswow-seo' ) );
		}

		$meta    = new Meta_Extractor( $body, $url );
		$found   = array();
		$missing = array();

		foreach ( self::REQUIRED_PROPERTIES as $prop ) {
			$value = $meta->get_og( $prop );
			if ( '' !== $value ) {
				$found[ $prop ] = $value;
			} else {
				$missing[] = $prop;
			}
		}

		if ( array() === $found ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'No Open Graph tags found. These are important for social media sharing.', 'presswow-seo' ) . '</p>'
			);
		}

		$html   = $this->render_tag_checklist( __( 'Open Graph tags found:', 'presswow-seo' ), $found, $missing );
		$status = array() === $missing
		? Audit_Result::STATUS_GREEN
		: ( count( $missing ) <= 2 ? Audit_Result::STATUS_YELLOW : Audit_Result::STATUS_RED );

		return new Audit_Result( $status, $html );
	}
}
