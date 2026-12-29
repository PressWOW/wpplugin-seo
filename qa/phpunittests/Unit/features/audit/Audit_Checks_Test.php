<?php
/**
 * Pure unit tests for all SEO audit checks and edge cases.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Checks\{
	Broken_Links_Check, Cache_Headers_Check, Connection_Check, Eeat_Check, Google_News_Check,
	Google_Preview, Heading_Structure_Check, Image_Check, Json_Ld_Check, Language_Check,
	Messaging_Apps_Preview, Meta_Tags_Check, Mixed_Content_Check, Oembed_Preview, Open_Graph_Check,
	Robots_Txt_Check, Search_Visibility_Check, Sitemap_Check, Social_Networks_Preview, Twitter_Cards_Check,
};
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

final class PWSEO_Audit_Unit_Fetcher extends Url_Fetcher {

	/** @var array<int, string> */
	public array $head_urls = array();

	public function __construct(
		private array $responses = array(),
		private array $redirects = array(),
		private array $default = array(),
	) {}

	public function fetch( string $url ): array|\WP_Error {
		$r = $this->responses[ $url ] ?? $this->default;
		if ( isset( $r['error'] ) ) {
			return new \WP_Error( 'http_failed', (string) $r['error'] );
		}
		return array(
			'body'        => (string) ( $r['body'] ?? '' ),
			'status_code' => (int) ( $r['status_code'] ?? 200 ),
			'headers'     => (array) ( $r['headers'] ?? array( 'content-type' => 'text/html; charset=UTF-8' ) ),
		);
	}

	public function get_body( string $url ): string {
		$res = $this->fetch( $url );
		return is_wp_error( $res ) ? '' : $res['body'];
	}

	public function get_status_code( string $url ): int {
		$res = $this->fetch( $url );
		return is_wp_error( $res ) ? 0 : $res['status_code'];
	}

	public function get_headers( string $url ): array {
		$res = $this->fetch( $url );
		return is_wp_error( $res ) ? array() : $res['headers'];
	}

	public function get_redirect_chain( string $url ): array { return $this->redirects[ $url ] ?? array(); }
	public function was_redirected( string $url ): bool { return ! empty( $this->redirects[ $url ] ); }

	public function head_status( string $url ): int {
		$this->head_urls[] = $url;
		if ( isset( $this->responses[ $url ] ) ) {
			return isset( $this->responses[ $url ]['error'] ) ? 0 : (int) ( $this->responses[ $url ]['status_code'] ?? 200 );
		}
		return str_contains( $url, 'missing' ) ? 404 : ( str_contains( $url, 'redirect' ) ? 301 : 200 );
	}

	public function head_headers( string $url ): array {
		if ( isset( $this->responses[ $url ] ) ) {
			$r = $this->responses[ $url ];
			return isset( $r['error'] )
				? array( 'status' => 0, 'headers' => array() )
				: array( 'status' => (int) ( $r['status_code'] ?? 200 ), 'headers' => (array) ( $r['headers'] ?? array( 'content-type' => 'text/html; charset=UTF-8' ) ) );
		}
		if ( str_ends_with( $url, '/sitemap.xml' ) ) {
			return array( 'status' => 200, 'headers' => array( 'content-type' => 'application/xml', 'content-length' => '180' ) );
		}
		$mime = match ( true ) {
			str_ends_with( $url, '.avif' ) => 'image/avif',
			str_ends_with( $url, '.webp' ) => 'image/webp',
			str_ends_with( $url, '.svg' )  => 'image/svg+xml',
			default                        => 'text/html',
		};
		return array( 'status' => 200, 'headers' => array( 'content-type' => $mime, 'content-length' => '2048' ) );
	}
}

final class Audit_Checks_Test extends TestCase {

	private const URL        = 'https://example.org/posts/complete-audit-page/';
	private const ROBOTS_URL = 'https://example.org/robots.txt';

	public function test_all_23_audit_checks_expose_non_empty_metadata(): void {
		$checks = $this->all_checks();
		$this->assertCount( 23, $checks );

		foreach ( $checks as $check ) {
			$this->assertNotSame( '', $check->get_id(), get_class( $check ) );
			$this->assertNotSame( '', $check->get_category(), $check->get_id() );
			$this->assertNotSame( '', $check->get_name(), $check->get_id() );
			$this->assertNotSame( '', $check->get_description(), $check->get_id() );
		}
	}

