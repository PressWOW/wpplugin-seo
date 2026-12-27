<?php
/**
 * Details FAQ service unit tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Services\Details_FAQ_Service;

final class Details_FAQ_Service_Test extends TestCase {

	/**
	 * @dataProvider decorator_provider
	 */
	public function test_normalize_decorator_allows_only_supported_values( string $raw, string $expected ): void {
		$service = new Details_FAQ_Service();

		$this->assertSame( $expected, $service->normalize_decorator( $raw ) );
	}

	public function decorator_provider(): array {
		return array(
			'none'       => array( 'none', 'none' ),
			'h2'         => array( 'h2', 'h2' ),
			'uppercase'  => array( 'H3', 'h3' ),
			'h4'         => array( 'h4', 'h4' ),
			'invalid h1' => array( 'h1', 'none' ),
			'html'       => array( '<h2>', 'none' ),
			'empty'      => array( '', 'none' ),
		);
	}
}
