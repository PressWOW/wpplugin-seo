<?php
/**
 * Breadcrumb visible-trail truncation unit tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Services\Breadcrumb_Service;

final class Breadcrumb_Trail_Test extends TestCase {

	/**
	 * @dataProvider visible_trail_provider
	 *
	 * @param array<int, string>      $labels
	 * @param array<int, string>|null $expected
	 */
	public function test_build_visible_trail_handles_suppression_ellipsis_and_tail_truncation(
		array $labels,
		int $max_levels,
		int $min_items,
		?array $expected
	): void {
		$items = array();
		$last  = count( $labels ) - 1;
		foreach ( $labels as $i => $label ) {
			$items[] = array(
				'label'      => $label,
				'url'        => (string) ( $i + 1 ),
				'is_current' => $i === $last,
				'is_link'    => $i !== $last,
			);
		}

		$visible = ( new Breadcrumb_Service( new Null_Provider() ) )->build_visible_trail( $items, $max_levels, $min_items );

		if ( null === $expected ) {
			$this->assertNull( $visible );
			return;
		}

		$this->assertIsArray( $visible );
		$this->assertSame( $expected, array_column( $visible, 'label' ) );
	}

	/** @return array<string, array{array<int, string>, int, int, array<int, string>|null}> */
	public function visible_trail_provider(): array {
		return array(
			'shortens middle with ellipsis' => array( array( 'One', 'Two', 'Three', 'Four' ), 3, 1, array( 'One', '…', 'Four' ) ),
			'suppresses short trail'        => array( array( 'One', 'Two', 'Three' ), 0, 4, null ),
			'truncates to tail when max<3'  => array( array( 'One', 'Two', 'Three' ), 2, 1, array( 'Two', 'Three' ) ),
			'keeps full trail when max=0'   => array( array( 'One', 'Two', 'Three' ), 0, 2, array( 'One', 'Two', 'Three' ) ),
		);
	}
}
