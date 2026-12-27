<?php
/**
 * Heading structure audit check.
 *
 * Analyses the full heading hierarchy (H1–H6) for best-practice compliance.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Checks the heading hierarchy for SEO best practices.
 */
class Heading_Structure_Check implements Audit_Check_Interface {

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
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Could not fetch the page to check heading structure.', 'presswow-seo' ) . '</p>'
			);
		}

		// Extract all headings in document order.
		preg_match_all( '/<(h[1-6])[^>]*>(.*?)<\/\1>/is', $body, $matches, PREG_SET_ORDER );

		if ( empty( $matches ) ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'No headings found on this page. Every page should have at least one H1 heading.', 'presswow-seo' ) . '</p>'
			);
		}

		$issues   = array();
		$headings = array();

		foreach ( $matches as $match ) {
			$headings[] = array(
				'level' => (int) substr( $match[1], 1 ),
				'tag'   => strtoupper( $match[1] ),
				'text'  => trim( wp_strip_all_tags( $match[2] ) ),
			);
		}

		// Count H1 tags.
		$h1_count = 0;
		foreach ( $headings as $heading ) {
			if ( 1 === $heading['level'] ) {
				++$h1_count;
			}
		}

		if ( 0 === $h1_count ) {
			$issues[] = esc_html__( 'No H1 heading found. Every page should have exactly one H1.', 'presswow-seo' );
		} elseif ( $h1_count > 1 ) {
			$issues[] = sprintf(
				/* translators: %d: number of H1 tags */
				esc_html__( 'Found %d H1 headings. A page should have exactly one H1.', 'presswow-seo' ),
				$h1_count
			);
		}

		// Check that H1 is the first heading.
		if ( $h1_count > 0 && 1 !== $headings[0]['level'] ) {
			$issues[] = sprintf(
				/* translators: %s: tag name of first heading */
				esc_html__( 'The first heading is %s instead of H1. The H1 should appear before other headings.', 'presswow-seo' ),
				$headings[0]['tag']
			);
		}

		// Check for skipped levels.
		$prev_level = 0;
		foreach ( $headings as $heading ) {
			if ( $prev_level > 0 && $heading['level'] > $prev_level + 1 ) {
				$issues[] = sprintf(
					/* translators: 1: expected tag, 2: actual tag, 3: heading text */
					esc_html__( 'Skipped heading level: jumped from H%1$d to H%2$d ("%3$s"). Do not skip levels (e.g. H2 → H4).', 'presswow-seo' ),
					$prev_level,
					$heading['level'],
					mb_substr( $heading['text'], 0, 50 )
				);
				break; // Only report the first skipped level to keep output concise.
			}
			$prev_level = $heading['level'];
		}

		// Check for empty headings.
		foreach ( $headings as $heading ) {
			if ( '' === $heading['text'] ) {
				$issues[] = sprintf(
					/* translators: %s: heading tag */
					esc_html__( 'Empty %s heading found. Headings should contain descriptive text.', 'presswow-seo' ),
					$heading['tag']
				);
				break; // Only report once.
			}
		}

		// Build heading overview tree.
		$tree_html = '<div class="pwseo-audit__heading-tree">';
		foreach ( $headings as $heading ) {
			$indent     = ( $heading['level'] - 1 ) * 20;
			$text       = '' !== $heading['text'] ? esc_html( mb_substr( $heading['text'], 0, 80 ) ) : '<em>' . esc_html__( '(empty)', 'presswow-seo' ) . '</em>';
			$tree_html .= '<div style="padding-left:' . $indent . 'px">';
			$tree_html .= '<code>' . esc_html( $heading['tag'] ) . '</code> ' . $text;
			$tree_html .= '</div>';
		}
		$tree_html .= '</div>';

		// Build full HTML output.
		$html = '';

		// Summary line.
		$counts = array_count_values( array_column( $headings, 'tag' ) );
		$parts  = array();
		for ( $i = 1; $i <= 6; $i++ ) {
			$tag = 'H' . $i;
			if ( isset( $counts[ $tag ] ) ) {
				$parts[] = $tag . ':&nbsp;' . $counts[ $tag ];
			}
		}
		$html .= '<p class="pwseo-audit__heading-summary">' . implode( ' &middot; ', $parts ) . '</p>';

		$html .= $tree_html;

		if ( ! empty( $issues ) ) {
			$html .= '<ul class="pwseo-audit__issues">';
			foreach ( $issues as $issue ) {
				$html .= '<li>' . $issue . '</li>';
			}
			$html .= '</ul>';
		}

		// Determine status.
		if ( 0 === $h1_count ) {
			return new Audit_Result( Audit_Result::STATUS_RED, $html );
		}

		if ( ! empty( $issues ) ) {
			return new Audit_Result( Audit_Result::STATUS_YELLOW, $html );
		}

		return new Audit_Result( Audit_Result::STATUS_GREEN, $html );
	}
}
