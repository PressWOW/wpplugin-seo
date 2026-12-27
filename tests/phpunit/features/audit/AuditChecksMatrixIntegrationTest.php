<?php
/**
 * Audit check matrix integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Checks\Broken_Links_Check;
use PressWOW\SEO\Audit\Checks\Cache_Headers_Check;
use PressWOW\SEO\Audit\Checks\Connection_Check;
use PressWOW\SEO\Audit\Checks\Eeat_Check;
use PressWOW\SEO\Audit\Checks\Google_News_Check;
use PressWOW\SEO\Audit\Checks\Google_Preview;
use PressWOW\SEO\Audit\Checks\Heading_Structure_Check;
use PressWOW\SEO\Audit\Checks\Image_Check;
use PressWOW\SEO\Audit\Checks\Json_Ld_Check;
use PressWOW\SEO\Audit\Checks\Language_Check;
use PressWOW\SEO\Audit\Checks\Messaging_Apps_Preview;
use PressWOW\SEO\Audit\Checks\Meta_Tags_Check;
use PressWOW\SEO\Audit\Checks\Mixed_Content_Check;
use PressWOW\SEO\Audit\Checks\Oembed_Preview;
use PressWOW\SEO\Audit\Checks\Open_Graph_Check;
use PressWOW\SEO\Audit\Checks\Robots_Txt_Check;
use PressWOW\SEO\Audit\Checks\Search_Visibility_Check;
use PressWOW\SEO\Audit\Checks\Sitemap_Check;
use PressWOW\SEO\Audit\Checks\Social_Networks_Preview;
use PressWOW\SEO\Audit\Checks\Twitter_Cards_Check;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

final class AuditChecksMatrixIntegrationTest extends WP_UnitTestCase {

	private const URL = 'https://example.org/posts/complete-audit-page/';

	private function fetcher( string $page_body, array $headers = array(), int $status = 200 ): Url_Fetcher {
		return new class( $page_body, $headers, $status ) extends Url_Fetcher {
			/**
			 * @param array<string, string> $headers Response headers.
			 */
			public function __construct(
				private string $page_body,
				private array $headers,
				private int $status,
			) {}

			public function fetch( string $url ): array|\WP_Error {
				if ( str_ends_with( $url, '/robots.txt' ) ) {
					return array(
						'body'        => "User-agent: *\nAllow: /\nSitemap: https://example.org/sitemap.xml\n",
						'headers'     => array( 'content-type' => 'text/plain' ),
						'status_code' => 200,
					);
				}

				if ( str_contains( $url, 'oembed' ) ) {
					return array(
						'body'        => wp_json_encode(
							array(
								'type'          => 'rich',
								'title'         => 'Complete Audit Page',
								'provider_name' => 'Example',
								'html'          => '<blockquote>Embedded preview</blockquote>',
							)
						),
						'headers'     => array( 'content-type' => 'application/json' ),
						'status_code' => 200,
					);
				}

				if ( str_ends_with( $url, '/sitemap.xml' ) ) {
					return array(
						'body'        => '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://example.org/posts/complete-audit-page/</loc><lastmod>2026-05-18</lastmod></url></urlset>',
						'headers'     => array( 'content-type' => 'application/xml' ),
						'status_code' => 200,
					);
				}

				return array(
					'body'        => $this->page_body,
					'headers'     => $this->headers,
					'status_code' => $this->status,
				);
			}

			public function get_body( string $url ): string {
				$result = $this->fetch( $url );
				return is_wp_error( $result ) ? '' : $result['body'];
			}

			public function get_status_code( string $url ): int {
				return $this->status;
			}

			public function get_headers( string $url ): array {
				return $this->headers;
			}

			public function head_status( string $url ): int {
				if ( str_contains( $url, 'missing' ) ) {
					return 404;
				}

				if ( str_contains( $url, 'redirect' ) ) {
					return 301;
				}

				return 200;
			}

			public function head_headers( string $url ): array {
				if ( str_ends_with( $url, '/sitemap.xml' ) ) {
					return array(
						'status'  => 200,
						'headers' => array(
							'content-type'   => 'application/xml',
							'content-length' => '180',
						),
					);
				}

				return array(
					'status'  => 200,
					'headers' => array(
						'content-type'   => str_ends_with( $url, '.avif' ) ? 'image/avif' : 'text/html',
						'content-length' => str_ends_with( $url, '.avif' ) ? '2048' : '512',
					),
				);
			}
		};
	}

	public function test_audit_checks_expose_metadata(): void {
		foreach ( $this->checks() as $check ) {
			$this->assertNotSame( '', $check->get_id(), get_class( $check ) );
			$this->assertNotSame( '', $check->get_category(), $check->get_id() );
			$this->assertNotSame( '', $check->get_name(), $check->get_id() );
			$this->assertNotSame( '', $check->get_description(), $check->get_id() );
		}
	}

	public function test_complete_page_returns_expected_audit_statuses(): void {
		$fetcher = $this->fetcher(
			$this->complete_page_html(),
			array(
				'cache-control'    => 'public, max-age=86400',
				'etag'             => '"abc123"',
				'last-modified'    => 'Mon, 18 May 2026 09:00:00 GMT',
				'content-language' => 'en-US',
				'content-type'     => 'text/html; charset=UTF-8',
				'x-robots-tag'     => 'index, follow',
			)
		);

		$expectations = array(
			array( new Connection_Check(), Audit_Result::STATUS_GREEN ),
			array( new Meta_Tags_Check(), Audit_Result::STATUS_YELLOW ),
			array( new Heading_Structure_Check(), Audit_Result::STATUS_GREEN ),
			array( new Cache_Headers_Check(), Audit_Result::STATUS_GREEN ),
			array( new Language_Check(), Audit_Result::STATUS_GREEN ),
			array( new Json_Ld_Check(), Audit_Result::STATUS_GREEN ),
			array( new Open_Graph_Check(), Audit_Result::STATUS_GREEN ),
			array( new Twitter_Cards_Check(), Audit_Result::STATUS_GREEN ),
			array( new Mixed_Content_Check(), Audit_Result::STATUS_GREEN ),
			array( new Broken_Links_Check(), Audit_Result::STATUS_GREEN ),
			array( new Image_Check(), Audit_Result::STATUS_GREEN ),
			array( new Google_Preview(), Audit_Result::STATUS_GREEN ),
			array( new Social_Networks_Preview(), Audit_Result::STATUS_GREEN ),
			array( new Messaging_Apps_Preview(), Audit_Result::STATUS_GREEN ),
			array( new Google_News_Check( Google_News_Check::RULE_ARTICLE_SCHEMA ), Audit_Result::STATUS_GREEN ),
			array( new Google_News_Check( Google_News_Check::RULE_BYLINE ), Audit_Result::STATUS_GREEN ),
			array( new Google_News_Check( Google_News_Check::RULE_DATES ), Audit_Result::STATUS_GREEN ),
			array( new Google_News_Check( Google_News_Check::RULE_PUBLISHER ), Audit_Result::STATUS_GREEN ),
			array( new Robots_Txt_Check(), Audit_Result::STATUS_GREEN ),
			array( new Search_Visibility_Check(), Audit_Result::STATUS_GREEN ),
			array( new Sitemap_Check(), Audit_Result::STATUS_GREEN ),
		);

		foreach ( $expectations as $expectation ) {
			$check           = $expectation[0];
			$expected_status = $expectation[1];
			$result = $check->run( $fetcher, self::URL );
			$this->assertSame( $expected_status, $result->status, $check->get_id() . ' status' );
			$this->assertNotSame( '', $result->html, $check->get_id() . ' html' );
		}
	}

	public function test_problem_page_exercises_warning_and_error_paths(): void {
		$fetcher = $this->fetcher(
			$this->problem_page_html(),
			array(
				'cache-control'    => 'no-store',
				'content-language' => 'de-DE',
				'content-type'     => 'text/html',
				'x-robots-tag'     => 'noindex',
			),
			404
		);

		$checks = array(
			new Connection_Check(),
			new Meta_Tags_Check(),
			new Heading_Structure_Check(),
			new Cache_Headers_Check(),
			new Language_Check(),
			new Json_Ld_Check(),
			new Open_Graph_Check(),
			new Twitter_Cards_Check(),
			new Mixed_Content_Check(),
			new Broken_Links_Check(),
			new Image_Check(),
			new Social_Networks_Preview(),
			new Messaging_Apps_Preview(),
			new Google_News_Check( Google_News_Check::RULE_BYLINE ),
			new Google_News_Check( Google_News_Check::RULE_DATES ),
			new Google_News_Check( Google_News_Check::RULE_PUBLISHER ),
			new Search_Visibility_Check(),
		);

		foreach ( $checks as $check ) {
			$result = $check->run( $fetcher, self::URL );
			$this->assertContains( $result->status, array( Audit_Result::STATUS_RED, Audit_Result::STATUS_YELLOW ), $check->get_id() );
		}
	}

	public function test_eeat_check_stays_hidden_without_ai_provider(): void {
		$result = ( new Eeat_Check() )->run( $this->fetcher( $this->complete_page_html() ), self::URL );

		$this->assertSame( Audit_Result::STATUS_HIDDEN, $result->status );
	}

	/**
	 * @return array<int, Audit_Check_Interface>
	 */
	private function checks(): array {
		return array(
			new Broken_Links_Check(),
			new Cache_Headers_Check(),
			new Connection_Check(),
			new Eeat_Check(),
			new Google_News_Check( Google_News_Check::RULE_ARTICLE_SCHEMA ),
			new Google_News_Check( Google_News_Check::RULE_BYLINE ),
			new Google_News_Check( Google_News_Check::RULE_DATES ),
			new Google_News_Check( Google_News_Check::RULE_PUBLISHER ),
			new Google_Preview(),
			new Heading_Structure_Check(),
			new Image_Check(),
			new Json_Ld_Check(),
			new Language_Check(),
			new Messaging_Apps_Preview(),
			new Meta_Tags_Check(),
			new Mixed_Content_Check(),
			new Oembed_Preview(),
			new Open_Graph_Check(),
			new Robots_Txt_Check(),
			new Search_Visibility_Check(),
			new Sitemap_Check(),
			new Social_Networks_Preview(),
			new Twitter_Cards_Check(),
		);
	}

	private function complete_page_html(): string {
		$description = 'This complete audit page has a carefully written meta description long enough for search previews and concise enough for real snippets.';
		$schema      = array(
			'@context'      => 'https://schema.org',
			'@type'         => 'NewsArticle',
			'headline'      => 'Complete Audit Page',
			'description'   => $description,
			'datePublished' => '2026-05-18T09:00:00+00:00',
			'dateModified'  => '2026-05-19T09:00:00+00:00',
			'author'        => array(
				'@type' => 'Person',
				'name'  => 'Jane Editor',
			),
			'publisher'     => array(
				'@type' => 'Organization',
				'name'  => 'Example Publishing',
				'logo'  => array(
					'@type' => 'ImageObject',
					'url'   => 'https://example.org/logo.avif',
				),
			),
			'image'         => array( 'https://example.org/images/hero.avif' ),
		);

		return '<!doctype html><html lang="en-US"><head>'
			. '<title>Complete Audit Page With Helpful Search Metadata</title>'
			. '<meta name="description" content="' . esc_attr( $description ) . '">'
			. '<link rel="canonical" href="' . esc_url( self::URL ) . '">'
			. '<link rel="alternate" hreflang="en-US" href="' . esc_url( self::URL ) . '">'
			. '<link rel="alternate" hreflang="x-default" href="' . esc_url( self::URL ) . '">'
			. '<link rel="icon" href="https://example.org/favicon.ico">'
			. '<link rel="alternate" type="application/json+oembed" href="https://example.org/oembed?url=' . rawurlencode( self::URL ) . '">'
			. '<meta property="og:title" content="Complete Audit Page">'
			. '<meta property="og:description" content="' . esc_attr( $description ) . '">'
			. '<meta property="og:image" content="https://example.org/images/hero.avif">'
			. '<meta property="og:url" content="' . esc_url( self::URL ) . '">'
			. '<meta property="og:type" content="article">'
			. '<meta property="og:site_name" content="Example Publishing">'
			. '<meta name="twitter:card" content="summary_large_image">'
			. '<meta name="twitter:title" content="Complete Audit Page">'
			. '<meta name="twitter:description" content="' . esc_attr( $description ) . '">'
			. '<script type="application/ld+json">' . wp_json_encode( $schema ) . '</script>'
			. '</head><body>'
			. '<article><h1>Complete Audit Page</h1><h2>Background</h2><h3>Details</h3>'
			. '<p class="byline">By Jane Editor</p><time datetime="2026-05-18T09:00:00+00:00">May 18, 2026</time>'
			. '<p>Useful body copy with author, sources, and publication context for the audit preview.</p>'
			. '<img src="https://example.org/images/hero.avif" alt="Complete audit hero image">'
			. '<a href="https://example.org/about/">About</a><a href="/contact/">Contact</a>'
			. '</article></body></html>';
	}

	private function problem_page_html(): string {
		return '<!doctype html><html><head>'
			. '<title>Bad</title>'
			. '<meta name="description" content="Tiny">'
			. '<meta name="robots" content="noindex,nofollow">'
			. '<script type="application/ld+json">{bad json}</script>'
			. '<script src="http://cdn.example.org/app.js"></script>'
			. '<meta property="og:title" content="Only one OG tag">'
			. '</head><body>'
			. '<h2>Starts too low</h2><h4>Skipped level</h4><h1>Late title</h1>'
			. '<img src="https://example.org/images/photo.jpg">'
			. '<a href="https://example.org/missing">Missing page</a>'
			. '<p>No byline or dates here.</p>'
			. '</body></html>';
	}
}
