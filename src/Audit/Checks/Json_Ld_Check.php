<?php
/**
 * Schema Markup (JSON-LD) audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Schema_Graph_Resolver;
use PressWOW\SEO\Audit\Schema_Presenter;
use PressWOW\SEO\Audit\Schema_Validator;
use PressWOW\SEO\Audit\Url_Fetcher;

class Json_Ld_Check extends Abstract_Audit_Check {

	public function get_id(): string {
		return 'json-ld';
	}

	public function get_category(): string {
		return 'structured-data';
	}

	public function get_name(): string {
		return __( 'Schema Markup', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Checks for structured data (Schema.org) on the page.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );
		if ( '' === $body ) {
			return $this->fetch_failed( __( 'Could not fetch the page to check structured data.', 'presswow-seo' ) );
		}

		preg_match_all( '/<script\b[^>]*\btype=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $body, $matches );
		if ( empty( $matches[1] ) ) {
			return new Audit_Result( Audit_Result::STATUS_RED, '<p>' . esc_html__( 'No JSON-LD structured data found. Adding structured data helps search engines understand your content.', 'presswow-seo' ) . '</p>' );
		}

		$html   = '';
		$blocks = array();
		$status = Audit_Result::STATUS_GREEN;

		foreach ( $matches[1] as $json_string ) {
			$data = json_decode( $json_string, true );
			if ( ! is_array( $data ) ) {
				$status = Audit_Result::STATUS_YELLOW;
				$html  .= '<p>' . esc_html__( 'Found invalid JSON-LD block (JSON parse error).', 'presswow-seo' ) . '</p>';
				continue;
			}
			$blocks[] = $data;
		}

		/* translators: %d: number of JSON-LD blocks */
		$html     .= '<p>' . sprintf( esc_html__( 'Found %d JSON-LD block(s).', 'presswow-seo' ), count( $matches[1] ) ) . '</p>';
		$validator = new Schema_Validator();
		$presenter = new Schema_Presenter();

		foreach ( Schema_Graph_Resolver::flatten_blocks( $blocks ) as $item ) {
			$validation = $validator->validate( $item );
			$html      .= $presenter->render_card( $item, $validation );
			$status     = Audit_Result::worst( $status, $validation['status'] );
		}

		return new Audit_Result( $status, $html );
	}
}