	public function test_complete_page_returns_expected_statuses_across_all_checks(): void {
		$oembed_url = 'https://example.org/oembed?url=' . rawurlencode( self::URL );
		$fetcher    = $this->fetcher(
			array(
				self::URL                         => array(
					'body'        => $this->complete_page_html(),
					'status_code' => 200,
					'headers'     => array(
						'cache-control'    => 'public, max-age=86400',
						'etag'             => '"abc123"',
						'last-modified'    => 'Mon, 18 May 2026 09:00:00 GMT',
						'content-language' => 'en-US',
						'content-type'     => 'text/html; charset=UTF-8',
						'x-robots-tag'     => 'index, follow',
					),
				),
				self::ROBOTS_URL                  => array( 'body' => "User-agent: *\nAllow: /\nSitemap: https://example.org/sitemap.xml\n", 'headers' => array( 'content-type' => 'text/plain' ) ),
				'https://example.org/sitemap.xml' => array( 'body' => '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>' . self::URL . '</loc><lastmod>2026-05-18</lastmod></url></urlset>', 'headers' => array( 'content-type' => 'application/xml' ) ),
				$oembed_url                       => array( 'body' => (string) wp_json_encode( array( 'type' => 'rich', 'title' => 'Complete Audit Page', 'provider_name' => 'Example', 'html' => '<blockquote>Preview</blockquote>' ) ), 'headers' => array( 'content-type' => 'application/json' ) ),
			)
		);

		foreach ( $this->all_checks() as $check ) {
			$expected_status = match ( get_class( $check ) ) {
				Meta_Tags_Check::class => Audit_Result::STATUS_YELLOW,
				Eeat_Check::class      => Audit_Result::STATUS_HIDDEN,
				default                => Audit_Result::STATUS_GREEN,
			};
			$result = $check->run( $fetcher, self::URL );
			$this->assertSame( $expected_status, $result->status, $check->get_id() );
			if ( Audit_Result::STATUS_HIDDEN !== $expected_status ) {
				$this->assertNotSame( '', $result->html, $check->get_id() );
			}
		}
	}

	public function test_problem_page_triggers_exact_warning_and_error_statuses(): void {
		$fetcher = $this->fetcher(
			array(
				self::URL => array(
					'body'        => '<!doctype html><html><head><title>Bad</title><meta name="description" content="Tiny">'
						. '<meta name="robots" content="noindex,nofollow"><script type="application/ld+json">{bad json}</script>'
						. '<script src="http://cdn.example.org/app.js"></script><meta property="og:title" content="Only one">'
						. '</head><body><h2>Low</h2><h4>Skipped</h4><h1>Late</h1><img src="https://example.org/photo.jpg">'
						. '<a href="https://example.org/missing">Missing</a><p>No byline.</p></body></html>',
					'status_code' => 404,
					'headers'     => array( 'cache-control' => 'no-store', 'content-language' => 'de-DE', 'content-type' => 'text/html', 'x-robots-tag' => 'noindex' ),
				),
			)
		);

		$r        = Audit_Result::STATUS_RED;
		$y        = Audit_Result::STATUS_YELLOW;
		$expected = array(
			array( new Connection_Check(), $r ), array( new Meta_Tags_Check(), $r ), array( new Heading_Structure_Check(), $y ),
			array( new Cache_Headers_Check(), $y ), array( new Language_Check(), $r ), array( new Json_Ld_Check(), $y ),
			array( new Open_Graph_Check(), $r ), array( new Twitter_Cards_Check(), $y ), array( new Mixed_Content_Check(), $r ),
			array( new Broken_Links_Check(), $r ), array( new Image_Check(), $r ), array( new Social_Networks_Preview(), $y ),
			array( new Messaging_Apps_Preview(), $y ), array( new Google_News_Check( Google_News_Check::RULE_BYLINE ), $r ),
			array( new Google_News_Check( Google_News_Check::RULE_DATES ), $r ), array( new Google_News_Check( Google_News_Check::RULE_PUBLISHER ), $y ),
			array( new Search_Visibility_Check(), $r ),
		);

		foreach ( $expected as list( $check, $status ) ) {
			$this->assertSame( $status, $check->run( $fetcher, self::URL )->status, $check->get_id() );
		}
	}

