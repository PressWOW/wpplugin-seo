<?php
/**
 * Breadcrumb service.
 *
 * Builds the canonical breadcrumb trail for any WordPress context.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Resolves the canonical breadcrumb trail for any WordPress request context.
 *
 * build_canonical_trail() is the primary public entry point. It returns a
 * normalized array containing context metadata and an ordered 'items' list.
 * Each item has: label, url, is_current, is_link.
 */
class Breadcrumb_Service {

	/**
	 * Per-render include-current override (null = read from option).
	 *
	 * @var bool|null
	 */
	private ?bool $include_current_override = null;

	/**
	 * Request-local memo shared by this service and include-current clones.
	 *
	 * @var \ArrayObject<string, array<string, mixed>|null>
	 */
	private \ArrayObject $trail_memo;

	/**
	 * Constructor.
	 *
	 * @param Language_Provider_Interface $language_provider Language provider.
	 */
	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {
		$this->trail_memo = new \ArrayObject();
	}

	/**
	 * Return a clone of this service with a fixed include-current value.
	 *
	 * Use this for per-block render overrides instead of manipulating global
	 * option filters.
	 *
	 * @param bool $value Whether to include the current item.
	 * @return static
	 */
	public function with_include_current( bool $value ): static {
		$clone                           = clone $this;
		$clone->include_current_override = $value;
		return $clone;
	}

	// -------------------------------------------------------------------------
	// Primary public API.
	// -------------------------------------------------------------------------

	/**
	 * Build the canonical breadcrumb trail for the given context.
	 *
	 * Returns an associative array with:
	 *   - context_key   Stable dedupe key (e.g. 'post:123', 'term:category:9').
	 *   - context_type  Descriptor string (e.g. 'singular:post').
	 *   - canonical_url Canonical URL for the current context.
	 *   - items         Ordered array of breadcrumb items.
	 *
	 * Each item contains: label, url, is_current, is_link.
	 *
	 * Returns null when the context cannot be resolved.
	 *
	 * @param array<string, mixed> $context Optional context overrides. Supports 'postId'.
	 * @return array<string, mixed>|null
	 */
	public function build_canonical_trail( array $context ): ?array {
		$resolved_context = $this->resolve_context( $context );
		$memo_key         = $this->get_memo_key( $resolved_context );

		if ( $this->trail_memo->offsetExists( $memo_key ) ) {
			return $this->trail_memo->offsetGet( $memo_key );
		}

		$trail = $this->build_resolved_trail( $resolved_context );
		$this->trail_memo->offsetSet( $memo_key, $trail );

		return $trail;
	}

