<?php
/**
 * Connection audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;

class Connection_Check extends Abstract_Audit_Check {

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
		$status_code = $fetcher->get_status_code( $url );
		$status      = Audit_Result::STATUS_GREEN;
		$details     = array();

		// 1. HTTPS check.
		if ( 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			$details[] = $this->badge_line( 'green', 'HTTPS', esc_html__( 'Page is served over HTTPS.', 'presswow-seo' ) );
		} else {
			$status    = Audit_Result::STATUS_RED;
			$details[] = $this->badge_line( 'red', 'HTTP', esc_html__( 'Page is not served over HTTPS. HTTPS is a ranking signal and essential for security.', 'presswow-seo' ) );
		}

		// 2. HTTP status code.
		list( $code_status, $code_badge, $code_msg ) = match ( true ) {
			0 === $status_code                        => array( Audit_Result::STATUS_RED, __( 'Unreachable', 'presswow-seo' ), __( 'Could not connect to the URL. The page may be unreachable.', 'presswow-seo' ) ),
			200 === $status_code                      => array( Audit_Result::STATUS_GREEN, 'HTTP 200', __( 'Page returns a successful response.', 'presswow-seo' ) ),
			$status_code >= 300 && $status_code < 400 => array( Audit_Result::STATUS_YELLOW, 'HTTP ' . $status_code, __( 'Page returns a redirect. The final destination should be audited instead.', 'presswow-seo' ) ),
			404 === $status_code                      => array( Audit_Result::STATUS_RED, 'HTTP 404', __( 'Page not found. This URL should be removed or redirected.', 'presswow-seo' ) ),
			$status_code >= 500                       => array( Audit_Result::STATUS_RED, 'HTTP ' . $status_code, __( 'Server error. The page is not functioning correctly.', 'presswow-seo' ) ),
			default                                   => array( Audit_Result::STATUS_YELLOW, 'HTTP ' . $status_code, __( 'Unexpected status code. Investigate further.', 'presswow-seo' ) ),
		};

		$status    = Audit_Result::worst( $status, $code_status );
		$details[] = $this->badge_line( $code_status, $code_badge, esc_html( $code_msg ) );

		// 3. Redirect chain.
		if ( $fetcher->was_redirected( $url ) ) {
			$chain = $fetcher->get_redirect_chain( $url );
			$hops  = count( $chain ) - 1;
			/* translators: %d: number of redirects */
			$chain_html = '<p>' . sprintf( esc_html__( 'Redirected %d time(s) before reaching the final page:', 'presswow-seo' ), $hops ) . '</p><ol class="pwseo-audit__redirect-chain">';

			foreach ( $chain as $index => $hop ) {
				/* translators: %d: HTTP status code */
				$label       = $hops === $index ? __( 'Final destination', 'presswow-seo' ) : sprintf( __( 'HTTP %d', 'presswow-seo' ), $hop['status_code'] );
				$chain_html .= '<li><span class="pwseo-audit__redirect-status">' . esc_html( $label ) . '</span> ' . $this->code( $hop['url'] ) . '</li>';
			}

			$chain_html .= '</ol>';
			if ( $hops > 1 ) {
				$status      = Audit_Result::worst( $status, Audit_Result::STATUS_YELLOW );
				$chain_html .= '<p>' . esc_html__( 'Multiple redirects add latency. Consider pointing directly to the final URL.', 'presswow-seo' ) . '</p>';
			}
			$details[] = $chain_html;
		}

		return new Audit_Result( $status, $this->detail_list( $details ) );
	}
}
