<?php
/**
 * Base class for Feed Audit checks.
 *
 * @package PressWOW\SEO\Feed_Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Feed_Audit\Feed_Parser;

/**
 * Shared feed check helpers.
 */
abstract class Abstract_Feed_Check {

	/**
	 * Parse the feed response.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return array<string, mixed>
	 */
	protected function parse_feed( Url_Fetcher $fetcher, string $url ): array {
		$parser = new Feed_Parser();
		return $parser->parse( $fetcher->get_body( $url ), $url );
	}

	/**
	 * Render a status badge.
	 *
	 * @param string $status Badge status.
	 * @param string $label  Badge label.
	 * @return string
	 */
	protected function badge( string $status, string $label ): string {
		return '<span class="pwseo-audit__badge pwseo-audit__badge--' . esc_attr( $status ) . '">' . esc_html( $label ) . '</span> ';
	}

	/**
	 * Render detail list.
	 *
	 * @param array<int, string> $items List items.
	 * @return string
	 */
	protected function detail_list( array $items ): string {
		$html = '<ul class="pwseo-audit__detail-list">';
		foreach ( $items as $item ) {
			$html .= '<li>' . $item . '</li>';
		}
		$html .= '</ul>';

		return $html;
	}

	/**
	 * Status from issue counts.
	 *
	 * @param int $errors   Error count.
	 * @param int $warnings Warning count.
	 * @return string
	 */
	protected function status_from_counts( int $errors, int $warnings ): string {
		if ( $errors > 0 ) {
			return Audit_Result::STATUS_RED;
		}

		if ( $warnings > 0 ) {
			return Audit_Result::STATUS_YELLOW;
		}

		return Audit_Result::STATUS_GREEN;
	}

	/**
	 * Check whether a URL starts with http(s).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	protected function is_http_url( string $url ): bool {
		return 1 === preg_match( '#^https?://#i', $url );
	}

	/**
	 * Render remediation guidance for non-passing checks.
	 *
	 * @param string $text    Guidance text.
	 * @param string $example Optional code example.
	 * @param string $source  Optional source URL.
	 * @return string
	 */
	protected function recommendation( string $text, string $example = '', string $source = '' ): string {
		$html = '<div class="pwseo-audit__recommendation"><strong>' . esc_html__( 'How to fix:', 'presswow-seo' ) . '</strong> ' . esc_html( $text );

		if ( '' !== $example ) {
			$html .= '<pre><code>' . esc_html( $example ) . '</code></pre>';
		}

		if ( '' !== $source ) {
			$html .= '<br><a href="' . esc_url( $source ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Reference', 'presswow-seo' ) . '</a>';
		}

		$html .= '</div>';

		return $html;
	}

	/**
	 * Render an image preview for audit details.
	 *
	 * @param string $url   Image URL.
	 * @param string $label Optional image label.
	 * @return string
	 */
	protected function image_preview( string $url, string $label = '', string $alt = '', string $source = '' ): string {
		if ( '' === $url ) {
			return '';
		}

		$html  = '<figure class="pwseo-feed-audit__image-preview">';
		$html .= '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">';
		$html .= '<img src="' . esc_url( $url ) . '" alt="" loading="lazy" />';
		$html .= '</a>';
		$html .= '<figcaption>';
		if ( '' !== $label ) {
			$html .= '<strong>' . esc_html( $label ) . '</strong><br>';
		}
		if ( '' !== $source ) {
			$html .= '<span>' . sprintf(
				/* translators: %s: image source */
				esc_html__( 'Source: %s', 'presswow-seo' ),
				esc_html( $source )
			) . '</span><br>';
		}
		if ( '' !== $alt ) {
			$html .= '<span>' . sprintf(
				/* translators: %s: image alt text */
				esc_html__( 'Alt: %s', 'presswow-seo' ),
				esc_html( $alt )
			) . '</span><br>';
		}
		$html .= '<code>' . esc_html( $url ) . '</code>';
		$html .= '</figcaption>';
		$html .= '</figure>';

		return $html;
	}
}