	/**
	 * Resolve explicit or ambient WordPress context into a stable descriptor.
	 *
	 * Explicit and ambient singular calls for the same object deliberately
	 * produce the same descriptor so schema and visual consumers can reuse a
	 * matching canonical trail.
	 *
	 * @param array<string, mixed> $context Optional context overrides.
	 * @return array<string, int|string>
	 */
	private function resolve_context( array $context ): array {
		$explicit_id = isset( $context['postId'] ) ? (int) $context['postId'] : null;

		if ( null !== $explicit_id && $explicit_id > 0 ) {
			if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $explicit_id ) {
				return array( 'type' => 'front_page' );
			}

			return array(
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

		// is_home() is the "blog posts index" (distinct from front page).
		if ( is_home() ) {
			return array( 'type' => 'posts_home' );
		}

		if ( is_post_type_archive() ) {
			$post_type = get_query_var( 'post_type' );
			if ( is_array( $post_type ) ) {
				$post_type = reset( $post_type );
			}

			return array(
				'type'      => 'post_type_archive',
				'post_type' => (string) $post_type,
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

		if ( is_404() ) {
			return array( 'type' => '404' );
		}

		return array( 'type' => 'unresolved' );
	}

	/**
	 * Build a canonical trail from a normalized context descriptor.
	 *
	 * This protected seam keeps memoization observable in focused tests while
	 * the concrete context builders remain private implementation details.
	 *
	 * @param array<string, int|string> $resolved_context Normalized context descriptor.
	 * @return array<string, mixed>|null
	 */
	protected function build_resolved_trail( array $resolved_context ): ?array {
		return match ( $resolved_context['type'] ) {
			'front_page'       => $this->build_front_page_trail(),
			'singular'         => $resolved_context['post_id'] > 0
			? $this->build_singular_trail( (int) $resolved_context['post_id'] )
			: null,
			'posts_home'       => $this->build_posts_home_trail(),
			'post_type_archive' => $this->build_post_type_archive_trail(),
			'taxonomy_archive' => $this->build_taxonomy_archive_trail(),
			'year_archive',
			'month_archive',
			'day_archive'      => $this->build_date_archive_trail(),
			'author_archive'   => $this->build_author_archive_trail(),
			'search'           => $this->build_search_trail(),
			'404'              => $this->build_404_trail(),
			default            => null,
		};
	}

	/**
	 * Build the memo key for all direct result-changing call inputs.
	 *
	 * @param array<string, int|string> $resolved_context Normalized context descriptor.
	 * @return string
	 */
	private function get_memo_key( array $resolved_context ): string {
		$key = wp_json_encode(
			array(
				'context'         => $resolved_context,
				'language'        => $this->language_provider->get_current_language(),
				'include_current' => $this->include_current(),
			)
		);

		return is_string( $key ) ? $key : '';
	}

	/**
	 * Build the visible breadcrumb trail from a canonical items list.
	 *
	 * Applies visibility rules:
	 * - Returns null when the item count is below $min_visible_items.
	 * - Returns the full list when $max_visible_levels is 0 or fits the count.
	 * - Returns a shortened list with a single ellipsis item in the middle
	 *   when the count exceeds $max_visible_levels.
	 *
	 * The canonical items list is never mutated. Ellipsis items are marked with
	 * is_ellipsis => true and must never enter schema data.
	 *
	 * @param array<int, array<string, mixed>> $canonical_items  Canonical items from build_canonical_trail().
	 * @param int                              $max_visible_levels Maximum visible items; 0 = no limit.
	 * @param int                              $min_visible_items  Minimum count required to display.
	 * @return array<int, array<string, mixed>>|null Visible items, or null to suppress output.
	 */
	public function build_visible_trail( array $canonical_items, int $max_visible_levels, int $min_visible_items ): ?array {
		$count = count( $canonical_items );

		if ( $count < $min_visible_items ) {
			return null;
		}

		if ( 0 === $max_visible_levels || $count <= $max_visible_levels ) {
			return $canonical_items;
		}

		// Not enough room for first + ellipsis + last — truncate to last N items.
		if ( $max_visible_levels < 3 ) {
			return array_slice( $canonical_items, -$max_visible_levels );
		}

		$tail_count = $max_visible_levels - 2;
		$first      = array_slice( $canonical_items, 0, 1 );
		$last       = array_slice( $canonical_items, -$tail_count );

		$ellipsis = array(
			'label'       => '…',
			'url'         => '',
			'is_current'  => false,
			'is_link'     => false,
			'is_ellipsis' => true,
		);

		return array_merge( $first, array( $ellipsis ), $last );
	}

	/**
	 * Get the home crumb.
	 *
	 * @return array{label: string, url: string}
	 */
	public function get_home_crumb(): array {
		$lang  = $this->language_provider->get_current_language();
		$label = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_breadcrumb_home_title_{$lang}" );

		// Fallback to legacy option key for previously saved data.
		if ( '' === $label ) {
			$label = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_breadcrumb_home_label' );
		}

		return array(
			'label' => '' !== $label ? $label : __( 'Home', 'presswow-seo' ),
			'url'   => $this->get_home_url_for_language( $lang ),
		);
	}

	/**
	 * Resolve the home URL for the active language through the provider.
	 *
	 * @param string $lang Current language slug.
	 * @return string
	 */
	private function get_home_url_for_language( string $lang ): string {
		if ( '' !== $lang ) {
			$language_home = $this->language_provider->get_language_home_url( $lang );
			if ( '' !== $language_home ) {
				return $language_home;
			}
		}

		return home_url( '/' );
	}

	private function get_exact_post_url( int $post_id ): string {
		return $this->language_provider->get_exact_post_url( $post_id );
	}

	private function get_exact_term_url( int $term_id, string $taxonomy ): string {
		return $this->language_provider->get_exact_term_url( $term_id, $taxonomy );
	}

	// -------------------------------------------------------------------------
	// Context-specific trail builders.
	// -------------------------------------------------------------------------

	/**
	 * Trail for the site front page.
	 *
	 * @return array<string, mixed>
	 */
	private function build_front_page_trail(): array {
		$home_crumb = $this->get_home_crumb();
		$items      = array();
		$this->add_home_item( $items, true );

		return array(
			'context_key'   => 'front-page',
			'context_type'  => 'front-page',
			'canonical_url' => $home_crumb['url'],
			'items'         => $this->dedupe_items( $items ),
		);
	}

	/**
	 * Trail for a singular post, page, or custom post type entry.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed>|null
	 */
	private function build_singular_trail( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		$post_type     = $post->post_type;
		$canonical_url = $this->get_exact_post_url( $post_id );
		$items         = array();

		$this->add_home_item( $items );

		if ( 'page' === $post_type ) {
			// Walk up the page hierarchy: root ancestor → immediate parent.
			$ancestors = array_reverse( get_post_ancestors( $post_id ) );
			foreach ( $ancestors as $ancestor_id ) {
				$items[] = $this->make_item(
					get_the_title( $ancestor_id ),
					$this->get_exact_post_url( $ancestor_id )
				);
			}
		} elseif ( 'post' === $post_type ) {
			// Optional posts-page root.
			$posts_page_id = $this->get_posts_page_id();
			if ( $posts_page_id > 0 ) {
				$items[] = $this->make_item(
					get_the_title( $posts_page_id ),
					$this->get_exact_post_url( $posts_page_id )
				);
			}

			$this->add_date_items( $items, $post, $post_type );
			$this->add_taxonomy_items( $items, $post_id, $post_type );
		} else {
			// Custom post types: optional root page, then archive fallback.
			$root_id = $this->get_root_page_id( $post_type );
			if ( $root_id > 0 ) {
				$items[] = $this->make_item(
					get_the_title( $root_id ),
					$this->get_exact_post_url( $root_id )
				);
			} elseif ( $this->post_type_has_archive( $post_type ) ) {
				$pt_obj       = get_post_type_object( $post_type );
				$archive_link = (string) get_post_type_archive_link( $post_type );
				if ( $pt_obj && '' !== $archive_link ) {
					$items[] = $this->make_item( $pt_obj->labels->name, $archive_link );
				}
			}

			$this->add_date_items( $items, $post, $post_type );
			$this->add_taxonomy_items( $items, $post_id, $post_type );
		}

		if ( $this->include_current() ) {
			$items[] = $this->make_item( get_the_title( $post_id ), $canonical_url, true );
		}

		return array(
			'context_key'   => "{$post_type}:{$post_id}",
			'context_type'  => "singular:{$post_type}",
			'canonical_url' => $canonical_url,
			'items'         => $this->dedupe_items( $items ),
		);
	}

	/**
	 * Trail for the blog posts index page (is_home, distinct from front page).
	 *
	 * Returns null when no dedicated posts page is configured, because in that
	 * case home == front-page and the front-page builder handles it.
	 *
	 * @return array<string, mixed>|null
	 */
	private function build_posts_home_trail(): ?array {
		$posts_page_id = $this->get_posts_page_id();
		if ( $posts_page_id <= 0 ) {
			return null;
		}

		$canonical_url = $this->get_exact_post_url( $posts_page_id );
		$items         = array();

		$this->add_home_item( $items );

		if ( $this->include_current() ) {
			$items[] = $this->make_item( get_the_title( $posts_page_id ), $canonical_url, true );
		}

		return array(
			'context_key'   => 'posts-home',
			'context_type'  => 'posts-home',
			'canonical_url' => $canonical_url,
			'items'         => $this->dedupe_items( $items ),
		);
	}

	/**
	 * Trail for a post type archive.
	 *
	 * @return array<string, mixed>|null
	 */
	private function build_post_type_archive_trail(): ?array {
		$post_type = get_query_var( 'post_type' );
		if ( is_array( $post_type ) ) {
			$post_type = reset( $post_type );
		}
		$post_type = (string) $post_type;

		$pt_obj = get_post_type_object( $post_type );
		if ( ! $pt_obj ) {
			return null;
		}

		$archive_link = (string) get_post_type_archive_link( $post_type );
		if ( '' === $archive_link ) {
			return null;
		}

		$items = array();
		$this->add_home_item( $items );

		if ( $this->include_current() ) {
			$items[] = $this->make_item( $pt_obj->labels->name, $archive_link, true );
		}

		return array(
			'context_key'   => "post_type_archive:{$post_type}",
			'context_type'  => 'post_type_archive',
			'canonical_url' => $archive_link,
			'items'         => $this->dedupe_items( $items ),
		);
	}

	/**
	 * Trail for a taxonomy archive (category, tag, or custom taxonomy).
	 *
	 * @return array<string, mixed>|null
	 */
	private function build_taxonomy_archive_trail(): ?array {
		$term = get_queried_object();
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}

		$taxonomy = $term->taxonomy;
		$term_url = $this->get_exact_term_url( $term->term_id, $taxonomy );
		$items    = array();

		$this->add_home_item( $items );

		// For category (associated with 'post'), optionally add posts page as root.
		if ( 'category' === $taxonomy ) {
			$posts_page_id = $this->get_posts_page_id();
			if ( $posts_page_id > 0 ) {
				$items[] = $this->make_item(
					get_the_title( $posts_page_id ),
					$this->get_exact_post_url( $posts_page_id )
				);
			}
		}

		// Ancestor terms for hierarchical taxonomies.
		$tax_obj = get_taxonomy( $taxonomy );
		if ( $tax_obj && $tax_obj->hierarchical && $term->parent > 0 ) {
			$ancestors = array_reverse( get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) );
			foreach ( $ancestors as $ancestor_id ) {
				$ancestor = get_term( $ancestor_id, $taxonomy );
				if ( ! $ancestor instanceof \WP_Term ) {
					continue;
				}
				$items[] = $this->make_item( $ancestor->name, $this->get_exact_term_url( $ancestor->term_id, $taxonomy ) );
			}
		}

		if ( $this->include_current() ) {
			$items[] = $this->make_item( $term->name, $term_url, true );
		}

		return array(
			'context_key'   => "term:{$taxonomy}:{$term->term_id}",
			'context_type'  => "taxonomy_archive:{$taxonomy}",
			'canonical_url' => $term_url,
			'items'         => $this->dedupe_items( $items ),
		);
	}

	/**
	 * Trail for a date archive (year, month, or day).
	 *
	 * @return array<string, mixed>|null
	 */
	private function build_date_archive_trail(): ?array {
		$year  = (string) get_query_var( 'year' );
		$month = (string) get_query_var( 'monthnum' );
		$day   = (string) get_query_var( 'day' );

		if ( '' === $year ) {
			return null;
		}

		$context_key = '';
		$canonical   = '';
		$items       = array();

		$this->add_home_item( $items );

		// Posts page as root when configured.
		$posts_page_id = $this->get_posts_page_id();
		if ( $posts_page_id > 0 ) {
			$items[] = $this->make_item(
				get_the_title( $posts_page_id ),
				$this->get_exact_post_url( $posts_page_id )
			);
		}

		if ( is_year() ) {
			$context_key = "date:year:{$year}";
			$canonical   = (string) get_year_link( (int) $year );

			if ( $this->include_current() ) {
				$items[] = $this->make_item( $year, $canonical, true );
			}
		} elseif ( is_month() ) {
			$context_key = "date:month:{$year}:{$month}";
			$canonical   = (string) get_month_link( (int) $year, (int) $month );
			$year_link   = (string) get_year_link( (int) $year );
			$month_label = (string) date_i18n( 'F Y', mktime( 0, 0, 0, (int) $month, 1, (int) $year ) );

			$items[] = $this->make_item( $year, $year_link );

			if ( $this->include_current() ) {
				$items[] = $this->make_item( $month_label, $canonical, true );
			}
		} else {
			// Day archive.
			$context_key = "date:day:{$year}:{$month}:{$day}";
			$canonical   = (string) get_day_link( (int) $year, (int) $month, (int) $day );
			$year_link   = (string) get_year_link( (int) $year );
			$month_link  = (string) get_month_link( (int) $year, (int) $month );
			$month_label = (string) date_i18n( 'F Y', mktime( 0, 0, 0, (int) $month, 1, (int) $year ) );
			$day_format  = (string) get_option( 'date_format', 'Y-m-d' );
			$day_label   = (string) date_i18n( $day_format, mktime( 0, 0, 0, (int) $month, (int) $day, (int) $year ) );

			$items[] = $this->make_item( $year, $year_link );
			$items[] = $this->make_item( $month_label, $month_link );

			if ( $this->include_current() ) {
				$items[] = $this->make_item( $day_label, $canonical, true );
			}
		}

		return array(
			'context_key'   => $context_key,
			'context_type'  => 'date_archive',
			'canonical_url' => $canonical,
			'items'         => $this->dedupe_items( $items ),
		);
	}

	/**
	 * Trail for an author archive.
	 *
	 * @return array<string, mixed>|null
	 */
	private function build_author_archive_trail(): ?array {
		$user = get_queried_object();
		if ( ! $user instanceof \WP_User ) {
			return null;
		}

		$lang       = $this->language_provider->get_current_language();
		$prefix     = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_breadcrumb_author_label_{$lang}" );
		$label      = '' !== $prefix
		? rtrim( $prefix ) . ' ' . $user->display_name
		: $user->display_name;
		$author_url = (string) get_author_posts_url( $user->ID );

		$items = array();
		$this->add_home_item( $items );

		if ( $this->include_current() ) {
			$items[] = $this->make_item( $label, $author_url, true );
		}

		return array(
			'context_key'   => "author:{$user->ID}",
			'context_type'  => 'author_archive',
			'canonical_url' => $author_url,
			'items'         => $this->dedupe_items( $items ),
		);
	}

	/**
	 * Trail for a search results page.
	 *
	 * @return array<string, mixed>
	 */
	private function build_search_trail(): array {
		$query     = (string) get_search_query( false );
		$canonical = (string) get_search_link( $query );
		$lang      = $this->language_provider->get_current_language();
		$base      = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_breadcrumb_search_label_{$lang}" );

		if ( '' !== $base ) {
			$label = '' !== $query ? $base . ': ' . $query : $base;
		} elseif ( '' !== $query ) {
			/* translators: %s: search query string. */
			$label = sprintf( __( 'Search: %s', 'presswow-seo' ), $query );
		} else {
			$label = __( 'Search results', 'presswow-seo' );
		}

		$items = array();
		$this->add_home_item( $items );

		if ( $this->include_current() ) {
			$items[] = $this->make_item( $label, $canonical, true );
		}

		return array(
			'context_key'   => 'search:' . rawurlencode( $query ),
			'context_type'  => 'search',
			'canonical_url' => $canonical,
			'items'         => $this->dedupe_items( $items ),
		);
	}

	/**
	 * Trail for a 404 page.
	 *
	 * @return array<string, mixed>
	 */
	private function build_404_trail(): array {
		$lang  = $this->language_provider->get_current_language();
		$label = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_breadcrumb_404_label_{$lang}" );
		if ( '' === $label ) {
			$label = __( '404 Not Found', 'presswow-seo' );
		}

		$items = array();
		$this->add_home_item( $items );

		if ( $this->include_current() ) {
			$items[] = $this->make_item( $label, '', true );
		}

		return array(
			'context_key'   => '404',
			'context_type'  => '404',
			'canonical_url' => '',
			'items'         => $this->dedupe_items( $items ),
		);
	}

	// -------------------------------------------------------------------------
	// Item assembly helpers.
	// -------------------------------------------------------------------------

	/**
	 * Append the home item to the items list.
	 *
	 * When $is_current is true the home item IS the current context (front page),
	 * so it is always added regardless of the show_home setting.
	 *
	 * @param array<int, array<string, mixed>> $items      Items list (passed by reference).
	 * @param bool                             $is_current Whether home is the current crumb.
	 * @return void
	 */
	private function add_home_item( array &$items, bool $is_current = false ): void {
		if ( ! $is_current && ! $this->show_home() ) {
			return;
		}

		$crumb   = $this->get_home_crumb();
		$items[] = $this->make_item( $crumb['label'], $crumb['url'], $is_current );
	}

	/**
	 * Append date-level items for a post.
	 *
	 * Adds year, month, and/or day links as configured for the post type.
	 *
	 * @param array<int, array<string, mixed>> $items     Items list (passed by reference).
	 * @param \WP_Post                         $post      Post object.
	 * @param string                           $post_type Post type slug.
	 * @return void
	 */
	private function add_date_items( array &$items, \WP_Post $post, string $post_type ): void {
		$levels = $this->get_date_levels_for_type( $post_type );
		if ( empty( $levels ) ) {
			return;
		}

		$year  = (string) get_the_date( 'Y', $post );
		$month = (string) get_the_date( 'm', $post );
		$day   = (string) get_the_date( 'd', $post );

		if ( in_array( 'year', $levels, true ) ) {
			$items[] = $this->make_item( $year, (string) get_year_link( (int) $year ) );
		}

		if ( in_array( 'month', $levels, true ) ) {
			$month_label = (string) date_i18n( 'F Y', mktime( 0, 0, 0, (int) $month, 1, (int) $year ) );
			$items[]     = $this->make_item( $month_label, (string) get_month_link( (int) $year, (int) $month ) );
		}

		if ( in_array( 'day', $levels, true ) ) {
			$day_format = (string) get_option( 'date_format', 'Y-m-d' );
			$day_label  = (string) date_i18n( $day_format, mktime( 0, 0, 0, (int) $month, (int) $day, (int) $year ) );
			$items[]    = $this->make_item( $day_label, (string) get_day_link( (int) $year, (int) $month, (int) $day ) );
		}
	}

	/**
	 * Append taxonomy term path items for a post.
	 *
	 * Uses the first enabled taxonomy for the post type. The primary term is
	 * chosen by: (1) primary-term meta, (2) deepest hierarchical term,
	 * (3) first term by stable term_id ordering. Ancestor terms are prepended
	 * for hierarchical taxonomies.
	 *
	 * @param array<int, array<string, mixed>> $items     Items list (passed by reference).
	 * @param int                              $post_id   Post ID.
	 * @param string                           $post_type Post type slug.
	 * @return void
	 */
	private function add_taxonomy_items( array &$items, int $post_id, string $post_type ): void {
		$taxonomies = $this->get_taxonomies_for_type( $post_type );
		if ( empty( $taxonomies ) ) {
			return;
		}

		$taxonomy = $taxonomies[0];
		$term     = $this->get_primary_term( $post_id, $taxonomy );

		if ( null === $term ) {
			return;
		}

		// Ancestor chain for hierarchical taxonomies (root → immediate parent).
		$tax_obj = get_taxonomy( $taxonomy );
		if ( $tax_obj && $tax_obj->hierarchical && $term->parent > 0 ) {
			$ancestors = array_reverse( get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) );
			foreach ( $ancestors as $ancestor_id ) {
				$ancestor = get_term( $ancestor_id, $taxonomy );
				if ( ! $ancestor instanceof \WP_Term ) {
					continue;
				}
				$items[] = $this->make_item( $ancestor->name, $this->get_exact_term_url( $ancestor->term_id, $taxonomy ) );
			}
		}

		$items[] = $this->make_item( $term->name, $this->get_exact_term_url( $term->term_id, $taxonomy ) );
	}

