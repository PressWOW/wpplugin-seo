<?php
/**
 * Audit check edge-case integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Checks\Google_Preview;
use PressWOW\SEO\Audit\Checks\Oembed_Preview;
use PressWOW\SEO\Audit\Checks\Robots_Txt_Check;
use PressWOW\SEO\Audit\Checks\Sitemap_Check;
use PressWOW\SEO\Audit\Url_Fetcher;

final class PWSEO_Audit_Checks_Edge_Fetcher extends Url_Fetcher {

	/**
	 * @param array<string, array{body?: string, status_code?: int, headers?: array<string, string>, error?: string}> $responses Responses keyed by URL.
	 * @param array<string, array<int, array{url: string, status_code: int}>>                              $redirects Redirect chains keyed by URL.
	 */
	public function __construct(
		private array $responses,
		private array $redirects = array(),
	) {}

	public function fetch( string $url ): array|\WP_Error {
		$response = $this->responses[ $url ] ?? array();

		if ( isset( $response['error'] ) ) {
			return new WP_Error( 'http_failed', (string) $response['error'] );
		}

		return array(
			'body'        => (string) ( $response['body'] ?? '' ),
			'status_code' => (int) ( $response['status_code'] ?? 200 ),
			'headers'     => (array) ( $response['headers'] ?? array( 'content-type' => 'text/html; charset=UTF-8' ) ),
		);
	}

	public function get_body( string $url ): string {
		$result = $this->fetch( $url );

		return is_wp_error( $result ) ? '' : $result['body'];
	}

	public function get_status_code( string $url ): int {
		$result = $this->fetch( $url );

		return is_wp_error( $result ) ? 0 : $result['status_code'];
	}

	public function get_headers( string $url ): array {
		$result = $this->fetch( $url );

		return is_wp_error( $result ) ? array() : $result['headers'];
	}

	public function get_redirect_chain( string $url ): array {
		return $this->redirects[ $url ] ?? array();
	}

	/**
	 * @var array<int, string>
	 */
	public array $head_urls = array();

	public function head_status( string $url ): int {
		$this->head_urls[] = $url;
		$response          = $this->responses[ $url ] ?? array();

		if ( isset( $response['error'] ) ) {
			return 0;
		}

		return (int) ( $response['status_code'] ?? 200 );
	}

	public function head_headers( string $url ): array {
		$response = $this->responses[ $url ] ?? array();

		if ( isset( $response['error'] ) ) {
			return array(
				'status'  => 0,
				'headers' => array(),
			);
		}

		return array(
			'status'  => (int) ( $response['status_code'] ?? 200 ),
			'headers' => (array) ( $response['headers'] ?? array( 'content-type' => 'text/html; charset=UTF-8' ) ),
		);
	}

	public function was_redirected( string $url ): bool {
		return ! empty( $this->redirects[ $url ] );
	}
}

final class AuditChecksEdgeCasesIntegrationTest extends WP_UnitTestCase {

	private const URL        = 'https://example.org/private/story/';
	private const ROBOTS_URL = 'https://example.org/robots.txt';

	private function fetcher( array $responses, array $redirects = array() ): Url_Fetcher {
		return new PWSEO_Audit_Checks_Edge_Fetcher( $responses, $redirects );
	}

	public function test_robots_txt_reports_missing_server_errors_unreachable_and_redirect_loops(): void {
		$missing = ( new Robots_Txt_Check() )->run(
			$this->fetcher(
				array(
					self::ROBOTS_URL => array(
						'status_code' => 404,
					),
				)
			),
			self::URL
		);
		$this->assertSame( Audit_Result::STATUS_YELLOW, $missing->status );
		$this->assertStringContainsString( 'No robots.txt found', $missing->html );

		$server_error = ( new Robots_Txt_Check() )->run(
			$this->fetcher(
				array(
					self::ROBOTS_URL => array(
						'status_code' => 503,
					),
				)
			),
			self::URL
		);
		$this->assertSame( Audit_Result::STATUS_RED, $server_error->status );
		$this->assertStringContainsString( 'HTTP 503', $server_error->html );

		$unreachable = ( new Robots_Txt_Check() )->run(
			$this->fetcher(
				array(
					self::ROBOTS_URL => array(
						'error' => 'DNS failed',
					),
				)
			),
			self::URL
		);
		$this->assertSame( Audit_Result::STATUS_RED, $unreachable->status );
		$this->assertStringContainsString( 'DNS failed', $unreachable->html );

		$redirect_loop = ( new Robots_Txt_Check() )->run(
			$this->fetcher(
				array(
					self::ROBOTS_URL => array(
						'status_code' => 200,
						'body'        => "User-agent: *\nAllow: /\n",
					),
				),
				array(
					self::ROBOTS_URL => array(
						array( 'url' => self::ROBOTS_URL, 'status_code' => 301 ),
						array( 'url' => 'https://example.org/r1', 'status_code' => 302 ),
						array( 'url' => 'https://example.org/r2', 'status_code' => 302 ),
						array( 'url' => 'https://example.org/r3', 'status_code' => 302 ),
						array( 'url' => 'https://example.org/r4', 'status_code' => 302 ),
						array( 'url' => 'https://example.org/robots.txt', 'status_code' => 200 ),
					),
				)
			),
			self::URL
		);
		$this->assertSame( Audit_Result::STATUS_RED, $redirect_loop->status );
		$this->assertStringContainsString( 'redirected 5 times', $redirect_loop->html );
	}

