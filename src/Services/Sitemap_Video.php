<?php
/**
 * Video sitemap service.
 *
 * Handles the standalone /video-sitemap.xml endpoint: registers rewrite rules,
 * queries posts with VideoObject schema data, renders the XML, and adds the
 * sitemap URL to robots.txt.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

/**
 * Generates a Google Video Sitemap compatible XML sitemap.
 */
class Sitemap_Video {
	/**
	 * Shared public-route delivery policy.
	 */
	private Public_Route $public_route;

	/**
	 * @param Indexability_Policy $indexability_policy Shared indexability policy.
	 */
	public function __construct(
		private Indexability_Policy $indexability_policy,
	) {
		$this->public_route = new Public_Route( 'pwseo_video_sitemap', array( '1' ) );
	}

	/**
	 * Maximum number of URLs per video sitemap page.
	 *
	 * @var int
	 */
	private const MAX_URLS_PER_PAGE = 2000;

	/**
	 * Number of schema-bearing candidates inspected per query.
	 *
	 * @var int
	 */
	private const CANDIDATE_BATCH_SIZE = 100;

	/**
	 * Maximum length for video descriptions.
	 *
	 * @var int
	 */
	private const MAX_DESCRIPTION_LENGTH = 2048;

	/**
	 * Transient key caching whether at least one renderable VideoObject post exists.
	 */
	public const AVAILABILITY_TRANSIENT = 'pwseo_video_sitemap_available';

	/**
	 * Register WordPress hooks for rewrite rules, template redirect, robots.txt, and cache invalidation.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_rewrite_rules' ) );
		$this->public_route->register_renderer( array( $this, 'render' ) );
		add_filter( 'robots_txt', array( $this, 'add_to_robots_txt' ), 10, 2 );

		add_action( 'added_post_meta', array( $this, 'handle_post_meta_change' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'handle_post_meta_change' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'handle_post_meta_change' ), 10, 3 );
		add_action( 'save_post', array( self::class, 'invalidate_availability_cache' ) );
		add_action( 'transition_post_status', array( self::class, 'invalidate_availability_cache' ) );
		add_action( 'delete_post', array( self::class, 'invalidate_availability_cache' ) );
		add_action( 'trashed_post', array( self::class, 'invalidate_availability_cache' ) );
		add_action( 'untrashed_post', array( self::class, 'invalidate_availability_cache' ) );
		add_action( 'added_option', array( $this, 'handle_option_change' ) );
		add_action( 'updated_option', array( $this, 'handle_option_change' ) );
		add_action( 'deleted_option', array( $this, 'handle_option_change' ) );
	}

	/**
	 * Clear the video sitemap availability cache.
	 *
	 * @return void
	 */
	public static function invalidate_availability_cache(): void {
		delete_transient( self::AVAILABILITY_TRANSIENT );
	}

	/**
	 * Invalidate availability when video schema, indexability, or thumbnail meta changes.
	 *
	 * @param mixed $meta_id  Meta ID.
	 * @param mixed $post_id  Post ID.
	 * @param mixed $meta_key Meta key.
	 * @return void
	 */
	public function handle_post_meta_change( mixed $meta_id, mixed $post_id, mixed $meta_key ): void {
		unset( $meta_id, $post_id );

		if ( in_array( $meta_key, array( '_pwseo_schema_data', '_pwseo_noindex', '_thumbnail_id' ), true ) ) {
			self::invalidate_availability_cache();
		}
	}

	/**
	 * Invalidate availability when robots indexability options change.
	 *
	 * @param mixed $option Changed option name.
	 * @return void
	 */
	public function handle_option_change( mixed $option ): void {
		if ( is_string( $option ) && str_starts_with( $option, 'pwseo_robots_' ) ) {
			self::invalidate_availability_cache();
		}
	}

	/**
	 * Register the rewrite tag and rule for /video-sitemap.xml.
	 *
	 * @return void
	 */
	public function register_rewrite_rules(): void {
		add_rewrite_tag( '%pwseo_video_sitemap%', '([0-9]+)' );
		add_rewrite_rule(
			'^video-sitemap\.xml$',
			'index.php?pwseo_video_sitemap=1',
			'top'
		);
	}

	/**
	 * Intercept the request on template_redirect and render the video sitemap XML.
	 *
	 * Sets a 404 status and returns early if no video posts are found.
	 *
	 * @return void
	 */
	public function render(): void {
		$sitemap_requested = (int) get_query_var( 'pwseo_video_sitemap', 0 );

		if ( 1 !== $sitemap_requested ) {
			return;
		}

		if ( '0' === get_transient( self::AVAILABILITY_TRANSIENT ) ) {
			$this->set_404();
			return;
		}

		$video_posts = $this->get_video_posts( self::MAX_URLS_PER_PAGE );
		set_transient( self::AVAILABILITY_TRANSIENT, empty( $video_posts ) ? '0' : '1', HOUR_IN_SECONDS );

		if ( empty( $video_posts ) ) {
			$this->set_404();
			return;
		}

		$this->send_xml( $video_posts );
	}

