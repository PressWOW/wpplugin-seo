<?php
/**
 * Request-scoped schema context.
 *
 * @package PressWOW\SEO\Schema
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Schema;

use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Immutable snapshot of the current request used by graph node providers.
 *
 * Built once per page render so every provider derives `@id` values, the
 * canonical URL, and the language from a single consistent source instead of
 * re-evaluating WordPress conditionals independently.
 */
final class Schema_Context {

	/**
	 * Constructor.
	 *
	 * @param Language_Provider_Interface $language_provider Language provider.
	 * @param array<string, bool>         $flags             Page-type flags.
	 * @param \WP_Post|null               $post              Queried post.
	 * @param \WP_User|null               $author            Queried author.
	 * @param \WP_Term|null               $term              Queried term.
	 * @param string                      $post_type         Queried post type.
	 * @param string                      $canonical_url     Canonical URL of the current page (paging-aware).
	 * @param string                      $home_url          Site home URL.
	 * @param int                         $page_number       Current pagination page (1-based).
	 * @param string                      $locale            BCP-47 locale, e.g. 'en-US'.
	 * @param Singular_Schema_Snapshot|null $singular_snapshot Shared singular input.
	 */
	private function __construct(
		private Language_Provider_Interface $language_provider,
		private array $flags,
		private ?\WP_Post $post,
		private ?\WP_User $author,
		private ?\WP_Term $term,
		private string $post_type,
		private string $canonical_url,
		private string $home_url,
		private int $page_number,
		private string $locale,
		private ?Singular_Schema_Snapshot $singular_snapshot,
	) {}

	/**
	 * Build the context for the current WordPress request.
	 *
	 * @param Language_Provider_Interface $language_provider Language provider.
	 * @return self
	 */
	public static function for_current_request( Language_Provider_Interface $language_provider ): self {
		$home_url = home_url( '/' );

		$flags = array(
			'front_page'        => is_front_page(),
			'singular'          => is_singular(),
			'home'              => is_home(),
			'archive'           => is_archive(),
			'author'            => is_author(),
			'post_type_archive' => is_post_type_archive(),
			'tax'               => is_category() || is_tag() || is_tax(),
			'date'              => is_date(),
			'search'            => is_search(),
			'not_found'         => is_404(),
		);

		$post   = null;
		$author = null;
		$term   = null;

		if ( $flags['singular'] ) {
			$queried       = get_queried_object();
			$fallback_post = get_post();
			$post          = $queried instanceof \WP_Post ? $queried : ( $fallback_post instanceof \WP_Post ? $fallback_post : null );
		} elseif ( $flags['author'] ) {
			$queried = get_queried_object();
			$author  = $queried instanceof \WP_User ? $queried : null;
		} elseif ( $flags['tax'] ) {
			$queried = get_queried_object();
			$term    = $queried instanceof \WP_Term ? $queried : null;
		}

		$post_type = '';
		if ( null !== $post ) {
			$post_type = (string) get_post_type( $post );
		} elseif ( $flags['post_type_archive'] ) {
			$queried   = get_queried_object();
			$post_type = $queried instanceof \WP_Post_Type ? $queried->name : '';
		}

		$singular_snapshot = null !== $post ? Singular_Schema_Snapshot::for_post( $post ) : null;
		$page_number       = self::resolve_page_number();
		$canonical_url     = self::resolve_canonical_url( $flags, $singular_snapshot, $author, $term, $home_url, $page_number );
		$locale            = str_replace( '_', '-', get_locale() );

		return new self(
			$language_provider,
			$flags,
			$post,
			$author,
			$term,
			$post_type,
			$canonical_url,
			$home_url,
			$page_number,
			$locale,
			$singular_snapshot
		);
	}

	/**
	 * Resolve the current pagination page (1-based).
	 *
	 * @return int
	 */
	private static function resolve_page_number(): int {
		$paged = (int) get_query_var( 'paged' );
		$page  = (int) get_query_var( 'page' );

		return max( 1, $paged, $page );
	}

