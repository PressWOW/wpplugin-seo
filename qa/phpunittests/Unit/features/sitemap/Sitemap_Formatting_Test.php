<?php
/**
 * Sitemap XML formatting unit tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Services\Sitemap_Renderer;

final class Sitemap_Formatting_Test extends TestCase {

	public function test_renderer_outputs_image_namespace_escapes_xml_and_preserves_stylesheet(): void {
		$stylesheet = '<?xml-stylesheet type="text/xsl" href="https://example.org/wp-sitemap.xsl" ?>';
		$renderer   = new class( $stylesheet ) extends Sitemap_Renderer {
			public function __construct( string $sheet ) {
				$this->stylesheet = $sheet;
			}
		};

		$xml = $renderer->get_sitemap_xml(
			array(
				array(
					'loc'        => 'https://example.org/image-post/?a=<b>',
					'lastmod'    => '2026-05-25T10:00:00+00:00',
					'changefreq' => 'daily',
					'priority'   => '0.8',
					'images'     => array( 'https://example.org/photo.jpg?size=<large>' ),
				),
			)
		);

		$this->assertIsString( $xml );
		$this->assertStringContainsString( $stylesheet, $xml );
		$this->assertLessThan( strpos( $xml, '<urlset' ), strpos( $xml, '<?xml-stylesheet' ) );
		$this->assertStringContainsString( 'xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"', $xml );
		$this->assertStringContainsString( '<image:image>', $xml );
		$this->assertStringContainsString( '<image:loc>https://example.org/photo.jpg?size=large</image:loc>', $xml );
		$this->assertStringContainsString( '<changefreq>daily</changefreq>', $xml );
		$this->assertStringContainsString( '<priority>0.8</priority>', $xml );
		$this->assertStringNotContainsString( '<large>', $xml );
	}

	public function test_renderer_omits_stylesheet_when_empty_and_delegates_without_images(): void {
		$renderer = new Sitemap_Renderer();

		$with_image = $renderer->get_sitemap_xml(
			array( array( 'loc' => 'https://example.org/a/', 'images' => array( 'https://example.org/a.jpg' ) ) )
		);
		$this->assertIsString( $with_image );
		$this->assertStringNotContainsString( '<?xml-stylesheet', $with_image );

		$plain = $renderer->get_sitemap_xml(
			array( array( 'loc' => 'https://example.org/plain-post/', 'lastmod' => '2026-05-25T10:00:00+00:00' ) )
		);
		$this->assertIsString( $plain );
		$this->assertStringNotContainsString( 'xmlns:image', $plain );
		$this->assertStringContainsString( '<loc>https://example.org/plain-post/</loc>', $plain );
	}
}
