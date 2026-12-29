<?php
/**
 * Shared WP_HTML_Tag_Processor fragment analyzer for Feed Audit checks.
 *
 * @package PressWOW\SEO\Feed_Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit;

/**
 * Inspects feed item HTML fragments in a single WP_HTML_Tag_Processor pass.
 */
final class Feed_Html_Analyzer {

	private const UNSAFE_TAGS    = array( 'SCRIPT', 'STYLE', 'IFRAME', 'FORM', 'INPUT', 'BUTTON', 'OBJECT', 'EMBED' );
	private const DOCUMENT_TAGS  = array( 'HTML', 'HEAD', 'BODY' );
	private const STRUCTURE_TAGS = array( 'P', 'UL', 'OL', 'LI', 'H2', 'H3', 'H4', 'BLOCKQUOTE', 'FIGURE', 'TABLE' );

	public static function looks_like_html( string $html ): bool {
		return 1 === preg_match( '/<[a-z][\s\S]*>/i', $html );
	}

	public static function is_http_url( string $url ): bool {
		return 1 === preg_match( '#^https?://#i', $url );
	}

	public static function is_feed_safe_url( string $url ): bool {
		return self::is_http_url( $url )
		|| str_starts_with( $url, 'mailto:' )
		|| str_starts_with( $url, 'tel:' )
		|| str_starts_with( $url, '#' );
	}

	/**
	 * Analyze one HTML fragment in a single WP_HTML_Tag_Processor pass.
	 *
	 * @return array{
	 *     full_document: int,
	 *     document_tags: array<int, string>,
	 *     unsafe_tags: int,
	 *     unsafe_tag_names: array<int, string>,
	 *     relative_links: int,
	 *     relative_images: int,
	 *     images_without_alt: int,
	 *     h1_headings: int,
	 *     unstructured_long: int,
	 *     has_structure: int,
	 *     tags: array<int, string>,
	 *     sample_issue: string,
	 *     issue_labels: array<int, string>,
	 *     has_error: bool
	 * }
	 */
	public static function analyze( string $html ): array {
		$analysis     = array(
			'full_document'      => 0,
			'document_tags'      => array(),
			'unsafe_tags'        => 0,
			'unsafe_tag_names'   => array(),
			'relative_links'     => 0,
			'relative_images'    => 0,
			'images_without_alt' => 0,
			'h1_headings'        => 0,
			'unstructured_long'  => 0,
			'has_structure'      => 0,
			'tags'               => array(),
			'sample_issue'       => '',
			'issue_labels'       => array(),
			'has_error'          => false,
		);
		$seen_tags    = array();
		$doc_tags     = array();
		$unsafe_names = array();
		$set_sample   = static function ( string $msg ) use ( &$analysis ): void {
			if ( '' === $analysis['sample_issue'] ) {
				$analysis['sample_issue'] = $msg;
			}
		};

		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag() ) {
			$tag   = (string) $processor->get_tag();
			$lower = '<' . strtolower( $tag ) . '>';

			if ( ! isset( $seen_tags[ $lower ] ) ) {
				$seen_tags[ $lower ] = true;
				$analysis['tags'][]  = $lower;
			}

			if ( in_array( $tag, self::DOCUMENT_TAGS, true ) ) {
				++$analysis['full_document'];
				$doc_tags[ $lower ] = true;
				$set_sample( sprintf( 'Found %s inside item HTML.', $lower ) );
			}
			if ( in_array( $tag, self::UNSAFE_TAGS, true ) ) {
				++$analysis['unsafe_tags'];
				$unsafe_names[ $lower ] = true;
				$set_sample( sprintf( 'Found %s inside item HTML.', $lower ) );
			}
			if ( in_array( $tag, self::STRUCTURE_TAGS, true ) ) {
				$analysis['has_structure'] = 1;
			}
			if ( 'H1' === $tag ) {
				++$analysis['h1_headings'];
				$set_sample( 'Found <h1> inside item HTML.' );
			}
			if ( 'A' === $tag ) {
				$href = $processor->get_attribute( 'href' );
				if ( is_string( $href ) && '' !== $href && ! self::is_feed_safe_url( $href ) ) {
					++$analysis['relative_links'];
					$set_sample( 'Found a relative or unsupported link URL: ' . $href );
				}
			}
			if ( 'IMG' === $tag ) {
				$src = $processor->get_attribute( 'src' );
				if ( is_string( $src ) && '' !== $src && ! self::is_http_url( $src ) ) {
					++$analysis['relative_images'];
					$set_sample( 'Found a relative image URL: ' . $src );
				}
				$alt = $processor->get_attribute( 'alt' );
				if ( ! is_string( $alt ) || '' === trim( $alt ) ) {
					++$analysis['images_without_alt'];
					$set_sample( 'Found an image without alt text.' );
				}
			}
		}

		if ( 300 < mb_strlen( trim( wp_strip_all_tags( $html ) ) ) && 0 === $analysis['has_structure'] ) {
			$analysis['unstructured_long'] = 1;
			$set_sample( 'Long item HTML has no paragraphs, lists, headings, quotes, figures, or tables.' );
		}

		$analysis['document_tags']    = array_keys( $doc_tags );
		$analysis['unsafe_tag_names'] = array_keys( $unsafe_names );
		$analysis['has_error']        = $analysis['full_document'] > 0 || $analysis['unsafe_tags'] > 0;

		$label_checks = array(
			array( array() !== $analysis['document_tags'], 'full document tag: ' . implode( ', ', $analysis['document_tags'] ) ),
			array( array() !== $analysis['unsafe_tag_names'], 'unsafe tag: ' . implode( ', ', $analysis['unsafe_tag_names'] ) ),
			array( $analysis['relative_links'] > 0, 'relative link' ),
			array( $analysis['relative_images'] > 0, 'relative image' ),
			array( $analysis['images_without_alt'] > 0, 'image missing alt' ),
			array( $analysis['h1_headings'] > 0, 'h1 inside item' ),
		);
		foreach ( $label_checks as list( $cond, $label ) ) {
			if ( $cond ) {
				$analysis['issue_labels'][] = $label;
			}
		}

		return $analysis;
	}
}
