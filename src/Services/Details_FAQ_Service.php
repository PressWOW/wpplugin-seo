<?php
/**
 * Details FAQ service.
 *
 * Handles FAQ-specific logic for core/details blocks: decorator normalisation,
 * summary markup transformation, and per-post FAQ item collection.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

/**
 * Business logic for Details-block FAQ behaviour.
 */
class Details_FAQ_Service {

	/**
	 * Per-request cache: post ID → collected FAQ items.
	 *
	 * @var array<int, array<int, array<string, string>>>
	 */
	private array $cache = array();

	/**
	 * Per-request cache: post ID → whether any Details block uses an active decorator.
	 *
	 * @var array<int, bool>
	 */
	private array $decorated_cache = array();

	/**
	 * Per-request cache: post ID → parsed blocks (when `wp:details` markup is present).
	 *
	 * @var array<int, array<int, array<string, mixed>>>
	 */
	private array $parsed_blocks_cache = array();

	/**
	 * Normalise a raw decorator attribute value to a valid heading tag or 'none'.
	 *
	 * @param string $value Raw attribute value (e.g. 'h2', 'H3', or anything invalid).
	 * @return string Lowercase heading tag ('h2'–'h4') or 'none'.
	 */
	public function normalize_decorator( string $value ): string {
		$allowed = array( 'none', 'h2', 'h3', 'h4' );
		$lower   = strtolower( $value );
		return in_array( $lower, $allowed, true ) ? $lower : 'none';
	}

	/**
	 * Wrap the visible summary text in the selected heading tag.
	 *
	 * Uses WP_HTML_Processor to validate the markup and confirm a <summary>
	 * element exists, then splices the heading wrapper around its inner content
	 * using non-regex string operations.
	 *
	 * @param string               $block_content Rendered block HTML.
	 * @param array<string, mixed> $attrs         Block attributes.
	 * @return string Modified block HTML.
	 */
	public function decorate_summary_markup( string $block_content, array $attrs ): string {
		$tag = $this->normalize_decorator( (string) ( $attrs['pwseoSummaryDecorator'] ?? 'none' ) );

		if ( 'none' === $tag ) {
			return $block_content;
		}

		// Add scoped class to <details> and confirm a <summary> element exists.
		$processor = \WP_HTML_Processor::create_fragment( $block_content );
		if ( null === $processor ) {
			return $block_content;
		}

		$found_summary = false;
		while ( $processor->next_tag() ) {
			if ( 'DETAILS' === $processor->get_tag() && ! $processor->is_tag_closer() ) {
				$processor->add_class( 'pwseo-details--decorated' );
			}
			if ( 'SUMMARY' === $processor->get_tag() && ! $processor->is_tag_closer() ) {
				$found_summary = true;
				break;
			}
		}

		if ( ! $found_summary ) {
			return $block_content;
		}

		// Carry forward the updated HTML (with the added class) for string manipulation.
		$block_content = $processor->get_updated_html();

		// Locate the opening <summary …> tag using non-regex string operations.
		$summary_open = stripos( $block_content, '<summary' );
		if ( false === $summary_open ) {
			return $block_content;
		}

		// Find the end of the opening tag using a character-by-character scan that
		// skips quoted attribute values, so a '>' inside an attribute does not
		// give a false positive.
		$scan         = $summary_open + strlen( '<summary' );
		$len          = strlen( $block_content );
		$open_tag_end = false;

		while ( $scan < $len ) {
			$ch = $block_content[ $scan ];

			if ( '>' === $ch ) {
				$open_tag_end = $scan;
				break;
			}

			if ( '"' === $ch || "'" === $ch ) {
				$quote = $ch;
				++$scan;
				while ( $scan < $len && $block_content[ $scan ] !== $quote ) {
					++$scan;
				}
			}

			++$scan;
		}

		if ( false === $open_tag_end ) {
			return $block_content;
		}

		$inner_start = $open_tag_end + 1;

		// Find the closing </summary> tag.
		$close_tag_pos = stripos( $block_content, '</summary>', $inner_start );
		if ( false === $close_tag_pos ) {
			return $block_content;
		}

		$inner_html = substr( $block_content, $inner_start, $close_tag_pos - $inner_start );

		return substr( $block_content, 0, $inner_start )
		. '<' . $tag . '>' . $inner_html . '</' . $tag . '>'
		. substr( $block_content, $close_tag_pos );
	}

