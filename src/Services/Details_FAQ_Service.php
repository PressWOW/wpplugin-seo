<?php
/**
 * Details FAQ service.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

/**
 * Handles core/details decorator normalization, summary markup decoration, and FAQ extraction.
 */
class Details_FAQ_Service {

	/** @var array<int, array<int, array<string, string>>> */
	private array $cache = array();

	/** @var array<int, bool> */
	private array $decorated_cache = array();

	/** @var array<int, array<int, array<string, mixed>>> */
	private array $parsed_blocks_cache = array();

	public function reset_cache(): void {
		$this->cache               = array();
		$this->decorated_cache     = array();
		$this->parsed_blocks_cache = array();
	}

	private function ensure_invalidation_hooks(): void {
		if ( function_exists( 'has_action' ) && ! has_action( 'switch_blog', array( $this, 'reset_cache' ) ) ) {
			add_action( 'switch_blog', array( $this, 'reset_cache' ), 10, 0 );
		}
	}

	public function normalize_decorator( string $value ): string {
		$lower = strtolower( $value );

		return in_array( $lower, array( 'none', 'h2', 'h3', 'h4' ), true ) ? $lower : 'none';
	}

	/** @param array<string, mixed> $attrs Block attributes. */
	public function decorate_summary_markup( string $block_content, array $attrs ): string {
		$tag = $this->normalize_decorator( (string) ( $attrs['pwseoSummaryDecorator'] ?? 'none' ) );
		if ( 'none' === $tag ) {
			return $block_content;
		}

		$span = $this->locate_summary( $block_content, true );
		if ( null === $span ) {
			return $block_content;
		}

		$html  = $span['html'];
		$inner = substr( $html, $span['inner_start'], $span['close_pos'] - $span['inner_start'] );

		return substr( $html, 0, $span['inner_start'] ) . '<' . $tag . '>' . $inner . '</' . $tag . '>' . substr( $html, $span['close_pos'] );
	}

	public function post_has_decorated_details( int $post_id ): bool {
		$this->ensure_invalidation_hooks();
		if ( isset( $this->decorated_cache[ $post_id ] ) ) {
			return $this->decorated_cache[ $post_id ];
		}

		$post                              = get_post( $post_id );
		$blocks                            = $post instanceof \WP_Post ? $this->get_parsed_blocks( $post ) : array();
		$this->decorated_cache[ $post_id ] = array() !== $blocks && $this->blocks_have_decorated_details( $blocks );

		return $this->decorated_cache[ $post_id ];
	}

	/** @param array<int, array<string, mixed>> $blocks Block list. */
	private function blocks_have_decorated_details( array $blocks ): bool {
		foreach ( $blocks as $block ) {
			if (
				'core/details' === ( $block['blockName'] ?? '' )
				&& 'none' !== $this->normalize_decorator( (string) ( $block['attrs']['pwseoSummaryDecorator'] ?? 'none' ) )
			) {
				return true;
			}
			if ( ! empty( $block['innerBlocks'] ) && $this->blocks_have_decorated_details( $block['innerBlocks'] ) ) {
				return true;
			}
		}

		return false;
	}

	/** @return array<int, array<string, string>> */
	public function collect_items_from_post( int $post_id ): array {
		$this->ensure_invalidation_hooks();
		if ( isset( $this->cache[ $post_id ] ) ) {
			return $this->cache[ $post_id ];
		}

		$post   = get_post( $post_id );
		$blocks = $post instanceof \WP_Post ? $this->get_parsed_blocks( $post ) : array();
		$items  = array();
		if ( array() !== $blocks ) {
			$this->walk_blocks( $blocks, $items );
		}
		$this->cache[ $post_id ] = $items;

		return $items;
	}

	public function invalidate( ?int $post_id = null ): void {
		if ( null === $post_id ) {
			$this->reset_cache();
			return;
		}

		unset( $this->cache[ $post_id ], $this->decorated_cache[ $post_id ], $this->parsed_blocks_cache[ $post_id ] );
	}

