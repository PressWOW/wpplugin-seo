<?php
/**
 * Social networks preview check (Facebook, LinkedIn, X).
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Meta_Extractor;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Shows how the page would appear when shared on Facebook, LinkedIn, and X.
 */
class Social_Networks_Preview extends Abstract_Preview_Check {

	public function get_id(): string {
		return 'preview-social-networks';
	}

	public function get_name(): string {
		return __( 'Social Networks', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Preview of how this page appears on Facebook, LinkedIn, and X.', 'presswow-seo' );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_red_issue_threshold(): int {
		return 4;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function get_validators( string $url ): array {
		return array(
			array(
				'url'   => 'https://developers.facebook.com/tools/debug/?q=' . rawurlencode( $url ),
				'label' => __( 'Facebook Debugger →', 'presswow-seo' ),
			),
			array(
				'url'   => 'https://www.linkedin.com/post-inspector/inspect/' . rawurlencode( $url ),
				'label' => __( 'LinkedIn Inspector →', 'presswow-seo' ),
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	protected function render_preview_body(
		Url_Fetcher $fetcher,
		Meta_Extractor $meta,
		string $url,
		string $body,
		array &$issues
	): string {
		$og_title = $meta->get_og( 'og:title' );
		$og_desc  = $meta->get_og( 'og:description' );
		$og_image = $meta->get_og( 'og:image' );
		$title    = '' !== $og_title ? $og_title : $meta->get_title();
		$desc     = '' !== $og_desc ? $og_desc : $meta->get_description();
		$domain   = $meta->get_domain();

		if ( '' === $og_title ) {
			$issues[] = __( 'Missing og:title', 'presswow-seo' );
			$issues[] = __( 'Missing og:title (required for LinkedIn rich card)', 'presswow-seo' );
		}
		if ( '' === $og_desc ) {
			$issues[] = __( 'Missing og:description', 'presswow-seo' );
		}
		if ( '' === $og_image ) {
			$issues[] = __( 'Missing og:image', 'presswow-seo' );
		}

		// Facebook card.
		$fb = $this->render_social_card(
			array(
				'label'  => 'Facebook',
				'prefix' => 'pwseo-fb',
				'image'  => $og_image,
				'fields' => array(
					'domain'      => strtoupper( $domain ),
					'title'       => $this->truncate( '' !== $title ? $title : __( '(No title)', 'presswow-seo' ), 90, '...' ),
					'description' => $this->truncate( $desc, 140, '...' ),
				),
			)
		);

		// LinkedIn card (requires og:title for rich image card).
		$li = $this->render_social_card(
			array(
				'label'  => 'LinkedIn',
				'prefix' => 'pwseo-linkedin',
				'image'  => ( '' !== $og_title && '' !== $og_image ) ? $og_image : '',
				'fields' => array(
					'title'  => $this->truncate( '' !== $title ? $title : __( '(No title)', 'presswow-seo' ), 100, '...' ),
					'domain' => $domain,
				),
			)
		);

		// X (Twitter) card.
		$tw_card  = $meta->get_twitter( 'twitter:card' );
		$tw_title = $meta->get_twitter( 'twitter:title' );
		$tw_desc  = $meta->get_twitter( 'twitter:description' );
		$tw_image = $meta->get_twitter( 'twitter:image' );

		if ( '' === $tw_card ) {
			$issues[] = __( 'Missing twitter:card', 'presswow-seo' );
		}
		if ( '' === $tw_title && '' === $og_title ) {
			$issues[] = __( 'Missing twitter:title and og:title', 'presswow-seo' );
		}

		$x_title = '' !== $tw_title ? $tw_title : $title;
		$x_desc  = '' !== $tw_desc ? $tw_desc : $meta->get_best_description();
		$x_image = '' !== $tw_image ? $tw_image : $meta->get_best_image();
		$x_class = 'summary_large_image' === $tw_card ? 'pwseo-x pwseo-x--large' : 'pwseo-x pwseo-x--summary';

		$x = $this->render_social_card(
			array(
				'label'      => 'X (Twitter)',
				'prefix'     => 'pwseo-x',
				'card_class' => $x_class,
				'image'      => $x_image,
				'fields'     => array(
					'domain'      => $domain,
					'title'       => $this->truncate( '' !== $x_title ? $x_title : __( '(No title)', 'presswow-seo' ), 70, '...' ),
					'description' => $this->truncate( $x_desc, 200, '...' ),
				),
			)
		);

		return '<div class="pwseo-preview__grid">' . $fb . $li . $x . '</div>';
	}
}
