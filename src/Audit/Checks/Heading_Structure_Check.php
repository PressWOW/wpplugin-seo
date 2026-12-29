<?php
/**
 * Heading structure audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Checks the heading hierarchy (H1–H6) for SEO best practices.
 */
class Heading_Structure_Check extends Abstract_Audit_Check {

	public function get_id(): string {
		return 'heading-structure';
	}

	public function get_category(): string {
		return 'content-seo';
	}

	public function get_name(): string {
		return __( 'Heading Structure', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Checks the heading hierarchy (H1–H6) for correct nesting and SEO best practices.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );
		if ( '' === $body ) {
			return $this->fetch_failed( __( 'Could not fetch the page to check heading structure.', 'presswow-seo' ) );
		}

		preg_match_all( '/<(h[1-6])[^>]*>(.*?)<\/\1>/is', $body, $matches, PREG_SET_ORDER );
		if ( array() === $matches ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'No headings found on this page. Every page should have at least one H1 heading.', 'presswow-seo' ) . '</p>'
			);
		}

		$counts     = array();
		$issues     = array();
		$h1_count   = 0;
		$prev_level = 0;
		$first_tag  = '';
		$first_lvl  = 0;
		$skipped    = false;
		$has_empty  = false;
		$tree_html  = '<div class="pwseo-audit__heading-tree">';

		foreach ( $matches as $match ) {
			$level          = (int) substr( $match[1], 1 );
			$tag            = strtoupper( $match[1] );
			$text           = trim( wp_strip_all_tags( $match[2] ) );
			$counts[ $tag ] = ( $counts[ $tag ] ?? 0 ) + 1;
			$first_tag      = '' === $first_tag ? $tag : $first_tag;
			$first_lvl      = 0 === $first_lvl ? $level : $first_lvl;
			$h1_count      += 1 === $level ? 1 : 0;

			if ( ! $skipped && $prev_level > 0 && $level > $prev_level + 1 ) {
				$skipped = true;
				/* translators: 1: expected tag, 2: actual tag, 3: heading text */
				$issues[] = sprintf( esc_html__( 'Skipped heading level: jumped from H%1$d to H%2$d ("%3$s"). Do not skip levels (e.g. H2 → H4).', 'presswow-seo' ), $prev_level, $level, esc_html( mb_substr( $text, 0, 50 ) ) );
			}
			if ( ! $has_empty && '' === $text ) {
				$has_empty = true;
				/* translators: %s: heading tag */
				$issues[] = sprintf( esc_html__( 'Empty %s heading found. Headings should contain descriptive text.', 'presswow-seo' ), $tag );
			}

			$prev_level = $level;
			$display    = '' !== $text ? esc_html( mb_substr( $text, 0, 80 ) ) : '<em>' . esc_html__( '(empty)', 'presswow-seo' ) . '</em>';
			$tree_html .= '<div style="padding-left:' . ( ( $level - 1 ) * 20 ) . 'px">' . $this->code( $tag ) . ' ' . $display . '</div>';
		}

		$h1_issues = array();
		if ( 0 === $h1_count ) {
			$h1_issues[] = esc_html__( 'No H1 heading found. Every page should have exactly one H1.', 'presswow-seo' );
		} elseif ( $h1_count > 1 ) {
			/* translators: %d: number of H1 tags */
			$h1_issues[] = sprintf( esc_html__( 'Found %d H1 headings. A page should have exactly one H1.', 'presswow-seo' ), $h1_count );
		}
		if ( $h1_count > 0 && 1 !== $first_lvl ) {
			/* translators: %s: tag name of first heading */
			$h1_issues[] = sprintf( esc_html__( 'The first heading is %s instead of H1. The H1 should appear before other headings.', 'presswow-seo' ), $first_tag );
		}

		$issues = array_merge( $h1_issues, $issues );
		$parts  = array();
		for ( $i = 1; $i <= 6; $i++ ) {
			$tag = 'H' . $i;
			if ( isset( $counts[ $tag ] ) ) {
				$parts[] = $tag . ':&nbsp;' . $counts[ $tag ];
			}
		}

		$html = '<p class="pwseo-audit__heading-summary">' . implode( ' &middot; ', $parts ) . '</p>' . $tree_html . '</div>'
		. ( array() !== $issues ? '<ul class="pwseo-audit__issues"><li>' . implode( '</li><li>', $issues ) . '</li></ul>' : '' );

		$status = 0 === $h1_count
		? Audit_Result::STATUS_RED
		: ( array() !== $issues ? Audit_Result::STATUS_YELLOW : Audit_Result::STATUS_GREEN );

		return new Audit_Result( $status, $html );
	}
}
