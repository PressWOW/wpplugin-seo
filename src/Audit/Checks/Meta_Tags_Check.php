<?php
/**
 * Meta tags audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Checks title tag and meta description for presence and optimal length.
 */
class Meta_Tags_Check extends Abstract_Audit_Check {

	public function get_id(): string {
		return 'meta-tags';
	}

	public function get_category(): string {
		return 'content-seo';
	}

	public function get_name(): string {
		return __( 'Title & Meta Description', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Checks the title tag (50–60 chars) and meta description (120–160 chars) for presence and optimal length.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );
		if ( '' === $body ) {
			return $this->fetch_failed( __( 'Could not fetch the page to check meta tags.', 'presswow-seo' ) );
		}

		$title_value = preg_match( '/<title[^>]*>(.*?)<\/title>/is', $body, $m )
		? trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) )
		: null;

		$title_result = $this->evaluate_tag(
			'title',
			$title_value,
			array( 50, 60, 30, 70, 0 ),
			array(
				__( 'No title tag found on this page.', 'presswow-seo' ),
				__( 'Title tag is empty.', 'presswow-seo' ),
				__( 'Title length is acceptable but not optimal. Aim for 50–60 characters.', 'presswow-seo' ),
				__( 'Title length is outside the recommended range. Aim for 50–60 characters.', 'presswow-seo' ),
			)
		);

		$desc_result = $this->evaluate_tag(
			'description',
			$this->extract_meta_description( $body ),
			array( 120, 160, 70, 200, 100 ),
			array(
				__( 'No meta description found on this page.', 'presswow-seo' ),
				__( 'Meta description is empty.', 'presswow-seo' ),
				__( 'Meta description length is acceptable but not optimal. Aim for 120–160 characters.', 'presswow-seo' ),
				__( 'Meta description length is outside the recommended range. Aim for 120–160 characters.', 'presswow-seo' ),
			)
		);

		return new Audit_Result(
			Audit_Result::worst( $title_result['status'], $desc_result['status'] ),
			$this->detail_list( array( $title_result['detail'], $desc_result['detail'] ) )
		);
	}

	private function extract_meta_description( string $body ): ?string {
		$processor = new \WP_HTML_Tag_Processor( $body );
		while ( $processor->next_tag( 'META' ) ) {
			$name = $processor->get_attribute( 'name' );
			if ( is_string( $name ) && 'description' === strtolower( trim( $name ) ) ) {
				$content = $processor->get_attribute( 'content' );
				return is_string( $content ) ? trim( $content ) : '';
			}
		}
		return null;
	}

	/**
	 * @param array{int, int, int, int, int}             $bounds   Optimal min/max, acceptable min/max, preview limit.
	 * @param array{string, string, string, string}      $messages Missing, empty, warn, and error messages.
	 * @return array{status: string, detail: string}
	 */
	private function evaluate_tag( string $badge, ?string $value, array $bounds, array $messages ): array {
		list( $opt_min, $opt_max, $acc_min, $acc_max, $preview_max ) = $bounds;
		list( $missing_msg, $empty_msg, $warn_msg, $error_msg )      = $messages;

		if ( null === $value || '' === $value ) {
			return array(
				'status' => Audit_Result::STATUS_RED,
				'detail' => $this->badge_line( 'red', $badge, esc_html( null === $value ? $missing_msg : $empty_msg ) ),
			);
		}

		$length  = mb_strlen( $value );
		$preview = ( $preview_max > 0 && $length > $preview_max ) ? mb_substr( $value, 0, $preview_max ) . '…' : $value;
		/* translators: 1: text preview, 2: character count */
		$summary = sprintf( esc_html__( '"%1$s" (%2$d characters)', 'presswow-seo' ), esc_html( $preview ), $length );

		if ( $length >= $opt_min && $length <= $opt_max ) {
			return array(
				'status' => Audit_Result::STATUS_GREEN,
				'detail' => $this->badge_line( 'green', $badge, $summary ),
			);
		}

		$is_warn = $length >= $acc_min && $length <= $acc_max;
		$status  = $is_warn ? Audit_Result::STATUS_YELLOW : Audit_Result::STATUS_RED;

		return array(
			'status' => $status,
			'detail' => $this->badge_line( $status, $badge, $summary . '<br>' . esc_html( $is_warn ? $warn_msg : $error_msg ) ),
		);
	}
}
