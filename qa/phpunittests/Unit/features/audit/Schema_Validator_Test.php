<?php
/**
 * Schema validator unit tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Audit\Schema_Validator;

final class Schema_Validator_Test extends TestCase {

	public function test_validate_reports_green_yellow_and_red_states(): void {
		$validator = new Schema_Validator();

		$green = $validator->validate(
			array(
				'@type'        => 'VideoObject',
				'name'         => 'Video',
				'uploadDate'   => '2026-05-18',
				'thumbnailUrl' => 'https://example.org/thumb.jpg',
				'description'  => 'Video description',
				'contentUrl'   => 'https://example.org/video.mp4',
				'duration'     => 'PT5M',
				'embedUrl'     => 'https://example.org/embed',
			)
		);
		$this->assertSame( 'green', $green['status'] );
		$this->assertSame( array(), $green['missing_required'] );

		$yellow = $validator->validate(
			array(
				'@type' => 'Product',
				'name'  => 'Product',
			)
		);
		$this->assertSame( 'yellow', $yellow['status'] );
		$this->assertContains( 'offers', $yellow['missing_recommended'] );

		$red = $validator->validate( array( '@type' => 'FAQPage' ) );
		$this->assertSame( 'red', $red['status'] );
		$this->assertSame( array( 'mainEntity' ), $red['missing_required'] );
	}

	public function test_validate_resolves_known_type_from_multi_type_arrays_and_unknown_types(): void {
		$validator = new Schema_Validator();

		$known = $validator->validate(
			array(
				'@type'           => array( 'Thing', 'Event' ),
				'name'            => 'Launch',
				'startDate'       => '2026-05-18',
				'location'        => array( '@type' => 'Place', 'name' => 'Hall' ),
			)
		);

		$this->assertSame( 'Event', $known['type'] );
		$this->assertTrue( $known['known'] );

		$unknown = $validator->validate( array( '@type' => array( array( 'bad' ), 'CustomType' ) ) );
		$this->assertSame( 'CustomType', $unknown['type'] );
		$this->assertFalse( $unknown['known'] );
		$this->assertSame( 'green', $unknown['status'] );
		$this->assertNotNull( Schema_Validator::get_rules( 'Product' ) );
	}
}
