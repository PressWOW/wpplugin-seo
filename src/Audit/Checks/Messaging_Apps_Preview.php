<?php
/**
 * Messaging apps preview check (WhatsApp, Telegram, Signal).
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
 * Shows how the page would appear when shared in WhatsApp, Telegram, and Signal.
 */
class Messaging_Apps_Preview implements Audit_Check_Interface {

	public function get_id(): string {
		return 'preview-messaging-apps';
	}

	public function get_category(): string {
		return 'preview';
	}

	public function get_name(): string {
		return __( 'Messaging Apps', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Preview of how this page appears in WhatsApp, Telegram, and Signal.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );

		if ( '' === $body ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Could not fetch the page.', 'presswow-seo' ) . '</p>'
			);
		}

		$meta   = new Meta_Extractor( $body, $url );
		$issues = array();

		$html  = '<div class="pwseo-preview__grid">';
		$html .= $this->render_whatsapp( $meta, $url, $issues );
		$html .= $this->render_telegram( $meta, $url, $issues );
		$html .= $this->render_signal( $meta, $url, $issues );
		$html .= '</div>';

		if ( ! empty( $issues ) ) {
			$unique = array_unique( $issues );
			$html  .= '<p class="pwseo-preview__issues">⚠ ' . esc_html( implode( ', ', $unique ) ) . '</p>';
		}

		$status = Audit_Result::STATUS_GREEN;
		if ( count( array_unique( $issues ) ) >= 3 ) {
			$status = Audit_Result::STATUS_RED;
		} elseif ( ! empty( $issues ) ) {
			$status = Audit_Result::STATUS_YELLOW;
		}