	public function test_meta_tags_and_heading_checks_escape_hostile_html_payloads(): void {
		$html         = '<!doctype html><html><head><title>&lt;script&gt;alert(1)&lt;/script&gt;<img src=x onerror=1> Title</title>'
			. '<meta name="description" content="<script>alert(1)</script><img src=x onerror=1> Desc"></head>'
			. '<body><h1><script>alert(1)</script><img src=x onerror=1> Primary & "Quoted" Heading</h1>'
			. '<h2><script>alert(1)</script> Secondary & \'Sub\' Heading</h2>'
			. '<h4><script>alert(1)</script> Skipped "Level" Heading</h4></body></html>';
		$fetcher      = $this->fetcher( array( self::URL => array( 'body' => $html ) ) );
		$meta_html    = ( new Meta_Tags_Check() )->run( $fetcher, self::URL )->html;
		$heading_html = ( new Heading_Structure_Check() )->run( $fetcher, self::URL )->html;

		foreach ( array( $meta_html, $heading_html ) as $output ) {
			$this->assertStringNotContainsString( '<script', $output );
			$this->assertStringNotContainsString( '<img', $output );
		}
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $meta_html );
		$this->assertStringContainsString( '&lt;img src=x onerror=1&gt;', $meta_html );
		$this->assertStringContainsString( 'Primary &amp; &quot;Quoted&quot; Heading', $heading_html );
		$this->assertStringContainsString( 'Secondary &amp; &#039;Sub&#039; Heading', $heading_html );
		$this->assertStringContainsString( 'Skipped &quot;Level&quot; Heading', $heading_html );
		$this->assertStringNotContainsString( 'Primary & "Quoted"', $heading_html );
		$this->assertStringNotContainsString( 'Skipped "Level"', $heading_html );
	}

	/**
	 * @dataProvider robots_txt_status_provider
	 */
	public function test_robots_txt_transport_and_rule_branches( array $response, array $redirects, string $expected_status, string $must_contain = '' ): void {
		$result = ( new Robots_Txt_Check() )->run( $this->fetcher( array( self::ROBOTS_URL => $response ), $redirects ), 'https://example.org/private/story/' );

		$this->assertSame( $expected_status, $result->status );
		if ( '' !== $must_contain ) {
			$this->assertStringContainsString( $must_contain, $result->html );
		}
	}

	public function robots_txt_status_provider(): array {
		$loop = array(
			array( 'url' => self::ROBOTS_URL, 'status_code' => 301 ),
			array( 'url' => 'https://example.org/r1', 'status_code' => 302 ),
			array( 'url' => 'https://example.org/r2', 'status_code' => 302 ),
			array( 'url' => 'https://example.org/r3', 'status_code' => 302 ),
			array( 'url' => 'https://example.org/r4', 'status_code' => 302 ),
			array( 'url' => self::ROBOTS_URL, 'status_code' => 200 ),
		);
		return array(
			'404 missing'                     => array( array( 'status_code' => 404 ), array(), Audit_Result::STATUS_YELLOW, '404' ),
			'503 error'                       => array( array( 'status_code' => 503 ), array(), Audit_Result::STATUS_RED, '503' ),
			'unreachable'                     => array( array( 'error' => 'DNS failed' ), array(), Audit_Result::STATUS_RED, 'DNS failed' ),
			'redirect loop'                   => array( array( 'status_code' => 200, 'body' => "User-agent: *\nAllow: /\n" ), array( self::ROBOTS_URL => $loop ), Audit_Result::STATUS_RED, '5' ),
			'longer allow overrides disallow' => array( array( 'status_code' => 200, 'body' => "User-agent: *\nDisallow: /private/\nAllow: /private/story/\nSitemap: https://example.org/sitemap.xml\n" ), array(), Audit_Result::STATUS_GREEN, '/private/story/' ),
		);
	}

	public function test_robots_txt_syntax_bot_rules_and_no_escaped_code_tags(): void {
		$robots = "Disallow: /before-agent\nUser-agent:\nBadDirective: nope\nNot a directive\n"
			. "User-agent: Googlebot\nDisallow: /\nUser-agent: Bingbot\nDisallow: /\n\n"
			. "User-agent: *\nDisallow: /private/\nAllow: /private/story/preview/\n\n"
			. "User-agent: GPTBot\nDisallow: /\nUser-agent: CCBot\nDisallow: /\n\nUser-agent: ClaudeBot\nAllow: /";

		$result = ( new Robots_Txt_Check() )->run(
			$this->fetcher( array( self::ROBOTS_URL => array( 'status_code' => 200, 'body' => $robots ) ) ),
			'https://example.org/private/story/'
		);

		$this->assertSame( Audit_Result::STATUS_RED, $result->status );
		$this->assertStringContainsString( 'Googlebot', $result->html );
		$this->assertStringContainsString( 'GPTBot', $result->html );
		$this->assertStringContainsString( 'ClaudeBot', $result->html );
		$this->assertStringNotContainsString( '&lt;/code&gt;', $result->html );
		$this->assertStringNotContainsString( '&lt;code&gt;', $result->html );
	}

	public function test_image_check_picture_source_does_not_fail_missing_alt_and_svg_not_labeled_webp(): void {
		$picture_html = '<html><body><picture><source srcset="https://example.org/hero.avif" type="image/avif">'
			. '<img src="https://example.org/hero.webp" alt="Hero picture"></picture></body></html>';
		$picture_res  = ( new Image_Check() )->run( $this->fetcher( array( self::URL => array( 'body' => $picture_html ) ) ), self::URL );
		$this->assertNotSame( Audit_Result::STATUS_RED, $picture_res->status );

		$svg_html = '<html><body><img src="https://example.org/logo.svg" alt="Brand logo"></body></html>';
		$svg_res  = ( new Image_Check() )->run( $this->fetcher( array( self::URL => array( 'body' => $svg_html ) ) ), self::URL );
		$this->assertSame( Audit_Result::STATUS_GREEN, $svg_res->status );
		$this->assertStringContainsString( 'SVG', $svg_res->html );
		$this->assertStringNotContainsString( 'WebP', $svg_res->html );
	}

	public function test_google_preview_covers_empty_missing_and_knowledge_panel(): void {
		$check = new Google_Preview();

		$this->assertSame( Audit_Result::STATUS_RED, $check->run( $this->fetcher( array( self::URL => array( 'body' => '' ) ) ), self::URL )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, $check->run( $this->fetcher( array( self::URL => array( 'body' => '<html><head></head><body>Plain</body></html>' ) ) ), self::URL )->status );

		$schema = array(
			'@context' => 'https://schema.org', '@type' => 'LocalBusiness', 'name' => 'Example Studio',
			'description' => str_repeat( 'Local description ', 20 ), 'logo' => array( 'contentUrl' => 'https://example.org/logo.png' ),
			'url' => 'https://example.org/', 'foundingDate' => '2020', 'founder' => array( 'name' => 'Jane Founder' ),
			'address' => array( 'streetAddress' => 'Main Street 1', 'postalCode' => '8000', 'addressLocality' => 'Zurich', 'addressCountry' => 'CH' ),
			'telephone' => '+41 44 000 00 00', 'email' => 'hello@example.org',
			'sameAs' => array( 'https://x.com/example', 'https://www.linkedin.com/company/example' ),
		);
		$html   = '<html><head><title>' . str_repeat( 'Long title ', 10 ) . '</title>'
			. '<meta name="description" content="' . esc_attr( str_repeat( 'Long description ', 20 ) ) . '">'
			. '<link rel="icon" href="/favicon.ico"><script type="application/ld+json">' . wp_json_encode( $schema ) . '</script></head><body>Business.</body></html>';

		$knowledge = $check->run( $this->fetcher( array( self::URL => array( 'body' => $html ) ) ), self::URL );
		$this->assertSame( Audit_Result::STATUS_GREEN, $knowledge->status );
		$this->assertStringContainsString( 'Example Studio', $knowledge->html );
		$this->assertStringContainsString( 'Jane Founder', $knowledge->html );
		$this->assertStringContainsString( 'linkedin.com', $knowledge->html );
	}

	public function test_oembed_preview_covers_success_missing_and_endpoint_error(): void {
		$check      = new Oembed_Preview();
		$oembed_url = 'https://example.org/wp-json/oembed/1.0/embed?url=' . rawurlencode( self::URL );
		$page_html  = '<html><head><title>Embed Title</title><meta name="description" content="' . esc_attr( str_repeat( 'Embed excerpt ', 15 ) ) . '">'
			. '<meta property="og:image" content="https://example.org/preview.jpg">'
			. '<link href="' . esc_url( $oembed_url ) . '" rel="alternate" type="application/json+oembed"></head><body>Body.</body></html>';

		$success = $check->run(
			$this->fetcher( array( self::URL => array( 'body' => $page_html ), $oembed_url => array( 'body' => (string) wp_json_encode( array( 'title' => 'oEmbed Response Title', 'provider_name' => 'Example Provider', 'thumbnail_url' => 'https://example.org/oembed.jpg' ) ) ) ) ),
			self::URL
		);
		$this->assertSame( Audit_Result::STATUS_GREEN, $success->status );
		$this->assertStringContainsString( 'oEmbed Response Title', $success->html );
		$this->assertStringContainsString( 'Example Provider', $success->html );

		$missing = $check->run( $this->fetcher( array( self::URL => array( 'body' => '<html><head></head><body>None</body></html>' ) ) ), self::URL );
		$this->assertSame( Audit_Result::STATUS_RED, $missing->status );

		$failed = $check->run( $this->fetcher( array( self::URL => array( 'body' => $page_html ), $oembed_url => array( 'error' => 'Endpoint failed' ) ) ), self::URL );
		$this->assertSame( Audit_Result::STATUS_YELLOW, $failed->status );
		$this->assertStringContainsString( 'Embed Title', $failed->html );
	}

	public function test_sitemap_check_covers_missing_index_malformed_limits_offsite_and_noindex(): void {
		$check   = new Sitemap_Check();
		$missing = $check->run(
			$this->fetcher( array( self::ROBOTS_URL => array( 'body' => "User-agent: *\nAllow: /\n", 'status_code' => 200 ), 'https://example.org/sitemap.xml' => array( 'status_code' => 404 ) ) ),
			self::URL
		);
		$this->assertSame( Audit_Result::STATUS_RED, $missing->status );

		$large_urls   = array_map( static fn ( int $i ): string => '<url><loc>https://example.org/bulk-' . $i . '/</loc></url>', range( 1, 10001 ) );
		$index_url    = 'https://example.org/sitemap-index.xml';
		$child_url    = 'https://example.org/post-sitemap.xml';
		$html_url     = 'https://example.org/html-sitemap.xml';
		$wrong_url    = 'https://example.org/feed-sitemap.xml';
		$broken_url   = 'https://example.org/broken-sitemap.xml';
		$large_url    = 'https://example.org/large-sitemap.xml';
		$header_page  = 'https://example.org/noindex-header/';
		$meta_page    = 'https://example.org/noindex-meta/';
		$outside_page = 'https://external.example.net/offsite/';

		$result = $check->run(
			$this->fetcher(
				array(
					self::ROBOTS_URL                  => array( 'body' => "User-agent: *\nSitemap: $index_url\nSitemap: $html_url\nSitemap: $wrong_url\nSitemap: $broken_url\nSitemap: $large_url" ),
					'https://example.org/sitemap.xml' => array( 'status_code' => 404 ),
					$index_url                        => array( 'body' => '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>' . $child_url . '</loc></sitemap></sitemapindex>', 'headers' => array( 'content-type' => 'application/xml', 'content-length' => '180' ) ),
					$child_url                        => array( 'body' => '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>' . self::URL . '</loc></url><url><loc>' . $header_page . '</loc></url><url><loc>' . $meta_page . '</loc></url><url><loc>' . $outside_page . '</loc></url></urlset>', 'headers' => array( 'content-type' => 'application/xml' ) ),
					$html_url                         => array( 'body' => '<html><body>Not XML' ),
					$wrong_url                        => array( 'body' => '<?xml version="1.0"?><feed><entry>wrong</entry></feed>' ),
					$broken_url                       => array( 'body' => '<urlset><url>' ),
					$large_url                        => array( 'body' => '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . implode( '', $large_urls ) . '</urlset>', 'headers' => array( 'content-type' => 'application/xml', 'content-length' => (string) ( 11 * 1024 * 1024 ) ) ),
					self::URL                         => array( 'body' => '<html><head></head><body>Indexed</body></html>' ),
					$header_page                      => array( 'body' => '<html><head></head><body>Header</body></html>', 'headers' => array( 'x-robots-tag' => 'noindex, nofollow' ) ),
					$meta_page                        => array( 'body' => '<html><head><meta name="robots" content="noindex, follow"></head><body>Meta</body></html>' ),
					$outside_page                     => array( 'body' => '<html><body>External</body></html>' ),
				)
			),
			self::URL
		);

		$this->assertSame( Audit_Result::STATUS_RED, $result->status );
		$this->assertStringContainsString( 'post-sitemap.xml', $result->html );
		$this->assertStringContainsString( '10,001', $result->html );
		$this->assertStringContainsString( 'X-Robots-Tag', $result->html );
	}

	public function test_broken_links_check_caps_head_requests_at_50(): void {
		$links     = array();
		$responses = array();
		for ( $i = 1; $i <= 60; $i++ ) {
			$target               = 'https://example.org/link-' . $i;
			$links[]              = '<a href="' . $target . '">Link ' . $i . '</a>';
			$responses[ $target ] = array( 'status_code' => 200 );
		}
		$responses[ self::URL ] = array( 'body' => '<html><body>' . implode( ' ', $links ) . '</body></html>' );

		$fetcher = $this->fetcher( $responses );
		$result  = ( new Broken_Links_Check() )->run( $fetcher, self::URL );

		$this->assertCount( Broken_Links_Check::MAX_LINKS_TO_CHECK, $fetcher->head_urls );
		$this->assertSame( Audit_Result::STATUS_GREEN, $result->status );
	}

	private function fetcher( array $responses = array(), array $redirects = array() ): PWSEO_Audit_Unit_Fetcher {
		return new PWSEO_Audit_Unit_Fetcher( $responses, $redirects );
	}

	/** @return array<int, Audit_Check_Interface> */
	private function all_checks(): array {
		return array(
			new Broken_Links_Check(), new Cache_Headers_Check(), new Connection_Check(), new Eeat_Check(),
			new Google_News_Check( Google_News_Check::RULE_ARTICLE_SCHEMA ), new Google_News_Check( Google_News_Check::RULE_BYLINE ),
			new Google_News_Check( Google_News_Check::RULE_DATES ), new Google_News_Check( Google_News_Check::RULE_PUBLISHER ),
			new Google_Preview(), new Heading_Structure_Check(), new Image_Check(), new Json_Ld_Check(),
			new Language_Check(), new Messaging_Apps_Preview(), new Meta_Tags_Check(), new Mixed_Content_Check(),
			new Oembed_Preview(), new Open_Graph_Check(), new Robots_Txt_Check(), new Search_Visibility_Check(),
			new Sitemap_Check(), new Social_Networks_Preview(), new Twitter_Cards_Check(),
		);
	}

	private function complete_page_html(): string {
		$desc   = 'This complete audit page has a carefully written meta description long enough for search previews and concise enough for real snippets.';
		$schema = array(
			'@context' => 'https://schema.org', '@type' => 'NewsArticle', 'headline' => 'Complete Audit Page', 'description' => $desc,
			'datePublished' => '2026-05-18T09:00:00+00:00', 'dateModified' => '2026-05-19T09:00:00+00:00',
			'author' => array( '@type' => 'Person', 'name' => 'Jane Editor' ),
			'publisher' => array( '@type' => 'Organization', 'name' => 'Example Publishing', 'logo' => array( '@type' => 'ImageObject', 'url' => 'https://example.org/logo.avif' ) ),
			'image' => array( 'https://example.org/images/hero.avif' ),
		);

		return '<!doctype html><html lang="en-US"><head><title>Complete Audit Page With Helpful Search Metadata</title>'
			. '<meta name="description" content="' . esc_attr( $desc ) . '"><link rel="canonical" href="' . esc_url( self::URL ) . '">'
			. '<link rel="alternate" hreflang="en-US" href="' . esc_url( self::URL ) . '"><link rel="alternate" hreflang="x-default" href="' . esc_url( self::URL ) . '">'
			. '<link rel="icon" href="https://example.org/favicon.ico"><link rel="alternate" type="application/json+oembed" href="https://example.org/oembed?url=' . rawurlencode( self::URL ) . '">'
			. '<meta property="og:title" content="Complete Audit Page"><meta property="og:description" content="' . esc_attr( $desc ) . '">'
			. '<meta property="og:image" content="https://example.org/images/hero.avif"><meta property="og:url" content="' . esc_url( self::URL ) . '">'
			. '<meta property="og:type" content="article"><meta property="og:site_name" content="Example Publishing">'
			. '<meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="Complete Audit Page"><meta name="twitter:description" content="' . esc_attr( $desc ) . '">'
			. '<script type="application/ld+json">' . wp_json_encode( $schema ) . '</script></head><body><article><h1>Complete Audit Page</h1><h2>Background</h2><h3>Details</h3>'
			. '<p class="byline">By Jane Editor</p><time datetime="2026-05-18T09:00:00+00:00">May 18, 2026</time>'
			. '<p>Useful body copy with author, sources, and publication context.</p><img src="https://example.org/images/hero.avif" alt="Complete audit hero image">'
			. '<a href="https://example.org/about/">About</a><a href="/contact/">Contact</a></article></body></html>';
	}
}
