<?php
/**
 * Base class for Feed Audit checks.
 *
 * @package PressWOW\SEO\Feed_Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit\Checks;

use PressWOW\SEO\Audit\Checks\Abstract_Audit_Check;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Feed_Audit\Feed_Parser;

/**
 * Shared feed check helpers and session-cached feed parsing.
 */
abstract class Abstract_Feed_Check extends Abstract_Audit_Check {

	/**
	 * @var array<string, array<string, mixed>>
	 */
	private array $parsed_feeds = array();

	/**
	 * @param array<string, mixed> $feed Parsed feed structure.
	 */
	public function set_parsed_feed( string $url, array $feed ): void {
		$this->parsed_feeds[ $url ] = $feed;
	}

	/**
	 * @return array<string, mixed>
	 */
	protected function parse_feed( Url_Fetcher $fetcher, string $url ): array {
		return $this->parsed_feeds[ $url ] ??= ( new Feed_Parser() )->parse( $fetcher->get_body( $url ), $url );
	}

	protected function image_preview( string $url, string $label = '', string $alt = '', string $source = '' ): string {
		if ( '' === $url ) {
			return '';
		}

		$caption = ( '' !== $label ? '<strong>' . esc_html( $label ) . '</strong><br>' : '' )
		/* translators: %s: image source */
		. ( '' !== $source ? '<span>' . sprintf( esc_html__( 'Source: %s', 'presswow-seo' ), esc_html( $source ) ) . '</span><br>' : '' )
		/* translators: %s: image alt text */
		. ( '' !== $alt ? '<span>' . sprintf( esc_html__( 'Alt: %s', 'presswow-seo' ), esc_html( $alt ) ) . '</span><br>' : '' )
		. $this->code( $url );

		return '<figure class="pwseo-feed-audit__image-preview"><a href="' . esc_url( $url )
		. '" target="_blank" rel="noopener noreferrer"><img src="' . esc_url( $url )
		. '" alt="" loading="lazy" /></a><figcaption>' . $caption . '</figcaption></figure>';
	}
}
