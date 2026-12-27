<?php
/**
 * Audience manager unit tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Services\Audience_Manager;

final class Audience_Manager_Test extends TestCase {

	public function test_sanitize_audience_strips_tags_and_preserves_textarea_newlines(): void {
		$manager = new Audience_Manager();

		$sanitized = $manager->sanitize_audience(
			array(
				'name'            => "  <b>Founders</b>\nClub  ",
				'problems'        => "<script>alert(1)</script>Too many tools\nNot enough time",
				'goals'           => '<p>Ship faster</p>',
				'fears'           => 'Wasted budget',
				'dreams'          => 'Calm growth',
				'social_pressure' => 'Peers are moving',
				'demographics'    => 'B2B owners',
				'extra'           => 'ignored',
			)
		);

		$this->assertSame( 'Founders Club', $sanitized['name'] );
		$this->assertStringContainsString( 'Too many tools', $sanitized['problems'] );
		$this->assertStringContainsString( 'Not enough time', $sanitized['problems'] );
		$this->assertStringNotContainsString( '<script>', $sanitized['problems'] );
		$this->assertSame( 'Ship faster', $sanitized['goals'] );
		$this->assertArrayNotHasKey( 'extra', $sanitized );
		$this->assertSame(
			array( 'name', 'problems', 'goals', 'fears', 'dreams', 'social_pressure', 'demographics' ),
			array_keys( $sanitized )
		);
	}

	public function test_missing_audience_fields_default_to_empty_strings(): void {
		$manager = new Audience_Manager();

		$this->assertSame(
			array(
				'name'            => '',
				'problems'        => '',
				'goals'           => '',
				'fears'           => '',
				'dreams'          => '',
				'social_pressure' => '',
				'demographics'    => '',
			),
			$manager->sanitize_audience( array() )
		);
	}
}
