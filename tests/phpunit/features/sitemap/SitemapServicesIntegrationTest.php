<?php
/**
 * Sitemap service integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Plugin;
use PressWOW\SEO\Services\Public_Route;
use PressWOW\SEO\Services\Sitemap_Image;
use PressWOW\SEO\Services\Indexability_Policy;
use PressWOW\SEO\Services\Sitemap_News;
use PressWOW\SEO\Services\Sitemap_Renderer;
use PressWOW\SEO\Services\Sitemap_Video;

final class SitemapServicesIntegrationTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		update_option( 'pwseo_robots_global_noindex', false );
		update_option( 'pwseo_robots_post_index', 'global' );
		update_option( 'pwseo_robots_page_index', 'global' );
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

	private function invoke_private( object $object, string $method, array $args = array() ): mixed {
		$reflection = new ReflectionMethod( $object, $method );

		return $reflection->invokeArgs( $object, $args );
	}

	private function get_private_property( object $object, string $property ): mixed {
		$reflection = new ReflectionProperty( $object, $property );

		return $reflection->getValue( $object );
	}

	private function capture_private_output( object $object, string $method, array $args = array() ): string {
		ob_start();
		$this->invoke_private( $object, $method, $args );

		return (string) ob_get_clean();
	}

	public function test_renderer_outputs_image_namespace_when_entries_have_images(): void {
		$renderer = new Sitemap_Renderer();

		$xml = $renderer->get_sitemap_xml(
			array(
				array(
					'loc'        => home_url( '/image-post/?a=<b>' ),
					'lastmod'    => '2026-05-25T10:00:00+00:00',
					'changefreq' => 'daily',
					'priority'   => '0.8',
					'images'     => array(
						'https://example.org/photo.jpg?size=<large>',
					),
				),
			)
		);

		$this->assertIsString( $xml );
		$this->assertStringContainsString( 'xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"', $xml );
		$this->assertStringContainsString( '<image:image>', $xml );
		$this->assertStringContainsString( '<changefreq>daily</changefreq>', $xml );
		$this->assertStringContainsString( '<priority>0.8</priority>', $xml );
		$this->assertStringNotContainsString( '<large>', $xml );
		$this->assertStringNotContainsString( '<?xml-stylesheet', $xml );
	}

	public function test_news_post_type_detection_and_robots_output_require_eligible_content(): void {
		$news = new Sitemap_News( $this->make_language_provider( 'de' ), $this->get_indexability_policy() );

		update_option( 'pwseo_schema_article_post', 'BlogPosting' );
		$this->assertNotContains( 'post', $news->get_news_post_types() );
		$this->assertSame( 'User-agent: *', $news->add_to_robots_txt( 'User-agent: *', true ) );

		update_option( 'pwseo_schema_article_post', 'NewsArticle' );
		$this->assertContains( 'post', $news->get_news_post_types() );
		$this->assertSame( 'User-agent: *', $news->add_to_robots_txt( 'User-agent: *', false ) );
		$this->assertSame( 'User-agent: *', $news->add_to_robots_txt( 'User-agent: *', true ) );

		self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_title'    => 'Eligible News',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			)
		);

		$this->assertStringContainsString( home_url( '/news-sitemap.xml' ), $news->add_to_robots_txt( 'User-agent: *', true ) );
	}

	public function test_news_availability_rejects_expired_unpublished_and_noindex_posts(): void {
		$news = new Sitemap_News( $this->make_language_provider(), $this->get_indexability_policy() );
		update_option( 'pwseo_schema_article_post', 'NewsArticle' );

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
				'post_title'    => 'Noindex News',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			)
		);
		update_post_meta( $noindex, '_pwseo_noindex', '1' );

		$posts = $this->invoke_private( $news, 'query_recent_posts', array( array( 'post' ) ) );

		$this->assertSame( array(), $posts );
		$this->assertSame( 'User-agent: *', $news->add_to_robots_txt( 'User-agent: *', true ) );
	}

	public function test_news_query_filters_recent_noindex_posts_and_renders_entry(): void {
		$news = new Sitemap_News( $this->make_language_provider( 'fr' ), $this->get_indexability_policy() );

		$included = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_title'    => 'Fresh News',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			)
		);
		$old      = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_title'    => 'Old News',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - ( 72 * HOUR_IN_SECONDS ) ),
			)
		);
		$noindex  = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_title'    => 'Hidden News',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			)
		);
		update_post_meta( $noindex, '_pwseo_noindex', '1' );

		$posts = $this->invoke_private( $news, 'query_recent_posts', array( array( 'post' ) ) );
		$ids   = wp_list_pluck( $posts, 'ID' );

		$this->assertContains( $included, $ids );
		$this->assertNotContains( $old, $ids );
		$this->assertNotContains( $noindex, $ids );

		$post = get_post( $included );
		$this->assertInstanceOf( WP_Post::class, $post );

		$xml = $this->capture_private_output( $news, 'render_url_entry', array( $post, 'PressWOW Daily', 'fr' ) );
		$this->assertStringContainsString( '<news:name>PressWOW Daily</news:name>', $xml );
		$this->assertStringContainsString( '<news:language>fr</news:language>', $xml );
		$this->assertStringContainsString( '<news:title>Fresh News</news:title>', $xml );
	}

	public function test_news_sitemap_applies_global_noindex_and_explicit_override(): void {
		update_option( 'pwseo_robots_global_noindex', true );
		update_option( 'pwseo_robots_post_index', 'global' );
		update_option( 'pwseo_schema_article_post', 'NewsArticle' );

		$inherited_id = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			)
		);
		$override_id  = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			)
		);

		$news = new Sitemap_News( $this->make_language_provider( 'en' ), $this->get_indexability_policy() );
		$this->assertSame( 'User-agent: *', $news->add_to_robots_txt( 'User-agent: *', true ) );

		update_post_meta( $override_id, '_pwseo_noindex', false );

		$posts = $this->invoke_private( $news, 'query_recent_posts', array( array( 'post' ) ) );
		$ids   = wp_list_pluck( $posts, 'ID' );

		$this->assertNotContains( $inherited_id, $ids );
		$this->assertContains( $override_id, $ids );
		$this->assertStringContainsString( home_url( '/news-sitemap.xml' ), $news->add_to_robots_txt( 'User-agent: *', true ) );
	}

	public function test_news_language_falls_back_to_blog_language_when_provider_is_empty(): void {
		$news = new Sitemap_News( $this->make_language_provider( '' ), $this->get_indexability_policy() );

		$locale_filter = static fn(): string => 'de_DE';
		add_filter( 'locale', $locale_filter );

		$this->assertSame( 'de', $this->invoke_private( $news, 'resolve_language' ) );

		remove_filter( 'locale', $locale_filter );
	}

	public function test_video_robots_output_and_helpers_cover_valid_video_entries(): void {
		$video = new Sitemap_Video( $this->get_indexability_policy() );

		$this->assertSame( 'User-agent: *', $video->add_to_robots_txt( 'User-agent: *', true ) );

		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Video Page',
				'post_excerpt' => 'Short video excerpt.',
			)
		);
		update_post_meta(
			$post_id,
			'_pwseo_schema_data',
			array(
				'VideoObject' => array(
					'videoUrl'     => 'https://example.org/video.mp4',
					'thumbnailUrl' => 'https://example.org/thumb.jpg',
					'duration'     => '1:02:03',
					'embedUrl'     => 'https://example.org/embed/video',
				),
			)
		);
		$this->assertSame( 3723, $this->invoke_private( $video, 'parse_duration', array( '1:02:03' ) ) );
		$this->assertSame( 330, $this->invoke_private( $video, 'parse_duration', array( '5:30' ) ) );
		$this->assertSame( 42, $this->invoke_private( $video, 'parse_duration', array( '42' ) ) );
		$this->assertSame( 0, $this->invoke_private( $video, 'parse_duration', array( 'nope' ) ) );

		$post = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );
		$this->assertSame( 'Short video excerpt.', $this->invoke_private( $video, 'get_description', array( $post ) ) );

		$entries = $this->invoke_private( $video, 'get_video_posts' );
		$this->assertCount( 1, $entries );
		$this->assertSame( $post_id, $entries[0]['post']->ID );

		$output = $video->add_to_robots_txt( 'User-agent: *', true );
		$this->assertStringContainsString( home_url( '/video-sitemap.xml' ), $output );
		$this->assertSame( 'User-agent: *', $video->add_to_robots_txt( 'User-agent: *', false ) );

		$xml = $this->capture_private_output( $video, 'render_url_entry', array( $post, $entries[0]['video'] ) );
		$this->assertStringContainsString( '<video:title>Video Page</video:title>', $xml );
		$this->assertStringContainsString( '<video:duration>3723</video:duration>', $xml );
		$this->assertStringContainsString( '<video:player_loc>https://example.org/embed/video</video:player_loc>', $xml );
	}

	public function test_video_sitemap_applies_post_type_noindex_and_explicit_override(): void {
		update_option( 'pwseo_robots_global_noindex', false );
		update_option( 'pwseo_robots_post_index', 'noindex' );

		$inherited_id = $this->create_video_post( 'Inherited Video' );
		$override_id  = $this->create_video_post( 'Explicit Video' );
		$video        = new Sitemap_Video( $this->get_indexability_policy() );

		$this->assertSame( 'User-agent: *', $video->add_to_robots_txt( 'User-agent: *', true ) );

		update_post_meta( $override_id, '_pwseo_noindex', false );

		$entries = $this->invoke_private( $video, 'get_video_posts' );
		$ids     = wp_list_pluck( wp_list_pluck( $entries, 'post' ), 'ID' );

		$this->assertNotContains( $inherited_id, $ids );
		$this->assertContains( $override_id, $ids );
	}

	private function create_video_post( string $title ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
		update_post_meta(
			$post_id,
			'_pwseo_schema_data',
			array(
				'VideoObject' => array(
					'videoUrl'     => 'https://example.org/' . sanitize_title( $title ) . '.mp4',
					'thumbnailUrl' => 'https://example.org/' . sanitize_title( $title ) . '.jpg',
				),
			)
		);

		return $post_id;
	}

	public function test_video_availability_rejects_unrenderable_and_unpublished_schema_data(): void {
		$video = new Sitemap_Video( $this->get_indexability_policy() );

		$unrelated = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta(
			$unrelated,
			'_pwseo_schema_data',
			array( 'Product' => array( 'name' => 'Not a video' ) )
		);

		$missing_url = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Missing URL',
			)
		);
		update_post_meta(
			$missing_url,
			'_pwseo_schema_data',
			array(
				'VideoObject' => array(
					'thumbnailUrl' => 'https://example.org/missing-url.jpg',
				),
			)
		);

		$missing_thumbnail = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Missing Thumbnail',
			)
		);
		update_post_meta(
			$missing_thumbnail,
			'_pwseo_schema_data',
			array(
				'VideoObject' => array(
					'videoUrl' => 'https://example.org/missing-thumbnail.mp4',
				),
			)
		);

		$draft = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Draft Video',
			)
		);
		update_post_meta(
			$draft,
			'_pwseo_schema_data',
			array(
				'VideoObject' => array(
					'videoUrl'     => 'https://example.org/draft.mp4',
					'thumbnailUrl' => 'https://example.org/draft.jpg',
				),
			)
		);

		$noindex = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Noindex Video',
			)
		);
		update_post_meta(
			$noindex,
			'_pwseo_schema_data',
			array(
				'VideoObject' => array(
					'videoUrl'     => 'https://example.org/noindex.mp4',
					'thumbnailUrl' => 'https://example.org/noindex.jpg',
				),
			)
		);
		update_post_meta( $noindex, '_pwseo_noindex', '1' );

		$this->assertSame( array(), $this->invoke_private( $video, 'get_video_posts' ) );
		$this->assertSame( 'User-agent: *', $video->add_to_robots_txt( 'User-agent: *', true ) );
	}

	public function test_video_availability_uses_featured_image_and_disappears_after_last_entry_removal(): void {
		$video = new Sitemap_Video( $this->get_indexability_policy() );

		$post_id       = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Featured Thumbnail Video',
			)
		);
		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $post_id );
		set_post_thumbnail( $post_id, $attachment_id );
		update_post_meta(
			$post_id,
			'_pwseo_schema_data',
			array(
				'VideoObject' => array(
					'videoUrl' => 'https://example.org/featured-thumbnail.mp4',
				),
			)
		);

		$entries = $this->invoke_private( $video, 'get_video_posts' );
		$this->assertCount( 1, $entries );
		$this->assertNotSame( '', $entries[0]['video']['thumbnailUrl'] );
		$this->assertStringContainsString( home_url( '/video-sitemap.xml' ), $video->add_to_robots_txt( 'User-agent: *', true ) );

		delete_post_meta( $post_id, '_pwseo_schema_data' );

		$this->assertSame( array(), $this->invoke_private( $video, 'get_video_posts' ) );
		$this->assertSame( 'User-agent: *', $video->add_to_robots_txt( 'User-agent: *', true ) );
	}

	public function test_video_description_falls_back_to_content_and_title(): void {
		$video = new Sitemap_Video( $this->get_indexability_policy() );

		$content_post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Content Video',
				'post_excerpt' => '',
				'post_content' => '<p>Content based <strong>description</strong>.</p>',
			)
		);
		$title_post_id   = self::factory()->post->create(
			array(
				'post_title'   => 'Title Fallback',
				'post_excerpt' => '',
				'post_content' => '',
			)
		);

		$content_post = get_post( $content_post_id );
		$title_post   = get_post( $title_post_id );
		$this->assertInstanceOf( WP_Post::class, $content_post );
		$this->assertInstanceOf( WP_Post::class, $title_post );

		$this->assertSame( 'Content based description.', $this->invoke_private( $video, 'get_description', array( $content_post ) ) );
		$this->assertSame( 'Title Fallback', $this->invoke_private( $video, 'get_description', array( $title_post ) ) );
	}

	public function test_video_rewrite_tag_is_registered(): void {
		global $wp_rewrite;

		$video = new Sitemap_Video( $this->get_indexability_policy() );
		$video->register_rewrite_rules();

		$this->assertContains( '%pwseo_video_sitemap%', $wp_rewrite->rewritecode );
	}

	public function test_news_rewrite_tag_is_registered(): void {
		global $wp_rewrite;

		$news = new Sitemap_News( $this->make_language_provider(), $this->get_indexability_policy() );
		$news->register_rewrite_rules();

		$this->assertContains( '%pwseo_news_sitemap%', $wp_rewrite->rewritecode );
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

	public function test_video_availability_transient_caches_and_invalidates_on_meta_post_and_option_changes(): void {
		global $wpdb;

		delete_transient( Sitemap_Video::AVAILABILITY_TRANSIENT );
		$video = new Sitemap_Video( $this->get_indexability_policy() );
		$video->register_hooks();

		try {
			$this->assertFalse( $video->has_video_posts() );
			$this->assertSame( '0', get_transient( Sitemap_Video::AVAILABILITY_TRANSIENT ) );

			$post_id = self::factory()->post->create(
				array(
					'post_status' => 'publish',
					'post_title'  => 'Cached Video Post',
				)
			);
			$thumb   = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $post_id );
			set_post_thumbnail( $post_id, $thumb );

			update_post_meta(
				$post_id,
				'_pwseo_schema_data',
				array(
					'VideoObject' => array(
						'videoUrl' => 'https://example.org/cached-video.mp4',
					),
				)
			);

			// Meta update invalidates transient immediately.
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
			delete_transient( Sitemap_Video::AVAILABILITY_TRANSIENT );
		}
	}

	public function test_video_description_truncates_multibyte_utf8_cleanly_at_2048_bytes(): void {
		$video   = new Sitemap_Video( $this->get_indexability_policy() );
		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Multibyte Video',
				'post_excerpt' => str_repeat( 'ü', 1200 ) . str_repeat( '🎬', 100 ),
			)
		);
		$post    = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );

		$description = $this->invoke_private( $video, 'get_description', array( $post ) );

		$this->assertIsString( $description );
		$this->assertLessThanOrEqual( 2048, strlen( $description ) );
		$this->assertGreaterThan( 2040, strlen( $description ) );
		$this->assertTrue( mb_check_encoding( $description, 'UTF-8' ) );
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

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$thumb   = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $post_id );
		set_post_thumbnail( $post_id, $thumb );
		update_post_meta( $post_id, '_pwseo_schema_data', array( 'VideoObject' => array( 'videoUrl' => 'https://example.org/v.mp4' ) ) );
		Sitemap_Video::invalidate_availability_cache();

		$this->assertStringContainsString( 'video-sitemap.xml', $video->add_to_robots_txt( 'User-agent: *', '1' ) );
	}
}