	/**
	 * Create a normalized breadcrumb item array.
	 *
	 * @param string $label      Display label.
	 * @param string $url        Absolute URL (empty string for non-link items).
	 * @param bool   $is_current Whether this item represents the current page.
	 * @return array<string, mixed>
	 */
	private function make_item( string $label, string $url, bool $is_current = false ): array {
		return array(
			'label'      => html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'url'        => $url,
			'is_current' => $is_current,
			'is_link'    => '' !== $url && ! $is_current,
		);
	}

	/**
	 * Remove duplicate adjacent items (same URL or same label back-to-back).
	 *
	 * @param array<int, array<string, mixed>> $items Items list.
	 * @return array<int, array<string, mixed>>
	 */
	private function dedupe_items( array $items ): array {
		$result     = array();
		$last_url   = null;
		$last_label = null;

		foreach ( $items as $item ) {
			// Never skip the current item — it must always be present in the trail.
			if ( ! $item['is_current'] ) {
				if ( '' !== $item['url'] && $item['url'] === $last_url ) {
					continue;
				}
				if ( '' !== $item['label'] && $item['label'] === $last_label ) {
					continue;
				}
			}

			$result[]   = $item;
			$last_url   = $item['url'];
			$last_label = $item['label'];
		}

		return $result;
	}

