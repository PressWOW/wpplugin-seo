<?php
/**
 * SEO meta frontend integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Features\Feature_Loader;
use PressWOW\SEO\Features\SeoMeta\Admin_Bar_Dashboard;
use PressWOW\SEO\Features\SeoMeta\Feature as Seo_Meta_Feature;
use PressWOW\SEO\Plugin;

if ( ! class_exists( 'Jetpack' ) ) {
	class Jetpack {
		public static bool $seo_tools = false;

		public static function is_module_active( string $module ): bool {
			return 'seo-tools' === $module && self::$seo_tools;
		}
	}
}

final class SeoMetaFrontendOutputTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		Jetpack::$seo_tools = false;
		unset( $_GET['post'] );
		update_option( 'pwseo_robots_global_noindex', false );
		update_option( 'pwseo_robots_global_nofollow', false );
		update_option( 'pwseo_robots_post_index', 'global' );
		update_option( 'pwseo_robots_post_follow', 'global' );
		update_option( 'blog_public', 1 );
		foreach ( array( 'pwseo_social_profiles', 'pwseo_audiences', 'pwseo_schema_org_name_custom', 'pwseo_schema_org_url_custom', 'pwseo_schema_org_logo_custom' ) as $option ) {
			delete_option( $option );
		}
	}

	public function tear_down(): void {
		Jetpack::$seo_tools = false;
		unset( $_GET['post'] );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	private function get_feature(): Seo_Meta_Feature {
		$loader = Plugin::instance()->get_service( 'feature_loader' );
		$this->assertInstanceOf( Feature_Loader::class, $loader );
		$feature = $loader->get_feature( 'seo-meta' );
		$this->assertInstanceOf( Seo_Meta_Feature::class, $feature );
		return $feature;
	}

	private function render_meta_tags(): string {
		ob_start();
		$this->get_feature()->output_meta_tags();
		return (string) ob_get_clean();
	}

	private function render_wordpress_robots(): string {
		ob_start();
		wp_robots();
		return (string) ob_get_clean();
	}

	public function test_singular_output_includes_description_robots_open_graph_and_twitter_tags(): void {
		update_option( 'blogname', 'SEO Test Site' );
		update_option( 'pwseo_social_profiles', array( 'x' => 'https://x.com/PressWOW' ) );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Frontend SEO Post', 'post_content' => 'Frontend body.' ) );
		update_post_meta( $post_id, '_pwseo_description', 'Search description.' );
		update_post_meta( $post_id, '_pwseo_noindex', true );
		update_post_meta( $post_id, '_pwseo_nofollow', true );

		$this->go_to( get_permalink( $post_id ) );
		$output = $this->render_meta_tags();
		$robots = $this->render_wordpress_robots();

		$this->assertStringContainsString( '<meta name="description" content="Search description.">', $output );
		$this->assertStringNotContainsString( 'name="robots"', $output );
		$this->assertSame( 1, substr_count( $robots, "<meta name='robots'" ) );
		$this->assertStringContainsString( 'noindex', $robots );
		$this->assertStringContainsString( 'nofollow', $robots );
		$this->assertStringContainsString( '<meta property="og:title" content="Frontend SEO Post', $output );
		$this->assertStringContainsString( '<meta property="og:description" content="Search description.">', $output );
		$this->assertStringContainsString( '<meta property="og:type" content="article">', $output );
		$this->assertStringContainsString( '<meta name="twitter:title" content="Frontend SEO Post', $output );
		$this->assertStringContainsString( '<meta name="twitter:site" content="@PressWOW">', $output );
	}

	public function test_editorial_sidebar_meta_does_not_leak_into_public_head_output(): void {
		update_option( 'blogname', 'Sidebar Contract Site' );
		update_option( 'pwseo_audiences', array( 'aud_editor' => array( 'name' => 'Editors' ) ) );

		$author_id = self::factory()->user->create( array( 'display_name' => 'Contract Author', 'user_url' => 'https://example.org/contract-author/' ) );
		$post_id   = self::factory()->post->create( array( 'post_author' => $author_id, 'post_status' => 'publish', 'post_title' => 'Sidebar Contract Post', 'post_content' => 'Sidebar contract body.' ) );

		update_post_meta( $post_id, '_pwseo_title', 'Sidebar Custom Title' );
		update_post_meta( $post_id, '_pwseo_keywords', 'editorial, only' );
		update_post_meta( $post_id, '_pwseo_description', 'Sidebar custom description.' );
		update_post_meta( $post_id, '_pwseo_audiences', array( 'aud_editor' ) );
		update_post_meta( $post_id, '_pwseo_audience_awareness', array( 'problem-aware', 'solution-aware' ) );
		update_post_meta( $post_id, '_pwseo_noindex', true );
		update_post_meta( $post_id, '_pwseo_nofollow', false );

		$this->go_to( get_permalink( $post_id ) );
		$output = $this->render_meta_tags();

		$this->assertStringContainsString( '<meta name="description" content="Sidebar custom description.">', $output );
		$this->assertStringNotContainsString( 'name="robots"', $output );
		$this->assertSame( array( 'noindex' => true, 'follow' => true ), $this->get_feature()->filter_robots_directives( array() ) );
		$this->assertStringContainsString( '<meta property="og:title" content="Sidebar Custom Title">', $output );
		$this->assertStringContainsString( '<meta name="twitter:title" content="Sidebar Custom Title">', $output );
		$this->assertStringContainsString( '<meta name="author" content="Contract Author">', $output );
		$this->assertStringNotContainsString( 'editorial, only', $output );
		$this->assertStringNotContainsString( 'Editors', $output );
		$this->assertStringNotContainsString( 'problem-aware', $output );
	}

	public function test_custom_schema_author_emits_frontend_author_tags(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Custom Author Sidebar Post' ) );
		update_post_meta( $post_id, '_pwseo_schema_author_source', 'custom' );
		update_post_meta( $post_id, '_pwseo_schema_author_name', 'Sidebar Custom Author' );
		update_post_meta( $post_id, '_pwseo_schema_author_url', 'https://example.org/sidebar-author/' );

		$this->go_to( get_permalink( $post_id ) );
		$output = $this->render_meta_tags();

		$this->assertStringContainsString( '<meta name="author" content="Sidebar Custom Author">', $output );
		$this->assertStringContainsString( '<meta property="article:author" content="https://example.org/sidebar-author/">', $output );
	}

	/** @dataProvider robots_directives_provider */
	public function test_robots_directives_matrix( bool $singular, bool $global_noindex, bool $global_nofollow, ?bool $post_noindex, ?bool $post_nofollow, array $expected ): void {
		update_option( 'pwseo_robots_global_noindex', $global_noindex );
		update_option( 'pwseo_robots_global_nofollow', $global_nofollow );

		if ( $singular ) {
			$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
			if ( null !== $post_noindex ) {
				update_post_meta( $post_id, '_pwseo_noindex', $post_noindex );
			}
			if ( null !== $post_nofollow ) {
				update_post_meta( $post_id, '_pwseo_nofollow', $post_nofollow );
			}
			$this->go_to( get_permalink( $post_id ) );
		} else {
			$this->go_to( home_url( '/' ) );
		}

		$this->assertSame( $expected, $this->get_feature()->filter_robots_directives( array() ) );
	}

	public function robots_directives_provider(): array {
		return array(
			'singular default index/follow' => array( true, false, false, null, null, array() ),
			'singular global noindex'       => array( true, true, false, null, null, array( 'noindex' => true, 'follow' => true ) ),
			'singular meta nofollow'        => array( true, false, false, null, true, array( 'index' => true, 'nofollow' => true ) ),
			'singular global nofollow'      => array( true, false, true, null, null, array( 'index' => true, 'nofollow' => true ) ),
			'singular combined negative'    => array( true, false, false, true, true, array( 'noindex' => true, 'nofollow' => true ) ),
			'non-singular global noindex'   => array( false, true, true, null, null, array( 'noindex' => true, 'follow' => true ) ),
		);
	}

	public function test_post_type_robots_override_and_per_post_meta_take_precedence(): void {
		$feature = $this->get_feature();

		update_option( 'pwseo_robots_global_noindex', true );
		update_option( 'pwseo_robots_global_nofollow', true );
		update_option( 'pwseo_robots_post_index', 'index' );
		update_option( 'pwseo_robots_post_follow', 'nofollow' );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->go_to( get_permalink( $post_id ) );
		$this->assertSame( array( 'index' => true, 'nofollow' => true ), $feature->filter_robots_directives( array() ) );

		update_post_meta( $post_id, '_pwseo_noindex', true );
		update_post_meta( $post_id, '_pwseo_nofollow', false );
		$this->assertSame( array( 'noindex' => true, 'follow' => true ), $feature->filter_robots_directives( array() ) );
	}

	public function test_wp_robots_pipeline_preserves_core_directives_and_negative_restrictions(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $post_id, '_pwseo_nofollow', true );
		$this->go_to( get_permalink( $post_id ) );

		$directives = $this->get_feature()->filter_robots_directives(
			array( 'max-image-preview' => 'large', 'noarchive' => true, 'noindex' => true, 'index' => true, 'follow' => true )
		);

		$this->assertSame( 'large', $directives['max-image-preview'] );
		$this->assertTrue( $directives['noarchive'] );
		$this->assertTrue( $directives['noindex'] );
		$this->assertTrue( $directives['nofollow'] );
		$this->assertArrayNotHasKey( 'index', $directives );
		$this->assertArrayNotHasKey( 'follow', $directives );

		update_post_meta( $post_id, '_pwseo_noindex', true );
		delete_post_meta( $post_id, '_pwseo_nofollow' );
		$pipeline = apply_filters( 'wp_robots', array() );
		$this->assertSame( 'large', $pipeline['max-image-preview'] );
		$this->assertTrue( $pipeline['noindex'] );
		$this->assertTrue( $pipeline['follow'] );
	}

	public function test_front_page_and_static_homepage_open_graph_tags(): void {
		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$logo_url      = wp_get_attachment_url( $attachment_id );
		$this->assertIsString( $logo_url );

		update_option( 'blogname', 'Fallback Site' );
		update_option( 'blogdescription', 'Front page description.' );
		update_option( 'pwseo_schema_org_name_custom', true );
		update_option( 'pwseo_schema_org_name_en', 'Custom Site Name' );
		update_option( 'pwseo_schema_org_logo_custom', true );
		update_option( 'pwseo_schema_org_logo', $attachment_id );
		update_option( 'pwseo_social_profiles', array( 'x' => 'https://twitter.com/presswow_seo' ) );

		$this->go_to( home_url( '/' ) );
		$output = $this->render_meta_tags();

		$this->assertStringContainsString( '<meta property="og:type" content="website">', $output );
		$this->assertStringContainsString( '<meta property="og:site_name" content="Custom Site Name">', $output );
		$this->assertStringContainsString( '<meta property="og:logo" content="' . esc_url( $logo_url ) . '">', $output );
		$this->assertStringContainsString( '<meta name="twitter:creator" content="@presswow_seo">', $output );

		$front_page_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Static Front Page', 'post_type' => 'page' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front_page_id );
		update_option( 'pwseo_social_title_homepage_en', 'Configured social homepage' );
		$this->go_to( home_url( '/' ) );
		$static_output = $this->render_meta_tags();

		delete_option( 'pwseo_social_title_homepage_en' );
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', 0 );

		$this->assertStringContainsString( '<meta property="og:title" content="Configured social homepage">', $static_output );
		$this->assertStringContainsString( '<meta name="twitter:title" content="Configured social homepage">', $static_output );
	}

	public function test_oembed_returns_seo_link_payload_and_respects_explicit_post_type_pattern(): void {
		$author_id = self::factory()->user->create( array( 'display_name' => 'Original Author', 'user_url' => 'https://example.org/original-author/' ) );
		$post_id   = self::factory()->post->create( array( 'post_author' => $author_id, 'post_status' => 'publish', 'post_title' => 'Core oEmbed Response Post' ) );

		update_post_meta( $post_id, '_pwseo_title', 'Custom oEmbed SEO Title' );
		update_post_meta( $post_id, '_pwseo_schema_author_source', 'custom' );
		update_post_meta( $post_id, '_pwseo_schema_author_name', 'oEmbed Contract Author' );
		update_post_meta( $post_id, '_pwseo_schema_author_url', 'https://example.org/oembed-author/' );

		$this->go_to( (string) get_permalink( $post_id ) );
		$data = get_oembed_response_data( $post_id, 640 );

		$this->assertIsArray( $data );
		$this->assertSame( 'link', $data['type'] );
		$this->assertSame( 'Custom oEmbed SEO Title', $data['title'] );
		$this->assertSame( 'oEmbed Contract Author', $data['author_name'] );
		$this->assertSame( 'https://example.org/oembed-author/', $data['author_url'] );
		$this->assertArrayNotHasKey( 'html', $data );
		$this->assertArrayNotHasKey( 'width', $data );
		$this->assertArrayNotHasKey( 'height', $data );

		// Discovery links remain in wp_head.
		ob_start();
		do_action( 'wp_head' );
		$this->assertStringContainsString( 'type="application/json+oembed"', (string) ob_get_clean() );

		// Non-singular context still resolves explicit post-type social pattern.
		register_post_type( 'pwseo_embed', array( 'public' => true, 'label' => 'Embeds', 'supports' => array( 'title', 'editor' ) ) );
		update_option( 'pwseo_social_title_default_pattern', 'Default social: {post_title}' );
		update_option( 'pwseo_social_title_pattern_pwseo_embed', 'Embed social: {post_title}' );

		$embed_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Resolver Embed', 'post_type' => 'pwseo_embed' ) );
		$this->go_to( home_url( '/?s=unrelated-oembed-request' ) );

		try {
			$embed_data = get_oembed_response_data( $embed_id, 640 );
		} finally {
			delete_option( 'pwseo_social_title_default_pattern' );
			delete_option( 'pwseo_social_title_pattern_pwseo_embed' );
			unregister_post_type( 'pwseo_embed' );
		}

		$this->assertIsArray( $embed_data );
		$this->assertSame( 'Embed social: Resolver Embed', $embed_data['title'] );
	}

	public function test_sidebar_audiences_and_bulk_fields_contract(): void {
		update_option(
			'pwseo_audiences',
			array(
				'aud_1' => array( 'name' => 'Founders <b>Group</b>' ),
				'aud_2' => array( 'name' => 'Operators' ),
				'bad'   => 'not-array',
				'aud_3' => array( 'name' => '' ),
			)
		);

		$feature = $this->get_feature();
		$this->assertSame( array( array( 'id' => 'aud_1', 'name' => 'Founders Group' ), array( 'id' => 'aud_2', 'name' => 'Operators' ) ), $feature->get_sidebar_audiences() );

		$fields = $feature->register_bulk_fields( array(), 'post' );
		$keys   = array_column( $fields, 'key' );
		$this->assertContains( '_pwseo_title', $keys );
		$this->assertContains( '_pwseo_audiences', $keys );
		$this->assertContains( '_pwseo_audience_awareness', $keys );
		$this->assertSame( array(), $feature->register_bulk_fields( array(), 'attachment' ) );

		$audience_field = $fields[ array_search( '_pwseo_audiences', $keys, true ) ];
		$this->assertSame( array( 'aud_1' => 'Founders Group', 'aud_2' => 'Operators' ), $audience_field['options'] );
		$this->assertTrue( $audience_field['validate']( array( 'aud_1' ), 0, $audience_field ) );
		$this->assertInstanceOf( WP_Error::class, $audience_field['validate']( array( 'missing' ), 0, $audience_field ) );

		$awareness_field = $fields[ array_search( '_pwseo_audience_awareness', $keys, true ) ];
		$this->assertTrue( $awareness_field['validate']( array( 'problem-aware' ), 0, $awareness_field ) );
		$this->assertInstanceOf( WP_Error::class, $awareness_field['validate']( array( 'bad-awareness' ), 0, $awareness_field ) );
	}

	public function test_admin_bar_dashboard_scoring_rendering_and_edit_posts_css_gate(): void {
		$dashboard = new Admin_Bar_Dashboard(
			static fn ( int $id ): bool => (bool) get_post_meta( $id, '_pwseo_noindex', true ),
			static fn ( int $id ): bool => (bool) get_post_meta( $id, '_pwseo_nofollow', true ),
		);

		$this->assertSame( 100, $dashboard->calculate_seo_score( 'Title', str_repeat( 'd', 130 ), false ) );
		$this->assertSame( 40, $dashboard->calculate_seo_score( '', 'short', true ) );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Admin Bar Post' ) );
		$html    = $dashboard->render_dashboard( $post_id, 'Custom Bar Title', str_repeat( 'x', 180 ), true, false, 'article' );
		$this->assertStringContainsString( 'Custom Bar Title', $html );
		$this->assertStringContainsString( 'pwseo-d__chars--over', $html );
		$this->assertStringContainsString( 'noindex', $html );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->go_to( get_permalink( $post_id ) );
		update_post_meta( $post_id, '_pwseo_noindex', true );

		if ( ! class_exists( WP_Admin_Bar::class ) ) {
			require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		}

		$admin_bar = new WP_Admin_Bar();
		$dashboard->add_admin_bar_menu( $admin_bar );

		$panel_title = (string) $admin_bar->get_node( 'pwseo-panel' )->title;
		$this->assertNotNull( $admin_bar->get_node( 'pwseo' ) );
		$this->assertStringContainsString( 'pwseo-dot--warn', (string) $admin_bar->get_node( 'pwseo' )->title );
		$this->assertStringContainsString( 'Admin Bar Post', $panel_title );
		$this->assertStringContainsString( 'pwseo-d__edit-icon', $panel_title );
		$this->assertStringNotContainsString( 'dashicons-edit', $panel_title );

		// Inline admin-bar CSS is gated on edit_posts.
		if ( ! wp_style_is( 'admin-bar', 'registered' ) ) {
			wp_register_style( 'admin-bar', false, array(), PWSEO_VERSION );
		}
		wp_enqueue_style( 'admin-bar' );
		wp_styles()->add_data( 'admin-bar', 'after', array() );
		show_admin_bar( true );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$dashboard->enqueue_inline_css();
		$subscriber_after = wp_styles()->get_data( 'admin-bar', 'after' );
		$this->assertSame( array(), is_array( $subscriber_after ) ? $subscriber_after : array() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$dashboard->enqueue_inline_css();
		$editor_after = wp_styles()->get_data( 'admin-bar', 'after' );
		$css_text     = is_array( $editor_after ) ? implode( "\n", $editor_after ) : (string) $editor_after;
		$this->assertStringContainsString( '#wpadminbar #wp-admin-bar-pwseo', $css_text );

		wp_styles()->add_data( 'admin-bar', 'after', array() );
		wp_set_current_user( 0 );
	}

	public function test_enqueue_sidebar_outputs_script_configuration_with_ai_and_audience_data(): void {
		$feature = $this->get_feature();
		update_option( 'pwseo_schema_org_name_custom', true );
		update_option( 'pwseo_schema_org_name_en', 'Sidebar Site' );
		update_option( 'pwseo_title_separator', 'dash' );
		update_option( 'pwseo_audiences', array( 'aud_1' => array( 'name' => 'Editors' ) ) );

		foreach ( array( 'react-jsx-runtime', 'wp-components', 'wp-core-data', 'wp-data', 'wp-editor', 'wp-element', 'wp-i18n', 'wp-plugins', 'pwai-gutenberg' ) as $dep ) {
			wp_register_script( $dep, false, array(), '1.0', true );
		}

		$feature->enqueue_sidebar();

		$this->assertTrue( wp_script_is( 'pwseo-seo-sidebar', 'enqueued' ) );
		$script = wp_scripts()->registered['pwseo-seo-sidebar'] ?? null;
		$this->assertInstanceOf( _WP_Dependency::class, $script );
		$this->assertContains( 'pwai-gutenberg', $script->deps );

		$inline_data = wp_scripts()->get_data( 'pwseo-seo-sidebar', 'before' );
		$inline      = is_array( $inline_data ) ? implode( "\n", $inline_data ) : (string) $inline_data;
		$this->assertStringContainsString( 'pwseoSeoMeta', $inline );
		$this->assertStringContainsString( 'titleSuffixLength', $inline );
		$this->assertStringContainsString( 'Sidebar Site', $inline );
		$this->assertStringContainsString( 'aiTemplatePaths', $inline );
		$this->assertStringContainsString( 'aud_1', $inline );
		$this->assertStringContainsString( 'options-general.php?page=pwseo-audiences', $inline );
	}

	public function test_jetpack_connector_syncs_on_save_imports_once_and_syncs_bulk_edits(): void {
		$feature = $this->get_feature();
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );

		Jetpack::$seo_tools = true;
		wp_set_current_user( $editor );

		// 1. handle_save_post() syncs _pwseo_* meta to Jetpack SEO meta keys.
		$saved_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Jetpack Save Post' ) );
		update_post_meta( $saved_id, '_pwseo_title', 'Saved SEO Title' );
		update_post_meta( $saved_id, '_pwseo_description', 'Saved SEO Description' );
		update_post_meta( $saved_id, '_pwseo_noindex', true );

		$saved_post = get_post( $saved_id );
		$this->assertInstanceOf( WP_Post::class, $saved_post );
		$feature->handle_save_post( $saved_id, $saved_post );

		$this->assertSame( 'Saved SEO Title', get_post_meta( $saved_id, 'jetpack_seo_html_title', true ) );
		$this->assertSame( 'Saved SEO Description', get_post_meta( $saved_id, 'advanced_seo_description', true ) );
		$this->assertSame( '1', get_post_meta( $saved_id, 'jetpack_seo_noindex', true ) );

		// 2. maybe_import_connector_data() imports Jetpack meta into missing _pwseo_* meta without clobbering existing values.
		$import_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Jetpack Import Post' ) );
		update_post_meta( $import_id, 'jetpack_seo_html_title', 'Imported Jetpack Title' );
		update_post_meta( $import_id, 'advanced_seo_description', 'Imported Jetpack Description' );
		update_post_meta( $import_id, 'jetpack_seo_noindex', '1' );

		$_GET['post'] = (string) $import_id;
		$feature->maybe_import_connector_data();

		$this->assertSame( 'Imported Jetpack Title', get_post_meta( $import_id, '_pwseo_title', true ) );
		$this->assertSame( 'Imported Jetpack Description', get_post_meta( $import_id, '_pwseo_description', true ) );
		$this->assertTrue( (bool) get_post_meta( $import_id, '_pwseo_noindex', true ) );

		$existing_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Existing PWSEO Post' ) );
		update_post_meta( $existing_id, '_pwseo_title', 'Keep Existing Title' );
		update_post_meta( $existing_id, 'jetpack_seo_html_title', 'Jetpack Should Not Overwrite' );
		update_post_meta( $existing_id, 'advanced_seo_description', 'Jetpack Desc Should Not Clobber' );

		$_GET['post'] = (string) $existing_id;
		$feature->maybe_import_connector_data();

		$this->assertSame( 'Keep Existing Title', get_post_meta( $existing_id, '_pwseo_title', true ) );
		$this->assertSame( '', get_post_meta( $existing_id, '_pwseo_description', true ) );

		// 3. Bulk field validate callbacks sync updated values to Jetpack meta.
		$bulk_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Jetpack Bulk Post' ) );
		$fields  = array_column( $feature->register_bulk_fields( array(), 'post' ), null, 'key' );

		$this->assertTrue( $fields['_pwseo_title']['validate']( 'Bulk Synced Title', $bulk_id, $fields['_pwseo_title'] ) );
		$this->assertTrue( $fields['_pwseo_description']['validate']( 'Bulk Synced Description', $bulk_id, $fields['_pwseo_description'] ) );
		$this->assertTrue( $fields['_pwseo_noindex']['validate']( true, $bulk_id, $fields['_pwseo_noindex'] ) );

		$this->assertSame( 'Bulk Synced Title', get_post_meta( $bulk_id, 'jetpack_seo_html_title', true ) );
		$this->assertSame( 'Bulk Synced Description', get_post_meta( $bulk_id, 'advanced_seo_description', true ) );
		$this->assertSame( '1', get_post_meta( $bulk_id, 'jetpack_seo_noindex', true ) );
	}
}
