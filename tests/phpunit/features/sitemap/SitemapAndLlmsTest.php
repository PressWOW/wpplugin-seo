<?php
/**
 * SEO sitemap and llms.txt integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Plugin;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\LlmsTxt\Feature as Llms_Txt_Feature;
use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Services\Public_Route;

final class SitemapAndLlmsTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( 'pwseo_llms_txt_enabled' );
		delete_option( 'pwseo_llms_txt_content' );
		delete_option( 'pwseo_flush_rewrite_rules' );

		parent::tear_down();
	}

	private function make_language_provider( bool $multilingual = false ): Null_Provider {
		return new class( $multilingual ) extends Null_Provider {
			public function __construct( private bool $multilingual ) {}

			public function get_active_languages(): array {
				return $this->multilingual ? array( 'en', 'de' ) : array( 'en' );
			}

			public function get_current_language(): string {
				return 'en';
			}

			public function get_default_language(): string {
				return 'en';
			}

			public function get_language_name( string $locale ): string {
				return array(
					'en' => 'English',
					'de' => 'Deutsch',
				)[ $locale ] ?? $locale;
			}

			public function is_multilingual(): bool {
				return $this->multilingual;
			}
		};
	}

	private function invoke_private( object $object, string $method, array $args = array() ): mixed {
		$reflection = new ReflectionMethod( $object, $method );

		return $reflection->invokeArgs( $object, $args );
	}

	private function get_public_route( object $owner ): Public_Route {
		$reflection = new ReflectionProperty( $owner, 'public_route' );
		$route = $reflection->getValue( $owner );

		$this->assertInstanceOf( Public_Route::class, $route );

		return $route;
	}

	private function register_cornerstone_taxonomy(): void {
		if ( taxonomy_exists( 'pwseo_cornerstone' ) ) {
			return;
		}

		register_taxonomy(
			'pwseo_cornerstone',
			array( 'post', 'page' ),
			array(
				'public'       => true,
				'hierarchical' => true,
			)
		);
	}

	public function test_sitemap_filters_exclude_noindex_posts(): void {
		$args = apply_filters(
			'wp_sitemaps_posts_query_args',
			array(
				'post_type' => 'post',
			),
			'post'
		);

		$this->assertArrayHasKey( 'meta_query', $args );
		$this->assertStringContainsString( '_pwseo_noindex', (string) wp_json_encode( $args['meta_query'] ) );
	}

	public function test_news_and_video_sitemap_rewrite_tags_are_registered(): void {
		global $wp_rewrite;

		$this->assertContains( '%pwseo_news_sitemap%', $wp_rewrite->rewritecode );
		$this->assertContains( '%pwseo_video_sitemap%', $wp_rewrite->rewritecode );
	}

	public function test_robots_txt_advertises_public_seo_files_when_enabled(): void {
		update_option( 'pwseo_schema_article_post', 'NewsArticle' );
		self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_title'    => 'News Sitemap Post',
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			)
		);

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Video Sitemap Post',
			)
		);
		update_post_meta(
			$post_id,
			'_pwseo_schema_data',
			array(
				'VideoObject' => array(
					'videoUrl'     => 'https://example.org/video.mp4',
					'thumbnailUrl' => 'https://example.org/thumb.jpg',
				),
			)
		);
		$output = apply_filters( 'robots_txt', 'User-agent: *', true );

		$this->assertStringContainsString( home_url( '/news-sitemap.xml' ), $output );
		$this->assertStringContainsString( home_url( '/video-sitemap.xml' ), $output );
	}

	public function test_llms_txt_registers_when_enabled_and_adds_robots_hint(): void {
		update_option( 'pwseo_llms_txt_enabled', '1' );
		update_option( 'pwseo_llms_txt_content', "# Test Site\n\n> Useful public summary." );

		$feature = Plugin::instance()->get_service( 'feature_loader' )?->get_feature( 'llms-txt' );

		$this->assertIsObject( $feature );
		$this->assertTrue( method_exists( $feature, 'register_hooks' ) );
		$this->assertTrue( method_exists( $feature, 'register_rewrite_rules' ) );
		$this->assertTrue( method_exists( $feature, 'add_to_robots_txt' ) );

		$feature->register_hooks();
		$feature->register_rewrite_rules();

		global $wp_rewrite;

		$this->assertContains( '%pwseo_llms_txt%', $wp_rewrite->rewritecode );

		$output = $feature->add_to_robots_txt( 'User-agent: *', true );

		$this->assertStringContainsString( 'Llms-txt: ' . home_url( '/llms.txt' ), $output );
	}

	public function test_llms_txt_builds_static_and_cornerstone_sections(): void {
		$this->register_cornerstone_taxonomy();

		update_option( 'pwseo_llms_txt_enabled', '1' );
		update_option( 'pwseo_llms_txt_content', "# Test Site\n\n> Editorial summary." );

		$term = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'pwseo_cornerstone',
				'name'     => 'Strategic Guides',
			)
		);
		$this->assertInstanceOf( WP_Term::class, $term );

		$alpha = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Alpha Guide',
			)
		);
		$beta  = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Beta Guide',
			)
		);

		wp_set_object_terms( $alpha, array( $term->term_id ), 'pwseo_cornerstone' );
		wp_set_object_terms( $beta, array( $term->term_id ), 'pwseo_cornerstone' );
		clean_term_cache( array( $term->term_id ), 'pwseo_cornerstone' );

		$feature = new Llms_Txt_Feature( $this->make_language_provider() );
		$output  = $this->invoke_private( $feature, 'build_output' );

		$this->assertStringContainsString( '# Test Site', $output );
		$this->assertStringContainsString( '## Strategic Guides', $output );
		$this->assertStringContainsString( '- [Alpha Guide](', $output );
		$this->assertStringContainsString( '- [Beta Guide](', $output );
		$this->assertStringContainsString( get_permalink( $alpha ), $output );

		// Regression: the body is served as text/plain, so Markdown control
		// characters (e.g. the leading "> summary" blockquote) must survive
		// verbatim and never be HTML-encoded into entities such as "&gt;".
		$this->assertStringContainsString( '> Editorial summary.', $output );
		$this->assertStringNotContainsString( '&gt;', $output );
		$this->assertStringNotContainsString( '&amp;', $output );

		update_option( 'pwseo_llms_txt_content', '' );
		$this->assertStringContainsString( 'Llms-txt: ' . home_url( '/llms.txt' ), $feature->add_to_robots_txt( 'User-agent: *', true ) );
		$this->assertSame( 'User-agent: *', $feature->add_to_robots_txt( 'User-agent: *', false ) );
	}

	public function test_llms_txt_settings_hooks_assets_and_language_instruction(): void {
		$feature = new Llms_Txt_Feature( $this->make_language_provider( true ) );

		$this->assertSame( 'LLMs.txt', $feature->get_name() );
		$this->assertInstanceOf( Settings_Feature_Interface::class, $feature );

		update_option( 'pwseo_llms_txt_enabled', '' );
		$feature->register_hooks();
		$this->assertFalse( has_action( 'template_redirect', array( $feature, 'render' ) ) );

		update_option( 'pwseo_llms_txt_enabled', '1' );
		$feature->register_hooks();
		$this->assertNotFalse( has_action( 'init', array( $feature, 'register_rewrite_rules' ) ) );
		$this->assertSame( Public_Route::DELIVERY_PRIORITY, has_action( 'template_redirect', array( $feature, 'render' ) ) );
		$route = $this->get_public_route( $feature );
		$this->assertNotFalse( has_filter( 'redirect_canonical', array( $route, 'prevent_canonical_redirect' ) ) );
		$this->assertNotFalse( has_filter( 'robots_txt', array( $feature, 'add_to_robots_txt' ) ) );

		$feature->register_admin_hooks();
		$this->assertNotFalse( has_action( 'wp_ajax_pwseo_generate_llms_txt', array( $feature, 'ajax_generate' ) ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( $feature, 'enqueue_admin_assets' ) ) );

		$feature->register_rewrite_rules();
		global $wp_rewrite;
		$this->assertContains( '%pwseo_llms_txt%', $wp_rewrite->rewritecode );

		$feature->enqueue_admin_assets( 'dashboard_page_nope' );
		$this->assertFalse( wp_script_is( 'pwseo-llms-txt-admin', 'enqueued' ) );

		$instruction = $this->invoke_private( $feature, 'build_language_instruction' );
		$this->assertStringContainsString( 'English and Deutsch', $instruction );
		$this->assertStringContainsString( 'primary language (English)', $instruction );

		ob_start();
		$feature->render_settings();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Enable llms.txt', $html );
		$this->assertStringContainsString( home_url( '/llms.txt' ), $html );

		remove_action( 'init', array( $feature, 'register_rewrite_rules' ) );
		remove_action( 'template_redirect', array( $feature, 'render' ), Public_Route::DELIVERY_PRIORITY );
		remove_filter( 'redirect_canonical', array( $route, 'prevent_canonical_redirect' ) );
		remove_filter( 'robots_txt', array( $feature, 'add_to_robots_txt' ) );
		remove_action( 'wp_ajax_pwseo_generate_llms_txt', array( $feature, 'ajax_generate' ) );
		remove_action( 'admin_enqueue_scripts', array( $feature, 'enqueue_admin_assets' ) );
	}

	public function test_llms_txt_skips_canonical_trailing_slash_redirect(): void {
		$feature = new Llms_Txt_Feature( $this->make_language_provider() );
		$route   = $this->get_public_route( $feature );

		// Regression: WordPress core's redirect_canonical() would otherwise
		// append a trailing slash (/llms.txt -> /llms.txt/) because this is a
		// custom query var with no trailing-slash type. The filter must cancel
		// the redirect only for our request.
		set_query_var( 'pwseo_llms_txt', 1 );
		$this->assertFalse( $route->prevent_canonical_redirect( 'http://example.org/llms.txt/' ) );

		// Any other request must pass through untouched.
		set_query_var( 'pwseo_llms_txt', 0 );
		$this->assertSame(
			'http://example.org/some-post/',
			$route->prevent_canonical_redirect( 'http://example.org/some-post/' )
		);
	}

	public function test_llms_txt_schedules_rewrite_flush_only_when_enabled_state_changes(): void {
		$feature = new Llms_Txt_Feature( $this->make_language_provider() );

		delete_option( 'pwseo_flush_rewrite_rules' );
		$feature->save_settings(
			array(
				'pwseo_llms_txt_enabled' => '1',
				'pwseo_llms_txt_content' => 'First body',
			)
		);
		$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );

		delete_option( 'pwseo_flush_rewrite_rules' );
		$feature->save_settings(
			array(
				'pwseo_llms_txt_enabled' => '1',
				'pwseo_llms_txt_content' => 'Changed body',
			)
		);
		$this->assertFalse( get_option( 'pwseo_flush_rewrite_rules', false ) );

		$feature->save_settings( array( 'pwseo_llms_txt_content' => 'Disabled body' ) );
		$this->assertTrue( get_option( 'pwseo_flush_rewrite_rules' ) );
	}
}
