<?php
/**
 * Meta extractor unit tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Audit\Meta_Extractor;

final class Meta_Extractor_Test extends TestCase {

	public function test_extracts_meta_open_graph_twitter_json_ld_favicon_and_language(): void {
		$extractor = new Meta_Extractor(
			'<!doctype html><html lang="en-US"><head>'
			. '<title>Article Title - Example Site</title>'
			. '<meta name="description" content="Plain description">'
			. '<meta property="og:title" content="OG Title">'
			. '<meta property="og:description" content="OG Description">'
			. '<meta property="og:image" content="https://example.org/og.jpg">'
			. '<meta property="og:site_name" content="OG Site">'
			. '<meta name="twitter:title" content="Twitter Title">'
			. '<meta name="twitter:image" content="https://example.org/twitter.jpg">'
			. '<link rel="icon" href="/favicon.ico">'
			. '<script type="application/ld+json">{"@graph":[{"@type":"Organization","name":"Example Org"},{"@type":["Thing","WebSite"],"name":"Example Web"}]}</script>'
			. '</head><body></body></html>',
			'https://example.org/path/article'
		);

		$this->assertSame( 'Article Title - Example Site', $extractor->get_title() );
		$this->assertSame( 'Plain description', $extractor->get_description() );
		$this->assertSame( 'OG Title', $extractor->get_og( 'og:title' ) );
		$this->assertSame( 'Twitter Title', $extractor->get_twitter( 'twitter:title' ) );
		$this->assertSame( 'OG Title', $extractor->get_best_title() );
		$this->assertSame( 'OG Description', $extractor->get_best_description() );
		$this->assertSame( 'https://example.org/og.jpg', $extractor->get_best_image() );
		$this->assertSame( 'OG Site', $extractor->get_site_name() );
		$this->assertSame( 'example.org', $extractor->get_domain() );
		$this->assertSame( 'https://example.org › path › article', $extractor->get_breadcrumb() );
		$this->assertSame( 'https://example.org/favicon.ico', $extractor->get_favicon() );
		$this->assertSame( 'en-US', $extractor->get_lang() );
		$this->assertCount( 2, $extractor->get_json_ld() );
		$this->assertSame( 'Example Web', $extractor->get_json_ld_by_type( 'WebSite' )['name'] );
	}

	public function test_site_name_falls_back_to_schema_title_separator_and_domain(): void {
		$schema = new Meta_Extractor(
			'<html><head><title>Fallback</title><script type="application/ld+json">{"@type":"WebSite","name":"Schema Site"}</script></head></html>',
			'https://www.example.org/'
		);
		$this->assertSame( 'Schema Site', $schema->get_site_name() );

		$title = new Meta_Extractor( '<html><head><title>Page | Title Site</title></head></html>', 'https://www.example.org/page' );
		$this->assertSame( 'Title Site', $title->get_site_name() );

		$domain = new Meta_Extractor( '<html><head></head></html>', 'https://www.example.org/' );
		$this->assertSame( 'example.org', $domain->get_site_name() );
	}
}
