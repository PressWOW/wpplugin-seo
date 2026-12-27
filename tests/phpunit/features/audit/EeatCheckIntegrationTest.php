<?php
/**
 * E-E-A-T audit check integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Checks\Eeat_Check;
use PressWOW\SEO\Audit\Meta_Extractor;

final class EeatCheckIntegrationTest extends WP_UnitTestCase {

	private function invoke_private( object $object, string $method, array $args = array() ): mixed {
		$reflection = new ReflectionMethod( $object, $method );

		return $reflection->invokeArgs( $object, $args );
	}

	public function test_parse_and_render_handles_code_fences_dimensions_and_worst_status(): void {
		$check    = new Eeat_Check();
		$response = "```json\n" . wp_json_encode(
			array(
				'experience'        => array(
					'score'           => 'green',
					'summary'         => 'Strong first-hand examples.',
					'findings'        => array( 'Shows lived experience.', '', array( 'ignored' ) ),
					'recommendations' => array( 'Keep examples fresh.' ),
				),
				'expertise'         => array(
					'score'           => 'yellow',
					'summary'         => 'Expertise is visible but thin.',
					'findings'        => array( 'Author credentials are brief.' ),
					'recommendations' => array( 'Add qualifications.' ),
				),
				'authoritativeness' => array(
					'score'           => 'red',
					'summary'         => 'Few external signals.',
					'findings'        => array( 'No citations.' ),
					'recommendations' => array( 'Cite trusted sources.' ),
				),
				'trustworthiness'   => array(
					'score'   => 'unexpected',
					'summary' => 'Contact details are present.',
				),
				'overall_summary'   => 'Good base, but authority needs work.',
			)
		) . "\n```";

		$result = $this->invoke_private( $check, 'parse_and_render', array( $response ) );

		$this->assertInstanceOf( Audit_Result::class, $result );
		$this->assertSame( Audit_Result::STATUS_RED, $result->status );
		$this->assertStringContainsString( 'Experience', $result->html );
		$this->assertStringContainsString( 'Strong first-hand examples.', $result->html );
		$this->assertStringContainsString( 'Add qualifications.', $result->html );
		$this->assertStringContainsString( 'Overall Assessment', $result->html );
		$this->assertStringNotContainsString( 'ignored', $result->html );
	}

	public function test_parse_and_render_reports_unexpected_and_empty_ai_shapes(): void {
		$check = new Eeat_Check();

		$invalid = $this->invoke_private( $check, 'parse_and_render', array( 'not-json' ) );
		$this->assertInstanceOf( Audit_Result::class, $invalid );
		$this->assertSame( Audit_Result::STATUS_YELLOW, $invalid->status );
		$this->assertStringContainsString( 'unexpected format', $invalid->html );

		$empty = $this->invoke_private( $check, 'parse_and_render', array( wp_json_encode( array( 'overall_summary' => 'No dimensions.' ) ) ) );
		$this->assertInstanceOf( Audit_Result::class, $empty );
		$this->assertSame( Audit_Result::STATUS_YELLOW, $empty->status );
		$this->assertStringContainsString( 'No dimensions.', $empty->html );
	}

	public function test_meta_schema_and_text_context_builders_extract_and_truncate_page_signals(): void {
		$check = new Eeat_Check();
		$long  = str_repeat( 'Readable content ', 700 );
		$html  = '<!doctype html><html lang="en-US"><head>'
			. '<title>EEAT Page</title>'
			. '<meta name="description" content="Useful page summary.">'
			. '<meta property="og:type" content="article">'
			. '<meta property="og:site_name" content="PressWOW">'
			. '<script type="application/ld+json">' . wp_json_encode(
				array(
					'@context' => 'https://schema.org',
					'@type'    => 'Article',
					'author'   => array(
						'@type' => 'Person',
						'name'  => 'Jane Expert',
					),
				)
			) . '</script>'
			. '</head><body><style>.hidden{display:none}</style><script>alert("drop")</script>'
			. '<h1>Heading</h1><p>' . esc_html( $long ) . '</p><!-- drop comment --></body></html>';

		$meta = new Meta_Extractor( $html, 'https://example.org/eeat/' );

		$meta_context = $this->invoke_private( $check, 'build_meta_context', array( $meta ) );
		$this->assertStringContainsString( 'Title: EEAT Page', $meta_context );
		$this->assertStringContainsString( 'Meta Description: Useful page summary.', $meta_context );
		$this->assertStringContainsString( 'Language: en-US', $meta_context );
		$this->assertStringContainsString( 'Author: Jane Expert', $meta_context );

		$schema_context = $this->invoke_private( $check, 'build_schema_context', array( $meta ) );
		$this->assertStringContainsString( '"@type": "Article"', $schema_context );
		$this->assertStringContainsString( 'Jane Expert', $schema_context );

		$text = $this->invoke_private( $check, 'extract_text_content', array( $html ) );
		$this->assertStringContainsString( 'Heading', $text );
		$this->assertStringContainsString( '[Content truncated at 8000 characters]', $text );
		$this->assertStringNotContainsString( 'alert', $text );
		$this->assertStringNotContainsString( 'drop comment', $text );

		$empty_text = $this->invoke_private( $check, 'extract_text_content', array( '<script>onlyScript()</script>' ) );
		$this->assertSame( 'No readable text content found on this page.', $empty_text );
	}

	public function test_helpers_cover_empty_meta_schema_serialization_and_status_normalization(): void {
		$check = new Eeat_Check();
		$meta  = new Meta_Extractor( '<html><head></head><body>No metadata</body></html>', 'https://example.org/' );

		$this->assertSame( 'No meta tags found.', $this->invoke_private( $check, 'build_meta_context', array( $meta ) ) );
		$this->assertSame( 'No JSON-LD structured data found on this page.', $this->invoke_private( $check, 'build_schema_context', array( $meta ) ) );
		$this->assertSame( 'green', $this->invoke_private( $check, 'normalize_score', array( ' Green ' ) ) );
		$this->assertSame( 'yellow', $this->invoke_private( $check, 'normalize_score', array( 'blue' ) ) );
		$this->assertSame( 'red', $this->invoke_private( $check, 'worst_status', array( array( 'green', 'red', 'yellow' ) ) ) );
		$this->assertSame( Audit_Result::STATUS_YELLOW, $this->invoke_private( $check, 'worst_status', array( array() ) ) );
	}
}
