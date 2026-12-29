<?php
/**
 * URL fetcher with per-audit session caching.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

/**
 * Fetches URLs server-side, follows redirects manually (SSRF-safe), and caches within a session.
 */
class Url_Fetcher {

	private const USER_AGENT         = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
	private const TIMEOUT            = 30;
	private const HEAD_TIMEOUT       = 5;
	private const MAX_REDIRECTS      = 10;
	private const HEAD_MAX_REDIRECTS = 5;

	/** @var array<string, array{body: string, headers: array<string, string>, status_code: int}> */
	private array $cache = array();
	/** @var array<string, array<int, array{url: string, status_code: int}>> */
	private array $redirect_chains = array();
	/** @var array<string, array{status: int, headers: array<string, string>}> */
	private array $head_response_cache = array();
	private bool $dirty                = false;
	private ?string $site_host         = null;

	public function reset(): void {
		$this->cache               = array();
		$this->redirect_chains     = array();
		$this->head_response_cache = array();
		$this->dirty               = false;
		$this->site_host           = null;
	}

	public function is_dirty(): bool {
		return $this->dirty;
	}

	/** @return array{cache: array<string, array{body: string, headers: array<string, string>, status_code: int}>, redirect_chains: array<string, array<int, array{url: string, status_code: int}>>, head_response_cache: array<string, array{status: int, headers: array<string, string>}>} */
	public function export_state(): array {
		return array(
			'cache'               => $this->cache,
			'redirect_chains'     => $this->redirect_chains,
			'head_response_cache' => $this->head_response_cache,
		);
	}

	/** @param array<mixed> $state Persisted plain-array session state. */
	public static function from_state( array $state ): self {
		$fetcher = new self();
		foreach ( is_array( $state['cache'] ?? null ) ? $state['cache'] : array() as $url => $entry ) {
			if ( is_string( $url ) && '' !== $url && is_array( $entry ) && is_string( $entry['body'] ?? null ) && is_int( $entry['status_code'] ?? null ) ) {
				$fetcher->cache[ $url ] = array(
					'body'        => $entry['body'],
					'headers'     => self::sanitize_string_map( $entry['headers'] ?? null ),
					'status_code' => $entry['status_code'],
				);
			}
		}
		foreach ( is_array( $state['redirect_chains'] ?? null ) ? $state['redirect_chains'] : array() as $url => $hops ) {
			if ( ! is_string( $url ) || '' === $url || ! is_array( $hops ) ) {
				continue;
			}
			$clean = array();
			foreach ( $hops as $hop ) {
				if ( is_array( $hop ) && is_string( $hop['url'] ?? null ) && is_int( $hop['status_code'] ?? null ) ) {
					$clean[] = array(
						'url'         => $hop['url'],
						'status_code' => $hop['status_code'],
					);
				}
			}
			if ( array() !== $clean ) {
				$fetcher->redirect_chains[ $url ] = $clean;
			}
		}
		foreach ( is_array( $state['head_response_cache'] ?? null ) ? $state['head_response_cache'] : array() as $url => $entry ) {
			if ( is_string( $url ) && '' !== $url && is_array( $entry ) && is_int( $entry['status'] ?? null ) ) {
				$fetcher->head_response_cache[ $url ] = array(
					'status'  => $entry['status'],
					'headers' => self::sanitize_string_map( $entry['headers'] ?? null ),
				);
			}
		}
		return $fetcher;
	}

	/** @return array<string, string> */
	private static function sanitize_string_map( mixed $raw ): array {
		$clean = array();
		foreach ( is_array( $raw ) ? $raw : array() as $k => $v ) {
			if ( is_string( $k ) && is_string( $v ) ) {
				$clean[ $k ] = $v;
			}
		}
		return $clean;
	}

	public function is_local_url( string $url ): bool {
		$this->site_host ??= strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$target_host       = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return '' !== $this->site_host && $target_host === $this->site_host;
	}

	/** @return array{body: string, headers: array<string, string>, status_code: int}|\WP_Error */
	public function fetch( string $url ): array|\WP_Error {
		if ( isset( $this->cache[ $url ] ) ) {
			return $this->cache[ $url ];
		}
		$response = $this->request_with_redirects( $url, 'GET', self::TIMEOUT, self::MAX_REDIRECTS, true );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$this->dirty         = true;
		$this->cache[ $url ] = array(
			'body'        => wp_remote_retrieve_body( $response ),
			'headers'     => $this->normalize_headers( wp_remote_retrieve_headers( $response ) ),
			'status_code' => (int) wp_remote_retrieve_response_code( $response ),
		);
		return $this->cache[ $url ];
	}

