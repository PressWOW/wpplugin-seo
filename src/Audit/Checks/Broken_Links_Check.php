<?php
/**
 * Broken links audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;

class Broken_Links_Check extends Abstract_Audit_Check {

	private const SKIP_SCHEMES      = array( 'mailto', 'tel', 'javascript', 'data', 'blob', 'ftp' );
	public const MAX_LINKS_TO_CHECK = 50;

	public function get_id(): string {
		return 'broken-links';
	}

	public function get_category(): string {
		return 'technical';
	}

	public function get_name(): string {
		return __( 'Broken Links', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Checks all links on the page for broken, redirected, or unreachable URLs.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );
		if ( '' === $body ) {
			return $this->fetch_failed( __( 'Could not fetch the page to check links.', 'presswow-seo' ) );
		}

		preg_match_all( '/<a\s[^>]*href=["\']([^"\']*)["\'][^>]*>(.*?)<\/a>/is', $body, $matches );

		$link_texts = array();
		foreach ( $matches[1] as $i => $href ) {
			$resolved = $this->resolve_href( $href, $url );
			if ( null === $resolved || isset( $link_texts[ $resolved ] ) ) {
				continue;
			}
			$text = trim( wp_strip_all_tags( $matches[2][ $i ] ) );
			if ( '[email&#160;protected]' !== $text && '[email protected]' !== $text ) {
				$link_texts[ $resolved ] = '' !== $text ? $text : $href;
			}
		}

		if ( array() === $link_texts ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, '<p>' . esc_html__( 'No links found on this page.', 'presswow-seo' ) . '</p>' );
		}

		$total_found = count( $link_texts );
		$urls        = array_slice( array_keys( $link_texts ), 0, self::MAX_LINKS_TO_CHECK );
		$groups      = array(
			'broken'    => array(),
			'blocked'   => array(),
			'errors'    => array(),
			'redirects' => array(),
			'ok'        => array(),
		);

		foreach ( $urls as $link_url ) {
			$status                 = $fetcher->head_status( $link_url );
			list( $bucket, $badge ) = match ( true ) {
				0 === $status   => array( 'errors', __( 'Error', 'presswow-seo' ) ),
				403 === $status => array( 'blocked', __( 'HTTP 403 (blocked)', 'presswow-seo' ) ),
				$status >= 400  => array( 'broken', 'HTTP ' . $status ),
				$status >= 300  => array( 'redirects', 'HTTP ' . $status ),
				default         => array( 'ok', 'HTTP ' . $status ),
			};
			$groups[ $bucket ][ $link_url ] = $badge;
		}

		$total = count( $urls );
		$html  = '<p>' . sprintf(
			/* translators: 1: total links, 2: working, 3: redirects, 4: broken, 5: unreachable, 6: blocked */
			esc_html__( 'Checked %1$d links: %2$d working, %3$d redirected, %4$d broken, %5$d unreachable, %6$d blocked.', 'presswow-seo' ),
			$total,
			count( $groups['ok'] ),
			count( $groups['redirects'] ),
			count( $groups['broken'] ),
			count( $groups['errors'] ),
			count( $groups['blocked'] )
		) . '</p>';

		$html .= $this->render_link_group( __( 'Broken links', 'presswow-seo' ), $groups['broken'], $link_texts, 'red' );
		$html .= $this->render_link_group( __( 'Blocked links', 'presswow-seo' ), $groups['blocked'], $link_texts, 'yellow', __( 'Some websites block automated requests. These links may still be accessible in a browser.', 'presswow-seo' ) );
		$html .= $this->render_link_group( __( 'Unreachable links', 'presswow-seo' ), $groups['errors'], $link_texts, 'red' );
		$html .= $this->render_link_group( __( 'Redirected links', 'presswow-seo' ), $groups['redirects'], $link_texts, 'yellow' );
		$html .= $this->render_link_group( __( 'Working links', 'presswow-seo' ), $groups['ok'], $link_texts, 'green' );

		if ( $total_found > $total ) {
			/* translators: 1: checked link count, 2: total unique links found */
			$html .= '<p><em>' . sprintf( esc_html__( 'Checked the first %1$d of %2$d unique links on this page.', 'presswow-seo' ), $total, $total_found ) . '</em></p>';
		}

		$status = Audit_Result::from_counts( count( $groups['broken'] ) + count( $groups['errors'] ), count( $groups['redirects'] ) + count( $groups['blocked'] ) );
		return new Audit_Result( $status, $html );
	}

	/**
	 * @param array<string, string> $items
	 * @param array<string, string> $link_texts
	 */
	private function render_link_group( string $heading, array $items, array $link_texts, string $badge_color, string $note = '' ): string {
		if ( array() === $items ) {
			return '';
		}

		$html = '<div class="pwseo-audit__link-group"><strong>' . esc_html( $heading ) . '</strong><ul class="pwseo-audit__link-list">';
		foreach ( $items as $link_url => $badge ) {
			$raw   = $link_texts[ $link_url ] ?? '';
			$label = '' !== $raw ? $this->truncate( preg_replace( '/\s+/', ' ', $raw ) ?? $raw, 50 ) : '';
			$html .= '<li>' . $this->badge( $badge_color, $badge ) . ' '
			. ( '' !== $label ? '"<strong>' . esc_html( $label ) . '</strong>" → ' : '' )
			. $this->code( $this->truncate( $link_url, 80 ) ) . '</li>';
		}

		return $html . '</ul>' . ( '' !== $note ? '<p><em>' . esc_html( $note ) . '</em></p>' : '' ) . '</div>';
	}

	private function resolve_href( string $href, string $page ): ?string {
		$href = trim( $href );
		if ( '' === $href || '#' === $href[0] ) {
			return null;
		}

		$lower = strtolower( $href );
		foreach ( self::SKIP_SCHEMES as $scheme ) {
			if ( str_starts_with( $lower, $scheme . ':' ) ) {
				return null;
			}
		}

		$resolved = \WP_Http::make_absolute_url( $href, $page );
		return $this->is_http_url( $resolved ) ? $resolved : null;
	}
}
