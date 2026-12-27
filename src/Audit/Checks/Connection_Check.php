<?php
/**
 * Connection audit check.
 *
 * Combines HTTPS, HTTP status code, and redirect chain analysis.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Checks HTTPS, HTTP status code, and redirect chain in one pass.
 */
class Connection_Check implements Audit_Check_Interface {

	public function get_id(): string {
		return 'connection';
	}

	public function get_category(): string {
		return 'technical';
	}

	public function get_name(): string {
		return __( 'Connection & Redirects', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Checks HTTPS, HTTP status code, and redirect chain.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$fetcher->fetch( $url );

		$status_code = $fetcher->get_status_code( $url );
		$parsed      = wp_parse_url( $url );
		$scheme      = $parsed['scheme'] ?? 'http';
		$issues      = array();
		$details     = array();

		// 1. HTTPS check.
		if ( 'https' === $scheme ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">HTTPS</span> '
			. esc_html__( 'Page is served over HTTPS.', 'presswow-seo' );
		} else {
			$issues[]  = 'https';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">HTTP</span> '
			. esc_html__( 'Page is not served over HTTPS. HTTPS is a ranking signal and essential for security.', 'presswow-seo' );
		}

		// 2. HTTP status code.
		if ( 0 === $status_code ) {
			$issues[]  = 'unreachable';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">' . esc_html__( 'Unreachable', 'presswow-seo' ) . '</span> '
			. esc_html__( 'Could not connect to the URL. The page may be unreachable.', 'presswow-seo' );
		} elseif ( 200 === $status_code ) {
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--green">HTTP ' . $status_code . '</span> '
			. esc_html__( 'Page returns a successful response.', 'presswow-seo' );
		} elseif ( $status_code >= 300 && $status_code < 400 ) {
			$issues[]  = 'redirect-status';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">HTTP ' . $status_code . '</span> '
			. esc_html__( 'Page returns a redirect. The final destination should be audited instead.', 'presswow-seo' );
		} elseif ( 404 === $status_code ) {
			$issues[]  = 'not-found';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">HTTP 404</span> '
			. esc_html__( 'Page not found. This URL should be removed or redirected.', 'presswow-seo' );
		} elseif ( $status_code >= 500 ) {
			$issues[]  = 'server-error';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--red">HTTP ' . $status_code . '</span> '
			. esc_html__( 'Server error. The page is not functioning correctly.', 'presswow-seo' );
		} else {
			$issues[]  = 'unexpected';
			$details[] = '<span class="pwseo-audit__badge pwseo-audit__badge--yellow">HTTP ' . $status_code . '</span> '
			. esc_html__( 'Unexpected status code. Investigate further.', 'presswow-seo' );
		}

		// 3. Redirect chain.
		if ( $fetcher->was_redirected( $url ) ) {
			$chain = $fetcher->get_redirect_chain( $url );
			$hops  = count( $chain ) - 1;

			$chain_html = '<p>' . sprintf(
				/* translators: %d: number of redirects */
				esc_html__( 'Redirected %d time(s) before reaching the final page:', 'presswow-seo' ),
				$hops
			) . '</p>';

			$chain_html .= '<ol class="pwseo-audit__redirect-chain">';

			foreach ( $chain as $index => $hop ) {
				$is_last = count( $chain ) - 1 === $index;
				$label   = $is_last
				? esc_html__( 'Final destination', 'presswow-seo' )
				: sprintf(
						/* translators: %d: HTTP status code */
					esc_html__( 'HTTP %d', 'presswow-seo' ),
					$hop['status_code']
				);

				$chain_html .= '<li>';
				$chain_html .= '<span class="pwseo-audit__redirect-status">' . esc_html( $label ) . '</span> ';
				$chain_html .= '<code>' . esc_html( $hop['url'] ) . '</code>';
				$chain_html .= '</li>';
			}

			$chain_html .= '</ol>';

			if ( $hops > 1 ) {
				$issues[]    = 'multiple-redirects';
				$chain_html .= '<p>' . esc_html__( 'Multiple redirects add latency. Consider pointing directly to the final URL.', 'presswow-seo' ) . '</p>';
			}

			$details[] = $chain_html;
		}

		// Build output HTML.
		$html = '<ul class="pwseo-audit__detail-list">';
		foreach ( $details as $detail ) {
			$html .= '<li>' . $detail . '</li>';
		}
		$html .= '</ul>';

		// Determine overall status.
		if ( in_array( 'unreachable', $issues, true )
			|| in_array( 'not-found', $issues, true )
			|| in_array( 'server-error', $issues, true )
			|| in_array( 'https', $issues, true )
		) {
			return new Audit_Result( Audit_Result::STATUS_RED, $html );
		}

		if ( ! empty( $issues ) ) {
			return new Audit_Result( Audit_Result::STATUS_YELLOW, $html );
		}

		return new Audit_Result( Audit_Result::STATUS_GREEN, $html );
	}
}