		return new Audit_Result( $status, $html );
	}

	/**
	 * Render WhatsApp link preview.
	 *
	 * WhatsApp uses OG tags. Shows image on top, bold title, description, and
	 * domain — all inside a chat-bubble-like card. Without image, only text shown.
	 *
	 * @param Meta_Extractor       $meta   Meta extractor.
	 * @param string               $url    Audited URL.
	 * @param array<int, string>   $issues Collected issues (by reference).
	 * @return string HTML.
	 */
	private function render_whatsapp( Meta_Extractor $meta, string $url, array &$issues ): string {
		$title  = '' !== $meta->get_og( 'og:title' ) ? $meta->get_og( 'og:title' ) : $meta->get_title();
		$desc   = '' !== $meta->get_og( 'og:description' ) ? $meta->get_og( 'og:description' ) : $meta->get_description();
		$image  = $meta->get_og( 'og:image' );
		$domain = $meta->get_domain();

		if ( '' === $meta->get_og( 'og:title' ) ) {
			$issues[] = __( 'Missing og:title', 'presswow-seo' );
		}
		if ( '' === $image ) {
			$issues[] = __( 'Missing og:image', 'presswow-seo' );
		}

		$display_title = '' !== $title ? $title : __( '(No title)', 'presswow-seo' );
		$display_desc  = '' !== $desc ? $desc : '';
		if ( mb_strlen( $display_title ) > 65 ) {
			$display_title = mb_substr( $display_title, 0, 62 ) . '...';
		}
		if ( mb_strlen( $display_desc ) > 155 ) {
			$display_desc = mb_substr( $display_desc, 0, 152 ) . '...';
		}

		$card_class = 'pwseo-wa';
		if ( '' === $image ) {
			$card_class .= ' pwseo-wa--no-image';
		}

		$html  = '<div class="pwseo-preview__card">';
		$html .= '<div class="pwseo-preview__card-label">WhatsApp</div>';
		$html .= '<div class="' . esc_attr( $card_class ) . '">';

		if ( '' !== $image ) {
			$html .= '<div class="pwseo-wa__image-wrap">';
			$html .= '<img class="pwseo-wa__image" src="' . esc_url( $image ) . '" alt="" />';
			$html .= '</div>';
		}

		$html .= '<div class="pwseo-wa__content">';
		$html .= '<div class="pwseo-wa__title">' . esc_html( $display_title ) . '</div>';
		if ( '' !== $display_desc ) {
			$html .= '<div class="pwseo-wa__description">' . esc_html( $display_desc ) . '</div>';
		}
		$html .= '<div class="pwseo-wa__domain">' . esc_html( $domain ) . '</div>';
		$html .= '</div>';
		$html .= '</div></div>';

		return $html;
	}

	/**
	 * Render Telegram link preview.
	 *
	 * Telegram uses OG tags. Shows a card with a left blue accent bar,
	 * site name, title, description, and image (if available).
	 *
	 * @param Meta_Extractor       $meta   Meta extractor.
	 * @param string               $url    Audited URL.
	 * @param array<int, string>   $issues Collected issues (by reference).
	 * @return string HTML.
	 */
	private function render_telegram( Meta_Extractor $meta, string $url, array &$issues ): string {
		$title     = '' !== $meta->get_og( 'og:title' ) ? $meta->get_og( 'og:title' ) : $meta->get_title();
		$desc      = '' !== $meta->get_og( 'og:description' ) ? $meta->get_og( 'og:description' ) : $meta->get_description();
		$image     = $meta->get_og( 'og:image' );
		$site_name = $meta->get_site_name();

		if ( '' === $title && '' === $meta->get_og( 'og:title' ) ) {
			$issues[] = __( 'Missing og:title', 'presswow-seo' );
		}

		$display_title = '' !== $title ? $title : __( '(No title)', 'presswow-seo' );
		$display_desc  = '' !== $desc ? $desc : '';
		if ( mb_strlen( $display_title ) > 80 ) {
			$display_title = mb_substr( $display_title, 0, 77 ) . '...';
		}
		if ( mb_strlen( $display_desc ) > 160 ) {
			$display_desc = mb_substr( $display_desc, 0, 157 ) . '...';
		}

		$html  = '<div class="pwseo-preview__card">';
		$html .= '<div class="pwseo-preview__card-label">Telegram</div>';
		$html .= '<div class="pwseo-tg">';
		$html .= '<div class="pwseo-tg__body">';
		$html .= '<div class="pwseo-tg__site-name">' . esc_html( $site_name ) . '</div>';
		$html .= '<div class="pwseo-tg__title">' . esc_html( $display_title ) . '</div>';

		if ( '' !== $display_desc ) {
			$html .= '<div class="pwseo-tg__description">' . esc_html( $display_desc ) . '</div>';
		}

		$html .= '</div>';

		if ( '' !== $image ) {
			$html .= '<div class="pwseo-tg__image-wrap">';
			$html .= '<img class="pwseo-tg__image" src="' . esc_url( $image ) . '" alt="" />';
			$html .= '</div>';
		}

		$html .= '</div></div>';

		return $html;
	}

	/**
	 * Render Signal link preview.
	 *
	 * Signal uses OG tags via privacy proxy. Card shows image on top,
	 * title, description, and domain — similar to WhatsApp but with
	 * Signal's blue accent styling.
	 *
	 * @param Meta_Extractor       $meta   Meta extractor.
	 * @param string               $url    Audited URL.
	 * @param array<int, string>   $issues Collected issues (by reference).
	 * @return string HTML.
	 */
	private function render_signal( Meta_Extractor $meta, string $url, array &$issues ): string {
		$title  = '' !== $meta->get_og( 'og:title' ) ? $meta->get_og( 'og:title' ) : $meta->get_title();
		$desc   = '' !== $meta->get_og( 'og:description' ) ? $meta->get_og( 'og:description' ) : $meta->get_description();
		$image  = $meta->get_og( 'og:image' );
		$domain = $meta->get_domain();

		if ( '' === $meta->get_og( 'og:title' ) ) {
			$issues[] = __( 'Missing og:title', 'presswow-seo' );
		}

		$display_title = '' !== $title ? $title : __( '(No title)', 'presswow-seo' );
		$display_desc  = '' !== $desc ? $desc : '';
		if ( mb_strlen( $display_title ) > 80 ) {
			$display_title = mb_substr( $display_title, 0, 77 ) . '...';
		}
		if ( mb_strlen( $display_desc ) > 160 ) {
			$display_desc = mb_substr( $display_desc, 0, 157 ) . '...';
		}

		$card_class = 'pwseo-signal';
		if ( '' === $image ) {
			$card_class .= ' pwseo-signal--no-image';
		}

		$html  = '<div class="pwseo-preview__card">';
		$html .= '<div class="pwseo-preview__card-label">Signal</div>';
		$html .= '<div class="' . esc_attr( $card_class ) . '">';

		if ( '' !== $image ) {
			$html .= '<div class="pwseo-signal__image-wrap">';
			$html .= '<img class="pwseo-signal__image" src="' . esc_url( $image ) . '" alt="" />';
			$html .= '</div>';
		}

		$html .= '<div class="pwseo-signal__content">';
		$html .= '<div class="pwseo-signal__title">' . esc_html( $display_title ) . '</div>';
		if ( '' !== $display_desc ) {
			$html .= '<div class="pwseo-signal__description">' . esc_html( $display_desc ) . '</div>';
		}
		$html .= '<div class="pwseo-signal__domain">' . esc_html( $domain ) . '</div>';
		$html .= '</div>';
		$html .= '</div></div>';

		return $html;
	}
}