	/**
	 * Check whether at least one published, indexable post has a renderable VideoObject entry.
	 *
	 * @return bool
	 */
	public function has_video_posts(): bool {
		$cached = get_transient( self::AVAILABILITY_TRANSIENT );
		if ( '1' === $cached || '0' === $cached ) {
			return '1' === $cached;
		}

		$available = ! empty( $this->get_video_posts( 1 ) );
		set_transient( self::AVAILABILITY_TRANSIENT, $available ? '1' : '0', HOUR_IN_SECONDS );

		return $available;
	}

	/**
	 * Append the video sitemap URL to robots.txt output.
	 *
	 * Only adds the line when the site is public and at least one published,
	 * indexable post has a renderable VideoObject entry.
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

		if ( ! $this->has_video_posts() ) {
			return $output;
		}

		$sitemap_url = home_url( '/video-sitemap.xml' );
		$output     .= "\nSitemap: " . esc_url( $sitemap_url ) . "\n";

		return $output;
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Query schema-bearing posts and collect renderable VideoObject entries.
	 *
	 * Candidates are fetched in bounded batches so an invalid early row cannot
	 * hide a later valid entry. The caller controls whether collection stops at
	 * the first entry for availability or at the XML output maximum.
	 *
	 * @param int $limit Maximum number of renderable entries to return.
	 * @return array<int, array{post: \WP_Post, video: array<string, string>}> Video post entries.
	 */
	private function get_video_posts( int $limit = self::MAX_URLS_PER_PAGE ): array {
		$public_types = get_post_types( array( 'public' => true ), 'names' );
		$post_types   = array();

		foreach ( $public_types as $type ) {
			if ( 'attachment' === $type ) {
				continue;
			}
			$post_types[] = $type;
		}

		if ( empty( $post_types ) ) {
			return array();
		}

		$limit         = max( 1, min( $limit, self::MAX_URLS_PER_PAGE ) );
		$video_entries = array();
		$page          = 1;

		do {
			$args = array(
				'post_type'      => $post_types,
				'post_status'    => 'publish',
				'posts_per_page' => self::CANDIDATE_BATCH_SIZE,
				'paged'          => $page,
				'orderby'        => array(
					'modified' => 'DESC',
					'ID'       => 'DESC',
				),
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_pwseo_schema_data',
						'compare' => 'EXISTS',
					),
				),
				'no_found_rows'  => true,
			);

			$query = new \WP_Query( $args );

			foreach ( $query->posts as $post ) {
				if ( ! $post instanceof \WP_Post ) {
					continue;
				}
				$entry = $this->build_video_entry( $post );

				if ( null === $entry ) {
					continue;
				}

				$video_entries[] = $entry;

				if ( count( $video_entries ) >= $limit ) {
					break 2;
				}
			}

			if ( count( $query->posts ) < self::CANDIDATE_BATCH_SIZE ) {
				break;
			}

