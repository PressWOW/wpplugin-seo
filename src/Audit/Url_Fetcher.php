<?php
/**
 * URL fetcher with per-audit session caching.
 *
 * Follows redirects manually (up to 10 hops) and records the full
 * redirect chain so audit checks can inspect it.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

/**
 * Fetches URLs server-side and caches responses within an audit session.
 */
class Url_Fetcher {

	/**
	 * Browser User-Agent string for requests.
	 */
	private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

	/**
	 * Request timeout in seconds.
	 */
	private const TIMEOUT = 30;

	/**
	 * Lightweight request timeout in seconds.
	 */
	private const HEAD_TIMEOUT = 5;

	/**
	 * Maximum number of redirects to follow.
	 */
	private const MAX_REDIRECTS = 10;

	/**
	 * Maximum number of redirects for lightweight requests.
	 */
	private const HEAD_MAX_REDIRECTS = 5;

	/**
	 * In-memory cache of fetched responses keyed by URL.
	 *
	 * @var array<string, array{body: string, headers: array<string, string>, status_code: int}>
	 */
	private array $cache = array();

	/**
	 * Redirect chains keyed by the original URL.
	 *
	 * Each entry is a list of redirect hops: [ { url, status_code }, … ]
	 *
	 * @var array<string, array<int, array{url: string, status_code: int}>>
	 */
	private array $redirect_chains = array();

	/**
	 * Lightweight HEAD-request cache keyed by URL.
	 *
	 * @var array<string, int>
	 */
	private array $head_cache = array();

	/**
	 * Full HEAD-response cache keyed by URL (status + headers).
	 *
	 * @var array<string, array{status: int, headers: array<string, string>}>
	 */
	private array $head_response_cache = array();

	/**
	 * Reset the cache for a new audit session.
	 *
	 * @return void
	 */
	public function reset(): void {
		$this->cache               = array();
		$this->redirect_chains     = array();
		$this->head_cache          = array();
		$this->head_response_cache = array();
	}

	/**
	 * Export cached HTTP state as plain scalar/array structures for transient persistence.
	 *
	 * @return array{
	 *     cache: array<string, array{body: string, headers: array<string, string>, status_code: int}>,
	 *     redirect_chains: array<string, array<int, array{url: string, status_code: int}>>,
	 *     head_cache: array<string, int>,
	 *     head_response_cache: array<string, array{status: int, headers: array<string, string>}>
	 * }
	 */
	public function export_state(): array {
		return array(
			'cache'               => $this->cache,
			'redirect_chains'     => $this->redirect_chains,
			'head_cache'          => $this->head_cache,
			'head_response_cache' => $this->head_response_cache,
		);
	}

	/**
	 * Rehydrate a URL fetcher from validated plain-array session state.
	 *
	 * @param array<mixed> $state Persisted plain-array session state.
	 * @return self
	 */
	public static function from_state( array $state ): self {
		$fetcher = new self();

		$cache = $state['cache'] ?? null;
		if ( is_array( $cache ) ) {
			foreach ( $cache as $url => $entry ) {
				if ( ! is_string( $url ) || '' === $url || ! is_array( $entry ) ) {
					continue;
				}
				$body        = $entry['body'] ?? null;
				$status_code = $entry['status_code'] ?? null;
				if ( ! is_string( $body ) || ! is_int( $status_code ) ) {
					continue;
				}
				$fetcher->cache[ $url ] = array(
					'body'        => $body,
					'headers'     => self::sanitize_string_map( $entry['headers'] ?? null ),
					'status_code' => $status_code,
				);
			}
		}

		$redirect_chains = $state['redirect_chains'] ?? null;
		if ( is_array( $redirect_chains ) ) {
			foreach ( $redirect_chains as $url => $hops ) {
				if ( ! is_string( $url ) || '' === $url || ! is_array( $hops ) ) {
					continue;
				}
				$clean_hops = array();
				foreach ( $hops as $hop ) {
					if ( ! is_array( $hop ) ) {
						continue;
					}
					$hop_url    = $hop['url'] ?? null;
					$hop_status = $hop['status_code'] ?? null;
					if ( is_string( $hop_url ) && is_int( $hop_status ) ) {
						$clean_hops[] = array(
							'url'         => $hop_url,
							'status_code' => $hop_status,
						);
					}
				}
				if ( array() !== $clean_hops ) {
					$fetcher->redirect_chains[ $url ] = $clean_hops;
				}
			}
		}

		$head_cache = $state['head_cache'] ?? null;
		if ( is_array( $head_cache ) ) {
			foreach ( $head_cache as $url => $status ) {
				if ( is_string( $url ) && '' !== $url && is_int( $status ) ) {
					$fetcher->head_cache[ $url ] = $status;
				}
			}
		}

		$head_response_cache = $state['head_response_cache'] ?? null;
		if ( is_array( $head_response_cache ) ) {
			foreach ( $head_response_cache as $url => $entry ) {
				if ( ! is_string( $url ) || '' === $url || ! is_array( $entry ) ) {
					continue;
				}
				$status = $entry['status'] ?? null;
				if ( ! is_int( $status ) ) {
					continue;
				}
				$fetcher->head_response_cache[ $url ] = array(
					'status'  => $status,
					'headers' => self::sanitize_string_map( $entry['headers'] ?? null ),
				);
			}
		}

		return $fetcher;
	}

