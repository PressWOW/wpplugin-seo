<?php
/**
 * Schema presenter unit tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Audit\Schema_Presenter;

final class Schema_Presenter_Test extends TestCase {

	public function test_render_scalar_formats_types_links_and_escapes_html(): void {
		$presenter = new Schema_Presenter();

		$this->assertSame( '<code class="pwseo-schema__bool">true</code>', $presenter->render_scalar( true ) );
		$this->assertSame( '<code class="pwseo-schema__null">null</code>', $presenter->render_scalar( null ) );
		$this->assertSame( '<code class="pwseo-schema__number">42</code>', $presenter->render_scalar( 42 ) );
		$this->assertStringContainsString( 'href="https://example.org/"', $presenter->render_scalar( 'https://example.org/' ) );
		$this->assertSame( '&lt;script&gt;alert(1)&lt;/script&gt;', $presenter->render_scalar( '<script>alert(1)</script>' ) );
	}

	public function test_render_tree_handles_nested_types_and_depth_limit(): void {
		$presenter = new Schema_Presenter();

		$html = $presenter->render_tree(
			array(
				'@type'  => array( 'Product', 'Thing', array( 'ignored' ) ),
				'name'   => 'Test <Product>',
				'offers' => array( array( '@type' => 'Offer', 'price' => '29.99' ) ),
			)
		);

		$this->assertStringContainsString( 'Product, Thing', $html );
		$this->assertStringContainsString( 'Test &lt;Product&gt;', $html );
		$this->assertStringContainsString( 'offers', $html );
		$this->assertStringContainsString( 'Offer', $html );
		$this->assertStringContainsString( 'pwseo-schema__max-depth', $presenter->render_tree( array( 'x' => 1 ), 10 ) );
	}

	public function test_render_card_escapes_values_and_renders_warnings_and_raw_tree(): void {
		$presenter = new Schema_Presenter();

		$html = $presenter->render_card(
			array(
				'@type'       => 'Product',
				'name'        => 'Coverage <b>Product</b>',
				'description' => 'Useful.',
				'url'         => 'https://example.org/product',
			),
			array(
				'type'                => 'Product',
				'known'               => true,
				'status'              => 'yellow',
				'missing_required'    => array( 'offers' ),
				'missing_recommended' => array( 'image' ),
				'present_required'    => array( 'name' ),
				'present_recommended' => array( 'description' ),
			)
		);

		$this->assertStringContainsString( 'pwseo-schema-card__type', $html );
		$this->assertStringContainsString( 'Coverage &lt;b&gt;Product&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( '<b>Product</b>', $html );
		$this->assertStringContainsString( 'pwseo-schema-card__warnings', $html );
		$this->assertStringContainsString( 'pwseo-schema-card__raw', $html );
	}
}