	/** @return array<int, array{url: string, status_code: int}> */
	public function get_redirect_chain( string $url ): array {
		return $this->redirect_chains[ $url ] ?? array();
	}
	public function was_redirected( string $url ): bool {
		return ! empty( $this->redirect_chains[ $url ] );
	}
	public function get_body( string $url ): string {
		$r = $this->fetch( $url );
		return is_wp_error( $r ) ? '' : $r['body'];
	}
	public function get_status_code( string $url ): int {
		$r = $this->fetch( $url );
		return is_wp_error( $r ) ? 0 : $r['status_code'];
	}
	/** @return array<string, string> */
	public function get_headers( string $url ): array {
		$r = $this->fetch( $url );
		return is_wp_error( $r ) ? array() : $r['headers'];
	}
	public function head_status( string $url ): int {
		return $this->head_headers( $url )['status'];
	}

	/** @return array{status: int, headers: array<string, string>} */
	public function head_headers( string $url ): array {
		return isset( $this->cache[ $url ] )
		? array(
			'status'  => $this->cache[ $url ]['status_code'],
			'headers' => $this->cache[ $url ]['headers'],
		)
		: $this->get_head_response( $url );
	}

	/** @return array<string, mixed>|\WP_Error */
	private function request_with_redirects( string $url, string $method, int $timeout, int $max_redirects, bool $record_chain = false ): array|\WP_Error {
		$chain       = array();
		$current_url = $url;
		$hops        = 0;
		$args        = array(
			'method'             => $method,
			'timeout'            => $timeout,
			'user-agent'         => self::USER_AGENT,
			'sslverify'          => true,
			'reject_unsafe_urls' => true,
			'redirection'        => 0,
		);

		while ( true ) {
			$response = wp_safe_remote_request( add_query_arg( 'nocache', (string) time(), $current_url ), $args );
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code < 300 || $code >= 400 ) {
				break;
			}
			$raw_location = wp_remote_retrieve_header( $response, 'location' );
			if ( is_array( $raw_location ) ) {
				$raw_location = end( $raw_location );
			}
			$location = is_string( $raw_location ) ? trim( $raw_location ) : '';
			if ( '' === $location ) {
				break;
			}
			$chain[] = array(
				'url'         => $current_url,
				'status_code' => $code,
			);
			if ( $hops >= $max_redirects ) {
				/* translators: %d: maximum number of redirects. */
				return new \WP_Error( 'too_many_redirects', sprintf( __( 'Too many redirects (more than %d). Aborting.', 'presswow-seo' ), $max_redirects ) );
			}
			$next_url = \WP_Http::make_absolute_url( $location, $current_url );
			if ( ! wp_http_validate_url( $next_url ) ) {
				return new \WP_Error( 'unsafe_redirect', __( 'The redirect destination is not a safe HTTP URL.', 'presswow-seo' ), $next_url );
			}
			$current_url = $next_url;
			++$hops;
		}

		if ( $record_chain && array() !== $chain ) {
			$chain[]                       = array(
				'url'         => $current_url,
				'status_code' => $code,
			);
			$this->redirect_chains[ $url ] = $chain;
			$this->dirty                   = true;
		}
		return $response;
	}

	/** @return array{status: int, headers: array<string, string>} */
	private function get_head_response( string $url ): array {
		if ( isset( $this->head_response_cache[ $url ] ) ) {
			return $this->head_response_cache[ $url ];
		}
		$response = $this->request_with_redirects( $url, 'HEAD', self::HEAD_TIMEOUT, self::HEAD_MAX_REDIRECTS );
		$used_get = false;
		if ( ! is_wp_error( $response ) && 405 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$response = $this->request_with_redirects( $url, 'GET', self::HEAD_TIMEOUT, self::HEAD_MAX_REDIRECTS );
			$used_get = true;
		}
		$status  = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$headers = is_wp_error( $response ) ? array() : $this->normalize_headers( wp_remote_retrieve_headers( $response ) );
		if ( $used_get && ! is_wp_error( $response ) ) {
			$this->cache[ $url ] = array(
				'body'        => wp_remote_retrieve_body( $response ),
				'headers'     => $headers,
				'status_code' => $status,
			);
		}
		$this->dirty                       = true;
		$this->head_response_cache[ $url ] = array(
			'status'  => $status,
			'headers' => $headers,
		);
		return $this->head_response_cache[ $url ];
	}

	/** @return array<string, string> */
	private function normalize_headers( mixed $raw_headers ): array {
		if ( $raw_headers instanceof \WpOrg\Requests\Utility\CaseInsensitiveDictionary ) {
			$raw_headers = $raw_headers->getAll();
		}
		$headers = array();
		foreach ( is_array( $raw_headers ) ? $raw_headers : array() as $k => $v ) {
			$headers[ strtolower( (string) $k ) ] = is_array( $v ) ? implode( ', ', array_map( 'strval', $v ) ) : (string) $v;
		}
		return $headers;
	}
}
