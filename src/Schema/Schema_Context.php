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
 */
final class Schema_Context {

	private ?string $language                                      = null;
	private ?Translation_Relationship_Builder $translation_builder = null;

	/** @param array<string, bool> $flags */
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

	public static function for_current_request( Language_Provider_Interface $language_provider ): self {
		$home_url = home_url( '/' );
		$flags    = array(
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

		$queried = get_queried_object();
		$post    = null;
		$author  = null;
		$term    = null;

		if ( $flags['singular'] ) {
			$fallback = get_post();
			$post     = $queried instanceof \WP_Post ? $queried : ( $fallback instanceof \WP_Post ? $fallback : null );
		} elseif ( $flags['author'] ) {
			$author = $queried instanceof \WP_User ? $queried : null;
		} elseif ( $flags['tax'] ) {
			$term = $queried instanceof \WP_Term ? $queried : null;
		}

		$post_type = '';
		if ( null !== $post ) {
			$post_type = (string) get_post_type( $post );
		} elseif ( $flags['post_type_archive'] && $queried instanceof \WP_Post_Type ) {
			$post_type = $queried->name;
		}

		$snapshot      = null !== $post ? Singular_Schema_Snapshot::for_post( $post ) : null;
		$page_number   = max( 1, (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ) );
		$canonical_url = self::resolve_canonical_url( $flags, $snapshot, $author, $term, $post_type, $home_url, $page_number );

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
			str_replace( '_', '-', get_locale() ),
			$snapshot
		);
	}

	/** @param array<string, bool> $flags */
	private static function resolve_canonical_url(
		array $flags,
		?Singular_Schema_Snapshot $snapshot,
		?\WP_User $author,
		?\WP_Term $term,
		string $post_type,
		string $home_url,
		int $page_number
	): string {
		$base = $home_url;

		if ( $flags['front_page'] ) {
			$base = $home_url;
		} elseif ( $flags['singular'] && null !== $snapshot ) {
			$permalink = $snapshot->get_permalink();
			$base      = false !== $permalink && '' !== $permalink ? $permalink : $home_url;
		} elseif ( $flags['home'] ) {
			$posts_page = (int) get_option( 'page_for_posts' );
			if ( $posts_page > 0 ) {
				$permalink = get_permalink( $posts_page );
				$base      = false !== $permalink ? $permalink : $home_url;
			}
		} elseif ( $flags['post_type_archive'] && '' !== $post_type ) {
			$link = get_post_type_archive_link( $post_type );
			$base = false !== $link ? $link : $home_url;
		} elseif ( $flags['tax'] && null !== $term ) {
			$link = get_term_link( $term );
			$base = is_wp_error( $link ) ? $home_url : $link;
		} elseif ( $flags['author'] && null !== $author ) {
			$base = get_author_posts_url( $author->ID );
		} elseif ( $flags['date'] ) {
			$year  = (int) get_query_var( 'year' );
			$month = (int) get_query_var( 'monthnum' );
			if ( is_day() ) {
				$base = get_day_link( $year, $month, (int) get_query_var( 'day' ) );
			} elseif ( is_month() ) {
				$base = get_month_link( $year, $month );
			} else {
				$base = get_year_link( $year );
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

	private function flag( string $flag ): bool {
		return ! empty( $this->flags[ $flag ] );
	}

	public function is_front_page(): bool {
		return $this->flag( 'front_page' );
	}

	public function is_singular(): bool {
		return $this->flag( 'singular' );
	}

	public function is_home(): bool {
		return $this->flag( 'home' );
	}

	public function is_archive(): bool {
		return $this->flag( 'archive' );
	}

	public function is_author(): bool {
		return $this->flag( 'author' );
	}

	public function is_post_type_archive(): bool {
		return $this->flag( 'post_type_archive' );
	}

	public function is_tax(): bool {
		return $this->flag( 'tax' );
	}

	public function is_date(): bool {
		return $this->flag( 'date' );
	}

	public function is_search(): bool {
		return $this->flag( 'search' );
	}

	public function is_404(): bool {
		return $this->flag( 'not_found' );
	}

	public function is_paged(): bool {
		return $this->page_number > 1;
	}

	public function get_page_number(): int {
		return $this->page_number;
	}

	public function get_post(): ?\WP_Post {
		return $this->post;
	}

	public function get_singular_snapshot(): ?Singular_Schema_Snapshot {
		return $this->singular_snapshot;
	}

	public function get_author(): ?\WP_User {
		return $this->author;
	}

	public function get_term(): ?\WP_Term {
		return $this->term;
	}

	public function get_post_type(): string {
		return $this->post_type;
	}

	public function get_canonical_url(): string {
		return $this->canonical_url;
	}

	public function get_home_url(): string {
		return $this->home_url;
	}

	public function get_language(): string {
		$this->language ??= $this->language_provider->get_current_language();

		return $this->language;
	}

	public function get_locale(): string {
		return $this->locale;
	}

	public function get_language_provider(): Language_Provider_Interface {
		return $this->language_provider;
	}

	/** @return array<string, array{'@id': string}|array<int, array{'@id': string}>> */
	public function get_translation_relationships( string $node_fragment ): array {
		if ( null === $this->post ) {
			return array();
		}

		$this->translation_builder ??= new Translation_Relationship_Builder( $this->language_provider );

		return $this->translation_builder->build_for_post( $this->post->ID, $this->post->post_type, $node_fragment );
	}
}
