<?php
/**
 * E-E-A-T audit check.
 *
 * Uses presswow-ai to analyze Experience, Expertise, Authoritativeness,
 * and Trustworthiness signals on a page.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Meta_Extractor;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Analyzes E-E-A-T quality signals using AI.
 */
class Eeat_Check implements Audit_Check_Interface {

	/**
	 * Maximum characters of page text content to send to the AI.
	 *
	 * @var int
	 */
	private const MAX_CONTENT_LENGTH = 8000;

	/**
	 * Template path relative to WP_CONTENT_DIR (no .md extension).
	 *
	 * @var string
	 */
	private const TEMPLATE_PATH = '/plugins/presswow-seo/prompt-templates/audit-eeat';

	/**
	 * EEAT dimension labels.
	 *
	 * @var array<string, string>
	 */
	private const DIMENSIONS = array(
		'experience'        => 'Experience',
		'expertise'         => 'Expertise',
		'authoritativeness' => 'Authoritativeness',
		'trustworthiness'   => 'Trustworthiness',
	);

	public function get_id(): string {
		return 'eeat-analysis';
	}

	public function get_category(): string {
		return 'eeat';
	}

	public function get_name(): string {
		return __( 'E-E-A-T Analysis', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'AI-powered analysis of Experience, Expertise, Authoritativeness, and Trustworthiness signals.', 'presswow-seo' );
	}

	/**
	 * Run the E-E-A-T audit check.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher with caching.
	 * @param string      $url     The URL being audited.
	 * @return Audit_Result
	 */
	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		// Guard: presswow-ai must be active and configured.
		if ( ! defined( 'PWAI_VERSION' ) || ! function_exists( 'pwai_generate' ) ) {
			return new Audit_Result( Audit_Result::STATUS_HIDDEN, '' );
		}

		$body = $fetcher->get_body( $url );

