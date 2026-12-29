<?php
/**
 * Messaging apps preview check (WhatsApp, Telegram, Signal).
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Meta_Extractor;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Shows how the page would appear when shared in WhatsApp, Telegram, and Signal.
 */
class Messaging_Apps_Preview extends Abstract_Preview_Check {

	public function get_id(): string {
		return 'preview-messaging-apps';
	}

	public function get_name(): string {
		return __( 'Messaging Apps', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Preview of how this page appears in WhatsApp, Telegram, and Signal.', 'presswow-seo' );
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
		$image    = $meta->get_og( 'og:image' );
		$title    = '' !== $og_title ? $og_title : $meta->get_title();
		$desc     = '' !== $og_desc ? $og_desc : $meta->get_description();
		$fallback = '' !== $title ? $title : __( '(No title)', 'presswow-seo' );
		$domain   = $meta->get_domain();

		if ( '' === $og_title ) {
			$issues[] = __( 'Missing og:title', 'presswow-seo' );
		}
		if ( '' === $image ) {
			$issues[] = __( 'Missing og:image', 'presswow-seo' );
		}

		$wa = $this->render_social_card(
			array(
				'label'  => 'WhatsApp',
				'prefix' => 'pwseo-wa',
				'image'  => $image,
				'fields' => array(
					'title'       => $this->truncate( $fallback, 65, '...' ),
					'description' => $this->truncate( $desc, 155, '...' ),
					'domain'      => $domain,
				),
			)
		);

		$tg = $this->render_social_card(
			array(
				'label'             => 'Telegram',
				'prefix'            => 'pwseo-tg',
				'image'             => $image,
				'no_image_modifier' => false,
				'image_after'       => true,
				'content_class'     => 'pwseo-tg__body',
				'fields'            => array(
					'site-name'   => $meta->get_site_name(),
					'title'       => $this->truncate( $fallback, 80, '...' ),
					'description' => $this->truncate( $desc, 160, '...' ),
				),
			)
		);

		$signal = $this->render_social_card(
			array(
				'label'  => 'Signal',
				'prefix' => 'pwseo-signal',
				'image'  => $image,
				'fields' => array(
					'title'       => $this->truncate( $fallback, 80, '...' ),
					'description' => $this->truncate( $desc, 160, '...' ),
					'domain'      => $domain,
				),
			)
		);

		return '<div class="pwseo-preview__grid">' . $wa . $tg . $signal . '</div>';
	}
}
