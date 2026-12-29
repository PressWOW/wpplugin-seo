<?php
/**
 * Shared base class for platform preview checks.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Meta_Extractor;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Provides shared fetch, Meta_Extractor, validator links, issues summary, and social card rendering.
 */
abstract class Abstract_Preview_Check extends Abstract_Audit_Check {

	public function get_category(): string {
		return 'preview';
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );
		if ( '' === $body ) {
			return $this->fetch_failed();
		}

		$meta   = new Meta_Extractor( $body, $url );
		$issues = array();
		$html   = $this->render_preview_body( $fetcher, $meta, $url, $body, $issues );

		$validators = $this->get_validators( $url );
		if ( array() !== $validators ) {
			$html .= '<div class="pwseo-preview__validators">';
			foreach ( $validators as $validator ) {
				$html .= '<a href="' . esc_url( $validator['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $validator['label'] ) . '</a>';
			}
			$html .= '</div>';
		}

		$unique_issues = array_values( array_unique( $issues ) );
		if ( array() !== $unique_issues ) {
			$html .= '<p class="pwseo-preview__issues">⚠ ' . esc_html( implode( ', ', $unique_issues ) ) . '</p>';
		}

		return new Audit_Result( $this->resolve_status( $unique_issues ), $html );
	}

	/**
	 * @param array<int, string> $issues Collected issues (by reference).
	 */
	abstract protected function render_preview_body( Url_Fetcher $fetcher, Meta_Extractor $meta, string $url, string $body, array &$issues ): string;

	/**
	 * @return array<int, array{url: string, label: string}>
	 */
	protected function get_validators( string $url ): array {
		return array();
	}

	protected function get_red_issue_threshold(): int {
		return 3;
	}

	/**
	 * @param array<int, string> $unique_issues Deduplicated issues.
	 */
	protected function resolve_status( array $unique_issues ): string {
		$count = count( $unique_issues );
		return $count >= $this->get_red_issue_threshold()
		? Audit_Result::STATUS_RED
		: ( $count > 0 ? Audit_Result::STATUS_YELLOW : Audit_Result::STATUS_GREEN );
	}

	/**
	 * @param array{
	 *     label: string,
	 *     prefix: string,
	 *     card_class?: string,
	 *     image?: string,
	 *     no_image_modifier?: bool,
	 *     image_after?: bool,
	 *     content_class?: string,
	 *     fields: array<string, string>,
	 * } $config Card rendering configuration.
	 */
	protected function render_social_card( array $config ): string {
		$prefix        = $config['prefix'];
		$image         = $config['image'] ?? '';
		$card_class    = $config['card_class'] ?? $prefix;
		$content_class = $config['content_class'] ?? ( $prefix . '__content' );

		if ( '' === $image && ( $config['no_image_modifier'] ?? true ) ) {
			$card_class .= ' ' . $prefix . '--no-image';
		}

		$image_html = '' !== $image
		? '<div class="' . esc_attr( $prefix . '__image-wrap' ) . '"><img class="' . esc_attr( $prefix . '__image' ) . '" src="' . esc_url( $image ) . '" alt="" /></div>'
		: '';

		$content_html = '<div class="' . esc_attr( $content_class ) . '">';
		foreach ( $config['fields'] as $suffix => $text ) {
			if ( '' !== $text ) {
				$content_html .= '<div class="' . esc_attr( $prefix . '__' . $suffix ) . '">' . esc_html( $text ) . '</div>';
			}
		}
		$content_html .= '</div>';

		$inner = ( $config['image_after'] ?? false ) ? ( $content_html . $image_html ) : ( $image_html . $content_html );

		return '<div class="pwseo-preview__card"><div class="pwseo-preview__card-label">' . esc_html( $config['label'] )
		. '</div><div class="' . esc_attr( $card_class ) . '">' . $inner . '</div></div>';
	}
}