		if ( '' === $body ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Could not fetch the page content for E-E-A-T analysis.', 'presswow-seo' ) . '</p>'
			);
		}

		$meta = new Meta_Extractor( $body, $url );

		// Build context for the prompt template.
		$context = array(
			'page_url'     => $url,
			'page_meta'    => $this->build_meta_context( $meta ),
			'page_schema'  => $this->build_schema_context( $meta ),
			'page_content' => $this->extract_text_content( $body ),
		);

		$result = pwai_generate(
			array(
				'template_path' => self::TEMPLATE_PATH,
				'context'       => $context,
			)
		);

		if ( is_wp_error( $result ) ) {
			return new Audit_Result(
				Audit_Result::STATUS_YELLOW,
				'<p>' . esc_html__( 'E-E-A-T analysis could not be completed.', 'presswow-seo' ) . ' '
				. esc_html( $result->get_error_message() ) . '</p>'
			);
		}

		return $this->parse_and_render( $result );
	}

	/**
	 * Parse the AI response JSON and render HTML output.
	 *
	 * @param string $response Raw AI response string.
	 * @return Audit_Result
	 */
	private function parse_and_render( string $response ): Audit_Result {
		// Strip markdown code fences if present.
		$response = preg_replace( '/^```(?:json)?\s*\n?/', '', trim( $response ) ) ?? $response;
		$response = preg_replace( '/\n?```\s*$/', '', $response ) ?? $response;

		$data = json_decode( $response, true );

		if ( ! is_array( $data ) ) {
			return new Audit_Result(
				Audit_Result::STATUS_YELLOW,
				'<p>' . esc_html__( 'E-E-A-T analysis returned an unexpected format.', 'presswow-seo' ) . '</p>'
			);
		}

		// Determine overall status from individual dimension scores.
		$statuses = array();
		$html     = '';

		foreach ( self::DIMENSIONS as $key => $label ) {
			if ( ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
				continue;
			}

			$dimension  = $data[ $key ];
			$score      = $this->normalize_score( $dimension['score'] ?? '' );
			$statuses[] = $score;

			$html .= $this->render_dimension( $label, $score, $dimension );
		}

		// Overall summary.
		if ( ! empty( $data['overall_summary'] ) ) {
			$html .= '<div class="pwseo-audit__eeat-overall">'
			. '<strong>' . esc_html__( 'Overall Assessment', 'presswow-seo' ) . '</strong>'
			. '<p>' . esc_html( $data['overall_summary'] ) . '</p>'
			. '</div>';
		}

		// Worst status wins.
		$overall = $this->worst_status( $statuses );

		return new Audit_Result( $overall, $html );
	}

	/**
	 * Render a single EEAT dimension as HTML.
	 *
	 * @param string               $label     Human-readable label.
	 * @param string               $status    Normalized status (green/yellow/red).
	 * @param array<string, mixed> $dimension Dimension data from AI response.
	 * @return string HTML.
	 */
	private function render_dimension( string $label, string $status, array $dimension ): string {
		$html = '<div class="pwseo-audit__eeat-dimension">';

		// Header with badge.
		$html .= '<div class="pwseo-audit__eeat-dimension-header">'
		. '<span class="pwseo-audit__badge pwseo-audit__badge--' . esc_attr( $status ) . '">'
		. esc_html( $label )
		. '</span>'
		. '</div>';

		// Summary.
		if ( ! empty( $dimension['summary'] ) ) {
			$html .= '<p class="pwseo-audit__eeat-summary">' . esc_html( $dimension['summary'] ) . '</p>';
		}

		// Findings.
		if ( ! empty( $dimension['findings'] ) && is_array( $dimension['findings'] ) ) {
			$html .= '<div class="pwseo-audit__eeat-section">'
			. '<strong>' . esc_html__( 'Findings', 'presswow-seo' ) . '</strong>'
			. '<ul class="pwseo-audit__detail-list">';

			foreach ( $dimension['findings'] as $finding ) {
				if ( is_string( $finding ) && '' !== $finding ) {
					$html .= '<li>' . esc_html( $finding ) . '</li>';
				}
			}

			$html .= '</ul></div>';
		}

		// Recommendations.
		if ( ! empty( $dimension['recommendations'] ) && is_array( $dimension['recommendations'] ) ) {
			$html .= '<div class="pwseo-audit__eeat-section">'
			. '<strong>' . esc_html__( 'Recommendations', 'presswow-seo' ) . '</strong>'
			. '<ul class="pwseo-audit__detail-list">';

			foreach ( $dimension['recommendations'] as $recommendation ) {
				if ( is_string( $recommendation ) && '' !== $recommendation ) {
					$html .= '<li>' . esc_html( $recommendation ) . '</li>';
				}
			}

			$html .= '</ul></div>';
		}

		$html .= '</div>';

		return $html;
	}

	/**
	 * Build meta tags context string for the prompt.
	 *
	 * @param Meta_Extractor $meta Meta extractor instance.
	 * @return string Formatted meta information.
	 */
	private function build_meta_context( Meta_Extractor $meta ): string {
		$parts = array();

		$title = $meta->get_title();
		if ( '' !== $title ) {
			$parts[] = 'Title: ' . $title;
		}

		$description = $meta->get_description();
		if ( '' !== $description ) {
			$parts[] = 'Meta Description: ' . $description;
		}

		$lang = $meta->get_lang();
		if ( '' !== $lang ) {
			$parts[] = 'Language: ' . $lang;
		}

		$og_type = $meta->get_og( 'og:type' );
		if ( '' !== $og_type ) {
			$parts[] = 'OG Type: ' . $og_type;
		}

		$og_site_name = $meta->get_og( 'og:site_name' );
		if ( '' !== $og_site_name ) {
			$parts[] = 'Site Name: ' . $og_site_name;
		}

		$author = $this->extract_meta_author( $meta );
		if ( '' !== $author ) {
			$parts[] = 'Author: ' . $author;
		}

		if ( empty( $parts ) ) {
			return 'No meta tags found.';
		}

		return implode( "\n", $parts );
	}

	/**
	 * Extract the author meta tag from the HTML.
	 *
	 * The Meta_Extractor does not expose a generic meta-by-name getter,
	 * so we re-extract the author tag from the stored HTML reference.
	 * This is lightweight — a single regex on an already-loaded string.
	 *
	 * @param Meta_Extractor $meta Meta extractor instance.
	 * @return string Author name or empty string.
	 */
	private function extract_meta_author( Meta_Extractor $meta ): string {
		// Meta_Extractor stores the HTML privately, but we can access
		// the JSON-LD Person/Article author as a fallback.
		$article = $meta->get_json_ld_by_type( 'Article' );

		if ( null !== $article ) {
			$author = $article['author'] ?? array();

			if ( is_string( $author ) ) {
				return $author;
			}

			if ( is_array( $author ) && ! empty( $author['name'] ) ) {
				return (string) $author['name'];
			}
		}

		$person = $meta->get_json_ld_by_type( 'Person' );

		if ( null !== $person && ! empty( $person['name'] ) ) {
			return (string) $person['name'];
		}

		return '';
	}

	/**
	 * Build JSON-LD context string for the prompt.
	 *
	 * @param Meta_Extractor $meta Meta extractor instance.
	 * @return string JSON-LD data or "None found" message.
	 */
	private function build_schema_context( Meta_Extractor $meta ): string {
		$json_ld = $meta->get_json_ld();

		if ( empty( $json_ld ) ) {
			return 'No JSON-LD structured data found on this page.';
		}

		$output = wp_json_encode( $json_ld, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG );

		if ( false === $output ) {
			return 'JSON-LD data could not be serialized.';
		}

		// Truncate if extremely long to stay within token limits.
		if ( strlen( $output ) > 4000 ) {
			$output = substr( $output, 0, 4000 ) . "\n... (truncated)";
		}

		return $output;
	}

	/**
	 * Extract readable text content from HTML body.
	 *
	 * Strips tags, scripts, styles, and normalizes whitespace.
	 *
	 * @param string $html Raw HTML body.
	 * @return string Plain text content, truncated to MAX_CONTENT_LENGTH.
	 */
	private function extract_text_content( string $html ): string {
		// Remove script and style blocks.
		$text = preg_replace( '/<script[^>]*>.*?<\/script>/is', '', $html ) ?? $html;
		$text = preg_replace( '/<style[^>]*>.*?<\/style>/is', '', $text ) ?? $text;

		// Remove HTML comments.
		$text = preg_replace( '/<!--.*?-->/s', '', $text ) ?? $text;

		// Convert block elements to newlines for readability.
		$text = preg_replace( '/<\/(p|div|h[1-6]|li|tr|blockquote|section|article|header|footer|nav|aside)>/i', "\n", $text ) ?? $text;

		// Strip remaining tags.
		$text = wp_strip_all_tags( $text );

		// Decode entities.
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );

		// Normalize whitespace: collapse runs of spaces/tabs, keep newlines.
		$text = preg_replace( '/[^\S\n]+/', ' ', $text ) ?? $text;
		$text = preg_replace( '/\n{3,}/', "\n\n", $text ) ?? $text;
		$text = trim( $text );

		if ( mb_strlen( $text ) > self::MAX_CONTENT_LENGTH ) {
			$text = mb_substr( $text, 0, self::MAX_CONTENT_LENGTH ) . "\n\n[Content truncated at " . self::MAX_CONTENT_LENGTH . ' characters]';
		}

		if ( '' === $text ) {
			return 'No readable text content found on this page.';
		}

		return $text;
	}

	/**
	 * Normalize a score string from the AI response to a valid status.
	 *
	 * @param string $score Score from AI (green/yellow/red).
	 * @return string Normalized status.
	 */
	private function normalize_score( string $score ): string {
		$score = strtolower( trim( $score ) );

		return match ( $score ) {
			'green', 'yellow', 'red' => $score,
			default                  => 'yellow',
		};
	}

	/**
	 * Get the worst status from an array of statuses.
	 *
	 * @param string[] $statuses Array of status strings.
	 * @return string Worst status (red > yellow > green).
	 */
	private function worst_status( array $statuses ): string {
		if ( empty( $statuses ) ) {
			return Audit_Result::STATUS_YELLOW;
		}

		$priority = array(
			'red'    => 0,
			'yellow' => 1,
			'green'  => 2,
		);

		$worst = 'green';

		foreach ( $statuses as $status ) {
			if ( ( $priority[ $status ] ?? 1 ) < ( $priority[ $worst ] ?? 1 ) ) {
				$worst = $status;
			}
		}

		return $worst;
	}
}
