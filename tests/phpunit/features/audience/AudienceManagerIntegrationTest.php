<?php
/**
 * Audience manager integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Services\Audience_Manager;

final class AudienceManagerIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( 'pwseo_audiences' );

		parent::tear_down();
	}

	public function test_audience_lifecycle_persists_updates_and_deletes_sanitized_records(): void {
		$manager = new Audience_Manager();

		$record = $manager->add_audience_record(
			array(
				'name'            => '<b>Founders</b>',
				'problems'        => "Too many tabs\n<script>bad</script>",
				'goals'           => 'Calm growth',
				'fears'           => 'Wasted budget',
				'dreams'          => 'Clear launch',
				'social_pressure' => 'Competitors are moving',
				'demographics'    => 'B2B owners',
			)
		);

		$this->assertStringStartsWith( 'aud_', $record['id'] );
		$this->assertSame( 'Founders', $record['audience']['name'] );
		$this->assertStringContainsString( 'Too many tabs', $record['audience']['problems'] );
		$this->assertStringNotContainsString( '<script>', $record['audience']['problems'] );
		$this->assertSame( $record['audience'], $manager->get_audiences()[ $record['id'] ] );

		$manager->update_audience(
			$record['id'],
			array(
				'name'  => 'Operators',
				'goals' => 'Ship faster',
			)
		);

		$updated = $manager->get_audiences()[ $record['id'] ];
		$this->assertSame( 'Operators', $updated['name'] );
		$this->assertSame( 'Ship faster', $updated['goals'] );
		$this->assertSame( '', $updated['problems'] );

		$this->assertTrue( $manager->delete_audience( $record['id'] ) );
		$this->assertFalse( $manager->delete_audience( $record['id'] ) );
		$this->assertSame( array(), $manager->get_audiences() );
	}

	public function test_get_audiences_ignores_corrupt_option_shapes(): void {
		update_option( 'pwseo_audiences', 'not-an-array' );

		$this->assertSame( array(), ( new Audience_Manager() )->get_audiences() );
	}
}
