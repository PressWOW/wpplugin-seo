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
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Checks for Schema.org structured data (JSON-LD) presence and validity.
 */
class Json_Ld_Check implements Audit_Check_Interface {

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
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Could not fetch the page to check structured data.', 'presswow-seo' ) . '</p>'
			);
		}

		preg_match_all( '/<script\s+type=["\']application\/ld\+json["\']\s*>(.*?)<\/script>/is', $body, $matches );

		if ( empty( $matches[1] ) ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'No JSON-LD structured data found. Adding structured data helps search engines understand your content.', 'presswow-seo' ) . '</p>'
			);
		}

		$html      = '';
		$blocks    = array();
		$has_error = false;

		foreach ( $matches[1] as $json_string ) {
			$data = json_decode( $json_string, true );

			if ( ! is_array( $data ) ) {
				$has_error = true;
				$html     .= '<p>' . esc_html__( 'Found invalid JSON-LD block (JSON parse error).', 'presswow-seo' ) . '</p>';
				continue;
			}

			$blocks[] = $data;
		}

		// Flatten @graph structures and resolve intra-graph @id references so
		// linked author / publisher / image data is inlined for validation
		// and presentation.
		$items = Schema_Graph_Resolver::flatten_blocks( $blocks );

		$count = count( $matches[1] );
		$html .= '<p>' . sprintf(
			/* translators: %d: number of JSON-LD blocks */
			esc_html__( 'Found %d JSON-LD block(s).', 'presswow-seo' ),
			$count
		) . '</p>';

		// Validate and render each item as a card.
		$validator = new Schema_Validator();
		$presenter = new Schema_Presenter();
		$worst     = 'green';

		foreach ( $items as $item ) {
			$validation = $validator->validate( $item );
			$html      .= $presenter->render_card( $item, $validation );
			$worst      = $this->worst_status( $worst, $validation['status'] );
		}

		// Determine overall status.
		if ( $has_error ) {
			$worst = $this->worst_status( $worst, 'yellow' );
		}

		$status = match ( $worst ) {
			'red'    => Audit_Result::STATUS_RED,
			'yellow' => Audit_Result::STATUS_YELLOW,
			default  => Audit_Result::STATUS_GREEN,
		};

		return new Audit_Result( $status, $html );
	}

	/**
	 * Return the worse of two status strings.
	 *
	 * Order: green < yellow < red.
	 *
	 * @param string $current The current worst status.
	 * @param string $new_status The new status to compare.
	 *
	 * @return string The worse of the two.
	 */
	private function worst_status( string $current, string $new_status ): string {
		$order = array(
			'green'  => 0,
			'yellow' => 1,
			'red'    => 2,
		);

		$current_weight = $order[ $current ] ?? 0;
		$new_weight     = $order[ $new_status ] ?? 0;

		return $new_weight > $current_weight ? $new_status : $current;
	}
}
