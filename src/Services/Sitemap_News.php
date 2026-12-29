<?php
/**
 * News sitemap service.
 *
 * Handles the standalone /news-sitemap.xml endpoint.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Features\Settings_UI;
use PressWOW\SEO\Options\Settings_Repository;

/**
 * Generates a Google News compatible XML sitemap.
 */
class Sitemap_News extends Sitemap_Xml_Endpoint {

	private const MAX_ENTRIES = 1000;

	private const NEWS_WINDOW_HOURS = 48;

	public function __construct(
		private Language_Provider_Interface $language_provider,
		Indexability_Policy $indexability_policy,
	) {
		parent::__construct( $indexability_policy, 'pwseo_news_sitemap', '^news-sitemap\.xml$', '/news-sitemap.xml' );
	}

	public function render(): void {
		if ( ! $this->is_requested() ) {
			return;
		}

		$news_post_types = self::get_news_post_types();
		$posts           = empty( $news_post_types ) ? array() : $this->query_recent_posts( $news_post_types, self::MAX_ENTRIES );

		if ( empty( $posts ) ) {
			$this->set_404();
			return;
		}

		$settings         = Settings_Repository::shared();
		$publication_name = $settings->bool( 'pwseo_sitemap_news_name_custom' )
		? $settings->string( 'pwseo_sitemap_news_name' )
		: '';

		if ( '' === $publication_name ) {
			$publication_name = get_bloginfo( 'name' );
		}

		$language = $this->resolve_language();

		$this->output_xml(
			'news',
			'http://www.google.com/schemas/sitemap-news/0.9',
			function () use ( $posts, $publication_name, $language ): void {
				foreach ( $posts as $post ) {
					$this->render_url_entry( $post, $publication_name, $language );
				}
			}
		);
	}

	/**
	 * Find post types that have the NewsArticle schema type configured.
	 *
	 * @return array<int, string> Post type slugs with NewsArticle schema.
	 */
	public static function get_news_post_types(): array {
		$settings        = Settings_Repository::shared();
		$news_post_types = array();

		foreach ( Settings_UI::public_content_post_types( 'names' ) as $type ) {
			$type    = (string) $type;
			$default = 'post' === $type ? 'BlogPosting' : 'none';

			if ( 'NewsArticle' === $settings->string( "pwseo_schema_article_{$type}", $default ) ) {
				$news_post_types[] = $type;
			}
		}

		return $news_post_types;
	}

	protected function has_entries(): bool {
		$news_post_types = self::get_news_post_types();

		return ! empty( $news_post_types ) && ! empty( $this->query_recent_posts( $news_post_types, 1 ) );
	}

	/**
	 * Query recent posts of the given types published within the news window.
	 *
	 * @param array<int, string> $post_types Post type slugs to query.
	 * @param int                $limit      Maximum number of eligible posts to return.
	 * @return array<int, \WP_Post> Recent posts.
	 */
	private function query_recent_posts( array $post_types, int $limit = self::MAX_ENTRIES ): array {
		if ( empty( $post_types ) ) {
			return array();
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::NEWS_WINDOW_HOURS * HOUR_IN_SECONDS ) );
		$limit  = max( 1, min( $limit, self::MAX_ENTRIES ) );

		// Group post types that share the same default indexability into a single WP_Query.
		$groups = array();
		foreach ( $post_types as $post_type ) {
			$key              = $this->indexability_policy->is_post_type_indexable( $post_type ) ? 1 : 0;
			$groups[ $key ][] = $post_type;
		}

		$posts = array();
		foreach ( $groups as $group_types ) {
			$query = new \WP_Query(
				array(
					'post_type'              => $group_types,
					'post_status'            => 'publish',
					'posts_per_page'         => $limit,
					'orderby'                => 'date',
					'order'                  => 'DESC',
					'date_query'             => array(
						array(
							'after'     => $cutoff,
							'inclusive' => true,
							'column'    => 'post_date_gmt',
						),
					),
					'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						$this->indexability_policy->get_sitemap_meta_query( $group_types[0] ),
					),
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'update_post_meta_cache' => false,
				)
			);

			foreach ( $query->posts as $post ) {
				if ( $post instanceof \WP_Post ) {
					$posts[] = $post;
				}
			}

			if ( 1 === $limit && ! empty( $posts ) ) {
				break;
			}
		}

		if ( count( $groups ) > 1 ) {
			usort( $posts, static fn ( \WP_Post $left, \WP_Post $right ): int => strcmp( $right->post_date_gmt, $left->post_date_gmt ) );
		}

		return array_slice( $posts, 0, $limit );
	}

	private function render_url_entry( \WP_Post $post, string $publication_name, string $language ): void {
		$datetime = get_post_datetime( $post, 'date', 'gmt' );
		if ( false === $datetime ) {
			return;
		}

		echo "\t<url>\n";
		echo "\t\t<loc>" . esc_url( (string) get_permalink( $post ) ) . "</loc>\n";
		echo "\t\t<news:news>\n";
		echo "\t\t\t<news:publication>\n";
		echo "\t\t\t\t<news:name>" . esc_xml( $publication_name ) . "</news:name>\n";
		echo "\t\t\t\t<news:language>" . esc_xml( $language ) . "</news:language>\n";
		echo "\t\t\t</news:publication>\n";
		echo "\t\t\t<news:publication_date>" . esc_xml( $datetime->format( DATE_W3C ) ) . "</news:publication_date>\n";
		echo "\t\t\t<news:title>" . esc_xml( get_the_title( $post ) ) . "</news:title>\n";
		echo "\t\t</news:news>\n";
		echo "\t</url>\n";
	}

	private function resolve_language(): string {
		$language = $this->language_provider->get_current_language();
		if ( '' !== $language ) {
			return $language;
		}

		return explode( '-', get_bloginfo( 'language' ) )[0];
	}
}