	public function test_robots_txt_reports_syntax_bot_policy_and_blocking_branches(): void {
		$robots = implode(
			"\n",
			array(
				'Disallow: /before-agent',
				'User-agent:',
				'BadDirective: nope',
				'Not a directive',
				'User-agent: Googlebot',
				'Disallow: /',
				'',
				'User-agent: *',
				'Disallow: /private/',
				'Allow: /private/story/preview/',
				'',
				'User-agent: GPTBot',
				'Disallow: /',
				'',
				'User-agent: ClaudeBot',
				'Allow: /',
			)
		);

		$result = ( new Robots_Txt_Check() )->run(
			$this->fetcher(
				array(
					self::ROBOTS_URL => array(
						'status_code' => 200,
						'body'        => $robots,
					),
				)
			),
			self::URL
		);

		$this->assertSame( Audit_Result::STATUS_RED, $result->status );
		$this->assertStringContainsString( 'Syntax issues found', $result->html );
		$this->assertStringContainsString( 'The audited path', $result->html );
		$this->assertStringContainsString( 'Googlebot', $result->html );
		$this->assertStringContainsString( 'GPTBot', $result->html );
		$this->assertStringContainsString( 'ClaudeBot', $result->html );

		$allowed = ( new Robots_Txt_Check() )->run(
			$this->fetcher(
				array(
					self::ROBOTS_URL => array(
						'status_code' => 200,
						'body'        => "User-agent: *\nDisallow: /private/\nAllow: /private/story/\nSitemap: https://example.org/sitemap.xml\n",
					),
				)
			),
			self::URL
		);

		$this->assertSame( Audit_Result::STATUS_GREEN, $allowed->status );
		$this->assertStringContainsString( 'not blocked by any rule', $allowed->html );
		$this->assertStringContainsString( 'No rules found for these AI crawlers', $allowed->html );
	}

	public function test_google_preview_reports_empty_missing_and_knowledge_panel_branches(): void {
		$empty = ( new Google_Preview() )->run(
			$this->fetcher(
				array(
					self::URL => array(
						'body' => '',
					),
				)
			),
			self::URL
		);
		$this->assertSame( Audit_Result::STATUS_RED, $empty->status );

		$missing = ( new Google_Preview() )->run(
			$this->fetcher(
				array(
					self::URL => array(
						'body' => '<html><head></head><body>No metadata.</body></html>',
					),
				)
			),
			self::URL
		);
		$this->assertSame( Audit_Result::STATUS_YELLOW, $missing->status );
		$this->assertStringContainsString( 'Missing title tag', $missing->html );
		$this->assertStringContainsString( '(No meta description)', $missing->html );

		$schema = array(
			'@context'     => 'https://schema.org',
			'@type'        => 'LocalBusiness',
			'name'         => 'Example Studio',
			'description'  => str_repeat( 'Local description ', 20 ),
			'logo'         => array( 'contentUrl' => 'https://example.org/logo.png' ),
			'url'          => 'https://example.org/',
			'foundingDate' => '2020',
			'founder'      => array( 'name' => 'Jane Founder' ),
			'address'      => array(
				'streetAddress'   => 'Main Street 1',
				'postalCode'      => '8000',
				'addressLocality' => 'Zurich',
				'addressCountry'  => 'CH',
			),
			'telephone'    => '+41 44 000 00 00',
			'email'        => 'hello@example.org',
			'sameAs'       => array( 'https://x.com/example', 'https://www.linkedin.com/company/example' ),
		);
		$html   = '<html><head><title>' . str_repeat( 'Long title ', 10 ) . '</title>'
			. '<meta name="description" content="' . esc_attr( str_repeat( 'Long description ', 20 ) ) . '">'
			. '<link rel="icon" href="/favicon.ico">'
			. '<script type="application/ld+json">' . wp_json_encode( $schema ) . '</script>'
			. '</head><body>Business page.</body></html>';

		$knowledge = ( new Google_Preview() )->run(
			$this->fetcher(
				array(
					self::URL => array(
						'body' => $html,
					),
				)
			),
			self::URL
		);

		$this->assertSame( Audit_Result::STATUS_GREEN, $knowledge->status );
		$this->assertStringContainsString( 'Knowledge Panel', $knowledge->html );
		$this->assertStringContainsString( 'Example Studio', $knowledge->html );
		$this->assertStringContainsString( 'Jane Founder', $knowledge->html );
		$this->assertStringContainsString( 'linkedin.com', $knowledge->html );
	}

