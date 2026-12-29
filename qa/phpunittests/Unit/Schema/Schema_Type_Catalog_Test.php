<?php
/**
 * Schema type catalog normalization and allow-list unit tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Features\SchemaPost\Schema_Type_Catalog;

final class Schema_Type_Catalog_Test extends TestCase {

	public function test_catalog_allow_list_recognizes_registered_types_and_rejects_unknown(): void {
		$keys = Schema_Type_Catalog::keys();

		$this->assertNotEmpty( $keys );
		$this->assertTrue( Schema_Type_Catalog::has( 'Product' ) );
		$this->assertTrue( Schema_Type_Catalog::has( 'VideoObject' ) );
		$this->assertFalse( Schema_Type_Catalog::has( 'BadType' ) );
		$this->assertFalse( Schema_Type_Catalog::has( 'product' ) );
		$this->assertArrayHasKey( 'price', Schema_Type_Catalog::fields( 'Product' ) );
		$this->assertSame( array(), Schema_Type_Catalog::fields( 'BadType' ) );
	}

	public function test_normalize_schema_data_drops_unknown_and_non_canonical_keys_and_strips_tags(): void {
		$normalized = Schema_Type_Catalog::normalize_schema_data(
			array(
				0               => 'non-string-key-dropped',
				'product'       => array( 'price' => '9.99' ),
				'Product'       => array(
					0             => 'non-string-field-dropped',
					'price'       => '<b>19.99</b>',
					'currency'    => 'CHF',
					'ratingValue' => '4.6',
					'ratingvalue' => 'non-canonical-dropped',
					'unknown'     => 'drop-me',
				),
				'VideoObject'   => array(
					'videoUrl'     => 'https://example.org/video.mp4',
					'thumbnailUrl' => 'https://example.org/thumb.jpg',
				),
				'LocalBusiness' => array(
					'_location_id' => 'loc_1',
					'businessName' => '<i>PressWOW HQ</i>',
				),
				'Recipe'        => array(
					'ingredients' => "Flour\nWater",
				),
				'JobPosting'    => array(
					'isRemote' => true,
				),
				'UnknownType'   => array( 'price' => '1' ),
				'Event'         => 'not-an-array',
			)
		);

		$this->assertSame(
			array(
				'Product'       => array(
					'price'       => '19.99',
					'currency'    => 'CHF',
					'ratingValue' => '4.6',
				),
				'VideoObject'   => array(
					'videoUrl'     => 'https://example.org/video.mp4',
					'thumbnailUrl' => 'https://example.org/thumb.jpg',
				),
				'LocalBusiness' => array(
					'_location_id' => 'loc_1',
					'businessName' => 'PressWOW HQ',
				),
				'Recipe'        => array(
					'ingredients' => "Flour\nWater",
				),
				'JobPosting'    => array(
					'isRemote' => true,
				),
			),
			$normalized
		);
	}
}