	/**
	 * Check whether a post contains at least one Details block with an active summary decorator.
	 *
	 * @param int $post_id Post ID to scan.
	 * @return bool True if any core/details block has pwseoSummaryDecorator set to h2–h4.
	 */
	public function post_has_decorated_details( int $post_id ): bool {
		if ( isset( $this->decorated_cache[ $post_id ] ) ) {
			return $this->decorated_cache[ $post_id ];
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			$this->decorated_cache[ $post_id ] = false;

			return false;
		}

		$blocks = $this->get_parsed_blocks( $post );
		$result = array() !== $blocks && $this->blocks_have_decorated_details( $blocks );

		$this->decorated_cache[ $post_id ] = $result;

		return $result;
	}

	/**
	 * Recursively check a block list for any Details block with an active decorator.
	 *
	 * @param array<int, array<string, mixed>> $blocks Block list.
	 * @return bool
	 */
	private function blocks_have_decorated_details( array $blocks ): bool {
		foreach ( $blocks as $block ) {
			if ( 'core/details' === ( $block['blockName'] ?? '' ) ) {
				$decorator = $this->normalize_decorator( (string) ( $block['attrs']['pwseoSummaryDecorator'] ?? 'none' ) );
				if ( 'none' !== $decorator ) {
					return true;
				}
			}

			if ( ! empty( $block['innerBlocks'] ) && $this->blocks_have_decorated_details( $block['innerBlocks'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Find all FAQ-flagged Details blocks in a post and return structured items.
	 *
	 * @param int $post_id Post ID to scan.
	 * @return array<int, array<string, string>> List of FAQ items with 'question' and 'answer' keys.
	 */
	public function collect_items_from_post( int $post_id ): array {
		if ( isset( $this->cache[ $post_id ] ) ) {
			return $this->cache[ $post_id ];
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			$this->cache[ $post_id ] = array();
			return array();
		}

		$blocks = $this->get_parsed_blocks( $post );
		$items  = array();

		if ( array() !== $blocks ) {
			$this->walk_blocks( $blocks, $items );
		}

		$this->cache[ $post_id ] = $items;

		return $items;
	}

	/**
	 * Invalidate cached Details FAQ data for one post or all posts.
	 *
	 * @param int|null $post_id Post ID, or null to clear all cached posts.
	 * @return void
	 */
	public function invalidate( ?int $post_id = null ): void {
		if ( null === $post_id ) {
			$this->cache               = array();
			$this->decorated_cache     = array();
			$this->parsed_blocks_cache = array();

			return;
		}

		unset( $this->cache[ $post_id ], $this->decorated_cache[ $post_id ], $this->parsed_blocks_cache[ $post_id ] );
	}

	/**
	 * Parse blocks only when the post content contains a core/details block marker.
	 *
	 * @param \WP_Post $post Post object.
	 * @return array<int, array<string, mixed>>
	 */
	private function get_parsed_blocks( \WP_Post $post ): array {
		if ( isset( $this->parsed_blocks_cache[ $post->ID ] ) ) {
			return $this->parsed_blocks_cache[ $post->ID ];
		}

		if ( ! str_contains( $post->post_content, 'wp:details' ) ) {
			$this->parsed_blocks_cache[ $post->ID ] = array();

			return array();
		}

		$this->parsed_blocks_cache[ $post->ID ] = parse_blocks( $post->post_content );

		return $this->parsed_blocks_cache[ $post->ID ];
	}

	/**
	 * Recursively walk a block list and collect FAQ items from flagged Details blocks.
	 *
	 * @param array<int, array<string, mixed>> $blocks Block list.
	 * @param array<int, array<string, string>> &$items Accumulator.
	 * @return void
	 */
	private function walk_blocks( array $blocks, array &$items ): void {
		foreach ( $blocks as $block ) {
			if ( 'core/details' === ( $block['blockName'] ?? '' )
				&& ! empty( $block['attrs']['pwseoIsFaqQuestion'] )
			) {
				$item = $this->extract_faq_item( $block );
				if ( null !== $item ) {
					$items[] = $item;
				}
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$this->walk_blocks( $block['innerBlocks'], $items );
			}
		}
	}

	/**
	 * Extract a single FAQ item from a flagged Details block.
	 *
	 * @param array<string, mixed> $block Parsed block data.
	 * @return array<string, string>|null FAQ item with 'question' and 'answer', or null if invalid.
	 */
	private function extract_faq_item( array $block ): ?array {
		$rendered = render_block( $block );
		$question = wp_strip_all_tags( (string) ( $block['attrs']['summary'] ?? '' ) );
		$question = trim( $question );

		if ( '' === $question ) {
			$question = $this->extract_summary_text_from_rendered( $rendered );
		}

		if ( '' === $question ) {
			return null;
		}

		$answer = $this->extract_answer_from_rendered( $rendered );

		if ( '' === $answer ) {
			return null;
		}

		return array(
			'question' => $question,
			'answer'   => $answer,
		);
	}

	/**
	 * Extract visible summary text from rendered Details block HTML.
	 *
	 * Modern core/details markup stores the summary in the saved HTML rather than
	 * a `summary` block attribute, so block-derived FAQ schema needs this fallback.
	 *
	 * @param string $rendered Rendered block HTML.
	 * @return string Summary text, or empty string when not extractable.
	 */
	private function extract_summary_text_from_rendered( string $rendered ): string {
		$inner_html = $this->extract_summary_inner_html( $rendered );

		if ( '' === $inner_html ) {
			return '';
		}

		return trim( wp_strip_all_tags( $inner_html ) );
	}

	/**
	 * Extract the inner HTML of the first <summary> element.
	 *
	 * @param string $rendered Rendered block HTML.
	 * @return string Inner summary HTML, or empty string when not extractable.
	 */
	private function extract_summary_inner_html( string $rendered ): string {
		$processor = \WP_HTML_Processor::create_fragment( $rendered );
		if ( null === $processor ) {
			return '';
		}

		$has_summary = false;
		while ( $processor->next_tag() ) {
			if ( 'SUMMARY' === $processor->get_tag() ) {
				$has_summary = true;
				break;
			}
		}

		if ( ! $has_summary ) {
			return '';
		}

		$summary_open = stripos( $rendered, '<summary' );
		if ( false === $summary_open ) {
			return '';
		}

		$open_tag_end = $this->find_open_tag_end( $rendered, $summary_open + strlen( '<summary' ) );
		if ( false === $open_tag_end ) {
			return '';
		}

		$close_tag_pos = stripos( $rendered, '</summary>', $open_tag_end + 1 );
		if ( false === $close_tag_pos ) {
			return '';
		}

		return substr( $rendered, $open_tag_end + 1, $close_tag_pos - $open_tag_end - 1 );
	}

	/**
	 * Find the closing `>` for an opening HTML tag, skipping quoted attributes.
	 *
	 * @param string $html HTML fragment.
	 * @param int    $scan Character offset where scanning should begin.
	 * @return int|false Offset of the closing `>` or false when not found.
	 */
	private function find_open_tag_end( string $html, int $scan ): int|false {
		$len = strlen( $html );

		while ( $scan < $len ) {
			$ch = $html[ $scan ];

			if ( '>' === $ch ) {
				return $scan;
			}

			if ( '"' === $ch || "'" === $ch ) {
				$quote = $ch;
				++$scan;
				while ( $scan < $len && $html[ $scan ] !== $quote ) {
					++$scan;
				}
			}

			++$scan;
		}

		return false;
	}

	/**
	 * Extract the answer body from rendered Details block HTML.
	 *
	 * Uses WP_HTML_Processor to confirm a <summary> element is present, then
	 * extracts the content that follows </summary> up to the closing </details>.
	 *
	 * @param string $rendered Rendered block HTML.
	 * @return string Answer HTML (trimmed), or empty string when not extractable.
	 */
	private function extract_answer_from_rendered( string $rendered ): string {
		$processor = \WP_HTML_Processor::create_fragment( $rendered );
		if ( null === $processor ) {
			return '';
		}

		$has_summary = false;
		while ( $processor->next_tag() ) {
			if ( 'SUMMARY' === $processor->get_tag() ) {
				$has_summary = true;
				break;
			}
		}

		if ( ! $has_summary ) {
			return '';
		}

		$close_summary = stripos( $rendered, '</summary>' );
		if ( false === $close_summary ) {
			return '';
		}

		$after_summary = $close_summary + strlen( '</summary>' );

		$close_details = strripos( $rendered, '</details>' );
		if ( false === $close_details || $close_details <= $after_summary ) {
			return '';
		}

		$answer = trim( substr( $rendered, $after_summary, $close_details - $after_summary ) );

		return wp_kses_post( $answer );
	}
}
