<?php
/**
 * Details FAQ service and block filter unit tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Features\DetailsFaq\Feature as Details_Faq_Feature;
use PressWOW\SEO\Services\Details_FAQ_Service;

final class Details_FAQ_Service_Test extends TestCase {

	/**
	 * @dataProvider decorator_provider
	 */
	public function test_normalize_decorator_allows_only_supported_values( string $raw, string $expected ): void {
		$this->assertSame( $expected, ( new Details_FAQ_Service() )->normalize_decorator( $raw ) );
	}

	/** @return array<string, array{string, string}> */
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

	public function test_decorate_summary_markup_wraps_summary_handles_quoted_gt_and_preserves_none(): void {
		$service = new Details_FAQ_Service();
		$raw     = '<details class="wp-block-details"><summary data-test="1 > 0">Question?</summary><p>Answer.</p></details>';

		$decorated = $service->decorate_summary_markup( $raw, array( 'pwseoSummaryDecorator' => 'h3' ) );
		$this->assertStringContainsString( 'pwseo-details--decorated', $decorated );
		$this->assertStringContainsString( '<summary data-test="1 > 0"><h3>Question?</h3></summary>', $decorated );

		$this->assertSame( $raw, $service->decorate_summary_markup( $raw, array( 'pwseoSummaryDecorator' => 'none' ) ) );
	}

	public function test_feature_filters_core_details_attributes_and_render_only(): void {
		$feature = new Details_Faq_Feature();

		$args = $feature->filter_details_block_args( array( 'attributes' => array() ), 'core/details' );
		$this->assertArrayHasKey( 'pwseoIsFaqQuestion', $args['attributes'] );
		$this->assertArrayHasKey( 'pwseoSummaryDecorator', $args['attributes'] );
		$this->assertSame(
			array( 'attributes' => array() ),
			$feature->filter_details_block_args( array( 'attributes' => array() ), 'core/paragraph' )
		);

		$html = $feature->filter_details_block_render(
			'<details><summary>How does FAQ schema work?</summary><p>Answer.</p></details>',
			array( 'attrs' => array( 'pwseoSummaryDecorator' => 'h2' ) )
		);
		$this->assertStringContainsString( 'pwseo-details--decorated', $html );
		$this->assertStringContainsString( '<summary><h2>How does FAQ schema work?</h2></summary>', $html );
	}
}
