<?php
/**
 * Social networks preview check (Facebook, LinkedIn, X).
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
 * Shows how the page would appear when shared on Facebook, LinkedIn, and X.
 */
class Social_Networks_Preview implements Audit_Check_Interface {

	public function get_id(): string {
		return 'preview-social-networks';
	}

	public function get_category(): string {
		return 'preview';
	}

	public function get_name(): string {
		return __( 'Social Networks', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Preview of how this page appears on Facebook, LinkedIn, and X.', 'presswow-seo' );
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
		$html .= $this->render_facebook( $meta, $url, $issues );
		$html .= $this->render_linkedin( $meta, $url, $issues );
		$html .= $this->render_x( $meta, $url, $issues );
		$html .= '</div>';

		// Validator links.
		$html .= '<div class="pwseo-preview__validators">';
		$html .= '<a href="' . esc_url( 'https://developers.facebook.com/tools/debug/?q=' . rawurlencode( $url ) ) . '" target="_blank" rel="noopener">';
		$html .= esc_html__( 'Facebook Debugger →', 'presswow-seo' ) . '</a>';
		$html .= '<a href="' . esc_url( 'https://www.linkedin.com/post-inspector/inspect/' . rawurlencode( $url ) ) . '" target="_blank" rel="noopener">';
		$html .= esc_html__( 'LinkedIn Inspector →', 'presswow-seo' ) . '</a>';
		$html .= '</div>';

		if ( ! empty( $issues ) ) {
			$unique = array_unique( $issues );
			$html  .= '<p class="pwseo-preview__issues">⚠ ' . esc_html( implode( ', ', $unique ) ) . '</p>';
		}

		$status = Audit_Result::STATUS_GREEN;
		if ( count( array_unique( $issues ) ) >= 4 ) {
			$status = Audit_Result::STATUS_RED;
		} elseif ( ! empty( $issues ) ) {
			$status = Audit_Result::STATUS_YELLOW;
		}

		return new Audit_Result( $status, $html );
	}

	/**
	 * Render Facebook card preview.
	 *
	 * @param Meta_Extractor       $meta   Meta extractor.
	 * @param string               $url    Audited URL.
	 * @param array<int, string>   $issues Collected issues (by reference).
	 * @return string HTML.
	 */
	private function render_facebook( Meta_Extractor $meta, string $url, array &$issues ): string {
		$title  = '' !== $meta->get_og( 'og:title' ) ? $meta->get_og( 'og:title' ) : $meta->get_title();
		$desc   = '' !== $meta->get_og( 'og:description' ) ? $meta->get_og( 'og:description' ) : $meta->get_description();
		$image  = $meta->get_og( 'og:image' );
		$domain = strtoupper( $meta->get_domain() );

		if ( '' === $meta->get_og( 'og:title' ) ) {
			$issues[] = __( 'Missing og:title', 'presswow-seo' );
		}
		if ( '' === $meta->get_og( 'og:description' ) ) {
			$issues[] = __( 'Missing og:description', 'presswow-seo' );
		}
		if ( '' === $image ) {
			$issues[] = __( 'Missing og:image', 'presswow-seo' );
		}

		$display_title = '' !== $title ? $title : __( '(No title)', 'presswow-seo' );
		$display_desc  = '' !== $desc ? $desc : '';
		if ( mb_strlen( $display_title ) > 90 ) {
			$display_title = mb_substr( $display_title, 0, 87 ) . '...';
		}
		if ( mb_strlen( $display_desc ) > 140 ) {
			$display_desc = mb_substr( $display_desc, 0, 137 ) . '...';
		}

		$card_class = 'pwseo-fb';
		if ( '' === $image ) {
			$card_class .= ' pwseo-fb--no-image';
		}

		$html  = '<div class="pwseo-preview__card">';
		$html .= '<div class="pwseo-preview__card-label">Facebook</div>';
		$html .= '<div class="' . esc_attr( $card_class ) . '">';

		if ( '' !== $image ) {
			$html .= '<div class="pwseo-fb__image-wrap">';
			$html .= '<img class="pwseo-fb__image" src="' . esc_url( $image ) . '" alt="" />';
			$html .= '</div>';
		}

		$html .= '<div class="pwseo-fb__content">';
		$html .= '<div class="pwseo-fb__domain">' . esc_html( $domain ) . '</div>';
		$html .= '<div class="pwseo-fb__title">' . esc_html( $display_title ) . '</div>';
		if ( '' !== $display_desc ) {
			$html .= '<div class="pwseo-fb__description">' . esc_html( $display_desc ) . '</div>';
		}
		$html .= '</div>';
		$html .= '</div></div>';

		return $html;
	}

	/**
	 * Render LinkedIn card preview.
	 *
	 * @param Meta_Extractor       $meta   Meta extractor.
	 * @param string               $url    Audited URL.
	 * @param array<int, string>   $issues Collected issues (by reference).
	 * @return string HTML.
	 */
	private function render_linkedin( Meta_Extractor $meta, string $url, array &$issues ): string {
		$og_title = $meta->get_og( 'og:title' );
		$og_image = $meta->get_og( 'og:image' );
		$title    = '' !== $og_title ? $og_title : $meta->get_title();

		// LinkedIn requires og:title for a rich card with image.
		$show_image = '' !== $og_title && '' !== $og_image;

		if ( '' === $og_title ) {
			$issues[] = __( 'Missing og:title (required for LinkedIn rich card)', 'presswow-seo' );
		}
		if ( '' === $og_image ) {
			$issues[] = __( 'Missing og:image', 'presswow-seo' );
		}

		$display_title = '' !== $title ? $title : __( '(No title)', 'presswow-seo' );
		if ( mb_strlen( $display_title ) > 100 ) {
			$display_title = mb_substr( $display_title, 0, 97 ) . '...';
		}

		$card_class = 'pwseo-linkedin';
		if ( ! $show_image ) {
			$card_class .= ' pwseo-linkedin--no-image';
		}

		$html  = '<div class="pwseo-preview__card">';
		$html .= '<div class="pwseo-preview__card-label">LinkedIn</div>';
		$html .= '<div class="' . esc_attr( $card_class ) . '">';

		if ( $show_image ) {
			$html .= '<div class="pwseo-linkedin__image-wrap">';
			$html .= '<img class="pwseo-linkedin__image" src="' . esc_url( $og_image ) . '" alt="" />';
			$html .= '</div>';
		}

		$html .= '<div class="pwseo-linkedin__content">';
		$html .= '<div class="pwseo-linkedin__title">' . esc_html( $display_title ) . '</div>';
		$html .= '<div class="pwseo-linkedin__domain">' . esc_html( $meta->get_domain() ) . '</div>';
		$html .= '</div>';
		$html .= '</div></div>';

		return $html;
	}

	/**
	 * Render X (Twitter) card preview.
	 *
	 * @param Meta_Extractor       $meta   Meta extractor.
	 * @param string               $url    Audited URL.
	 * @param array<int, string>   $issues Collected issues (by reference).
	 * @return string HTML.
	 */
	private function render_x( Meta_Extractor $meta, string $url, array &$issues ): string {
		$twitter_card        = $meta->get_twitter( 'twitter:card' );
		$twitter_title       = $meta->get_twitter( 'twitter:title' );
		$twitter_description = $meta->get_twitter( 'twitter:description' );
		$twitter_image       = $meta->get_twitter( 'twitter:image' );
		$og_title            = $meta->get_og( 'og:title' );
		$card_type           = '' !== $twitter_card ? $twitter_card : 'summary';
		$title               = '' !== $twitter_title ? $twitter_title : ( '' !== $og_title ? $og_title : $meta->get_title() );
		$desc                = '' !== $twitter_description ? $twitter_description : $meta->get_best_description();
		$image               = '' !== $twitter_image ? $twitter_image : $meta->get_best_image();
		$domain              = $meta->get_domain();

		if ( '' === $meta->get_twitter( 'twitter:card' ) ) {
			$issues[] = __( 'Missing twitter:card', 'presswow-seo' );
		}
		if ( '' === $meta->get_twitter( 'twitter:title' ) && '' === $meta->get_og( 'og:title' ) ) {
			$issues[] = __( 'Missing twitter:title and og:title', 'presswow-seo' );
		}

		$display_title = '' !== $title ? $title : __( '(No title)', 'presswow-seo' );
		$display_desc  = '' !== $desc ? $desc : '';
		if ( mb_strlen( $display_title ) > 70 ) {
			$display_title = mb_substr( $display_title, 0, 67 ) . '...';
		}
		if ( mb_strlen( $display_desc ) > 200 ) {
			$display_desc = mb_substr( $display_desc, 0, 197 ) . '...';
		}

		$is_large   = ( 'summary_large_image' === $card_type );
		$card_class = $is_large ? 'pwseo-x pwseo-x--large' : 'pwseo-x pwseo-x--summary';
		if ( '' === $image ) {
			$card_class .= ' pwseo-x--no-image';
		}

		$html  = '<div class="pwseo-preview__card">';
		$html .= '<div class="pwseo-preview__card-label">X (Twitter)</div>';
		$html .= '<div class="' . esc_attr( $card_class ) . '">';

		if ( '' !== $image ) {
			$html .= '<div class="pwseo-x__image-wrap">';
			$html .= '<img class="pwseo-x__image" src="' . esc_url( $image ) . '" alt="" />';
			$html .= '</div>';
		}

		$html .= '<div class="pwseo-x__content">';
		$html .= '<div class="pwseo-x__domain">' . esc_html( $domain ) . '</div>';
		$html .= '<div class="pwseo-x__title">' . esc_html( $display_title ) . '</div>';
		if ( '' !== $display_desc ) {
			$html .= '<div class="pwseo-x__description">' . esc_html( $display_desc ) . '</div>';
		}
		$html .= '</div>';
		$html .= '</div></div>';

		return $html;
	}
}