	// -------------------------------------------------------------------------
	// Term resolution helpers.
	// -------------------------------------------------------------------------

	/**
	 * Get the primary term for a post within a taxonomy.
	 *
	 * Selection order:
	 * 1. Primary term from post meta (_pwseo_primary_{taxonomy}).
	 * 2. Deepest term for hierarchical taxonomies.
	 * 3. First term by stable term_id ordering.
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return \WP_Term|null
	 */
	private function get_primary_term( int $post_id, string $taxonomy ): ?\WP_Term {
		// 1. Explicit primary term from post meta.
		$primary_id = (int) get_post_meta( $post_id, "_pwseo_primary_{$taxonomy}", true );
		if ( $primary_id > 0 ) {
			$term = get_term( $primary_id, $taxonomy );
			if ( $term instanceof \WP_Term ) {
				return $term;
			}
		}

		$terms = get_the_terms( $post_id, $taxonomy );
		if ( ! is_array( $terms ) || empty( $terms ) ) {
			return null;
		}

		// 2. Deepest term for hierarchical taxonomies.
		$tax_obj = get_taxonomy( $taxonomy );
		if ( $tax_obj && $tax_obj->hierarchical ) {
			return $this->get_deepest_term( $terms, $taxonomy );
		}

		// 3. First by stable term_id.
		usort( $terms, static fn( \WP_Term $a, \WP_Term $b ) => $a->term_id <=> $b->term_id );

		return $terms[0];
	}

