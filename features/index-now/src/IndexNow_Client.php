<?php
/**
 * IndexNow batch submission client.
 *
 * @package PressWOW\SEO\Features\IndexNow
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\IndexNow;

/**
 * Sends verified same-host URLs to the IndexNow batch endpoint.
 */
final class IndexNow_Client {
	/**
	 * IndexNow's shared API endpoint.
	 */
	private const API_ENDPOINT = 'https://api.indexnow.org/indexnow';

	/**
	 * Maximum URLs accepted by the IndexNow batch protocol.
	 */
	private const MAX_URLS_PER_REQUEST = 10000;

	/**
	 * Submit an IndexNow batch without waiting for a remote response.
	 *
	 * @param array<array-key, mixed> $urls    Candidate URLs to submit.
	 * @param string                   $api_key IndexNow API key (8-128 ASCII letters, digits, or dashes).
	 * @return true|\WP_Error True when the request was accepted for dispatch, or an error on validation or transport failure.
	 */
	public function submit( array $urls, string $api_key ): true|\WP_Error {
		if ( 1 !== preg_match( '/\A[A-Za-z0-9-]{8,128}\z/D', $api_key ) ) {
			return new \WP_Error(
				'pwseo_indexnow_invalid_key',
				__( 'The IndexNow API key must contain 8 to 128 letters, digits, or dashes.', 'presswow-seo' )
			);
		}

		$normalized_urls = $this->normalize_urls( $urls );
		if ( array() === $normalized_urls ) {
			return new \WP_Error(
				'pwseo_indexnow_no_urls',
				__( 'No valid same-site URLs are available for IndexNow submission.', 'presswow-seo' )
			);
		}

		if ( self::MAX_URLS_PER_REQUEST < count( $normalized_urls ) ) {
			return new \WP_Error(
				'pwseo_indexnow_too_many_urls',
				__( 'An IndexNow batch may contain at most 10,000 URLs.', 'presswow-seo' )
			);
		}

		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $host ) {
			return new \WP_Error(
				'pwseo_indexnow_invalid_home_url',
				__( 'The site home URL does not have a valid host for IndexNow submission.', 'presswow-seo' )
			);
		}

		$payload = array(
			'host'        => $host,
			'key'         => $api_key,
			'keyLocation' => home_url( '/' . $api_key . '.txt' ),
			'urlList'     => $normalized_urls,
		);
		$body    = wp_json_encode( $payload );

		if ( false === $body ) {
			return new \WP_Error(
				'pwseo_indexnow_encoding_failed',
				__( 'The IndexNow request payload could not be encoded as JSON.', 'presswow-seo' )
			);
		}

		$response = wp_remote_post(
			self::API_ENDPOINT,
			array(
				'headers'   => array(
					'Content-Type' => 'application/json; charset=utf-8',
				),
				'body'      => $body,
				'timeout'   => 5,
				'blocking'  => false,
				'sslverify' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( $status_code >= 400 ) {
			return new \WP_Error(
				'pwseo_indexnow_http_error',
				sprintf(
					/* translators: %d: HTTP status code returned by IndexNow. */
					__( 'IndexNow batch submission returned HTTP status %d.', 'presswow-seo' ),
					$status_code
				)
			);
		}

		return true;
	}

	/**
	 * Normalize valid current-site HTTP(S) URLs and remove duplicates.
	 *
	 * @param array<array-key, mixed> $urls Candidate URLs.
	 * @return array<int, string> Valid URLs in first-seen order.
	 */
	private function normalize_urls( array $urls ): array {
		$home_host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$normalized = array();
		$seen       = array();

		if ( '' === $home_host ) {
			return $normalized;
		}

		foreach ( $urls as $url ) {
			if ( ! is_string( $url ) ) {
				continue;
			}

			$url = trim( $url );
			if ( '' === $url ) {
				continue;
			}

			$url   = esc_url_raw( $url, array( 'http', 'https' ) );
			$parts = wp_parse_url( $url );
			if ( '' === $url || ! is_array( $parts ) ) {
				continue;
			}

			$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
			$host   = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || strtolower( $home_host ) !== $host ) {
				continue;
			}

			if ( isset( $seen[ $url ] ) ) {
				continue;
			}

			$seen[ $url ] = true;
			$normalized[] = $url;
		}

		return $normalized;
	}
}