			++$page;
		} while ( true );

		return $video_entries;
	}

	/**
	 * Convert one candidate post into the exact entry accepted by the renderer.
	 *
	 * @param \WP_Post $post Candidate post.
	 * @return array{post: \WP_Post, video: array<string, string>}|null Renderable entry or null.
	 */
	private function build_video_entry( \WP_Post $post ): ?array {
		if ( ! $this->indexability_policy->is_indexable( $post ) ) {
			return null;
		}

		$schema_data = get_post_meta( $post->ID, '_pwseo_schema_data', true );

		if ( ! is_array( $schema_data ) ) {
			$schema_data = (array) $schema_data;
		}

		$video_data = $schema_data['VideoObject'] ?? null;

		if ( ! is_array( $video_data ) ) {
			return null;
		}

		$video_url = trim( (string) ( $video_data['videoUrl'] ?? '' ) );

		if ( '' === $video_url ) {
			return null;
		}

		$thumbnail_url = trim( (string) ( $video_data['thumbnailUrl'] ?? '' ) );

		if ( '' === $thumbnail_url ) {
			$thumbnail_url = (string) get_the_post_thumbnail_url( $post, 'full' );
		}

		if ( '' === $thumbnail_url ) {
			return null;
		}

		if ( '' === get_the_title( $post ) ) {
			return null;
		}

		return array(
			'post'  => $post,
			'video' => array(
				'videoUrl'     => $video_url,
				'thumbnailUrl' => $thumbnail_url,
				'duration'     => trim( (string) ( $video_data['duration'] ?? '' ) ),
				'embedUrl'     => trim( (string) ( $video_data['embedUrl'] ?? '' ) ),
			),
		);
	}

	/**
	 * Send the XML response and terminate.
	 *
	 * @param array<int, array{post: \WP_Post, video: array<string, string>}> $entries Video entries.
	 * @return void
	 */
	private function send_xml( array $entries ): void {
		// Clear any buffered output before sending XML headers.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow' );

		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
		echo '        xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">' . "\n";

		foreach ( $entries as $entry ) {
			$this->render_url_entry( $entry['post'], $entry['video'] );
		}

		echo '</urlset>' . "\n";

		exit;
	}

	/**
	 * Render a single <url> entry for a video post.
	 *
	 * @param \WP_Post              $post       The post object.
	 * @param array<string, string> $video_data Video schema data.
	 * @return void
	 */
	private function render_url_entry( \WP_Post $post, array $video_data ): void {
		$permalink = get_permalink( $post );

		$title       = get_the_title( $post );
		$description = $this->get_description( $post );

		echo "\t<url>\n";
		echo "\t\t<loc>" . esc_url( $permalink ) . "</loc>\n";
		echo "\t\t<video:video>\n";
		echo "\t\t\t<video:thumbnail_loc>" . esc_url( $video_data['thumbnailUrl'] ) . "</video:thumbnail_loc>\n";
		echo "\t\t\t<video:title>" . esc_xml( $title ) . "</video:title>\n";
		echo "\t\t\t<video:description>" . esc_xml( $description ) . "</video:description>\n";
		echo "\t\t\t<video:content_loc>" . esc_url( $video_data['videoUrl'] ) . "</video:content_loc>\n";

		// Optional: duration.
		$duration = $this->parse_duration( $video_data['duration'] );

		if ( $duration > 0 ) {
			echo "\t\t\t<video:duration>" . (int) $duration . "</video:duration>\n";
		}

		// Optional: player_loc.
		if ( '' !== $video_data['embedUrl'] ) {
			echo "\t\t\t<video:player_loc>" . esc_url( $video_data['embedUrl'] ) . "</video:player_loc>\n";
		}

		// Optional: publication_date.
		$datetime = get_post_datetime( $post, 'date', 'gmt' );

		if ( false !== $datetime ) {
			echo "\t\t\t<video:publication_date>" . esc_xml( $datetime->format( DATE_W3C ) ) . "</video:publication_date>\n";
		}

		echo "\t\t</video:video>\n";
		echo "\t</url>\n";
	}

	/**
	 * Get a description for the video.
	 *
	 * Uses post excerpt if available, otherwise strips tags from post content.
	 * Truncated to MAX_DESCRIPTION_LENGTH characters.
	 *
	 * @param \WP_Post $post The post object.
	 * @return string Video description.
	 */
	private function get_description( \WP_Post $post ): string {
		$description = $post->post_excerpt;

		if ( '' === trim( $description ) ) {
			$description = wp_strip_all_tags( $post->post_content );
		}

		$description = trim( $description );

		if ( '' === $description ) {
			$description = get_the_title( $post );
		}

		// Google's 2048 limit is in bytes, not characters.
		if ( strlen( $description ) > self::MAX_DESCRIPTION_LENGTH ) {
			$description = mb_strcut( $description, 0, self::MAX_DESCRIPTION_LENGTH, 'UTF-8' );
		}

		return $description;
	}

	/**
	 * Parse a duration string into seconds.
	 *
	 * Supports formats:
	 * - "5:30"    (M:SS)    -> 330
	 * - "1:05:30" (H:MM:SS) -> 3930
	 * - "330"     (seconds) -> 330
	 *
	 * @param string $duration Raw duration value.
	 * @return int Duration in seconds, 0 if unparseable.
	 */
	private function parse_duration( string $duration ): int {
		if ( '' === $duration ) {
			return 0;
		}

		// Raw seconds (digits only).
		if ( preg_match( '/^\d+$/', $duration ) ) {
			return (int) $duration;
		}

		// H:MM:SS format.
		if ( preg_match( '/^(\d+):(\d{1,2}):(\d{2})$/', $duration, $matches ) ) {
			return ( (int) $matches[1] * 3600 ) + ( (int) $matches[2] * 60 ) + (int) $matches[3];
		}

		// M:SS format.
		if ( preg_match( '/^(\d+):(\d{2})$/', $duration, $matches ) ) {
			return ( (int) $matches[1] * 60 ) + (int) $matches[2];
		}

		return 0;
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
