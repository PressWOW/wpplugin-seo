<?php
/**
 * WordPress oEmbed preview check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Meta_Extractor;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Shows how the page appears when embedded via WordPress oEmbed.
 */
class Oembed_Preview implements Audit_Check_Interface {

	public function get_id(): string {
		return 'preview-oembed';
	}

	public function get_category(): string {
		return 'preview';
	}

	public function get_name(): string {
		return __( 'oEmbed', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Preview of how this page appears when embedded in other WordPress sites.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );

		if ( '' === $body ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Could not fetch the page.', 'presswow-seo' ) . '</p>'
			);
		}

		$meta = new Meta_Extractor( $body, $url );

		// Try to discover oEmbed endpoint from HTML.
		$oembed_data = null;
		if ( preg_match( '/<link[^>]+type=["\']application\/json\+oembed["\']\s+[^>]*href=["\'](.*?)["\']/is', $body, $m )
			|| preg_match( '/<link[^>]+href=["\'](.*?)["\']\s+[^>]*type=["\']application\/json\+oembed["\']/is', $body, $m )
		) {
			$oembed_url      = html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' );
			$oembed_response = $fetcher->fetch( $oembed_url );

			if ( ! is_wp_error( $oembed_response ) ) {
				$oembed_data = json_decode( $oembed_response['body'], true );
			}
		}

		$title     = $oembed_data['title'] ?? $meta->get_title();
		$site_name = $oembed_data['provider_name'] ?? $meta->get_site_name();
		$image     = $oembed_data['thumbnail_url'] ?? $meta->get_best_image();
		$favicon   = $meta->get_favicon();

		$issues = array();
		if ( null === $oembed_data ) {
			$issues[] = __( 'No oEmbed endpoint found', 'presswow-seo' );
		}
		if ( '' === $title ) {
			$issues[] = __( 'Missing title', 'presswow-seo' );
		}

		$display_title = '' !== $title ? $title : __( '(No title)', 'presswow-seo' );

		// Build WordPress embed preview.
		$html = '<div class="pwseo-oembed">';

		if ( '' !== $image ) {
			$html .= '<div class="pwseo-oembed__image-wrap">';
			$html .= '<img class="pwseo-oembed__image" src="' . esc_url( $image ) . '" alt="" />';
			$html .= '</div>';
		}

		$html .= '<div class="pwseo-oembed__content">';
		$html .= '<div class="pwseo-oembed__title">' . esc_html( $display_title ) . '</div>';

		// Excerpt from description.
		$excerpt = $meta->get_best_description();
		if ( '' !== $excerpt ) {
			if ( mb_strlen( $excerpt ) > 120 ) {
				$excerpt = mb_substr( $excerpt, 0, 117 ) . '...';
			}
			$html .= '<div class="pwseo-oembed__excerpt">' . esc_html( $excerpt ) . '</div>';
		}

		$html .= '<div class="pwseo-oembed__footer">';
		if ( '' !== $favicon ) {
			$html .= '<img class="pwseo-oembed__favicon" src="' . esc_url( $favicon ) . '" alt="" width="16" height="16" />';
		}
		$html .= '<span class="pwseo-oembed__site-name">' . esc_html( $site_name ) . '</span>';
		$html .= '</div>';
		$html .= '</div>';
		$html .= '</div>';

		// Link to embed preview.
		$embed_url = add_query_arg( 'embed', 'true', $url );
		$html     .= '<p class="pwseo-preview__validator">';
		$html     .= '<a href="' . esc_url( $embed_url ) . '" target="_blank" rel="noopener">';
		$html     .= esc_html__( 'Open oEmbed preview →', 'presswow-seo' );
		$html     .= '</a></p>';

		if ( ! empty( $issues ) ) {
			$html .= '<p class="pwseo-preview__issues">⚠ ' . esc_html( implode( ', ', $issues ) ) . '</p>';
		}

		$status = Audit_Result::STATUS_GREEN;
		if ( null === $oembed_data && '' === $title ) {
			$status = Audit_Result::STATUS_RED;
		} elseif ( ! empty( $issues ) ) {
			$status = Audit_Result::STATUS_YELLOW;
		}

		return new Audit_Result( $status, $html );
	}
}