	/**
	 * Return the deepest term in the hierarchy; break ties by lowest term_id.
	 *
	 * @param array<\WP_Term> $terms    Terms to compare.
	 * @param string          $taxonomy Taxonomy slug (used for depth traversal).
	 * @return \WP_Term
	 */
	private function get_deepest_term( array $terms, string $taxonomy ): \WP_Term {
		$deepest   = $terms[0];
		$max_depth = $this->get_term_depth( $deepest, $taxonomy );

		foreach ( $terms as $term ) {
			$depth = $this->get_term_depth( $term, $taxonomy );
			if ( $depth > $max_depth || ( $depth === $max_depth && $term->term_id < $deepest->term_id ) ) {
				$deepest   = $term;
				$max_depth = $depth;
			}
		}

		return $deepest;
	}

	/**
	 * Count the depth of a term in its hierarchy (root terms = 0).
	 *
	 * @param \WP_Term $term     Term to evaluate.
	 * @param string   $taxonomy Taxonomy slug.
	 * @return int
	 */
	private function get_term_depth( \WP_Term $term, string $taxonomy ): int {
		$depth   = 0;
		$parent  = $term->parent;
		$visited = array( $term->term_id => true );

		while ( $parent > 0 ) {
			if ( isset( $visited[ $parent ] ) ) {
				break; // Circular reference — stop traversal.
			}
			++$depth;
			$parent_term = get_term( $parent, $taxonomy );
			if ( ! $parent_term instanceof \WP_Term ) {
				break;
			}
			$visited[ $parent ] = true;
			$parent             = $parent_term->parent;
		}

		return $depth;
	}