	/** @return array<int, array<string, mixed>> */
	private function get_parsed_blocks( \WP_Post $post ): array {
		if ( ! isset( $this->parsed_blocks_cache[ $post->ID ] ) ) {
			$this->parsed_blocks_cache[ $post->ID ] = str_contains( $post->post_content, 'wp:details' ) ? parse_blocks( $post->post_content ) : array();
		}

		return $this->parsed_blocks_cache[ $post->ID ];
	}

	/**
	 * @param array<int, array<string, mixed>>  $blocks Block list.
	 * @param array<int, array<string, string>> $items  Accumulator.
	 */
	private function walk_blocks( array $blocks, array &$items ): void {
		foreach ( $blocks as $block ) {
			if ( 'core/details' === ( $block['blockName'] ?? '' ) && ! empty( $block['attrs']['pwseoIsFaqQuestion'] ) ) {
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
	 * @param array<string, mixed> $block Parsed block data.
	 * @return array<string, string>|null
	 */
	private function extract_faq_item( array $block ): ?array {
		$rendered  = render_block( $block );
		$question  = trim( wp_strip_all_tags( (string) ( $block['attrs']['summary'] ?? '' ) ) );
		$extracted = $this->extract_summary_and_answer( $rendered, '' === $question );
		$question  = '' !== $question ? $question : $extracted['question'];

		if ( '' === $question || '' === $extracted['answer'] ) {
			return null;
		}

		return array(
			'question' => $question,
			'answer'   => $extracted['answer'],
		);
	}

	/** @return array{question: string, answer: string} */
	private function extract_summary_and_answer( string $rendered, bool $need_question ): array {
		$span = $this->locate_summary( $rendered );
		if ( null === $span ) {
			return array(
				'question' => '',
				'answer'   => '',
			);
		}

		$question      = $need_question ? trim( wp_strip_all_tags( substr( $rendered, $span['inner_start'], $span['close_pos'] - $span['inner_start'] ) ) ) : '';
		$after_summary = $span['close_pos'] + strlen( '</summary>' );
		$close_details = strripos( $rendered, '</details>' );
		$answer        = '';
		if ( false !== $close_details && $close_details > $after_summary ) {
			$answer = wp_kses_post( trim( substr( $rendered, $after_summary, $close_details - $after_summary ) ) );
		}

		return array(
			'question' => $question,
			'answer'   => $answer,
		);
	}

	/**
	 * Locate the first `<summary>...</summary>` span using WP_HTML_Processor.
	 *
	 * @return array{html: string, inner_start: int, close_pos: int}|null
	 */
	private function locate_summary( string $html, bool $decorate_details = false ): ?array {
		$processor = \WP_HTML_Processor::create_fragment( $html );
		if ( null === $processor ) {
			return null;
		}

		$found_summary = false;
		while ( $processor->next_tag() ) {
			if ( $decorate_details && 'DETAILS' === $processor->get_tag() && ! $processor->is_tag_closer() ) {
				$processor->add_class( 'pwseo-details--decorated' );
			}
			if ( 'SUMMARY' === $processor->get_tag() && ! $processor->is_tag_closer() ) {
				$found_summary = true;
				break;
			}
		}

		if ( ! $found_summary ) {
			return null;
		}
		if ( $decorate_details ) {
			$html = $processor->get_updated_html();
		}

		$summary_open = stripos( $html, '<summary' );
		$open_tag_end = false !== $summary_open ? $this->find_open_tag_end( $html, $summary_open + 8 ) : false;
		$close_pos    = false !== $open_tag_end ? stripos( $html, '</summary>', $open_tag_end + 1 ) : false;
		if ( false === $open_tag_end || false === $close_pos ) {
			return null;
		}

		return array(
			'html'        => $html,
			'inner_start' => $open_tag_end + 1,
			'close_pos'   => $close_pos,
		);
	}

	private function find_open_tag_end( string $html, int $scan ): int|false {
		$len = strlen( $html );
		while ( $scan < $len ) {
			$ch = $html[ $scan ];
			if ( '>' === $ch ) {
				return $scan;
			}
			if ( '"' === $ch || "'" === $ch ) {
				++$scan;
				while ( $scan < $len && $html[ $scan ] !== $ch ) {
					++$scan;
				}
			}
			++$scan;
		}

		return false;
	}
}
