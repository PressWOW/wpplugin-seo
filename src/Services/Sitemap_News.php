<?php
/**
 * News sitemap service.
 *
 * Handles the standalone /news-sitemap.xml endpoint: registers rewrite rules,
 * queries recent NewsArticle posts, renders the XML, and adds the sitemap
 * URL to robots.txt.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Generates a Google News compatible XML sitemap.
 */
class Sitemap_News {
	/**
	 * Shared public-route delivery policy.
	 */
	private Public_Route $public_route;

	/**
	 * Maximum number of entries Google News accepts.
	 *
	 * @var int
	 */
	private const MAX_ENTRIES = 1000;

	/**
	 * Only posts published within this many hours are included.
	 *
	 * @var int
	 */
	private const NEWS_WINDOW_HOURS = 48;

	/**
	 * Constructor.
	 *
	 * @param Language_Provider_Interface $language_provider Language provider for publication language.
	 * @param Indexability_Policy         $indexability_policy Shared indexability policy.
	 */
	public function __construct(
		private Language_Provider_Interface $language_provider,
		private Indexability_Policy $indexability_policy,
	) {
		$this->public_route = new Public_Route( 'pwseo_news_sitemap', array( '1' ) );
	}

	/**
	 * Register WordPress hooks for rewrite rules, template redirect, and robots.txt.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_rewrite_rules' ) );
		$this->public_route->register_renderer( array( $this, 'render' ) );
		add_filter( 'robots_txt', array( $this, 'add_to_robots_txt' ), 10, 2 );
	}

	/**
	 * Register the rewrite tag and rule for /news-sitemap.xml.
	 *
	 * @return void
	 */
	public function register_rewrite_rules(): void {
		add_rewrite_tag( '%pwseo_news_sitemap%', '([0-9]+)' );
		add_rewrite_rule(
			'^news-sitemap\.xml$',
			'index.php?pwseo_news_sitemap=1',
			'top'
		);
	}

	/**
	 * Intercept the request on template_redirect and render the news sitemap XML.
	 *
	 * Sets a 404 status and returns early if no NewsArticle post types are
	 * configured or no recent posts exist.
	 *
	 * @return void
	 */
	public function render(): void {
		$sitemap_requested = (int) get_query_var( 'pwseo_news_sitemap', 0 );

		if ( 1 !== $sitemap_requested ) {
			return;
		}

		$news_post_types = $this->get_news_post_types();

		if ( empty( $news_post_types ) ) {
			$this->set_404();
			return;
		}

		$posts = $this->query_recent_posts( $news_post_types, self::MAX_ENTRIES );

		if ( empty( $posts ) ) {
			$this->set_404();
			return;
		}

		$this->send_xml( $posts );
	}

	/**
	 * Find post types that have the NewsArticle schema type configured.
	 *
	 * Uses the same default logic as schema-article: `post` defaults to
	 * `BlogPosting`, all others default to `none`.
	 *
	 * @return array<int, string> Post type slugs with NewsArticle schema.
	 */
	public function get_news_post_types(): array {
		$public_types    = get_post_types( array( 'public' => true ), 'names' );
		$news_post_types = array();

		foreach ( $public_types as $type ) {
			if ( 'attachment' === $type ) {
				continue;
			}

			$default      = 'post' === $type ? 'BlogPosting' : 'none';
			$article_type = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_article_{$type}", $default );

			if ( 'NewsArticle' === $article_type ) {
				$news_post_types[] = $type;
			}
		}

		return $news_post_types;
	}

	/**
	 * Append the news sitemap URL to robots.txt output.
	 *
	 * Only adds the line when the site is public and at least one recent,
	 * published, indexable NewsArticle post can be rendered.
	 *
	 * @param mixed $output    The existing robots.txt content.
	 * @param mixed $is_public Whether the site is public (not discouraged from indexing).
	 * @return string Modified robots.txt content.
	 */
	public function add_to_robots_txt( mixed $output, mixed $is_public ): string {
		$output = is_string( $output ) ? $output : '';

		if ( ! filter_var( $is_public, FILTER_VALIDATE_BOOLEAN ) ) {
			return $output;
		}

		$news_post_types = $this->get_news_post_types();

		if ( empty( $news_post_types ) ) {
			return $output;
		}

		$posts = $this->query_recent_posts( $news_post_types, 1 );

		if ( empty( $posts ) ) {
			return $output;
		}

		$sitemap_url = home_url( '/news-sitemap.xml' );
		$output     .= "\nSitemap: " . esc_url( $sitemap_url ) . "\n";

		return $output;
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Query recent posts of the given types published within the news window.
	 *
	 * Excludes noindex posts and caps results at MAX_ENTRIES.
	 *
	 * @param array<int, string> $post_types Post type slugs to query.
	 * @param int                $limit      Maximum number of eligible posts to return.
	 * @return array<int, \WP_Post> Recent posts.
	 */
	private function query_recent_posts( array $post_types, int $limit = self::MAX_ENTRIES ): array {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::NEWS_WINDOW_HOURS * HOUR_IN_SECONDS ) );
		$limit  = max( 1, min( $limit, self::MAX_ENTRIES ) );

