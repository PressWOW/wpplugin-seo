<?php
/**
 * Breadcrumb service.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Options\Settings_Repository;

/**
 * Resolves the canonical breadcrumb trail for any WordPress request context.
 */
class Breadcrumb_Service {

	private ?bool $include_current_override = null;

	/** @var \ArrayObject<string, array<string, mixed>|null> */
	private \ArrayObject $trail_memo;

	public function __construct( private Language_Provider_Interface $language_provider ) {
		$this->trail_memo = new \ArrayObject();
	}

	public function with_include_current( bool $value ): static {
		$clone                           = clone $this;
		$clone->include_current_override = $value;

		return $clone;
	}

	public function reset_cache(): void {
		$this->trail_memo->exchangeArray( array() );
	}

	public function handle_option_change( mixed $option ): void {
		if ( is_string( $option ) && ( str_starts_with( $option, 'pwseo_breadcrumb_' ) || in_array( $option, array( 'show_on_front', 'page_on_front', 'page_for_posts', 'permalink_structure', 'blogname' ), true ) ) ) {
			$this->reset_cache();
		}
	}

	/**
	 * @param array<string, mixed> $context Optional context overrides. Supports 'postId'.
	 * @return array<string, mixed>|null
	 */
	public function build_canonical_trail( array $context ): ?array {
		if ( function_exists( 'has_action' ) && ! has_action( 'switch_blog', array( $this, 'reset_cache' ) ) ) {
			add_action( 'switch_blog', array( $this, 'reset_cache' ), 10, 0 );
			foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
				add_action( $hook, array( $this, 'handle_option_change' ), 10, 1 );
			}
		}

		$resolved_context = $this->resolve_context( $context );
		$memo_key         = $this->language_provider->get_current_language()
		. ':' . ( $this->include_current() ? '1' : '0' )
		. ':' . implode( '|', $resolved_context );

		if ( $this->trail_memo->offsetExists( $memo_key ) ) {
			return $this->trail_memo->offsetGet( $memo_key );
		}

		$trail = $this->build_resolved_trail( $resolved_context );
		$this->trail_memo->offsetSet( $memo_key, $trail );

