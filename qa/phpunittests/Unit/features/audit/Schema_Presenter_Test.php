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

	public function test_render_scalar_formats_scalar_values_and_urls(): void {
		$presenter = new Schema_Presenter();

		$this->assertSame( '<code class="pwseo-schema__bool">true</code>', $presenter->render_scalar( true ) );
		$this->assertSame( '<code class="pwseo-schema__null">null</code>', $presenter->render_scalar( null ) );
		$this->assertSame( '<code class="pwseo-schema__number">42</code>', $presenter->render_scalar( 42 ) );
		$this->assertStringContainsString( 'href="https://example.org/"', $presenter->render_scalar( 'https://example.org/' ) );
		$this->assertSame( '&lt;unsafe&gt;', $presenter->render_scalar( '<unsafe>' ) );
	}

	public function test_render_tree_labels_arrays_and_limits_depth(): void {
		$presenter = new Schema_Presenter();

		$html = $presenter->render_tree(
			array(
				'@type'    => array( 'Product', 'Thing', array( 'ignored' ) ),
				'name'     => 'Test Product',
				'offers'   => array(
					array(
						'@type' => 'Offer',
						'price' => '29.99',
					),
				),
			)
		);

		$this->assertStringContainsString( 'Product, Thing', $html );
		$this->assertStringContainsString( 'offers', $html );
		$this->assertStringContainsString( 'Offer', $html );
		$this->assertSame( 'Item 3', $presenter->get_array_item_label( array(), 2 ) );
	}

	public function test_render_card_outputs_type_badge_fields_and_warnings(): void {
		$presenter = new Schema_Presenter();

		$html = $presenter->render_card(
			array(
				'@type'       => 'Product',
				'name'        => 'Coverage Product',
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

		$this->assertStringContainsString( 'Product', $html );
		$this->assertStringContainsString( 'Incomplete', $html );
		$this->assertStringContainsString( 'Coverage Product', $html );
		$this->assertStringContainsString( 'Missing required', $html );
		$this->assertStringContainsString( 'Show all data', $html );
	}
}
