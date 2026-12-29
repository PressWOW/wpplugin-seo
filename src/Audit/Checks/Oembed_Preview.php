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

/**
 * Shows how the page appears when embedded via WordPress oEmbed.
 */
class Oembed_Preview extends Abstract_Preview_Check {

	private bool $missing_both = false;

	public function get_id(): string {
		return 'preview-oembed';
	}

	public function get_name(): string {
		return __( 'oEmbed', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Preview of how this page appears when embedded in other WordPress sites.', 'presswow-seo' );
	}

	protected function render_preview_body( Url_Fetcher $fetcher, Meta_Extractor $meta, string $url, string $body, array &$issues ): string {
		$oembed_data = $this->fetch_oembed_data( $fetcher, $body, $url );
		$title       = is_array( $oembed_data ) && is_string( $oembed_data['title'] ?? null ) ? $oembed_data['title'] : $meta->get_title();
		$site_name   = is_array( $oembed_data ) && is_string( $oembed_data['provider_name'] ?? null ) ? $oembed_data['provider_name'] : $meta->get_site_name();
		$image       = is_array( $oembed_data ) && is_string( $oembed_data['thumbnail_url'] ?? null ) ? $oembed_data['thumbnail_url'] : $meta->get_best_image();
		$favicon     = $meta->get_favicon();
		$excerpt     = $meta->get_best_description();

		if ( null === $oembed_data ) {
			$issues[] = __( 'No oEmbed endpoint found', 'presswow-seo' );
		}
		if ( '' === $title ) {
			$issues[] = __( 'Missing title', 'presswow-seo' );
		}
		$this->missing_both = ( null === $oembed_data && '' === $title );

		return '<div class="pwseo-oembed">'
		. ( '' !== $image ? '<div class="pwseo-oembed__image-wrap"><img class="pwseo-oembed__image" src="' . esc_url( $image ) . '" alt="" /></div>' : '' )
		. '<div class="pwseo-oembed__content">'
		. '<div class="pwseo-oembed__title">' . esc_html( '' !== $title ? $title : __( '(No title)', 'presswow-seo' ) ) . '</div>'
		. ( '' !== $excerpt ? '<div class="pwseo-oembed__excerpt">' . esc_html( $this->truncate( $excerpt, 120, '...' ) ) . '</div>' : '' )
		. '<div class="pwseo-oembed__footer">'
		. ( '' !== $favicon ? '<img class="pwseo-oembed__favicon" src="' . esc_url( $favicon ) . '" alt="" width="16" height="16" />' : '' )
		. '<span class="pwseo-oembed__site-name">' . esc_html( $site_name ) . '</span></div></div></div>'
		. '<p class="pwseo-preview__validator"><a href="' . esc_url( add_query_arg( 'embed', 'true', $url ) ) . '" target="_blank" rel="noopener">'
		. esc_html__( 'Open oEmbed preview →', 'presswow-seo' ) . '</a></p>';
	}

	protected function resolve_status( array $unique_issues ): string {
		if ( $this->missing_both ) {
			return Audit_Result::STATUS_RED;
		}
		return array() !== $unique_issues ? Audit_Result::STATUS_YELLOW : Audit_Result::STATUS_GREEN;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function fetch_oembed_data( Url_Fetcher $fetcher, string $body, string $base_url ): ?array {
		$processor = new \WP_HTML_Tag_Processor( $body );
		while ( $processor->next_tag( 'LINK' ) ) {
			if ( 'application/json+oembed' !== strtolower( (string) $processor->get_attribute( 'type' ) ) ) {
				continue;
			}
			$href = $processor->get_attribute( 'href' );
			if ( ! is_string( $href ) || '' === $href ) {
				continue;
			}
			$response = $fetcher->fetch( \WP_Http::make_absolute_url( $href, $base_url ) );
			if ( ! is_wp_error( $response ) ) {
				$decoded = json_decode( $response['body'], true );
				return is_array( $decoded ) ? $decoded : null;
			}
			break;
		}
		return null;
	}
}
