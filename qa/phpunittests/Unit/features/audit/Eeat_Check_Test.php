<?php
/**
 * E-E-A-T audit check pure unit tests (via public run(), zero Reflection).
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Checks\Eeat_Check;
use PressWOW\SEO\Audit\Url_Fetcher;

final class Eeat_Check_Test extends TestCase {

	private const URL = 'https://example.org/eeat/';

	private function fetcher( string $body ): Url_Fetcher {
		return new class( $body ) extends Url_Fetcher {
			public function __construct( private string $body ) {}
			public function get_body( string $url ): string { return $this->body; }
		};
	}

	private function install_ai_double(): void {
		if ( ! defined( 'PWAI_VERSION' ) ) {
			define( 'PWAI_VERSION', '1.0-test' );
		}
		if ( ! function_exists( 'pwai_generate' ) ) {
			function pwai_generate( array $args ): string|\WP_Error {
				$GLOBALS['pwseo_eeat_last_request'] = $args;
				return $GLOBALS['pwseo_eeat_response'];
			}
		}
	}

	public function test_returns_hidden_when_ai_provider_is_unavailable(): void {
		$result = ( new Eeat_Check() )->run( $this->fetcher( '<html><body>Hi</body></html>' ), self::URL );

		$this->assertSame( Audit_Result::STATUS_HIDDEN, $result->status );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_parses_fenced_json_rolls_up_worst_status_and_extracts_truncated_context(): void {
		$this->install_ai_double();
		$GLOBALS['pwseo_eeat_response'] = "```json\n" . wp_json_encode(
			array(
				'experience'        => array( 'score' => ' Green ', 'summary' => 'Strong first-hand examples.', 'findings' => array( 'Lived experience.', '', array( 'ignored' ) ), 'recommendations' => array( 'Keep fresh.' ) ),
				'expertise'         => array( 'score' => 'yellow', 'summary' => 'Thin credentials.', 'findings' => array( 'Brief bio.' ), 'recommendations' => array( 'Add qualifications.' ) ),
				'authoritativeness' => array( 'score' => 'red', 'summary' => 'Few citations.' ),
				'trustworthiness'   => array( 'score' => 'unexpected', 'summary' => 'Contact details present.' ),
				'overall_summary'   => 'Good base, authority needs work.',
			)
		) . "\n```";

		$html = '<!doctype html><html lang="en-US"><head><title>EEAT Page</title>'
			. '<meta name="description" content="Useful summary."><meta property="og:type" content="article"><meta property="og:site_name" content="PressWOW">'
			. '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'Article', 'author' => array( '@type' => 'Person', 'name' => 'Jane Expert' ) ) ) . '</script>'
			. '</head><body><style>.hidden{display:none}</style><script>alert("drop")</script>'
			. '<h1>Heading</h1><p>' . str_repeat( 'Readable content ', 700 ) . '</p><!-- drop comment --></body></html>';

		$result = ( new Eeat_Check() )->run( $this->fetcher( $html ), self::URL );

		$this->assertSame( Audit_Result::STATUS_RED, $result->status );
		$this->assertStringContainsString( 'Strong first-hand examples.', $result->html );
		$this->assertStringContainsString( 'Add qualifications.', $result->html );
		$this->assertStringContainsString( 'pwseo-audit__badge--yellow', $result->html );
		$this->assertStringNotContainsString( 'ignored', $result->html );

		$ctx = $GLOBALS['pwseo_eeat_last_request']['context'];
		$this->assertStringContainsString( 'Title: EEAT Page', $ctx['page_meta'] );
		$this->assertStringContainsString( 'Language: en-US', $ctx['page_meta'] );
		$this->assertStringContainsString( 'Author: Jane Expert', $ctx['page_meta'] );
		$this->assertStringContainsString( '"@type": "Article"', $ctx['page_schema'] );
		$this->assertStringContainsString( 'Heading', $ctx['page_content'] );
		$this->assertStringContainsString( '8000', $ctx['page_content'] );
		$this->assertStringNotContainsString( 'alert', $ctx['page_content'] );
		$this->assertStringNotContainsString( 'drop comment', $ctx['page_content'] );
		$this->assertStringNotContainsString( '.hidden', $ctx['page_content'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_handles_empty_body_wp_error_malformed_json_and_empty_dimensions(): void {
		$this->install_ai_double();
		$check = new Eeat_Check();

		$this->assertSame( Audit_Result::STATUS_RED, $check->run( $this->fetcher( '' ), self::URL )->status );

		$GLOBALS['pwseo_eeat_response'] = new \WP_Error( 'ai_fail', 'Provider timeout' );
		$err                            = $check->run( $this->fetcher( '<script>onlyScript()</script>' ), self::URL );
		$this->assertSame( Audit_Result::STATUS_YELLOW, $err->status );
		$this->assertStringContainsString( 'Provider timeout', $err->html );
		$this->assertStringNotContainsString( 'onlyScript', $GLOBALS['pwseo_eeat_last_request']['context']['page_content'] );

		$GLOBALS['pwseo_eeat_response'] = 'not-json';
		$this->assertSame( Audit_Result::STATUS_YELLOW, $check->run( $this->fetcher( '<html><body>Text</body></html>' ), self::URL )->status );

		$GLOBALS['pwseo_eeat_response'] = (string) wp_json_encode( array( 'overall_summary' => 'No dimensions.' ) );
		$empty                          = $check->run( $this->fetcher( '<html><body>Text</body></html>' ), self::URL );
		$this->assertSame( Audit_Result::STATUS_YELLOW, $empty->status );
		$this->assertStringContainsString( 'No dimensions.', $empty->html );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_resolves_graph_id_reference_for_article_author(): void {
		$this->install_ai_double();
		$GLOBALS['pwseo_eeat_response'] = (string) wp_json_encode(
			array(
				'experience' => array( 'score' => 'green', 'summary' => 'Clear authorship.' ),
			)
		);

		$graph = array(
			'@context' => 'https://schema.org',
			'@graph'   => array(
				array(
					'@type' => 'Person',
					'@id'   => 'https://example.org/#other',
					'name'  => 'Unrelated Person',
				),
				array(
					'@type'    => 'Article',
					'@id'      => 'https://example.org/eeat/#article',
					'headline' => 'Graph Authored Post',
					'author'   => array( '@id' => 'https://example.org/#author' ),
				),
				array(
					'@type' => 'Person',
					'@id'   => 'https://example.org/#author',
					'name'  => 'Graph Resolved Author',
				),
			),
		);

		$html = '<!doctype html><html lang="en-US"><head><title>Graph EEAT</title>'
			. '<script type="application/ld+json">' . wp_json_encode( $graph ) . '</script>'
			. '</head><body><article><h1>Graph Authored Post</h1><p>Body copy.</p></article></body></html>';

		$result = ( new Eeat_Check() )->run( $this->fetcher( $html ), self::URL );

		$this->assertSame( Audit_Result::STATUS_GREEN, $result->status );
		$page_meta = $GLOBALS['pwseo_eeat_last_request']['context']['page_meta'];
		$this->assertStringContainsString( 'Author: Graph Resolved Author', $page_meta );
		$this->assertStringNotContainsString( 'Unrelated Person', $page_meta );
	}
}