	// -------------------------------------------------------------------------
	// Settings readers.
	// -------------------------------------------------------------------------

	/**
	 * Whether to prepend the home link.
	 *
	 * @return bool
	 */
	private function show_home(): bool {
		return \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_breadcrumb_show_home', true );
	}

	/**
	 * Whether to include the current page as the last item.
	 *
	 * Returns the per-render override when set, otherwise reads the global option.
	 *
	 * @return bool
	 */
	private function include_current(): bool {
		if ( null !== $this->include_current_override ) {
			return $this->include_current_override;
		}

		return \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_breadcrumb_include_current', true );
	}

	/**
	 * Get the enabled date breadcrumb levels for a post type.
	 *
	 * @param string $post_type Post type slug.
	 * @return array<string> Subset of ['year', 'month', 'day'].
	 */
	private function get_date_levels_for_type( string $post_type ): array {
		$value = \PressWOW\SEO\Options\Settings_Repository::shared()->array( "pwseo_breadcrumb_date_levels_{$post_type}" );

		return array_values( array_filter( $value, 'is_string' ) );
	}

	/**
	 * Get the enabled taxonomy slugs for a post type's breadcrumb trail.
	 *
	 * @param string $post_type Post type slug.
	 * @return array<string>
	 */
	private function get_taxonomies_for_type( string $post_type ): array {
		$value = \PressWOW\SEO\Options\Settings_Repository::shared()->array( "pwseo_breadcrumb_taxonomies_{$post_type}" );

		return array_values( array_filter( $value, 'is_string' ) );
	}

