<?php
/**
 * Meta tags audit check.
 *
 * Combines title tag and meta description analysis.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Checks title tag and meta description for presence and optimal length.
 */
class Meta_Tags_Check implements Audit_Check_Interface {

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
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Could not fetch the page to check meta tags.', 'presswow-seo' ) . '</p>'
			);
		}

		$details      = array();
		$title_status = 'green';
		$desc_status  = 'green';

		// 1. Title tag.
		if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $body, $title_match ) ) {
			$title  = trim( html_entity_decode( wp_strip_all_tags( $title_match[1] ), ENT_QUOTES, 'UTF-8' ) );
			$length = mb_strlen( $title );

			if ( 0 === $length ) {
				$title_status = 'red';
				$details[]    = '<span class="pwseo-audit__badge pwseo-audit__badge--red">title</span> '
				. esc_html__( 'Title tag is empty.', 'presswow-seo' );
			} else {
				$title_html = sprintf(
					/* translators: 1: title text, 2: character count */
					esc_html__( '"%1$s" (%2$d characters)', 'presswow-seo' ),
					esc_html( $title ),
					$length
				);

				if ( $length >= 50 && $length <= 60 ) {
					$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">title</span> ' . $title_html;
				} elseif ( $length >= 30 && $length <= 70 ) {
					$title_status = 'yellow';
					$details[]    = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">title</span> '
					. $title_html . '<br>'
					. esc_html__( 'Title length is acceptable but not optimal. Aim for 50–60 characters.', 'presswow-seo' );
				} else {
					$title_status = 'red';
					$details[]    = '<span class="pwseo-audit__badge pwseo-audit__badge--red">title</span> '
					. $title_html . '<br>'
					. esc_html__( 'Title length is outside the recommended range. Aim for 50–60 characters.', 'presswow-seo' );
				}
			}
		} else {
			$title_status = 'red';
			$details[]    = '<span class="pwseo-audit__badge pwseo-audit__badge--red">title</span> '
			. esc_html__( 'No title tag found on this page.', 'presswow-seo' );
		}

		// 2. Meta description.
		$has_desc = preg_match( '/<meta\s+name=["\']description["\']\s+content=["\'](.*?)["\']/is', $body, $desc_match )
		|| preg_match( '/<meta\s+content=["\'](.*?)["\']\s+name=["\']description["\']/is', $body, $desc_match );

		if ( $has_desc ) {
			$description = trim( html_entity_decode( $desc_match[1], ENT_QUOTES, 'UTF-8' ) );
			$length      = mb_strlen( $description );

			if ( 0 === $length ) {
				$desc_status = 'red';
				$details[]   = '<span class="pwseo-audit__badge pwseo-audit__badge--red">description</span> '
				. esc_html__( 'Meta description is empty.', 'presswow-seo' );
			} else {
				$preview   = mb_strlen( $description ) > 100 ? mb_substr( $description, 0, 100 ) . '…' : $description;
				$desc_html = sprintf(
					/* translators: 1: description preview, 2: character count */
					esc_html__( '"%1$s" (%2$d characters)', 'presswow-seo' ),
					esc_html( $preview ),
					$length
				);

				if ( $length >= 120 && $length <= 160 ) {
					$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">description</span> ' . $desc_html;
				} elseif ( $length >= 70 && $length <= 200 ) {
					$desc_status = 'yellow';
					$details[]   = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">description</span> '
					. $desc_html . '<br>'
					. esc_html__( 'Meta description length is acceptable but not optimal. Aim for 120–160 characters.', 'presswow-seo' );
				} else {
					$desc_status = 'red';
					$details[]   = '<span class="pwseo-audit__badge pwseo-audit__badge--red">description</span> '
					. $desc_html . '<br>'
					. esc_html__( 'Meta description length is outside the recommended range. Aim for 120–160 characters.', 'presswow-seo' );
				}
			}
		} else {
			$desc_status = 'red';
			$details[]   = '<span class="pwseo-audit__badge pwseo-audit__badge--red">description</span> '
			. esc_html__( 'No meta description found on this page.', 'presswow-seo' );
		}

		// Build output HTML.
		$html = '<ul class="pwseo-audit__detail-list">';
		foreach ( $details as $detail ) {
			$html .= '<li>' . $detail . '</li>';
		}
		$html .= '</ul>';

		// Determine overall status (worst of the two).
		$status_priority = array(
			'red'    => 0,
			'yellow' => 1,
			'green'  => 2,
		);

		$worst = $status_priority[ $title_status ] <= $status_priority[ $desc_status ]
		? $title_status
		: $desc_status;

		return new Audit_Result( $worst, $html );
	}
}