	/**
	 * Validate a header map so only string keys and string values survive.
	 *
	 * @param mixed $raw Raw map.
	 * @return array<string, string>
	 */
	private static function sanitize_string_map( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$clean = array();
		foreach ( $raw as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) ) {
				$clean[ $key ] = $value;
			}
		}

		return $clean;
	}

	/**
	 * Prepare a URL for fetching by appending a cache-busting query parameter.
	 *
	 * @param string $url URL to prepare.
	 * @return string Prepared URL.
	 */
	private function prepare_url( string $url ): string {
		// Cache-busting parameter to bypass CDN / reverse-proxy caches.
		return add_query_arg( 'nocache', (string) time(), $url );
	}

	/**
	 * Check whether a URL belongs to this WordPress site.
	 *
	 * @param string $url URL to check.
	 * @return bool
	 */
	public function is_local_url( string $url ): bool {
		$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$url_host  = wp_parse_url( $url, PHP_URL_HOST );

		return null !== $site_host && strtolower( (string) $site_host ) === strtolower( (string) $url_host );
	}

	/**
	 * Fetch a URL, following redirects manually and caching the final response.
	 *
	 * @param string $url URL to fetch.
	 * @return array{body: string, headers: array<string, string>, status_code: int}|\WP_Error
	 */
	public function fetch( string $url ): array|\WP_Error {
		if ( isset( $this->cache[ $url ] ) ) {
			return $this->cache[ $url ];
		}

		$response = $this->request_with_redirects(
			$url,
			'GET',
			self::TIMEOUT,
			self::MAX_REDIRECTS,
			true
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$result = array(
			'body'        => wp_remote_retrieve_body( $response ),
			'headers'     => $this->normalize_headers( wp_remote_retrieve_headers( $response ) ),
			'status_code' => (int) wp_remote_retrieve_response_code( $response ),
		);

		$this->cache[ $url ] = $result;

		return $result;
	}

	/**
	 * Get the redirect chain for a URL, if any.
	 *
	 * @param string $url The original URL that was fetched.
	 * @return array<int, array{url: string, status_code: int}> Empty array if no redirects.
	 */
	public function get_redirect_chain( string $url ): array {
		return $this->redirect_chains[ $url ] ?? array();
	}

	/**
	 * Check whether a URL was redirected.
	 *
	 * @param string $url The original URL that was fetched.
	 * @return bool
	 */
	public function was_redirected( string $url ): bool {
		return ! empty( $this->redirect_chains[ $url ] );
	}

	/**
	 * Get the HTML body of a URL.
	 *
	 * @param string $url URL to fetch.
	 * @return string HTML body or empty string on error.
	 */
	public function get_body( string $url ): string {
		$result = $this->fetch( $url );

		if ( is_wp_error( $result ) ) {
			return '';
		}

		return $result['body'];
	}

	/**
	 * Get the HTTP status code of a URL.
	 *
	 * @param string $url URL to fetch.
	 * @return int Status code or 0 on error.
	 */
	public function get_status_code( string $url ): int {
		$result = $this->fetch( $url );

		if ( is_wp_error( $result ) ) {
			return 0;
		}

		return $result['status_code'];
	}

	/**
	 * Get response headers of a URL.
	 *
	 * @param string $url URL to fetch.
	 * @return array<string, string> Headers or empty array on error.
	 */
	public function get_headers( string $url ): array {
		$result = $this->fetch( $url );

		if ( is_wp_error( $result ) ) {
			return array();
		}

		return $result['headers'];
	}

	/**
	 * Lightweight status check via HEAD request (5 s timeout).
	 *
	 * Falls back to the full-response cache when the URL was already fetched
	 * with {@see fetch()}, and falls back to a GET request when the server
	 * returns 405 Method Not Allowed for HEAD.
	 *
	 * @param string $url URL to check.
	 * @return int HTTP status code, or 0 on connection error.
	 */
	public function head_status( string $url ): int {
		// Return from full cache if already fetched.
		if ( isset( $this->cache[ $url ] ) ) {
			return $this->cache[ $url ]['status_code'];
		}

		// Return from HEAD cache if already checked.
		if ( isset( $this->head_cache[ $url ] ) ) {
			return $this->head_cache[ $url ];
		}

		return $this->get_head_response( $url )['status'];
	}

	/**
	 * Lightweight HEAD request returning headers (5 s timeout).
	 *
	 * Uses the full-response cache when available. Caches HEAD responses
	 * to avoid repeated requests for the same URL.
	 *
	 * @param string $url URL to check.
	 * @return array{status: int, headers: array<string, string>}
	 */
	public function head_headers( string $url ): array {
		// Return from full cache if already fetched.
		if ( isset( $this->cache[ $url ] ) ) {
			return array(
				'status'  => $this->cache[ $url ]['status_code'],
				'headers' => $this->cache[ $url ]['headers'],
			);
		}

		return $this->get_head_response( $url );
	}

	/**
	 * Send a safe request and follow validated redirects manually.
	 *
	 * @param string $url                   Original URL.
	 * @param string $method                HTTP method.
	 * @param int    $timeout               Timeout in seconds.
	 * @param int    $max_redirects         Maximum redirects to follow.
	 * @param bool   $record_redirect_chain Whether to retain the chain for audit reporting.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function request_with_redirects(
		string $url,
		string $method,
		int $timeout,
		int $max_redirects,
		bool $record_redirect_chain = false
	): array|\WP_Error {
		$chain          = array();
		$current_url    = $url;
		$redirect_count = 0;

		while ( true ) {
			$response = wp_safe_remote_request(
				$this->prepare_url( $current_url ),
				array(
					'method'             => $method,
					'timeout'            => $timeout,
					'user-agent'         => self::USER_AGENT,
					'sslverify'          => true,
					'reject_unsafe_urls' => true,
					'redirection'        => 0,
				)
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$status_code = (int) wp_remote_retrieve_response_code( $response );

			if ( $status_code < 300 || $status_code >= 400 ) {
				break;
			}

			$chain[] = array(
				'url'         => $current_url,
				'status_code' => $status_code,
			);

			$location = trim( (string) wp_remote_retrieve_header( $response, 'location' ) );

			if ( '' === $location ) {
				break;
			}

			if ( $redirect_count >= $max_redirects ) {
				return new \WP_Error(
					'too_many_redirects',
					sprintf(
						/* translators: %d: maximum number of redirects. */
						__( 'Too many redirects (more than %d). Aborting.', 'presswow-seo' ),
						$max_redirects
					)
				);
			}

			$next_url = \WP_Http::make_absolute_url( $location, $current_url );

			if ( ! wp_http_validate_url( $next_url ) ) {
				return new \WP_Error(
					'unsafe_redirect',
					__( 'The redirect destination is not a safe HTTP URL.', 'presswow-seo' ),
					$next_url
				);
			}

			$current_url = $next_url;
			++$redirect_count;
		}

		if ( $record_redirect_chain && ! empty( $chain ) ) {
			$chain[] = array(
				'url'         => $current_url,
				'status_code' => $status_code,
			);

			$this->redirect_chains[ $url ] = $chain;
		}

		return $response;
	}

	/**
	 * Get and cache a lightweight response, falling back to GET after HEAD 405.
	 *
	 * @param string $url URL to request.
	 * @return array{status: int, headers: array<string, string>}
	 */
	private function get_head_response( string $url ): array {
		if ( isset( $this->head_response_cache[ $url ] ) ) {
			return $this->head_response_cache[ $url ];
		}

		$response = $this->request_with_redirects(
			$url,
			'HEAD',
			self::HEAD_TIMEOUT,
			self::HEAD_MAX_REDIRECTS
		);

		if ( ! is_wp_error( $response ) && 405 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$response = $this->request_with_redirects(
				$url,
				'GET',
				self::HEAD_TIMEOUT,
				self::HEAD_MAX_REDIRECTS
			);
		}

		$result = is_wp_error( $response )
		? array(
			'status'  => 0,
			'headers' => array(),
		)
		: array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'headers' => $this->normalize_headers( wp_remote_retrieve_headers( $response ) ),
		);

		$this->head_response_cache[ $url ] = $result;
		$this->head_cache[ $url ]          = $result['status'];

		return $result;
	}

	/**
	 * Normalize WordPress response headers into a lower-case scalar map.
	 *
	 * @param mixed $raw_headers WordPress response headers.
	 * @return array<string, string>
	 */
	private function normalize_headers( mixed $raw_headers ): array {
		if ( $raw_headers instanceof \WpOrg\Requests\Utility\CaseInsensitiveDictionary ) {
			$raw_headers = $raw_headers->getAll();
		}

		if ( ! is_array( $raw_headers ) ) {
			return array();
		}

		$headers = array();

		foreach ( $raw_headers as $key => $values ) {
			$headers[ strtolower( (string) $key ) ] = is_array( $values )
			? implode( ', ', array_map( 'strval', $values ) )
			: (string) $values;
		}

		return $headers;
	}
}
