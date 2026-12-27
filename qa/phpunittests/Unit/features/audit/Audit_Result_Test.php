<?php
/**
 * Audit result unit tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Audit\Audit_Result;

final class Audit_Result_Test extends TestCase {

	/**
	 * @dataProvider status_score_provider
	 */
	public function test_status_maps_to_score( string $status, ?int $score ): void {
		$result = new Audit_Result( $status, '<p>Details</p>' );

		$this->assertSame( $score, $result->get_score() );
		$this->assertSame(
			array(
				'status' => $status,
				'html'   => '<p>Details</p>',
				'score'  => $score,
			),
			$result->to_array()
		);
	}

	public function status_score_provider(): array {
		return array(
			'green'   => array( Audit_Result::STATUS_GREEN, 100 ),
			'yellow'  => array( Audit_Result::STATUS_YELLOW, 50 ),
			'red'     => array( Audit_Result::STATUS_RED, 0 ),
			'hidden'  => array( Audit_Result::STATUS_HIDDEN, null ),
			'running' => array( Audit_Result::STATUS_RUNNING, null ),
		);
	}
}