	/**
	 * Resolve the canonical URL for the current page, honouring pagination.
	 *
	 * @param array<string, bool> $flags       Page-type flags.
	 * @param Singular_Schema_Snapshot|null $singular_snapshot Singular post input.
	 * @param \WP_User|null       $author      Queried author.
	 * @param \WP_Term|null       $term        Queried term.
	 * @param string              $home_url    Site home URL.
	 * @param int                 $page_number Current pagination page.
	 * @return string
	 */
	private static function resolve_canonical_url(
		array $flags,
		?Singular_Schema_Snapshot $singular_snapshot,
		?\WP_User $author,
		?\WP_Term $term,
		string $home_url,
		int $page_number
	): string {
		$base = $home_url;

		if ( $flags['front_page'] ) {
			$base = $home_url;
		} elseif ( $flags['singular'] && null !== $singular_snapshot ) {
			$permalink = $singular_snapshot->get_permalink();
			$base      = false !== $permalink && '' !== $permalink ? $permalink : $home_url;
		} elseif ( $flags['home'] ) {
			$posts_page = (int) get_option( 'page_for_posts' );
			if ( $posts_page > 0 ) {
				$permalink = get_permalink( $posts_page );
				$base      = false !== $permalink ? $permalink : $home_url;
			}
		} elseif ( $flags['post_type_archive'] ) {
			$queried = get_queried_object();
			if ( $queried instanceof \WP_Post_Type ) {
				$link = get_post_type_archive_link( $queried->name );
				$base = false !== $link ? $link : $home_url;
			}
		} elseif ( $flags['tax'] && null !== $term ) {
			$link = get_term_link( $term );
			$base = is_wp_error( $link ) ? $home_url : $link;
		} elseif ( $flags['author'] && null !== $author ) {
			$base = get_author_posts_url( $author->ID );
		} elseif ( $flags['date'] ) {
			if ( is_day() ) {
				$base = get_day_link( (int) get_query_var( 'year' ), (int) get_query_var( 'monthnum' ), (int) get_query_var( 'day' ) );
			} elseif ( is_month() ) {
				$base = get_month_link( (int) get_query_var( 'year' ), (int) get_query_var( 'monthnum' ) );
			} else {
				$base = get_year_link( (int) get_query_var( 'year' ) );
			}
		} elseif ( $flags['search'] ) {
			$base = get_search_link();
		}

		if ( $page_number > 1 ) {
			$paged_link = get_pagenum_link( $page_number, false );
			if ( '' !== $paged_link ) {
				return $paged_link;
			}
		}

		return $base;
	}

	/**
	 * Whether the flag is set.
	 *
	 * @param string $flag Flag key.
	 * @return bool
	 */
	private function flag( string $flag ): bool {
		return ! empty( $this->flags[ $flag ] );
	}

	/** @return bool Whether this is the site front page. */
	public function is_front_page(): bool {
		return $this->flag( 'front_page' );
	}

	/** @return bool Whether this is a singular post/page. */
	public function is_singular(): bool {
		return $this->flag( 'singular' );
	}

	/** @return bool Whether this is the blog posts index. */
	public function is_home(): bool {
		return $this->flag( 'home' );
	}

	/** @return bool Whether this is any archive. */
	public function is_archive(): bool {
		return $this->flag( 'archive' );
	}

	/** @return bool Whether this is an author archive. */
	public function is_author(): bool {
		return $this->flag( 'author' );
	}

	/** @return bool Whether this is a post-type archive. */
	public function is_post_type_archive(): bool {
		return $this->flag( 'post_type_archive' );
	}

	/** @return bool Whether this is a taxonomy/category/tag archive. */
	public function is_tax(): bool {
		return $this->flag( 'tax' );
	}

	/** @return bool Whether this is a date archive. */
	public function is_date(): bool {
		return $this->flag( 'date' );
	}

	/** @return bool Whether this is a search results page. */
	public function is_search(): bool {
		return $this->flag( 'search' );
	}

	/** @return bool Whether this is a 404 page. */
	public function is_404(): bool {
		return $this->flag( 'not_found' );
	}

	/** @return bool Whether this is a paginated (page 2+) view. */
	public function is_paged(): bool {
		return $this->page_number > 1;
	}

	/** @return int Current pagination page (1-based). */
	public function get_page_number(): int {
		return $this->page_number;
	}

	/** @return \WP_Post|null Queried post, when singular. */
	public function get_post(): ?\WP_Post {
		return $this->post;
	}

	/** @return Singular_Schema_Snapshot|null Shared singular input, or null outside singular requests. */
	public function get_singular_snapshot(): ?Singular_Schema_Snapshot {
		return $this->singular_snapshot;
	}

	/** @return \WP_User|null Queried author, when on an author archive. */
	public function get_author(): ?\WP_User {
		return $this->author;
	}

	/** @return \WP_Term|null Queried term, when on a taxonomy archive. */
	public function get_term(): ?\WP_Term {
		return $this->term;
	}

	/** @return string Queried post type, or empty string. */
	public function get_post_type(): string {
		return $this->post_type;
	}

	/** @return string Canonical URL of the current page (paging-aware). */
	public function get_canonical_url(): string {
		return $this->canonical_url;
	}

	/** @return string Site home URL. */
	public function get_home_url(): string {
		return $this->home_url;
	}

	/** @return string Current language slug, e.g. 'en'. */
	public function get_language(): string {
		return $this->language_provider->get_current_language();
	}

	/** @return string BCP-47 locale for the current request, e.g. 'en-US'. */
	public function get_locale(): string {
		return $this->locale;
	}

	/** @return Language_Provider_Interface The language provider. */
	public function get_language_provider(): Language_Provider_Interface {
		return $this->language_provider;
	}
}
