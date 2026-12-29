<?php
/**
 * Sitemap service integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Plugin;
use PressWOW\SEO\Services\Indexability_Policy;
use PressWOW\SEO\Services\Sitemap_Image;
use PressWOW\SEO\Services\Sitemap_News;
use PressWOW\SEO\Services\Sitemap_Video;

final class SitemapServicesIntegrationTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		update_option( 'pwseo_robots_global_noindex', false );
		update_option( 'pwseo_robots_post_index', 'global' );
		update_option( 'pwseo_robots_page_index', 'global' );
		delete_option( 'pwseo_schema_article_post' );
		delete_option( 'pwseo_sitemap_news_name_custom' );
		delete_option( 'pwseo_sitemap_news_name' );
		delete_transient( Sitemap_Video::AVAILABILITY_TRANSIENT );
	}

	public function tear_down(): void {
		set_query_var( 'pwseo_news_sitemap', 0 );
		set_query_var( 'pwseo_video_sitemap', 0 );
		delete_transient( Sitemap_Video::AVAILABILITY_TRANSIENT );

		parent::tear_down();
	}

	private function get_indexability_policy(): Indexability_Policy {
		$policy = Plugin::instance()->get_service( 'indexability_policy' );
		$this->assertInstanceOf( Indexability_Policy::class, $policy );

		return $policy;
	}

	private function make_language_provider( string $current = 'en' ): Null_Provider {
		return new class( $current ) extends Null_Provider {
			public function __construct( private string $current ) {}

			public function get_active_languages(): array {
				return array( $this->current );
			}

			public function get_current_language(): string {
				return $this->current;
			}

			public function get_default_language(): string {
				return $this->current;
			}
		};
	}

	/**
	 * Build a Sitemap_News instance that captures XML instead of calling exit().
	 */
	private function make_capturing_news( string $lang = 'en' ): Sitemap_News {
		return new class( $this->make_language_provider( $lang ), $this->get_indexability_policy() ) extends Sitemap_News {
			public string $captured_xml = '';

			public string $captured_prefix = '';

			public string $captured_uri = '';

			protected function output_xml( string $xmlns_prefix, string $xmlns_uri, callable $render_entries ): void {
				$this->captured_prefix = $xmlns_prefix;
				$this->captured_uri    = $xmlns_uri;
				ob_start();
				echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
				echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:' . esc_attr( $xmlns_prefix ) . '="' . esc_url( $xmlns_uri ) . '">' . "\n";
				$render_entries();
				echo '</urlset>' . "\n";
				$this->captured_xml = (string) ob_get_clean();
			}
		};
	}

	/**
	 * Build a Sitemap_Video instance that captures XML instead of calling exit().
	 */
	private function make_capturing_video(): Sitemap_Video {
		return new class( $this->get_indexability_policy() ) extends Sitemap_Video {
			public string $captured_xml = '';

			public string $captured_prefix = '';

			public string $captured_uri = '';

			protected function output_xml( string $xmlns_prefix, string $xmlns_uri, callable $render_entries ): void {
				$this->captured_prefix = $xmlns_prefix;
				$this->captured_uri    = $xmlns_uri;
				ob_start();
				echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
				echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:' . esc_attr( $xmlns_prefix ) . '="' . esc_url( $xmlns_uri ) . '">' . "\n";
				$render_entries();
				echo '</urlset>' . "\n";
				$this->captured_xml = (string) ob_get_clean();
			}
		};
	}

	private function create_video_post( string $title, array $extra_video = array(), array $post_args = array() ): int {
		$post_id = self::factory()->post->create(
			array_merge(
				array(
					'post_status' => 'publish',
					'post_title'  => $title,
				),
				$post_args
			)
		);
		update_post_meta(
			$post_id,
			'_pwseo_schema_data',
			array(
				'VideoObject' => array_merge(
					array(
						'videoUrl'     => 'https://example.org/' . sanitize_title( $title ) . '.mp4',
						'thumbnailUrl' => 'https://example.org/' . sanitize_title( $title ) . '.jpg',
					),
					$extra_video
				),
			)
		);

		return $post_id;
	}

	public function test_news_sitemap_returns_404_when_empty_and_renders_valid_filtered_xml(): void {
		$captured_status = null;
		$status_filter   = static function ( string $header, int $code ) use ( &$captured_status ): string {
			$captured_status = $code;
			return $header;
		};
		add_filter( 'status_header', $status_filter, 10, 2 );

		try {
			$news = $this->make_capturing_news( 'fr' );

			// Not NewsArticle -> empty post types, robots silent, render sets 404.
			update_option( 'pwseo_schema_article_post', 'BlogPosting' );
			$this->assertNotContains( 'post', Sitemap_News::get_news_post_types() );
			$this->assertSame( 'User-agent: *', $news->add_to_robots_txt( 'User-agent: *', true ) );

			set_query_var( 'pwseo_news_sitemap', 1 );
			$news->render();
			$this->assertSame( 404, $captured_status );
			$this->assertTrue( $GLOBALS['wp_query']->is_404() );
			$this->assertSame( '', $news->captured_xml );

			// NewsArticle enabled, but only expired/draft/noindex posts -> still 404.
			update_option( 'pwseo_schema_article_post', 'NewsArticle' );
			$this->assertContains( 'post', Sitemap_News::get_news_post_types() );

			self::factory()->post->create(
				array(
					'post_status'   => 'publish',
					'post_title'    => 'Expired News',
					'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - ( 72 * HOUR_IN_SECONDS ) ),
				)
			);
			self::factory()->post->create(
				array(
					'post_status'   => 'draft',
					'post_title'    => 'Draft News',
					'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
				)
			);
			$noindex = self::factory()->post->create(
				array(
					'post_status'   => 'publish',
					'post_title'    => 'Hidden News',
					'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
				)
			);
			update_post_meta( $noindex, '_pwseo_noindex', '1' );

			$captured_status = null;
			$news->render();
			$this->assertSame( 404, $captured_status );
			$this->assertSame( 'User-agent: *', $news->add_to_robots_txt( 'User-agent: *', true ) );

			// Eligible fresh news post renders complete XML and advertises in robots.txt.
			update_option( 'pwseo_sitemap_news_name_custom', true );
			update_option( 'pwseo_sitemap_news_name', 'PressWOW Daily' );
			$fresh_id = self::factory()->post->create(
				array(
					'post_status'   => 'publish',
					'post_title'    => 'Fresh News',
					'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
				)
			);

			$this->assertStringContainsString( home_url( '/news-sitemap.xml' ), $news->add_to_robots_txt( 'User-agent: *', true ) );
			$this->assertSame( 'User-agent: *', $news->add_to_robots_txt( 'User-agent: *', false ) );

			$news->render();
			$this->assertSame( 'news', $news->captured_prefix );
			$this->assertSame( 'http://www.google.com/schemas/sitemap-news/0.9', $news->captured_uri );
			$this->assertStringContainsString( '<loc>' . esc_url( (string) get_permalink( $fresh_id ) ) . '</loc>', $news->captured_xml );
			$this->assertStringContainsString( '<news:name>PressWOW Daily</news:name>', $news->captured_xml );
			$this->assertStringContainsString( '<news:language>fr</news:language>', $news->captured_xml );
			$this->assertStringContainsString( '<news:title>Fresh News</news:title>', $news->captured_xml );
			$this->assertStringNotContainsString( 'Expired News', $news->captured_xml );
			$this->assertStringNotContainsString( 'Hidden News', $news->captured_xml );
		} finally {
			remove_filter( 'status_header', $status_filter, 10 );
		}
	}

	public function test_news_sitemap_applies_global_noindex_override_and_locale_fallback(): void {
		update_option( 'pwseo_robots_global_noindex', true );
		update_option( 'pwseo_robots_post_index', 'global' );
		update_option( 'pwseo_schema_article_post', 'NewsArticle' );

		self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_title'    => 'Inherited Noindex News',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			)
		);
		$override_id = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_title'    => 'Explicit Index News',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			)
		);

		$news = $this->make_capturing_news( '' );
		$this->assertSame( 'User-agent: *', $news->add_to_robots_txt( 'User-agent: *', true ) );

		update_post_meta( $override_id, '_pwseo_noindex', false );
		$locale_filter = static fn (): string => 'de_DE';
		add_filter( 'locale', $locale_filter );
		try {
			set_query_var( 'pwseo_news_sitemap', 1 );
			$news->render();
		} finally {
			remove_filter( 'locale', $locale_filter );
		}

		$this->assertStringContainsString( '<news:title>Explicit Index News</news:title>', $news->captured_xml );
		$this->assertStringContainsString( '<news:language>de</news:language>', $news->captured_xml );
		$this->assertStringNotContainsString( 'Inherited Noindex News', $news->captured_xml );
	}

	public function test_video_sitemap_returns_404_when_empty_and_renders_valid_xml_with_fallbacks(): void {
		$captured_status = null;
		$status_filter   = static function ( string $header, int $code ) use ( &$captured_status ): string {
			$captured_status = $code;
			return $header;
		};
		add_filter( 'status_header', $status_filter, 10, 2 );

		try {
			$video = $this->make_capturing_video();

			// Unrenderable candidates (Product, missing URL, missing thumbnail, draft, noindex) yield 404.
			$unrelated = self::factory()->post->create( array( 'post_status' => 'publish' ) );
			update_post_meta( $unrelated, '_pwseo_schema_data', array( 'Product' => array( 'name' => 'Not video' ) ) );

			$missing_url = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Missing URL' ) );
			update_post_meta( $missing_url, '_pwseo_schema_data', array( 'VideoObject' => array( 'thumbnailUrl' => 'https://example.org/t.jpg' ) ) );

			$missing_thumb = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Missing Thumb' ) );
			update_post_meta( $missing_thumb, '_pwseo_schema_data', array( 'VideoObject' => array( 'videoUrl' => 'https://example.org/v.mp4' ) ) );

			$this->create_video_post( 'Draft Video', array(), array( 'post_status' => 'draft' ) );
			$noindex_id = $this->create_video_post( 'Noindex Video' );
			update_post_meta( $noindex_id, '_pwseo_noindex', '1' );

			set_query_var( 'pwseo_video_sitemap', 1 );
			$video->render();
			$this->assertSame( 404, $captured_status );
			$this->assertSame( '', $video->captured_xml );
			$this->assertSame( 'User-agent: *', $video->add_to_robots_txt( 'User-agent: *', true ) );

			// Valid video with duration, embedUrl, excerpt, plus content/title/featured-thumb fallbacks.
			Sitemap_Video::invalidate_availability_cache();
			$excerpt_id = $this->create_video_post(
				'Video Page',
				array(
					'duration' => '1:02:03',
					'embedUrl' => 'https://example.org/embed/video',
				),
				array( 'post_excerpt' => 'Short video excerpt.' )
			);
			$content_id = $this->create_video_post(
				'Content Video',
				array(),
				array( 'post_excerpt' => '', 'post_content' => '<p>Content based <strong>description</strong>.</p>' )
			);
			$featured_id = self::factory()->post->create(
				array(
					'post_status'  => 'publish',
					'post_title'   => 'Featured Thumb Video',
					'post_excerpt' => '',
					'post_content' => '',
				)
			);
			$thumb_id    = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $featured_id );
			set_post_thumbnail( $featured_id, $thumb_id );
			update_post_meta( $featured_id, '_pwseo_schema_data', array( 'VideoObject' => array( 'videoUrl' => 'https://example.org/featured.mp4' ) ) );

			$video->render();
			$this->assertSame( 'video', $video->captured_prefix );
			$this->assertSame( 'http://www.google.com/schemas/sitemap-video/1.1', $video->captured_uri );
			$this->assertStringContainsString( '<loc>' . esc_url( (string) get_permalink( $excerpt_id ) ) . '</loc>', $video->captured_xml );
			$this->assertStringContainsString( '<video:title>Video Page</video:title>', $video->captured_xml );
			$this->assertStringContainsString( '<video:description>Short video excerpt.</video:description>', $video->captured_xml );
			$this->assertStringContainsString( '<video:duration>3723</video:duration>', $video->captured_xml );
			$this->assertStringContainsString( '<video:player_loc>https://example.org/embed/video</video:player_loc>', $video->captured_xml );
			$this->assertStringContainsString( '<video:description>Content based description.</video:description>', $video->captured_xml );
			$this->assertStringContainsString( '<video:description>Featured Thumb Video</video:description>', $video->captured_xml );
			$this->assertStringContainsString( esc_url( (string) get_permalink( $content_id ) ), $video->captured_xml );
			$this->assertStringNotContainsString( 'Noindex Video', $video->captured_xml );
			$this->assertStringNotContainsString( 'Draft Video', $video->captured_xml );

			$this->assertStringContainsString( home_url( '/video-sitemap.xml' ), $video->add_to_robots_txt( 'User-agent: *', true ) );
			$this->assertSame( 'User-agent: *', $video->add_to_robots_txt( 'User-agent: *', false ) );
		} finally {
			remove_filter( 'status_header', $status_filter, 10 );
		}
	}

	public function test_video_sitemap_applies_post_type_noindex_and_truncates_multibyte_utf8_at_2048_bytes(): void {
		update_option( 'pwseo_robots_post_index', 'noindex' );

		$this->create_video_post( 'Inherited Noindex Video' );
		$override_id = $this->create_video_post(
			'Multibyte Video',
			array(),
			array( 'post_excerpt' => str_repeat( 'ü', 1200 ) . str_repeat( '🎬', 100 ) )
		);

		$video = $this->make_capturing_video();
		$this->assertFalse( $video->has_video_posts() );

		update_post_meta( $override_id, '_pwseo_noindex', false );
		Sitemap_Video::invalidate_availability_cache();

		set_query_var( 'pwseo_video_sitemap', 1 );
		$video->render();

		$this->assertStringNotContainsString( 'Inherited Noindex Video', $video->captured_xml );
		$this->assertMatchesRegularExpression( '/<video:description>(.*?)<\/video:description>/s', $video->captured_xml );
		preg_match( '/<video:description>(.*?)<\/video:description>/s', $video->captured_xml, $matches );
		$description = html_entity_decode( (string) ( $matches[1] ?? '' ), ENT_XML1, 'UTF-8' );

		$this->assertLessThanOrEqual( 2048, strlen( $description ) );
		$this->assertGreaterThan( 2040, strlen( $description ) );
		$this->assertTrue( mb_check_encoding( $description, 'UTF-8' ) );
	}

	public function test_video_availability_transient_caches_with_zero_warm_queries_and_invalidates(): void {
		global $wpdb;

		$video = new Sitemap_Video( $this->get_indexability_policy() );
		$video->register_hooks();

		try {
			$this->assertFalse( $video->has_video_posts() );
			$this->assertSame( '0', get_transient( Sitemap_Video::AVAILABILITY_TRANSIENT ) );

			$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Cached Video Post' ) );
			$thumb   = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $post_id );
			set_post_thumbnail( $post_id, $thumb );

			update_post_meta( $post_id, '_pwseo_schema_data', array( 'VideoObject' => array( 'videoUrl' => 'https://example.org/cached.mp4' ) ) );

			$this->assertFalse( get_transient( Sitemap_Video::AVAILABILITY_TRANSIENT ) );
			$this->assertTrue( $video->has_video_posts() );
			$this->assertSame( '1', get_transient( Sitemap_Video::AVAILABILITY_TRANSIENT ) );

			// Warm read uses transient with zero WP_Query database queries.
			$queries_before = $wpdb->num_queries;
			$this->assertTrue( $video->has_video_posts() );
			$this->assertSame( $queries_before, $wpdb->num_queries );

			// Robots option update also invalidates availability cache.
			update_option( 'pwseo_robots_global_noindex', true );
			$this->assertFalse( get_transient( Sitemap_Video::AVAILABILITY_TRANSIENT ) );
			$this->assertFalse( $video->has_video_posts() );
		} finally {
			remove_action( 'added_post_meta', array( $video, 'handle_post_meta_change' ), 10 );
			remove_action( 'updated_post_meta', array( $video, 'handle_post_meta_change' ), 10 );
			remove_action( 'deleted_post_meta', array( $video, 'handle_post_meta_change' ), 10 );
			remove_action( 'added_option', array( $video, 'handle_option_change' ), 10 );
			remove_action( 'updated_option', array( $video, 'handle_option_change' ), 10 );
			remove_action( 'deleted_option', array( $video, 'handle_option_change' ), 10 );
		}
	}

	public function test_image_service_extracts_featured_content_gallery_and_normalizes_urls(): void {
		$post_id       = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$featured_id   = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $post_id );
		$gallery_id    = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $post_id );
		$gallery_url   = wp_get_attachment_image_url( $gallery_id, 'full' );
		$featured_url  = wp_get_attachment_image_url( $featured_id, 'full' );
		$relative_path = '/wp-content/uploads/relative-image.jpg';

		set_post_thumbnail( $post_id, $featured_id );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => sprintf(
					'<p><img src="%1$s" /><img src="%2$s" /><img src="//cdn.example.org/image.jpg" /><img src="data:image/png;base64,abc" /></p>[gallery ids="%3$d,0"]',
					$relative_path,
					$featured_url,
					$gallery_id
				),
			)
		);

		$post = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );

		$images = ( new Sitemap_Image() )->get_images( $post );

		$this->assertContains( $featured_url, $images );
		$this->assertContains( $gallery_url, $images );
		$this->assertContains( home_url( $relative_path ), $images );
		$this->assertContains( 'https://cdn.example.org/image.jpg', $images );
		$this->assertSame( count( $images ), count( array_unique( $images ) ) );
		$this->assertStringNotContainsString( 'data:image', implode( "\n", $images ) );
	}

	public function test_robots_txt_callbacks_accept_string_boolean_flags_under_strict_types(): void {
		$policy = $this->get_indexability_policy();
		$lang   = $this->make_language_provider();
		$video  = new Sitemap_Video( $policy );
		$news   = new Sitemap_News( $lang, $policy );
		$llms   = new \PressWOW\SEO\Features\LlmsTxt\Feature( $lang );

		$this->assertSame( 'User-agent: *', $video->add_to_robots_txt( 'User-agent: *', '0' ) );
		$this->assertSame( 'User-agent: *', $news->add_to_robots_txt( 'User-agent: *', '0' ) );
		$this->assertSame( 'User-agent: *', $llms->add_to_robots_txt( 'User-agent: *', '0' ) );

		$this->create_video_post( 'String Flag Video' );
		Sitemap_Video::invalidate_availability_cache();

		$this->assertStringContainsString( 'video-sitemap.xml', $video->add_to_robots_txt( 'User-agent: *', '1' ) );
	}
}
