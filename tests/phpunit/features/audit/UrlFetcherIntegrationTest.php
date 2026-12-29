<?php
/**
 * URL fetcher integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Audit\Url_Fetcher;
use WpOrg\Requests\Utility\CaseInsensitiveDictionary;

final class UrlFetcherIntegrationTest extends WP_UnitTestCase {

	/**
	 * @var array<int, array{url: string, method: string, args: array<string, mixed>}>
	 */
	private array $requests = array();

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		$this->requests = array();

		parent::tear_down();
	}

	/**
	 * @param callable(string, array<string, mixed>): (array<string, mixed>|\WP_Error) $handler HTTP handler.
	 */
	private function fake_http( callable $handler ): void {
		add_filter(
			'pre_http_request',
			function ( mixed $preempt, array $args, string $url ) use ( $handler ): array|\WP_Error {
				$method           = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
				$this->requests[] = array(
					'url'    => $url,
					'method' => $method,
					'args'   => $args,
				);

				return $handler( $url, $args );
			},
			10,
			3
		);
	}

	/**
	 * @param array<string, string> $headers Response headers.
	 * @return array<string, mixed>
	 */
	private function response( int $status, string $body = '', array $headers = array() ): array {
		return array(
			'headers'  => new CaseInsensitiveDictionary( $headers ),
			'body'     => $body,
			'response' => array(
				'code'    => $status,
				'message' => 200 === $status ? 'OK' : 'HTTP ' . (string) $status,
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function path_for( string $url ): string {
		return (string) wp_parse_url( $url, PHP_URL_PATH );
	}

	private function without_cache_buster( string $url ): string {
		return remove_query_arg( 'nocache', $url );
	}

	/**
	 * @param array<string, mixed> $args HTTP request arguments.
	 */
	private function assert_safe_request_args( array $args, string $method ): void {
		$this->assertSame( $method, strtoupper( (string) ( $args['method'] ?? '' ) ) );
		$this->assertTrue( $args['reject_unsafe_urls'] ?? false );
		$this->assertTrue( $args['sslverify'] ?? false );
		$this->assertSame( 0, $args['redirection'] ?? null );
	}

	public function test_fetch_follows_relative_redirects_records_headers_and_caches_response(): void {
		$this->fake_http(
			function ( string $url ): array {
				if ( '/start' === $this->path_for( $url ) ) {
					return $this->response( 301, '', array( 'Location' => '/final' ) );
				}

				return $this->response(
					200,
					'<html><body>Final</body></html>',
					array(
						'Content-Type' => 'text/html; charset=UTF-8',
						'ETag'         => '"abc123"',
					)
				);
			}
		);

		$fetcher = new Url_Fetcher();
		$result  = $fetcher->fetch( 'https://8.8.8.8/start' );

		$this->assertIsArray( $result );
		$this->assertSame( 200, $result['status_code'] );
		$this->assertSame( '<html><body>Final</body></html>', $result['body'] );
		$this->assertSame( 'text/html; charset=UTF-8', $result['headers']['content-type'] );
		$this->assertSame( '"abc123"', $result['headers']['etag'] );
		$this->assertTrue( $fetcher->was_redirected( 'https://8.8.8.8/start' ) );
		$this->assertSame(
			array(
				array(
					'url'         => 'https://8.8.8.8/start',
					'status_code' => 301,
				),
				array(
					'url'         => 'https://8.8.8.8/final',
					'status_code' => 200,
				),
			),
			$fetcher->get_redirect_chain( 'https://8.8.8.8/start' )
		);

		$this->assertSame( 2, count( $this->requests ) );
		$this->assertSame( 200, $fetcher->get_status_code( 'https://8.8.8.8/start' ) );
		$this->assertSame( '<html><body>Final</body></html>', $fetcher->get_body( 'https://8.8.8.8/start' ) );
		$this->assertSame( '"abc123"', $fetcher->get_headers( 'https://8.8.8.8/start' )['etag'] );
		$this->assertSame( 2, count( $this->requests ), 'Cached helpers should not make another request.' );

		$fetcher->reset();
		$this->assertFalse( $fetcher->was_redirected( 'https://8.8.8.8/start' ) );

		$fetcher->fetch( 'https://8.8.8.8/start' );
		$this->assertSame( 4, count( $this->requests ), 'Reset should clear the response cache.' );
	}

	public function test_fetch_resolves_every_supported_redirect_reference(): void {
		// Public IP literals avoid DNS while pre_http_request prevents real network access.
		$cases = array(
			array(
				'base'     => 'https://8.8.8.8:8080/section/start?old=1',
				'location' => '/absolute',
				'expected' => 'https://8.8.8.8:8080/absolute',
			),
			array(
				'base'     => 'https://8.8.8.8:8080/section/start?old=1',
				'location' => 'next',
				'expected' => 'https://8.8.8.8:8080/section/next',
			),
			array(
				'base'     => 'https://8.8.8.8:8080/section/start?old=1',
				'location' => '//1.1.1.1:8080/final',
				'expected' => 'https://1.1.1.1:8080/final',
			),
			array(
				'base'     => 'https://8.8.8.8:8080/section/start?old=1',
				'location' => '?page=2',
				'expected' => 'https://8.8.8.8:8080/section/start?page=2',
			),
		);

		foreach ( $cases as $case ) {
			$this->requests = array();
			$this->fake_http(
				function () use ( $case ): array {
					if ( 1 === count( $this->requests ) ) {
						return $this->response( 302, '', array( 'Location' => $case['location'] ) );
					}

					return $this->response( 200, 'resolved' );
				}
			);

			$result = ( new Url_Fetcher() )->fetch( $case['base'] );

			$this->assertIsArray( $result );
			$this->assertSame( 200, $result['status_code'] );
			$this->assertCount( 2, $this->requests );
			$this->assertSame( $case['expected'], $this->without_cache_buster( $this->requests[1]['url'] ) );

			remove_all_filters( 'pre_http_request' );
		}
	}

	public function test_fetch_rejects_unsafe_redirect_before_dispatch(): void {
		foreach ( array( 'http://127.0.0.1/private', 'http://[::1]/', 'http://169.254.169.254/latest/meta-data/', 'file:///etc/passwd' ) as $target ) {
			$this->requests = array();
			$this->fake_http( fn (): array => 1 === count( $this->requests ) ? $this->response( 302, '', array( 'Location' => $target ) ) : $this->response( 200, 'unsafe' ) );

			$result = ( new Url_Fetcher() )->fetch( 'https://8.8.8.8/start' );
			remove_all_filters( 'pre_http_request' );

			$this->assertInstanceOf( WP_Error::class, $result, $target );
			$this->assertSame( 'unsafe_redirect', $result->get_error_code(), $target );
			$this->assertSame( $target, $result->get_error_data(), $target );
			$this->assertCount( 1, $this->requests, $target );
		}
	}

	public function test_fetch_rejects_an_unsafe_initial_url(): void {
		foreach ( array( 'http://127.0.0.1/private', 'http://[::1]/', 'http://169.254.169.254/latest/meta-data/', 'file:///etc/passwd' ) as $url ) {
			$fetcher = new Url_Fetcher();
			$result  = $fetcher->fetch( $url );
			$this->assertInstanceOf( WP_Error::class, $result, $url );
			$this->assertSame( 'http_request_failed', $result->get_error_code(), $url );
			$this->assertSame( 0, $fetcher->head_status( $url ), $url );
		}
	}

	public function test_head_status_and_head_headers_block_unsafe_initial_urls_and_redirects(): void {
		$fetcher = new Url_Fetcher();

		// Loopback initial URL is rejected before dispatching any request.
		$this->assertSame( 0, $fetcher->head_status( 'http://127.0.0.1/private-status' ) );
		$this->assertSame(
			array(
				'status'  => 0,
				'headers' => array(),
			),
			$fetcher->head_headers( 'http://127.0.0.1/private-headers' )
		);

		// Unsafe redirect to loopback is blocked after the first hop for both head_status and head_headers.
		$this->fake_http(
			function (): array {
				if ( 1 === count( $this->requests ) ) {
					return $this->response( 302, '', array( 'Location' => 'http://127.0.0.1/internal' ) );
				}

				return $this->response( 200, 'unsafe destination was requested' );
			}
		);

		$this->assertSame( 0, ( new Url_Fetcher() )->head_status( 'https://8.8.8.8/head-ssrf' ) );
		$this->assertCount( 1, $this->requests );

		$this->requests = array();
		$this->assertSame(
			array(
				'status'  => 0,
				'headers' => array(),
			),
			( new Url_Fetcher() )->head_headers( 'https://8.8.8.8/head-headers-ssrf' )
		);
		$this->assertCount( 1, $this->requests );
	}

	public function test_fetch_uses_safe_tls_verified_requests_for_every_hop(): void {
		$this->fake_http(
			function (): array {
				return 1 === count( $this->requests )
					? $this->response( 302, '', array( 'Location' => '/final' ) )
					: $this->response( 200, 'safe' );
			}
		);

		$result = ( new Url_Fetcher() )->fetch( 'https://8.8.8.8/start' );

		$this->assertIsArray( $result );
		$this->assertCount( 2, $this->requests );
		foreach ( $this->requests as $request ) {
			$this->assert_safe_request_args( $request['args'], 'GET' );
		}
	}

	public function test_fetch_allows_ten_redirects_before_the_final_response(): void {
		$this->fake_http(
			function ( string $url ): array {
				$path = $this->path_for( $url );
				$hop  = (int) substr( $path, strrpos( $path, '-' ) + 1 );

				if ( 10 > $hop ) {
					return $this->response( 302, '', array( 'Location' => '/redirect-' . (string) ( $hop + 1 ) ) );
				}

				return $this->response( 200, 'done' );
			}
		);

		$result = ( new Url_Fetcher() )->fetch( 'https://8.8.8.8/redirect-0' );

		$this->assertIsArray( $result );
		$this->assertSame( 200, $result['status_code'] );
		$this->assertCount( 11, $this->requests );
	}

	public function test_fetch_reports_errors_and_too_many_redirects(): void {
		$this->fake_http(
			static function (): \WP_Error {
				return new WP_Error( 'http_request_failed', 'Network down' );
			}
		);

		$fetcher = new Url_Fetcher();

		$this->assertInstanceOf( WP_Error::class, $fetcher->fetch( 'https://remote.example/error' ) );
		$this->assertSame( '', $fetcher->get_body( 'https://remote.example/error' ) );
		$this->assertSame( 0, $fetcher->get_status_code( 'https://remote.example/error' ) );
		$this->assertSame( array(), $fetcher->get_headers( 'https://remote.example/error' ) );

		remove_all_filters( 'pre_http_request' );
		$this->requests = array();
		$this->fake_http(
			function (): array {
				$next = '/redirect-' . (string) ( count( $this->requests ) + 1 );

				return $this->response( 302, '', array( 'Location' => $next ) );
			}
		);

		$result = ( new Url_Fetcher() )->fetch( 'https://8.8.8.8/redirect-0' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'too_many_redirects', $result->get_error_code() );
	}

	public function test_head_status_uses_cache_and_falls_back_to_get_after_405(): void {
		$this->fake_http(
			function ( string $url, array $args ): array {
				if ( 'HEAD' === strtoupper( (string) ( $args['method'] ?? 'GET' ) ) ) {
					return $this->response( 405 );
				}

				return $this->response( 204 );
			}
		);

		$fetcher = new Url_Fetcher();

		$this->assertSame( 204, $fetcher->head_status( 'https://remote.example/head-fallback' ) );
		$this->assertSame(
			array( 'HEAD', 'GET' ),
			wp_list_pluck( $this->requests, 'method' )
		);

		$this->assertSame( 204, $fetcher->head_status( 'https://remote.example/head-fallback' ) );
		$this->assertSame( 2, count( $this->requests ), 'HEAD status should be cached.' );

		$this->assert_safe_request_args( $this->requests[0]['args'], 'HEAD' );
		$this->assert_safe_request_args( $this->requests[1]['args'], 'GET' );
	}

	public function test_head_status_follows_redirects_through_the_same_safe_transport(): void {
		$this->fake_http(
			function (): array {
				return 1 === count( $this->requests )
					? $this->response( 301, '', array( 'Location' => 'final' ) )
					: $this->response( 204 );
			}
		);

		$status = ( new Url_Fetcher() )->head_status( 'https://8.8.8.8/section/start' );

		$this->assertSame( 204, $status );
		$this->assertCount( 2, $this->requests );
		$this->assertSame( 'https://8.8.8.8/section/final', $this->without_cache_buster( $this->requests[1]['url'] ) );
		foreach ( $this->requests as $request ) {
			$this->assert_safe_request_args( $request['args'], 'HEAD' );
		}
	}

	public function test_head_status_stops_after_five_redirects(): void {
		$this->fake_http(
			function (): array {
				return $this->response(
					302,
					'',
					array( 'Location' => '/redirect-' . (string) count( $this->requests ) )
				);
			}
		);

		$status = ( new Url_Fetcher() )->head_status( 'https://8.8.8.8/redirect-0' );

		$this->assertSame( 0, $status );
		$this->assertCount( 6, $this->requests );
	}

	public function test_head_headers_caches_headers_and_handles_error_fallback(): void {
		$this->fake_http(
			function ( string $url, array $args ): array|\WP_Error {
				if ( str_contains( $url, 'error-after-405' ) ) {
					if ( 'HEAD' === strtoupper( (string) ( $args['method'] ?? 'GET' ) ) ) {
						return $this->response( 405 );
					}

					return new WP_Error( 'http_request_failed', 'GET failed' );
				}

				return $this->response(
					200,
					'',
					array(
						'Content-Type'   => 'image/jpeg',
						'Content-Length' => '2048',
					)
				);
			}
		);

		$fetcher = new Url_Fetcher();
		$result  = $fetcher->head_headers( 'https://remote.example/image.jpg' );

		$this->assertSame( 200, $result['status'] );
		$this->assertSame( 'image/jpeg', $result['headers']['content-type'] );
		$this->assertSame( '2048', $result['headers']['content-length'] );
		$this->assertSame( 200, $fetcher->head_status( 'https://remote.example/image.jpg' ) );
		$this->assertSame( 1, count( $this->requests ), 'head_status should reuse head_headers status cache.' );

		$fetcher->reset();
		$fetcher->head_headers( 'https://remote.example/image.jpg' );
		$this->assertSame( 2, count( $this->requests ), 'Reset should clear the full HEAD response cache.' );

		$error = $fetcher->head_headers( 'https://remote.example/error-after-405' );

		$this->assertSame( 0, $error['status'] );
		$this->assertSame( array(), $error['headers'] );
	}
}