		return $trail;
	}

	/**
	 * @param array<string, mixed> $context Optional context overrides.
	 * @return array<string, int|string>
	 */
	private function resolve_context( array $context ): array {
		$explicit_id = isset( $context['postId'] ) ? (int) $context['postId'] : 0;
		if ( $explicit_id > 0 ) {
			return ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $explicit_id )
			? array( 'type' => 'front_page' )
			: array(
				'type'    => 'singular',
				'post_id' => $explicit_id,
			);
		}

		if ( is_front_page() ) {
			return array( 'type' => 'front_page' );
		}
		if ( is_singular() ) {
			return array(
				'type'    => 'singular',
				'post_id' => get_queried_object_id(),
			);
		}
		if ( is_home() ) {
			return array( 'type' => 'posts_home' );
		}
		if ( is_post_type_archive() ) {
			$pt = get_query_var( 'post_type' );
			return array(
				'type'      => 'post_type_archive',
				'post_type' => (string) ( is_array( $pt ) ? reset( $pt ) : $pt ),
			);
		}
		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			return array(
				'type'     => 'taxonomy_archive',
				'taxonomy' => $term instanceof \WP_Term ? $term->taxonomy : '',
				'term_id'  => $term instanceof \WP_Term ? $term->term_id : 0,
			);
		}
		if ( is_date() ) {
			return array(
				'type'  => is_year() ? 'year_archive' : ( is_month() ? 'month_archive' : 'day_archive' ),
				'year'  => (int) get_query_var( 'year' ),
				'month' => (int) get_query_var( 'monthnum' ),
				'day'   => (int) get_query_var( 'day' ),
			);
		}
		if ( is_author() ) {
			$user = get_queried_object();
			return array(
				'type'    => 'author_archive',
				'user_id' => $user instanceof \WP_User ? $user->ID : 0,
			);
		}
		if ( is_search() ) {
			return array(
				'type'  => 'search',
				'query' => (string) get_search_query( false ),
			);
		}

		return is_404() ? array( 'type' => '404' ) : array( 'type' => 'unresolved' );
	}

	/**
	 * Build a canonical trail from a normalized context descriptor (protected seam for tests).
	 *
	 * @param array<string, int|string> $resolved_context Normalized context descriptor.
	 * @return array<string, mixed>|null
	 */
	protected function build_resolved_trail( array $resolved_context ): ?array {
		return match ( $resolved_context['type'] ) {
			'front_page'        => $this->build_front_page_trail(),
			'singular'          => ( (int) $resolved_context['post_id'] ) > 0 ? $this->build_singular_trail( (int) $resolved_context['post_id'] ) : null,
			'posts_home'        => $this->build_posts_home_trail(),
			'post_type_archive' => $this->build_post_type_archive_trail( (string) $resolved_context['post_type'] ),
			'taxonomy_archive'  => $this->build_taxonomy_archive_trail( (string) $resolved_context['taxonomy'], (int) $resolved_context['term_id'] ),
			'year_archive',
			'month_archive',
			'day_archive'       => $this->build_date_archive_trail( (string) $resolved_context['type'], (int) $resolved_context['year'], (int) $resolved_context['month'], (int) $resolved_context['day'] ),
			'author_archive'    => $this->build_author_archive_trail( (int) $resolved_context['user_id'] ),
			'search'            => $this->build_search_trail( (string) $resolved_context['query'] ),
			'404'               => $this->build_404_trail(),
			default             => null,
		};
	}

	/**
	 * @param array<int, array<string, mixed>> $canonical_items    Canonical items.
	 * @param int                              $max_visible_levels Maximum visible items; 0 = no limit.
	 * @param int                              $min_visible_items  Minimum count required to display.
	 * @return array<int, array<string, mixed>>|null
	 */
	public function build_visible_trail( array $canonical_items, int $max_visible_levels, int $min_visible_items ): ?array {
		$count = count( $canonical_items );
		if ( $count < $min_visible_items ) {
			return null;
		}
		if ( 0 === $max_visible_levels || $count <= $max_visible_levels ) {
			return $canonical_items;
		}
		if ( $max_visible_levels < 3 ) {
			return array_slice( $canonical_items, -$max_visible_levels );
		}

		return array_merge(
			array_slice( $canonical_items, 0, 1 ),
			array(
				array(
					'label'       => '…',
					'url'         => '',
					'is_current'  => false,
					'is_link'     => false,
					'is_ellipsis' => true,
				),
			),
			array_slice( $canonical_items, -( $max_visible_levels - 2 ) )
		);
	}

	/** @return array{label: string, url: string} */
	public function get_home_crumb(): array {
		$lang  = $this->language_provider->get_current_language();
		$label = Settings_Repository::shared()->string( "pwseo_breadcrumb_home_title_{$lang}" );
		$url   = '' !== $lang ? $this->language_provider->get_language_home_url( $lang ) : '';

		return array(
			'label' => '' !== $label ? $label : __( 'Home', 'presswow-seo' ),
			'url'   => '' !== $url ? $url : home_url( '/' ),
		);
	}

	/** @return array<string, mixed> */
	private function build_front_page_trail(): array {
		$home = $this->get_home_crumb();

		return $this->finalize_trail( 'front-page', 'front-page', $home['url'], array( $this->make_item( $home['label'], $home['url'], true ) ) );
	}

	/** @return array<string, mixed>|null */
	private function build_singular_trail( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		$post_type = $post->post_type;
		$middle    = array();

		if ( 'page' === $post_type ) {
			foreach ( array_reverse( get_post_ancestors( $post_id ) ) as $ancestor_id ) {
				$middle[] = $this->make_item( get_the_title( $ancestor_id ), $this->language_provider->get_exact_post_url( $ancestor_id ) );
			}
		} else {
			if ( 'post' === $post_type ) {
				$this->add_posts_page_item( $middle );
			} else {
				$root_id = Settings_Repository::shared()->int( "pwseo_breadcrumb_root_page_{$post_type}" );
				if ( $root_id > 0 ) {
					$middle[] = $this->make_item( get_the_title( $root_id ), $this->language_provider->get_exact_post_url( $root_id ) );
				} else {
					$pt_obj       = get_post_type_object( $post_type );
					$archive_link = ( $pt_obj instanceof \WP_Post_Type && ! empty( $pt_obj->has_archive ) ) ? (string) get_post_type_archive_link( $post_type ) : '';
					if ( '' !== $archive_link ) {
						$middle[] = $this->make_item( (string) $pt_obj->labels->name, $archive_link );
					}
				}
			}

			$date_levels = $this->get_string_list( "pwseo_breadcrumb_date_levels_{$post_type}" );
			if ( array() !== $date_levels ) {
				$year  = (int) get_the_date( 'Y', $post );
				$month = (int) get_the_date( 'm', $post );
				$day   = (int) get_the_date( 'd', $post );
				foreach ( array( 'year', 'month', 'day' ) as $level ) {
					if ( in_array( $level, $date_levels, true ) ) {
						$middle[] = $this->make_date_item( $level, $year, $month, $day );
					}
				}
			}

			$this->add_taxonomy_items( $middle, $post_id, $post_type );
		}

		return $this->build_simple_trail( "{$post_type}:{$post_id}", "singular:{$post_type}", $this->language_provider->get_exact_post_url( $post_id ), get_the_title( $post_id ), $middle );
	}

	/** @return array<string, mixed>|null */
	private function build_posts_home_trail(): ?array {
		$posts_page_id = $this->get_posts_page_id();

		return $posts_page_id > 0
		? $this->build_simple_trail( 'posts-home', 'posts-home', $this->language_provider->get_exact_post_url( $posts_page_id ), get_the_title( $posts_page_id ) )
		: null;
	}

	/** @return array<string, mixed>|null */
	private function build_post_type_archive_trail( string $post_type ): ?array {
		$pt_obj       = get_post_type_object( $post_type );
		$archive_link = $pt_obj instanceof \WP_Post_Type ? (string) get_post_type_archive_link( $post_type ) : '';

		return ( $pt_obj instanceof \WP_Post_Type && '' !== $archive_link )
		? $this->build_simple_trail( "post_type_archive:{$post_type}", 'post_type_archive', $archive_link, (string) $pt_obj->labels->name )
		: null;
	}

	/** @return array<string, mixed>|null */
	private function build_taxonomy_archive_trail( string $taxonomy, int $term_id ): ?array {
		$term = ( '' !== $taxonomy && $term_id > 0 ) ? get_term( $term_id, $taxonomy ) : null;
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}

		$middle = array();
		if ( 'category' === $taxonomy ) {
			$this->add_posts_page_item( $middle );
		}
		if ( $term->parent > 0 ) {
			$tax_obj = get_taxonomy( $taxonomy );
			if ( $tax_obj instanceof \WP_Taxonomy && $tax_obj->hierarchical ) {
				$this->append_term_ancestors( $middle, get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ), $taxonomy );
			}
		}

		return $this->build_simple_trail( "term:{$taxonomy}:{$term->term_id}", "taxonomy_archive:{$taxonomy}", $this->language_provider->get_exact_term_url( $term->term_id, $taxonomy ), $term->name, $middle );
	}

	/** @return array<string, mixed>|null */
	private function build_date_archive_trail( string $type, int $year, int $month, int $day ): ?array {
		if ( $year <= 0 ) {
			return null;
		}

		list( $context_key, $canonical, $levels ) = match ( $type ) {
			'year_archive'  => array( "date:year:{$year}", (string) get_year_link( $year ), array( 'year' ) ),
			'month_archive' => array( "date:month:{$year}:{$month}", (string) get_month_link( $year, $month ), array( 'year', 'month' ) ),
			default         => array( "date:day:{$year}:{$month}:{$day}", (string) get_day_link( $year, $month, $day ), array( 'year', 'month', 'day' ) ),
		};

		$items = array();
		$this->add_home_item( $items );
		$this->add_posts_page_item( $items );

		$last_index = count( $levels ) - 1;
		foreach ( $levels as $index => $level ) {
			$is_last = $index === $last_index;
			if ( ! $is_last || $this->include_current() ) {
				$items[] = $this->make_date_item( $level, $year, $month, $day, $is_last );
			}
		}

		return $this->finalize_trail( $context_key, 'date_archive', $canonical, $items );
	}

	/** @return array<string, mixed>|null */
	private function build_author_archive_trail( int $user_id ): ?array {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user instanceof \WP_User ) {
			return null;
		}

		$prefix = Settings_Repository::shared()->string( 'pwseo_breadcrumb_author_label_' . $this->language_provider->get_current_language() );
		$label  = '' !== $prefix ? rtrim( $prefix ) . ' ' . $user->display_name : $user->display_name;

		return $this->build_simple_trail( "author:{$user->ID}", 'author_archive', (string) get_author_posts_url( $user->ID ), $label );
	}

	/** @return array<string, mixed> */
	private function build_search_trail( string $query ): array {
		$base = Settings_Repository::shared()->string( 'pwseo_breadcrumb_search_label_' . $this->language_provider->get_current_language() );
		if ( '' !== $base ) {
			$label = '' !== $query ? $base . ': ' . $query : $base;
		} elseif ( '' !== $query ) {
			/* translators: %s: search query string. */
			$label = sprintf( __( 'Search: %s', 'presswow-seo' ), $query );
		} else {
			$label = __( 'Search results', 'presswow-seo' );
		}

		return $this->build_simple_trail( 'search:' . rawurlencode( $query ), 'search', (string) get_search_link( $query ), $label );
	}

	/** @return array<string, mixed> */
	private function build_404_trail(): array {
		$label = Settings_Repository::shared()->string( 'pwseo_breadcrumb_404_label_' . $this->language_provider->get_current_language() );

		return $this->build_simple_trail( '404', '404', '', '' !== $label ? $label : __( '404 Not Found', 'presswow-seo' ) );
	}

	/**
	 * @param array<int, array<string, mixed>> $middle Intermediate trail items.
	 * @return array<string, mixed>
	 */
	private function build_simple_trail( string $context_key, string $context_type, string $canonical_url, string $current_label, array $middle = array() ): array {
		$items = array();
		$this->add_home_item( $items );
		foreach ( $middle as $item ) {
			$items[] = $item;
		}
		if ( $this->include_current() ) {
			$items[] = $this->make_item( $current_label, $canonical_url, true );
		}

		return $this->finalize_trail( $context_key, $context_type, $canonical_url, $items );
	}

	/**
	 * @param array<int, array<string, mixed>> $items Breadcrumb items.
	 * @return array<string, mixed>
	 */
	private function finalize_trail( string $context_key, string $context_type, string $canonical_url, array $items ): array {
		return array(
			'context_key'   => $context_key,
			'context_type'  => $context_type,
			'canonical_url' => $canonical_url,
			'items'         => $this->dedupe_items( $items ),
		);
	}

	/** @param array<int, array<string, mixed>> $items */
	private function add_home_item( array &$items ): void {
		if ( Settings_Repository::shared()->bool( 'pwseo_breadcrumb_show_home', true ) ) {
			$crumb   = $this->get_home_crumb();
			$items[] = $this->make_item( $crumb['label'], $crumb['url'] );
		}
	}

	/** @param array<int, array<string, mixed>> $items */
	private function add_posts_page_item( array &$items ): void {
		$posts_page_id = $this->get_posts_page_id();
		if ( $posts_page_id > 0 ) {
			$items[] = $this->make_item( get_the_title( $posts_page_id ), $this->language_provider->get_exact_post_url( $posts_page_id ) );
		}
	}

	/** @return array<string, mixed> */
	private function make_date_item( string $level, int $year, int $month = 1, int $day = 1, bool $is_current = false ): array {
		if ( 'year' === $level ) {
			return $this->make_item( (string) $year, (string) get_year_link( $year ), $is_current );
		}

		$timezone = wp_timezone();
		$is_month = 'month' === $level;
		$dt       = date_create_immutable( sprintf( '%04d-%02d-%02d', $year, max( 1, $month ), $is_month ? 1 : max( 1, $day ) ), $timezone );
		$format   = $is_month ? 'F Y' : (string) get_option( 'date_format', 'Y-m-d' );
		$label    = false !== $dt ? (string) wp_date( $format, $dt->getTimestamp(), $timezone ) : '';
		$url      = $is_month ? (string) get_month_link( $year, $month ) : (string) get_day_link( $year, $month, $day );

		return $this->make_item( $label, $url, $is_current );
	}

	/** @param array<int, array<string, mixed>> $items */
	private function add_taxonomy_items( array &$items, int $post_id, string $post_type ): void {
		$taxonomies = $this->get_string_list( "pwseo_breadcrumb_taxonomies_{$post_type}" );
		$taxonomy   = $taxonomies[0] ?? '';
		$terms      = '' !== $taxonomy ? get_the_terms( $post_id, $taxonomy ) : false;
		if ( ! is_array( $terms ) || array() === $terms ) {
			return;
		}
		$terms = array_values( $terms );

		$tax_obj = get_taxonomy( $taxonomy );
		if ( $tax_obj instanceof \WP_Taxonomy && $tax_obj->hierarchical ) {
			$best_term      = $terms[0];
			$best_ancestors = get_ancestors( $best_term->term_id, $taxonomy, 'taxonomy' );
			$max_depth      = count( $best_ancestors );

			for ( $i = 1, $n = count( $terms ); $i < $n; ++$i ) {
				$ancestors = get_ancestors( $terms[ $i ]->term_id, $taxonomy, 'taxonomy' );
				$depth     = count( $ancestors );
				if ( $depth > $max_depth || ( $depth === $max_depth && $terms[ $i ]->term_id < $best_term->term_id ) ) {
					$best_term      = $terms[ $i ];
					$best_ancestors = $ancestors;
					$max_depth      = $depth;
				}
			}

			$this->append_term_ancestors( $items, $best_ancestors, $taxonomy );
			$term = $best_term;
		} else {
			usort( $terms, static fn( \WP_Term $a, \WP_Term $b ): int => $a->term_id <=> $b->term_id );
			$term = $terms[0];
		}

		$items[] = $this->make_item( $term->name, $this->language_provider->get_exact_term_url( $term->term_id, $taxonomy ) );
	}

	/**
	 * @param array<int, array<string, mixed>> $items        Items list.
	 * @param array<int, int>                  $ancestor_ids Ancestor term IDs (closest-first).
	 */
	private function append_term_ancestors( array &$items, array $ancestor_ids, string $taxonomy ): void {
		foreach ( array_reverse( $ancestor_ids ) as $ancestor_id ) {
			$ancestor = get_term( $ancestor_id, $taxonomy );
			if ( $ancestor instanceof \WP_Term ) {
				$items[] = $this->make_item( $ancestor->name, $this->language_provider->get_exact_term_url( $ancestor->term_id, $taxonomy ) );
			}
		}
	}

	/** @return array<string, mixed> */
	private function make_item( string $label, string $url, bool $is_current = false ): array {
		return array(
			'label'      => html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'url'        => $url,
			'is_current' => $is_current,
			'is_link'    => '' !== $url && ! $is_current,
		);
	}

	/**
	 * @param array<int, array<string, mixed>> $items Items list.
	 * @return array<int, array<string, mixed>>
	 */
	private function dedupe_items( array $items ): array {
		$result     = array();
		$last_url   = null;
		$last_label = null;

		foreach ( $items as $item ) {
			if ( ! $item['is_current'] && ( ( '' !== $item['url'] && $item['url'] === $last_url ) || ( '' !== $item['label'] && $item['label'] === $last_label ) ) ) {
				continue;
			}
			$result[]   = $item;
			$last_url   = $item['url'];
			$last_label = $item['label'];
		}

		return $result;
	}

	private function include_current(): bool {
		return $this->include_current_override ?? Settings_Repository::shared()->bool( 'pwseo_breadcrumb_include_current', true );
	}

	/** @return array<int, string> */
	private function get_string_list( string $option ): array {
		return array_values( array_filter( Settings_Repository::shared()->array( $option ), 'is_string' ) );
	}

	private function get_posts_page_id(): int {
		$id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0;

		return ( $id > 0 && (int) get_option( 'page_on_front' ) !== $id ) ? $id : 0;
	}
}
