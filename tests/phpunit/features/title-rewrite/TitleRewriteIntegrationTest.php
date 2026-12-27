<?php
/**
 * Title rewrite and resolver integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Features\TitleRewrite\Feature as Title_Rewrite_Feature;
use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Services\Title_Resolver;

final class PWSEO_Title_Resolver_Test_Language_Provider extends Null_Provider {

	public string $active_language = 'en';

	/** @var array<int, string> */
	public array $resolved_languages = array();

	public function get_post_language( int $post_id ): string {
		return 'de';
	}

	public function with_language( string $language, callable $callback ): mixed {
		$previous                   = $this->active_language;
		$this->active_language       = $language;
		$this->resolved_languages[]  = $language;

		try {
			return $callback();
		} finally {
			$this->active_language = $previous;
		}
	}
}

final class TitleRewriteIntegrationTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		register_post_type(
			'pwseo_story',
			array(
				'public'      => true,
				'has_archive' => true,
				'label'       => 'Stories',
				'labels'      => array(
					'name'          => 'Stories',
					'singular_name' => 'Story',
				),
				'supports'    => array( 'title', 'editor' ),
			)
		);
	}

	public function tear_down(): void {
		delete_option( 'pwseo_title_separator' );
		delete_option( 'pwseo_title_separator_custom' );
		delete_option( 'pwseo_title_default_pattern' );
		delete_option( 'pwseo_title_pattern_post' );
		delete_option( 'pwseo_title_homepage_en' );
		delete_option( 'pwseo_social_title_separator' );
		delete_option( 'pwseo_social_title_separator_custom' );
		delete_option( 'pwseo_social_title_default_pattern' );
		delete_option( 'pwseo_social_title_pattern_post' );
		delete_option( 'pwseo_social_title_pattern_pwseo_story' );
		delete_option( 'pwseo_social_title_homepage_en' );
		delete_option( 'pwseo_title_pattern_pwseo_story' );
		unregister_post_type( 'pwseo_story' );
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', 0 );
		update_option( 'page_for_posts', 0 );

		parent::tear_down();
	}

	private function make_resolver(): Title_Resolver {
		return new Title_Resolver( new Null_Provider() );
	}

	public function test_title_resolver_uses_post_meta_post_type_pattern_and_custom_separator(): void {
		update_option( 'blogname', 'Resolver Site' );
		update_option( 'pwseo_title_separator', 'custom' );
		update_option( 'pwseo_title_separator_custom', '::' );
		update_option( 'pwseo_title_pattern_post', 'Article {separator} {post_title} {separator} {site_name}' );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Original Title',
			)
		);
		update_post_meta( $post_id, '_pwseo_title', 'Custom SEO Title' );

		$this->go_to( get_permalink( $post_id ) );

		$this->assertSame(
			'Article :: Custom SEO Title :: Resolver Site',
			$this->make_resolver()->resolve( $post_id )
		);
	}

	public function test_title_resolver_uses_social_context_options(): void {
		update_option( 'blogname', 'Social Site' );
		update_option( 'pwseo_social_title_separator', 'dash' );
		update_option( 'pwseo_social_title_default_pattern', '{post_title} {separator} shared by {site_name}' );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Social Context Post',
			)
		);

		$this->go_to( get_permalink( $post_id ) );

		$this->assertSame(
			'Social Context Post - shared by Social Site',
			$this->make_resolver()->resolve( $post_id, 'social' )
		);
	}

	public function test_explicit_post_uses_its_post_type_pattern_outside_singular_request(): void {
		update_option( 'pwseo_social_title_default_pattern', 'Default {post_title}' );
		update_option( 'pwseo_social_title_pattern_pwseo_story', 'Story social: {post_title}' );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Deterministic Story',
				'post_type'   => 'pwseo_story',
			)
		);

		$this->go_to( home_url( '/?s=unrelated-request' ) );

		$this->assertFalse( is_singular() );
		$this->assertSame(
			'Story social: Deterministic Story',
			$this->make_resolver()->resolve( $post_id, 'social' )
		);
	}

	public function test_explicit_post_ignores_ambient_homepage_pattern(): void {
		update_option( 'pwseo_title_homepage_en', 'Ambient homepage' );
		update_option( 'pwseo_title_pattern_pwseo_story', 'Explicit story: {post_title}' );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Unrelated Story',
				'post_type'   => 'pwseo_story',
			)
		);

		$this->go_to( home_url( '/' ) );

		$this->assertTrue( is_front_page() );
		$this->assertSame(
			'Explicit story: Unrelated Story',
			$this->make_resolver()->resolve( $post_id )
		);
	}

	public function test_explicit_post_resolves_inside_its_content_language(): void {
		update_option( 'pwseo_title_pattern_pwseo_story', '{post_title}' );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'English Story',
				'post_type'   => 'pwseo_story',
			)
		);
		$provider = new PWSEO_Title_Resolver_Test_Language_Provider();
		$filter   = static function ( string $title, int $resolved_post_id ) use ( $provider, $post_id ): string {
			if ( $post_id === $resolved_post_id && 'de' === $provider->active_language ) {
				return 'Deutsche Geschichte';
			}

			return $title;
		};
		add_filter( 'the_title', $filter, 10, 2 );

		try {
			$title = ( new Title_Resolver( $provider ) )->resolve( $post_id );
		} finally {
			remove_filter( 'the_title', $filter, 10 );
		}

		$this->assertSame( 'Deutsche Geschichte', $title );
		$this->assertSame( array( 'de' ), $provider->resolved_languages );
	}

	public function test_current_archive_request_keeps_archive_placeholder_resolution(): void {
		update_option( 'pwseo_title_default_pattern', 'Archive: {archive_title}' );

		$this->go_to( get_post_type_archive_link( 'pwseo_story' ) );

		$this->assertTrue( is_post_type_archive( 'pwseo_story' ) );
		$this->assertSame( 'Archive: Stories', $this->make_resolver()->resolve() );
	}

	public function test_homepage_pattern_takes_precedence_for_front_page(): void {
		update_option( 'blogname', 'Homepage Site' );
		update_option( 'show_on_front', 'posts' );
		update_option( 'pwseo_title_homepage_en', 'Home {separator} {site_name}' );

		$this->go_to( home_url( '/' ) );

		$this->assertSame( 'Home | Homepage Site', $this->make_resolver()->resolve() );
	}

	public function test_title_rewrite_replaces_existing_title_and_preserves_head_markup(): void {
		update_option( 'blogname', 'Rewrite Site' );
		update_option( 'pwseo_title_default_pattern', '{post_title} {separator} {site_name}' );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Rewrite Post',
			)
		);
		$this->go_to( get_permalink( $post_id ) );

		$feature = new Title_Rewrite_Feature( new Null_Provider() );
		$feature->set_title_resolver( $this->make_resolver() );

		ob_start();
		$feature->start_title_buffer();
		echo "\n<title>Original Browser Title</title>\n<meta name=\"viewport\" content=\"width=device-width\">";
		$feature->end_title_buffer();
		$output = (string) ob_get_clean();

		$this->assertStringStartsWith( '<title>Rewrite Post | Rewrite Site</title>', $output );
		$this->assertStringNotContainsString( 'Original Browser Title', $output );
		$this->assertStringContainsString( '<meta name="viewport" content="width=device-width">', $output );
	}

	public function test_empty_archives_resolve_without_strict_type_error(): void {
		update_option( 'pwseo_title_default_pattern', 'Archive: {archive_title}' );
		register_taxonomy( 'pwseo_topic', 'pwseo_story', array( 'public' => true ) );

		try {
			$cat   = self::factory()->category->create_and_get( array( 'name' => 'Empty Category' ) );
			$tag   = self::factory()->tag->create_and_get( array( 'name' => 'Empty Tag' ) );
			$topic = self::factory()->term->create_and_get(
				array(
					'taxonomy' => 'pwseo_topic',
					'name'     => 'Empty Topic',
				)
			);

			$this->go_to( get_category_link( $cat ) );
			$this->assertSame( 'Archive: Empty Category', $this->make_resolver()->resolve() );

			$this->go_to( get_tag_link( $tag ) );
			$this->assertSame( 'Archive: Empty Tag', $this->make_resolver()->resolve() );

			$this->go_to( get_term_link( $topic ) );
			$this->assertSame( 'Archive: Empty Topic', $this->make_resolver()->resolve() );

			$this->go_to( get_post_type_archive_link( 'pwseo_story' ) );
			$this->assertSame( 'Archive: Stories', $this->make_resolver()->resolve() );

			// Empty date archives with 0 posts trigger single_month_title() === false and get_the_date() === false fallbacks.
			$this->go_to( home_url( '/' ) );
			unset( $GLOBALS['post'] );

			$date_query             = $GLOBALS['wp_query'];
			$date_query->is_home    = false;
			$date_query->is_404     = false;
			$date_query->is_archive = true;
			$date_query->is_date    = true;
			$date_query->is_year    = true;
			$date_query->is_month   = false;
			$date_query->is_day     = false;
			$date_query->posts      = array();
			$date_query->post       = null;
			$date_query->set( 'year', 2024 );
			$date_query->set( 'monthnum', 0 );
			$date_query->set( 'day', 0 );
			$date_query->set( 'm', '' );
			$this->assertSame( 'Archive: 2024', $this->make_resolver()->resolve() );

			// Empty month archive where m is not set forces single_month_title() === false fallback to year/monthnum.
			$date_query->is_year  = false;
			$date_query->is_month = true;
			$date_query->set( 'year', 2024 );
			$date_query->set( 'monthnum', 6 );
			$date_query->set( 'm', '' );
			$resolved_month = $this->make_resolver()->resolve();
			$this->assertStringContainsString( '2024', $resolved_month );

			$date_query->is_month = false;
			$date_query->is_day   = true;
			$date_query->set( 'day', 15 );
			$resolved_day = $this->make_resolver()->resolve();
			$this->assertNotSame( 'Archive: ', $resolved_day );
			$this->assertStringContainsString( '2024', $resolved_day );
		} finally {
			unregister_taxonomy( 'pwseo_topic' );
		}
	}

	public function test_resolve_pattern_evaluates_placeholders_lazily(): void {
		$cat = self::factory()->category->create_and_get( array( 'name' => 'Lazy Category' ) );
		$this->go_to( get_category_link( $cat ) );

		$archive_evaluations = 0;
		$filter              = static function ( string $title ) use ( &$archive_evaluations ): string {
			++$archive_evaluations;
			return $title;
		};
		add_filter( 'single_cat_title', $filter );

		try {
			update_option( 'pwseo_title_default_pattern', 'Static Custom Title' );
			$this->assertSame( 'Static Custom Title', $this->make_resolver()->resolve() );
			$this->assertSame( 0, $archive_evaluations );

			update_option( 'pwseo_title_default_pattern', 'Category: {archive_title}' );
			$this->assertSame( 'Category: Lazy Category', $this->make_resolver()->resolve() );
			$this->assertSame( 1, $archive_evaluations );
		} finally {
			remove_filter( 'single_cat_title', $filter );
		}
	}
}