	public function test_oembed_preview_covers_success_missing_and_failed_endpoint_paths(): void {
		$oembed_url = 'https://example.org/wp-json/oembed/1.0/embed?url=' . rawurlencode( self::URL );
		$page_html  = '<html><head><title>Embed Title</title>'
			. '<meta name="description" content="' . esc_attr( str_repeat( 'Embed excerpt ', 15 ) ) . '">'
			. '<meta property="og:image" content="https://example.org/preview.jpg">'
			. '<link href="' . esc_url( $oembed_url ) . '" rel="alternate" type="application/json+oembed">'
			. '<link rel="icon" href="/favicon.ico">'
			. '</head><body>Embed body.</body></html>';

		$success = ( new Oembed_Preview() )->run(
			$this->fetcher(
				array(
					self::URL  => array(
						'body' => $page_html,
					),
					$oembed_url => array(
						'body' => wp_json_encode(
							array(
								'title'         => 'oEmbed Response Title',
								'provider_name' => 'Example Provider',
								'thumbnail_url' => 'https://example.org/oembed.jpg',
							)
						),
					),
				)
			),
			self::URL
		);
		$this->assertSame( Audit_Result::STATUS_GREEN, $success->status );
		$this->assertStringContainsString( 'oEmbed Response Title', $success->html );
		$this->assertStringContainsString( 'Example Provider', $success->html );

		$missing = ( new Oembed_Preview() )->run(
			$this->fetcher(
				array(
					self::URL => array(
						'body' => '<html><head></head><body>No embed metadata.</body></html>',
					),
				)
			),
			self::URL
		);
		$this->assertSame( Audit_Result::STATUS_RED, $missing->status );
		$this->assertStringContainsString( 'No oEmbed endpoint found', $missing->html );

		$failed_endpoint = ( new Oembed_Preview() )->run(
			$this->fetcher(
				array(
					self::URL  => array(
						'body' => $page_html,
					),
					$oembed_url => array(
						'error' => 'Endpoint failed',
					),
				)
			),
			self::URL
		);
		$this->assertSame( Audit_Result::STATUS_YELLOW, $failed_endpoint->status );
		$this->assertStringContainsString( 'Embed Title', $failed_endpoint->html );
	}

