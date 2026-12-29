<?php
/**
 * Shared base class for SEO and Feed audit checks.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Provides common HTML formatting, escaping, and validation helpers for audit checks.
 */
abstract class Abstract_Audit_Check implements Audit_Check_Interface {

	protected function badge( string $color, string $label ): string {
		return '<span class="pwseo-audit__badge pwseo-audit__badge--' . esc_attr( $color ) . '">' . esc_html( $label ) . '</span>';
	}

	protected function badge_line( string $color, string $label, string $body_html ): string {
		return $this->badge( $color, $label ) . ' ' . $body_html;
	}

	protected function code( string $value ): string {
		return '<code>' . esc_html( $value ) . '</code>';
	}

	/**
	 * @param array<int, string> $items Escaped HTML list items.
	 */
	protected function detail_list( array $items ): string {
		return array() === $items
		? '<ul class="pwseo-audit__detail-list"></ul>'
		: '<ul class="pwseo-audit__detail-list"><li>' . implode( '</li><li>', $items ) . '</li></ul>';
	}

	protected function single_result( string $status, string $label, string $body_html ): Audit_Result {
		return new Audit_Result( $status, $this->detail_list( array( $this->badge_line( $status, $label, $body_html ) ) ) );
	}

	/**
	 * Safely escape each value individually, wrap in <code>, and join with commas.
	 *
	 * @param array<int, string> $values Plain-text values.
	 */
	protected function code_list( array $values ): string {
		return implode( ', ', array_map( fn( string $value ): string => $this->code( $value ), $values ) );
	}

	protected function recommendation( string $text, string $example = '', string $source = '' ): string {
		$html = '<div class="pwseo-audit__recommendation"><strong>' . esc_html__( 'How to fix:', 'presswow-seo' ) . '</strong> ' . esc_html( $text );
		if ( '' !== $example ) {
			$html .= '<pre><code>' . esc_html( $example ) . '</code></pre>';
		}
		if ( '' !== $source ) {
			$html .= '<br><a href="' . esc_url( $source ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Reference', 'presswow-seo' ) . '</a>';
		}
		return $html . '</div>';
	}

	protected function truncate( string $text, int $max, string $suffix = '…' ): string {
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		return mb_substr( $text, 0, max( 1, $max - mb_strlen( $suffix ) ) ) . $suffix;
	}

	protected function format_size( int $bytes ): string {
		if ( 0 === $bytes ) {
			return '—';
		}
		return $bytes >= 1024 * 1024
		? number_format( $bytes / ( 1024 * 1024 ), 1 ) . "\xc2\xa0MB"
		: number_format( $bytes / 1024, 1 ) . "\xc2\xa0KB";
	}

	protected function fetch_failed( ?string $message = null ): Audit_Result {
		return new Audit_Result(
			Audit_Result::STATUS_RED,
			'<p>' . esc_html( $message ?? __( 'Could not fetch the page.', 'presswow-seo' ) ) . '</p>'
		);
	}

	protected function is_http_url( string $url ): bool {
		return 1 === preg_match( '#^https?://#i', $url );
	}

	protected function url_origin( string $url ): string {
		$parsed = wp_parse_url( $url );
		$port   = isset( $parsed['port'] ) ? ':' . (int) $parsed['port'] : '';

		return ( $parsed['scheme'] ?? 'https' ) . '://' . ( $parsed['host'] ?? '' ) . $port;
	}

	/**
	 * Parse an XML string with isolated libxml error handling (restores previous state).
	 *
	 * @return array{xml: \SimpleXMLElement|false, errors: array<int, \LibXMLError>}
	 */
	public static function parse_xml( string $raw ): array {
		$previous = libxml_use_internal_errors( true );
		libxml_clear_errors();
		$xml    = simplexml_load_string( $raw, 'SimpleXMLElement', LIBXML_NONET );
		$errors = libxml_get_errors();
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return array(
			'xml'    => $xml,
			'errors' => $errors,
		);
	}

	/**
	 * Render a checklist of found and missing meta tags (Open Graph / Twitter Cards).
	 *
	 * @param string                $heading Heading text.
	 * @param array<string, string> $found   Found property => value pairs.
	 * @param array<int, string>    $missing Missing property names.
	 */
	protected function render_tag_checklist( string $heading, array $found, array $missing ): string {
		$html = '<p>' . esc_html( $heading ) . '</p><ul>';
		foreach ( $found as $prop => $value ) {
			$preview = mb_strlen( $value ) > 60 ? mb_substr( $value, 0, 60 ) . '…' : $value;
			$html   .= '<li>✅ ' . $this->code( $prop ) . ': ' . esc_html( $preview ) . '</li>';
		}
		foreach ( $missing as $prop ) {
			$html .= '<li>❌ ' . $this->code( $prop ) . ': ' . esc_html__( 'missing', 'presswow-seo' ) . '</li>';
		}
		return $html . '</ul>';
	}
}