		$posts = array();

		foreach ( $post_types as $post_type ) {
			$args = array(
				'post_type'      => $post_type,
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'date_query'     => array(
					array(
						'after'     => $cutoff,
						'inclusive' => true,
						'column'    => 'post_date_gmt',
					),
				),
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					$this->indexability_policy->get_sitemap_meta_query( $post_type ),
				),
				'no_found_rows'  => true,
			);

			$query = new \WP_Query( $args );

			foreach ( $query->posts as $post ) {
				if ( $post instanceof \WP_Post ) {
					$posts[] = $post;
				}
			}
		}

		usort( $posts, static fn ( \WP_Post $left, \WP_Post $right ): int => strcmp( $right->post_date_gmt, $left->post_date_gmt ) );

		return array_slice( $posts, 0, $limit );
	}

	/**
	 * Send the XML response and terminate.
	 *
	 * @param array<int, \WP_Post> $posts Posts to include in the sitemap.
	 * @return void
	 */
	private function send_xml( array $posts ): void {
		// Clear any buffered output before sending XML headers.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow' );

		$name_custom      = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_sitemap_news_name_custom' );
		$publication_name = $name_custom ? \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_sitemap_news_name' ) : '';

		if ( '' === $publication_name ) {
			$publication_name = get_bloginfo( 'name' );
		}

		$language = $this->resolve_language();

		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
		echo '        xmlns:news="http://www.google.com/schemas/sitemap-news/0.9">' . "\n";

		foreach ( $posts as $post ) {
			$this->render_url_entry( $post, $publication_name, $language );
		}

		echo '</urlset>' . "\n";

		exit;
	}

	/**
	 * Render a single <url> entry for a post.
	 *
	 * @param \WP_Post $post             The post object.
	 * @param string   $publication_name The news publication name.
	 * @param string   $language         The publication language code.
	 * @return void
	 */
	private function render_url_entry( \WP_Post $post, string $publication_name, string $language ): void {
		$permalink = get_permalink( $post );

		$datetime = get_post_datetime( $post, 'date', 'gmt' );

		if ( false === $datetime ) {
			return;
		}

		$publication_date = $datetime->format( DATE_W3C );
		$title            = get_the_title( $post );

		echo "\t<url>\n";
		echo "\t\t<loc>" . esc_url( $permalink ) . "</loc>\n";
		echo "\t\t<news:news>\n";
		echo "\t\t\t<news:publication>\n";
		echo "\t\t\t\t<news:name>" . esc_xml( $publication_name ) . "</news:name>\n";
		echo "\t\t\t\t<news:language>" . esc_xml( $language ) . "</news:language>\n";
		echo "\t\t\t</news:publication>\n";
		echo "\t\t\t<news:publication_date>" . esc_xml( $publication_date ) . "</news:publication_date>\n";
		echo "\t\t\t<news:title>" . esc_xml( $title ) . "</news:title>\n";
		echo "\t\t</news:news>\n";
		echo "\t</url>\n";
	}

	/**
	 * Resolve the publication language code.
	 *
	 * Uses the language provider first; falls back to extracting the
	 * primary subtag from get_bloginfo('language') (e.g. "en-US" -> "en").
	 *
	 * @return string ISO 639 language code.
	 */
	private function resolve_language(): string {
		$language = $this->language_provider->get_current_language();

		if ( '' !== $language ) {
			return $language;
		}

		$blog_language = get_bloginfo( 'language' );
		$parts         = explode( '-', $blog_language );

		return $parts[0];
	}

	/**
	 * Set the global WP_Query to 404 and send a 404 status header.
	 *
	 * @return void
	 */
	private function set_404(): void {
		global $wp_query;

		$wp_query->set_404();
		status_header( 404 );
	}
}