	public function test_sitemap_check_reports_discovery_accessibility_format_scope_and_noindex_paths(): void {
		$missing = ( new Sitemap_Check() )->run(
			$this->fetcher(
				array(
					self::ROBOTS_URL                 => array(
						'body'        => "User-agent: *\nAllow: /\n",
						'status_code' => 200,
					),
					'https://example.org/sitemap.xml' => array(
						'status_code' => 404,
					),
				)
			),
			self::URL
		);
		$this->assertSame( Audit_Result::STATUS_RED, $missing->status );
		$this->assertStringContainsString( 'No sitemap found', $missing->html );

		$large_urls = array();
		for ( $i = 1; $i <= 10001; $i++ ) {
			$large_urls[] = '<url><loc>https://example.org/bulk-' . $i . '/</loc></url>';
		}

		$index_url    = 'https://example.org/sitemap-index.xml';
		$child_url    = 'https://example.org/post-sitemap.xml';
		$html_url     = 'https://example.org/html-sitemap.xml';
		$wrong_url    = 'https://example.org/feed-sitemap.xml';
		$broken_url   = 'https://example.org/broken-sitemap.xml';
		$large_url    = 'https://example.org/large-sitemap.xml';
		$header_page  = 'https://example.org/noindex-header/';
		$meta_page    = 'https://example.org/noindex-meta/';
		$outside_page = 'https://external.example.net/offsite/';

		$result = ( new Sitemap_Check() )->run(
			$this->fetcher(
				array(
					self::ROBOTS_URL => array(
						'body'        => implode(
							"\n",
							array(
								'User-agent: *',
								'Sitemap: ' . $index_url,
								'Sitemap: ' . $html_url,
								'Sitemap: ' . $wrong_url,
								'Sitemap: ' . $broken_url,
								'Sitemap: ' . $large_url,
							)
						),
						'status_code' => 200,
					),
					'https://example.org/sitemap.xml' => array(
						'status_code' => 404,
					),
					$index_url => array(
						'body'        => '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>' . esc_url_raw( $child_url ) . '</loc></sitemap></sitemapindex>',
						'status_code' => 200,
						'headers'     => array(
							'content-type'   => 'application/xml',
							'content-length' => '180',
						),
					),
					$child_url => array(
						'body'        => '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
							. '<url><loc>' . esc_url_raw( self::URL ) . '</loc></url>'
							. '<url><loc>' . esc_url_raw( $header_page ) . '</loc></url>'
							. '<url><loc>' . esc_url_raw( $meta_page ) . '</loc></url>'
							. '<url><loc>' . esc_url_raw( $outside_page ) . '</loc></url>'
							. '</urlset>',
						'status_code' => 200,
						'headers'     => array(
							'content-type' => 'application/xml',
						),
					),
					$html_url => array(
						'body'        => '<html><body>Not XML',
						'status_code' => 200,
					),
					$wrong_url => array(
						'body'        => '<?xml version="1.0"?><feed><entry>wrong</entry></feed>',
						'status_code' => 200,
					),
					$broken_url => array(
						'body'        => '<urlset><url>',
						'status_code' => 200,
					),
					$large_url => array(
						'body'        => '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . implode( '', $large_urls ) . '</urlset>',
						'status_code' => 200,
						'headers'     => array(
							'content-type'   => 'application/xml',
							'content-length' => (string) ( 11 * 1024 * 1024 ),
						),
					),
					self::URL => array(
						'body'        => '<html><head></head><body>Indexed page</body></html>',
						'status_code' => 200,
					),
					$header_page => array(
						'body'        => '<html><head></head><body>Noindex header</body></html>',
						'status_code' => 200,
						'headers'     => array(
							'x-robots-tag' => 'noindex, nofollow',
						),
					),
					$meta_page => array(
						'body'        => '<html><head><meta name="robots" content="noindex, follow"></head><body>Noindex meta</body></html>',
						'status_code' => 200,
					),
					$outside_page => array(
						'body'        => '<html><body>External URL</body></html>',
						'status_code' => 200,
					),
				)
			),
			self::URL
		);

		$this->assertSame( Audit_Result::STATUS_RED, $result->status );
		$this->assertStringContainsString( 'Sitemap Index', $result->html );
		$this->assertStringContainsString( 'This page is listed in post-sitemap.xml', $result->html );
		$this->assertStringContainsString( 'URL returns HTML instead of XML', $result->html );
		$this->assertStringContainsString( 'Invalid sitemap format', $result->html );
		$this->assertStringContainsString( 'XML syntax error', $result->html );
		$this->assertStringContainsString( 'Sitemap exceeds 10 MB limit', $result->html );
		$this->assertStringContainsString( 'Sitemap contains 10,001 URLs', $result->html );
		$this->assertStringContainsString( 'different domain', $result->html );
		$this->assertStringContainsString( 'noindex page', $result->html );
		$this->assertStringContainsString( 'X-Robots-Tag', $result->html );
		$this->assertStringContainsString( 'meta robots', $result->html );
	}

	public function test_broken_links_check_caps_checked_links_at_limit_and_reports_truncation(): void {
		$links     = array();
		$responses = array();

		for ( $i = 1; $i <= 60; $i++ ) {
			$target_url               = 'https://example.org/link-' . $i;
			$links[]                  = '<a href="' . $target_url . '">Link ' . $i . '</a>';
			$responses[ $target_url ] = array( 'status_code' => 200 );
		}

		$responses[ self::URL ] = array(
			'body'        => '<html><body>' . implode( ' ', $links ) . '</body></html>',
			'status_code' => 200,
		);

		$fetcher = new PWSEO_Audit_Checks_Edge_Fetcher( $responses );
		$check   = new \PressWOW\SEO\Audit\Checks\Broken_Links_Check();
		$result  = $check->run( $fetcher, self::URL );

		$this->assertCount( \PressWOW\SEO\Audit\Checks\Broken_Links_Check::MAX_LINKS_TO_CHECK, $fetcher->head_urls );
		$this->assertSame( Audit_Result::STATUS_GREEN, $result->status );
		$this->assertStringContainsString( 'Checked the first 50 of 60 unique links', $result->html );
	}
}