	/**
	 * Get the configured root page ID for a non-post post type.
	 *
	 * @param string $post_type Post type slug.
	 * @return int Page ID, or 0 when not configured.
	 */
	private function get_root_page_id( string $post_type ): int {
		return \PressWOW\SEO\Options\Settings_Repository::shared()->int( "pwseo_breadcrumb_root_page_{$post_type}" );
	}

	/**
	 * Get the ID of the static posts page used as the 'post' type root.
	 *
	 * Returns 0 when WordPress is not set to a static front page, when no
	 * posts page is configured, or when the posts page is also the front page.
	 *
	 * @return int
	 */
	private function get_posts_page_id(): int {
		if ( 'page' !== get_option( 'show_on_front' ) ) {
			return 0;
		}

		$id = (int) get_option( 'page_for_posts' );
		if ( $id <= 0 ) {
			return 0;
		}

		// Guard: posts page must not be the same as the static front page.
		if ( (int) get_option( 'page_on_front' ) === $id ) {
			return 0;
		}

		return $id;
	}

	/**
	 * Whether a post type has an archive.
	 *
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	private function post_type_has_archive( string $post_type ): bool {
		$pt_obj = get_post_type_object( $post_type );
		return $pt_obj && ! empty( $pt_obj->has_archive );
	}
}
