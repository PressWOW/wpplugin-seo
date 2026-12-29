<?php
/**
 * E-E-A-T audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Meta_Extractor;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Analyzes Experience, Expertise, Authoritativeness, and Trustworthiness signals via presswow-ai.
 */
class Eeat_Check extends Abstract_Audit_Check {

	private const MAX_CONTENT_LENGTH = 8000;
	private const TEMPLATE_PATH      = '/plugins/presswow-seo/prompt-templates/audit-eeat';
	private const DIMENSIONS         = array(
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

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		if ( ! defined( 'PWAI_VERSION' ) || ! function_exists( 'pwai_generate' ) ) {
			return new Audit_Result( Audit_Result::STATUS_HIDDEN, '' );
		}

		$body = $fetcher->get_body( $url );
		if ( '' === $body ) {
			return $this->fetch_failed( __( 'Could not fetch the page content for E-E-A-T analysis.', 'presswow-seo' ) );
		}

		$result = pwai_generate(
			array(
				'template_path' => self::TEMPLATE_PATH,
				'context'       => $this->analyze_html( $body, $url ),
			)
		);

		if ( is_wp_error( $result ) ) {
			return new Audit_Result(
				Audit_Result::STATUS_YELLOW,
				'<p>' . esc_html__( 'E-E-A-T analysis could not be completed.', 'presswow-seo' ) . ' ' . esc_html( $result->get_error_message() ) . '</p>'
			);
		}

		return $this->parse_and_render( (string) $result );
	}

	/**
	 * @return array{page_url: string, page_meta: string, page_schema: string, page_content: string}
	 */
	public function analyze_html( string $html, string $url ): array {
		$meta = new Meta_Extractor( $html, $url );

		return array(
			'page_url'     => $url,
			'page_meta'    => $this->build_meta_context( $meta ),
			'page_schema'  => $this->build_schema_context( $meta ),
			'page_content' => $this->extract_text_content( $html ),
		);
	}

	public function parse_and_render( string $response ): Audit_Result {
		$clean = preg_replace( array( '/^```(?:json)?\s*\n?/', '/\n?```\s*$/' ), '', trim( $response ) ) ?? $response;
		$data  = json_decode( $clean, true );

		if ( ! is_array( $data ) ) {
			return new Audit_Result(
				Audit_Result::STATUS_YELLOW,
				'<p>' . esc_html__( 'E-E-A-T analysis returned an unexpected format.', 'presswow-seo' ) . '</p>'
			);
		}

		$statuses = array();
		$html     = '';

		foreach ( self::DIMENSIONS as $key => $label ) {
			if ( ! is_array( $data[ $key ] ?? null ) ) {
				continue;
			}
			$raw_score  = strtolower( trim( (string) ( $data[ $key ]['score'] ?? '' ) ) );
			$score      = in_array( $raw_score, array( 'green', 'yellow', 'red' ), true ) ? $raw_score : Audit_Result::STATUS_YELLOW;
			$statuses[] = $score;
			$html      .= $this->render_dimension( $label, $score, $data[ $key ] );
		}

		if ( ! empty( $data['overall_summary'] ) ) {
			$html .= '<div class="pwseo-audit__eeat-overall"><strong>' . esc_html__( 'Overall Assessment', 'presswow-seo' )
			. '</strong><p>' . esc_html( (string) $data['overall_summary'] ) . '</p></div>';
		}

		return new Audit_Result( array() === $statuses ? Audit_Result::STATUS_YELLOW : Audit_Result::worst( ...$statuses ), $html );
	}

	public function extract_meta_author( Meta_Extractor $meta ): string {
		$article = $meta->get_json_ld_by_type( 'Article' );
		if ( null !== $article ) {
			$author = $article['author'] ?? null;
			if ( is_string( $author ) ) {
				return $author;
			}
			if ( is_array( $author ) && ! empty( $author['name'] ) ) {
				return (string) $author['name'];
			}
		}

		$person = $meta->get_json_ld_by_type( 'Person' );
		return ( null !== $person && ! empty( $person['name'] ) ) ? (string) $person['name'] : '';
	}

	/**
	 * @param array<string, mixed> $dimension Dimension data.
	 */
	private function render_dimension( string $label, string $status, array $dimension ): string {
		$html = '<div class="pwseo-audit__eeat-dimension"><div class="pwseo-audit__eeat-dimension-header">' . $this->badge( $status, $label ) . '</div>';
		if ( ! empty( $dimension['summary'] ) ) {
			$html .= '<p class="pwseo-audit__eeat-summary">' . esc_html( (string) $dimension['summary'] ) . '</p>';
		}

		foreach ( array(
			'findings'        => __( 'Findings', 'presswow-seo' ),
			'recommendations' => __( 'Recommendations', 'presswow-seo' ),
		) as $field => $heading ) {
			$items = is_array( $dimension[ $field ] ?? null )
			? array_values( array_filter( $dimension[ $field ], static fn( mixed $item ): bool => is_string( $item ) && '' !== $item ) )
			: array();
			if ( array() !== $items ) {
				$html .= '<div class="pwseo-audit__eeat-section"><strong>' . esc_html( $heading ) . '</strong>'
				. $this->detail_list( array_map( 'esc_html', $items ) ) . '</div>';
			}
		}

		return $html . '</div>';
	}

	private function build_meta_context( Meta_Extractor $meta ): string {
		$parts = array();
		foreach ( array(
			'Title'            => $meta->get_title(),
			'Meta Description' => $meta->get_description(),
			'Language'         => $meta->get_lang(),
			'OG Type'          => $meta->get_og( 'og:type' ),
			'Site Name'        => $meta->get_og( 'og:site_name' ),
			'Author'           => $this->extract_meta_author( $meta ),
		) as $label => $value ) {
			if ( '' !== $value ) {
				$parts[] = $label . ': ' . $value;
			}
		}
		return array() === $parts ? 'No meta tags found.' : implode( "\n", $parts );
	}

	private function build_schema_context( Meta_Extractor $meta ): string {
		$json_ld = $meta->get_json_ld();
		if ( array() === $json_ld ) {
			return 'No JSON-LD structured data found on this page.';
		}
		$output = wp_json_encode( $json_ld, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG );
		if ( false === $output ) {
			return 'JSON-LD data could not be serialized.';
		}
		return strlen( $output ) > 4000 ? substr( $output, 0, 4000 ) . "\n... (truncated)" : $output;
	}

	private function extract_text_content( string $html ): string {
		$text = preg_replace(
			array( '/<script[^>]*>.*?<\/script>/is', '/<style[^>]*>.*?<\/style>/is', '/<!--.*?-->/s', '/<\/(p|div|h[1-6]|li|tr|blockquote|section|article|header|footer|nav|aside)>/i' ),
			array( '', '', '', "\n" ),
			$html
		) ?? $html;
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' );
		$text = trim( preg_replace( array( '/[^\S\n]+/', '/\n{3,}/' ), array( ' ', "\n\n" ), $text ) ?? $text );

		if ( mb_strlen( $text ) > self::MAX_CONTENT_LENGTH ) {
			$text = mb_substr( $text, 0, self::MAX_CONTENT_LENGTH ) . "\n\n[Content truncated at " . self::MAX_CONTENT_LENGTH . ' characters]';
		}

		return '' === $text ? 'No readable text content found on this page.' : $text;
	}
}
