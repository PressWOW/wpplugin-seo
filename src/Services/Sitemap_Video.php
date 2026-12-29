<?php
/**
 * Video sitemap service.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

use PressWOW\SEO\Features\Settings_UI;
use PressWOW\SEO\Schema\Schema_Nodes;

/**
 * Generates a Google Video Sitemap compatible XML sitemap at /video-sitemap.xml.
 */
class Sitemap_Video extends Sitemap_Xml_Endpoint {

	private const MAX_URLS_PER_PAGE      = 2000;
	private const CANDIDATE_BATCH_SIZE   = 100;
	private const MAX_DESCRIPTION_LENGTH = 2048;

	public const AVAILABILITY_TRANSIENT = 'pwseo_video_sitemap_available';

	public function __construct( Indexability_Policy $indexability_policy ) {
		parent::__construct( $indexability_policy, 'pwseo_video_sitemap', '^video-sitemap\.xml$', '/video-sitemap.xml' );
	}

	public function register_hooks(): void {
		parent::register_hooks();

		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'handle_post_meta_change' ), 10, 3 );
		}
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, array( $this, 'handle_option_change' ) );
		}
		add_action( 'transition_post_status', array( $this, 'handle_status_transition' ), 10, 3 );
		add_action( 'delete_post', array( $this, 'handle_post_delete' ) );
	}

	public static function invalidate_availability_cache(): void {
		if ( false !== get_transient( self::AVAILABILITY_TRANSIENT ) ) {
			delete_transient( self::AVAILABILITY_TRANSIENT );
		}
	}

	public function handle_post_meta_change( mixed $meta_id, mixed $post_id, mixed $meta_key ): void {
		unset( $meta_id, $post_id );
		if ( in_array( $meta_key, array( '_pwseo_schema_data', '_pwseo_noindex', '_thumbnail_id' ), true ) ) {
			self::invalidate_availability_cache();
		}
	}

	public function handle_status_transition( mixed $new_status, mixed $old_status, mixed $post ): void {
		if ( ( 'publish' === $new_status || 'publish' === $old_status ) && $this->is_public_candidate_post( $post ) ) {
			self::invalidate_availability_cache();
		}
	}

	public function handle_post_delete( mixed $post_id ): void {
		$post = ( is_numeric( $post_id ) && (int) $post_id > 0 ) ? get_post( (int) $post_id ) : null;
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status && $this->is_public_candidate_post( $post ) ) {
			self::invalidate_availability_cache();
		}
	}

	public function handle_option_change( mixed $option ): void {
		if ( is_string( $option ) && str_starts_with( $option, 'pwseo_robots_' ) ) {
			self::invalidate_availability_cache();
		}
	}

	private function is_public_candidate_post( mixed $post ): bool {
		return $post instanceof \WP_Post
		&& isset( Settings_UI::public_content_post_types( 'names' )[ $post->post_type ] )
		&& ! wp_is_post_revision( $post )
		&& ! wp_is_post_autosave( $post );
	}

	public function render(): void {
		if ( ! $this->is_requested() ) {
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

		$this->output_xml(
			'video',
			'http://www.google.com/schemas/sitemap-video/1.1',
			function () use ( $video_posts ): void {
				foreach ( $video_posts as $entry ) {
					$this->render_url_entry( $entry['post'], $entry['video'] );
				}
			}
		);
	}

	public function has_video_posts(): bool {
		$cached = get_transient( self::AVAILABILITY_TRANSIENT );
		if ( '1' === $cached || '0' === $cached ) {
			return '1' === $cached;
		}

		$available = ! empty( $this->get_video_posts( 1 ) );
		set_transient( self::AVAILABILITY_TRANSIENT, $available ? '1' : '0', HOUR_IN_SECONDS );

		return $available;
	}

	protected function has_entries(): bool {
		return $this->has_video_posts();
	}

	/** @return array<int, array{post: \WP_Post, video: array<string, string>}> */
	private function get_video_posts( int $limit = self::MAX_URLS_PER_PAGE ): array {
		$post_types = array_values( Settings_UI::public_content_post_types( 'names' ) );
		if ( empty( $post_types ) ) {
			return array();
		}

		$limit         = max( 1, min( $limit, self::MAX_URLS_PER_PAGE ) );
		$video_entries = array();
		$page          = 1;

		do {
			$query = new \WP_Query(
				array(
					'post_type'              => $post_types,
					'post_status'            => 'publish',
					'posts_per_page'         => self::CANDIDATE_BATCH_SIZE,
					'paged'                  => $page,
					'orderby'                => array(
						'modified' => 'DESC',
						'ID'       => 'DESC',
					),
					'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'     => '_pwseo_schema_data',
							'value'   => '"VideoObject"',
							'compare' => 'LIKE',
						),
					),
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
				)
			);

			foreach ( $query->posts as $post ) {
				$entry = $post instanceof \WP_Post ? $this->build_video_entry( $post ) : null;
				if ( null !== $entry ) {
					$video_entries[] = $entry;
					if ( count( $video_entries ) >= $limit ) {
						break 2;
					}
				}
			}

			if ( count( $query->posts ) < self::CANDIDATE_BATCH_SIZE ) {
				break;
			}
			++$page;
		} while ( true );

		return $video_entries;
	}

	/** @return array{post: \WP_Post, video: array<string, string>}|null */
	private function build_video_entry( \WP_Post $post ): ?array {
		if ( ! $this->indexability_policy->is_indexable( $post ) ) {
			return null;
		}

		$schema_data = get_post_meta( $post->ID, '_pwseo_schema_data', true );
		$video_data  = is_array( $schema_data ) ? ( $schema_data['VideoObject'] ?? null ) : null;
		$video_url   = is_array( $video_data ) ? trim( (string) ( $video_data['videoUrl'] ?? '' ) ) : '';
		if ( '' === $video_url ) {
			return null;
		}

		$thumbnail_url = trim( (string) ( $video_data['thumbnailUrl'] ?? '' ) );
		$thumbnail_url = '' !== $thumbnail_url ? $thumbnail_url : (string) get_the_post_thumbnail_url( $post, 'full' );
		if ( '' === $thumbnail_url || '' === get_the_title( $post ) ) {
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

	/** @param array<string, string> $video_data Video schema data. */
	private function render_url_entry( \WP_Post $post, array $video_data ): void {
		$duration = Schema_Nodes::parse_duration_seconds( $video_data['duration'], false ) ?? 0;
		$datetime = get_post_datetime( $post, 'date', 'gmt' );

		echo "\t<url>\n\t\t<loc>" . esc_url( (string) get_permalink( $post ) ) . "</loc>\n\t\t<video:video>\n";
		echo "\t\t\t<video:thumbnail_loc>" . esc_url( $video_data['thumbnailUrl'] ) . "</video:thumbnail_loc>\n";
		echo "\t\t\t<video:title>" . esc_xml( get_the_title( $post ) ) . "</video:title>\n";
		echo "\t\t\t<video:description>" . esc_xml( $this->get_description( $post ) ) . "</video:description>\n";
		echo "\t\t\t<video:content_loc>" . esc_url( $video_data['videoUrl'] ) . "</video:content_loc>\n";
		if ( $duration > 0 ) {
			echo "\t\t\t<video:duration>" . (int) $duration . "</video:duration>\n";
		}
		if ( '' !== $video_data['embedUrl'] ) {
			echo "\t\t\t<video:player_loc>" . esc_url( $video_data['embedUrl'] ) . "</video:player_loc>\n";
		}
		if ( false !== $datetime ) {
			echo "\t\t\t<video:publication_date>" . esc_xml( $datetime->format( DATE_W3C ) ) . "</video:publication_date>\n";
		}
		echo "\t\t</video:video>\n\t</url>\n";
	}

	private function get_description( \WP_Post $post ): string {
		$description = trim( $post->post_excerpt );
		if ( '' === $description ) {
			$description = trim( wp_strip_all_tags( $post->post_content ) );
		}
		if ( '' === $description ) {
			$description = get_the_title( $post );
		}

		// Google's 2048 limit is in bytes, not characters.
		return strlen( $description ) > self::MAX_DESCRIPTION_LENGTH
		? mb_strcut( $description, 0, self::MAX_DESCRIPTION_LENGTH, 'UTF-8' )
		: $description;
	}
}
