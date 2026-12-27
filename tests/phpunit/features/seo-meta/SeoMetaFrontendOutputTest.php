<?php
/**
 * SEO meta frontend integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Connectors\Jetpack_Connector;
use PressWOW\SEO\Features\Feature_Loader;
use PressWOW\SEO\Features\SeoMeta\Admin_Bar_Dashboard;
use PressWOW\SEO\Features\SeoMeta\Feature as Seo_Meta_Feature;
use PressWOW\SEO\Plugin;

final class PWSEO_Seo_Meta_Test_Connector extends Jetpack_Connector {

	/**
	 * @var array<int, array<string, mixed>>
	 */
	public array $writes = array();

	/**
	 * @param array<string, mixed> $read_data Connector data returned by read_meta().
	 */
	public function __construct(
		private bool $active = true,
		private array $read_data = array(),
	) {}

	public function is_active(): bool {
		return $this->active;
	}

	public function read_meta( int $post_id ): array {
		return $this->read_data;
	}

	public function write_meta( int $post_id, array $data ): void {
		$this->writes[] = array(
			'post_id' => $post_id,
			'data'    => $data,
		);
	}

	public function register_hooks(): void {}
}

final class SeoMetaFrontendOutputTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		update_option( 'pwseo_robots_global_noindex', false );
		update_option( 'pwseo_robots_global_nofollow', false );
		update_option( 'pwseo_robots_post_index', 'global' );
		update_option( 'pwseo_robots_post_follow', 'global' );
		update_option( 'blog_public', 1 );
		delete_option( 'pwseo_social_profiles' );
		delete_option( 'pwseo_audiences' );
		delete_option( 'pwseo_schema_org_name_custom' );
		delete_option( 'pwseo_schema_org_url_custom' );
		delete_option( 'pwseo_schema_org_logo_custom' );
	}

	private function get_feature(): Seo_Meta_Feature {
		$loader = Plugin::instance()->get_service( 'feature_loader' );
		$this->assertInstanceOf( Feature_Loader::class, $loader );

		$feature = $loader->get_feature( 'seo-meta' );
		$this->assertInstanceOf( Seo_Meta_Feature::class, $feature );

		return $feature;
	}

	private function invoke_private( object $object, string $method, array $args = array() ): mixed {
		$reflection = new ReflectionMethod( $object, $method );

		return $reflection->invokeArgs( $object, $args );
	}

	/**
	 * Override the active Jetpack connector instance for testing.
	 *
	 * @param Seo_Meta_Feature  $feature   SEO meta feature.
	 * @param Jetpack_Connector $connector Connector instance.
	 */
	private function set_connector( Seo_Meta_Feature $feature, Jetpack_Connector $connector ): void {
		$property = new ReflectionProperty( $feature, 'jetpack_connector' );
		$property->setValue( $feature, $connector );
	}

	/**
	 * Render the native WordPress robots tag.
	 */
	private function render_wordpress_robots(): string {
		ob_start();
		wp_robots();

		return (string) ob_get_clean();
	}

	public function test_singular_output_includes_description_robots_open_graph_and_twitter_tags(): void {
		update_option( 'blogname', 'SEO Test Site' );
		update_option( 'pwseo_social_profiles', array( 'x' => 'https://x.com/PressWOW' ) );

		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Frontend SEO Post',
				'post_content' => 'Frontend body.',
			)
		);

		update_post_meta( $post_id, '_pwseo_description', 'Search description.' );
		update_post_meta( $post_id, '_pwseo_noindex', true );
		update_post_meta( $post_id, '_pwseo_nofollow', true );

		$this->go_to( get_permalink( $post_id ) );

		$feature = $this->get_feature();

		ob_start();
		$feature->output_meta_tags();
		$output = (string) ob_get_clean();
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

	public function test_sidebar_meta_frontend_contract_for_all_non_schema_sections(): void {
		update_option( 'blogname', 'Sidebar Contract Site' );
		update_option(
			'pwseo_audiences',
			array(
				'aud_editor' => array( 'name' => 'Editors' ),
			)
		);

		$author_id = self::factory()->user->create(
			array(
				'display_name' => 'Contract Author',
				'user_url'     => 'https://example.org/contract-author/',
			)
		);
		$post_id   = self::factory()->post->create(
			array(
				'post_author'  => $author_id,
				'post_status'  => 'publish',
				'post_title'   => 'Sidebar Contract Post',
				'post_content' => 'Sidebar contract body.',
			)
		);

		update_post_meta( $post_id, '_pwseo_title', 'Sidebar Custom Title' );
		update_post_meta( $post_id, '_pwseo_keywords', 'editorial, only' );
		update_post_meta( $post_id, '_pwseo_description', 'Sidebar custom description.' );
		update_post_meta( $post_id, '_pwseo_audiences', array( 'aud_editor' ) );
		update_post_meta( $post_id, '_pwseo_audience_awareness', array( 'problem-aware', 'solution-aware' ) );
		update_post_meta( $post_id, '_pwseo_noindex', true );
		update_post_meta( $post_id, '_pwseo_nofollow', false );

		$this->go_to( get_permalink( $post_id ) );

		ob_start();
		$this->get_feature()->output_meta_tags();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( '<meta name="description" content="Sidebar custom description.">', $output );
		$this->assertStringNotContainsString( 'name="robots"', $output );
		$this->assertSame(
			array(
				'noindex' => true,
				'follow'  => true,
			),
			$this->get_feature()->filter_robots_directives( array() )
		);
		$this->assertStringContainsString( '<meta property="og:title" content="Sidebar Custom Title">', $output );
		$this->assertStringContainsString( '<meta property="og:description" content="Sidebar custom description.">', $output );
		$this->assertStringContainsString( '<meta name="twitter:title" content="Sidebar Custom Title">', $output );
		$this->assertStringContainsString( '<meta name="twitter:description" content="Sidebar custom description.">', $output );
		$this->assertStringContainsString( '<meta name="author" content="Contract Author">', $output );
		$this->assertStringNotContainsString( 'editorial, only', $output, 'SEO keywords are editorial sidebar data and must not emit public meta output.' );
		$this->assertStringNotContainsString( 'Editors', $output, 'Audience assignments are editorial sidebar data and must not emit public meta output.' );
		$this->assertStringNotContainsString( 'problem-aware', $output, 'Audience awareness is editorial sidebar data and must not emit public meta output.' );
	}

	public function test_sidebar_schema_author_custom_fields_emit_frontend_author_tags(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Custom Author Sidebar Post',
			)
		);

		update_post_meta( $post_id, '_pwseo_schema_author_source', 'custom' );
		update_post_meta( $post_id, '_pwseo_schema_author_name', 'Sidebar Custom Author' );
		update_post_meta( $post_id, '_pwseo_schema_author_url', 'https://example.org/sidebar-author/' );
		update_post_meta( $post_id, '_pwseo_schema_author_image', 'https://example.org/sidebar-author.jpg' );

		$this->go_to( get_permalink( $post_id ) );

		ob_start();
		$this->get_feature()->output_meta_tags();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( '<meta name="author" content="Sidebar Custom Author">', $output );
		$this->assertStringContainsString( '<meta property="article:author" content="https://example.org/sidebar-author/">', $output );
	}

	public function test_singular_index_follow_adds_no_plugin_directives(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$this->go_to( get_permalink( $post_id ) );

		$this->assertSame( array(), $this->get_feature()->filter_robots_directives( array() ) );
	}

	public function test_global_noindex_resolves_to_native_noindex_follow_directives(): void {
		update_option( 'pwseo_robots_global_noindex', true );
		update_option( 'pwseo_robots_global_nofollow', false );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$this->go_to( get_permalink( $post_id ) );

		$this->assertSame(
			array(
				'noindex' => true,
				'follow'  => true,
			),
			$this->get_feature()->filter_robots_directives( array() )
		);
	}

	public function test_singular_nofollow_resolves_to_native_index_nofollow_directives(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $post_id, '_pwseo_nofollow', true );

		$this->go_to( get_permalink( $post_id ) );

		$this->assertSame(
			array(
				'index'    => true,
				'nofollow' => true,
			),
			$this->get_feature()->filter_robots_directives( array() )
		);
	}

	public function test_global_nofollow_resolves_to_native_index_nofollow_directives(): void {
		update_option( 'pwseo_robots_global_nofollow', true );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$this->go_to( get_permalink( $post_id ) );

		$this->assertSame(
			array(
				'index'    => true,
				'nofollow' => true,
			),
			$this->get_feature()->filter_robots_directives( array() )
		);
	}

	public function test_singular_combined_negative_directives_use_native_array(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $post_id, '_pwseo_noindex', true );
		update_post_meta( $post_id, '_pwseo_nofollow', true );

		$this->go_to( get_permalink( $post_id ) );

		$this->assertSame(
			array(
				'noindex'  => true,
				'nofollow' => true,
			),
			$this->get_feature()->filter_robots_directives( array() )
		);
	}

	public function test_global_noindex_outputs_on_non_singular_public_context(): void {
		update_option( 'pwseo_robots_global_noindex', true );
		update_option( 'pwseo_robots_global_nofollow', true );

		$this->go_to( home_url( '/' ) );
		$this->assertFalse( is_singular() );

		$this->assertSame(
			array(
				'noindex' => true,
				'follow'  => true,
			),
			$this->get_feature()->filter_robots_directives( array() )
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

		$this->assertSame(
			array(
				'index'    => true,
				'nofollow' => true,
			),
			$feature->filter_robots_directives( array() )
		);

		update_post_meta( $post_id, '_pwseo_noindex', true );
		update_post_meta( $post_id, '_pwseo_nofollow', false );

		$this->assertSame(
			array(
				'noindex' => true,
				'follow'  => true,
			),
			$feature->filter_robots_directives( array() )
		);
	}

	public function test_native_filter_preserves_core_directives_and_negative_restrictions(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $post_id, '_pwseo_nofollow', true );

		$this->go_to( get_permalink( $post_id ) );

		$directives = $this->get_feature()->filter_robots_directives(
			array(
				'max-image-preview' => 'large',
				'noarchive'         => true,
				'noindex'           => true,
				'index'             => true,
				'follow'            => true,
			)
		);

		$this->assertSame( 'large', $directives['max-image-preview'] );
		$this->assertTrue( $directives['noarchive'] );
		$this->assertTrue( $directives['noindex'] );
		$this->assertTrue( $directives['nofollow'] );
		$this->assertArrayNotHasKey( 'index', $directives );
		$this->assertArrayNotHasKey( 'follow', $directives );
	}

	public function test_wordpress_filter_pipeline_keeps_max_image_preview_with_presswow_directives(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_post_meta( $post_id, '_pwseo_noindex', true );

		$this->go_to( get_permalink( $post_id ) );

		$directives = apply_filters( 'wp_robots', array() );

		$this->assertSame( 'large', $directives['max-image-preview'] );
		$this->assertTrue( $directives['noindex'] );
		$this->assertTrue( $directives['follow'] );
	}

	public function test_front_page_open_graph_uses_site_settings_logo_and_twitter_handle(): void {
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

		ob_start();
		$this->get_feature()->output_meta_tags();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( '<meta property="og:type" content="website">', $output );
		$this->assertStringContainsString( '<meta property="og:site_name" content="Custom Site Name">', $output );
		$this->assertStringContainsString( '<meta property="og:logo" content="' . esc_url( $logo_url ) . '">', $output );
		$this->assertStringContainsString( '<meta name="twitter:creator" content="@presswow_seo">', $output );
	}

	public function test_static_front_page_open_graph_keeps_social_homepage_pattern(): void {
		$front_page_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Static Front Page',
				'post_type'   => 'page',
			)
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front_page_id );
		update_option( 'pwseo_social_title_homepage_en', 'Configured social homepage' );
		$this->go_to( home_url( '/' ) );

		ob_start();
		$this->get_feature()->output_meta_tags();
		$output        = (string) ob_get_clean();
		$is_front_page = is_front_page();

		delete_option( 'pwseo_social_title_homepage_en' );
		update_option( 'show_on_front', 'posts' );
		update_option( 'page_on_front', 0 );

		$this->assertTrue( $is_front_page );
		$this->assertStringContainsString( '<meta property="og:title" content="Configured social homepage">', $output );
		$this->assertStringContainsString( '<meta name="twitter:title" content="Configured social homepage">', $output );
	}

	public function test_oembed_response_uses_link_response_shape(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'OEmbed SEO Post',
			)
		);
		$post    = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );

		$data = $this->get_feature()->filter_oembed_response(
			array(
				'title'  => 'Original',
				'type'   => 'rich',
				'html'   => '<iframe></iframe>',
				'width'  => 640,
				'height' => 360,
			),
			$post,
			640,
			360
		);

		$this->assertSame( 'link', $data['type'] );
		$this->assertArrayNotHasKey( 'html', $data );
		$this->assertArrayNotHasKey( 'width', $data );
		$this->assertArrayNotHasKey( 'height', $data );
		$this->assertStringContainsString( 'OEmbed SEO Post', (string) $data['title'] );
	}

	public function test_oembed_uses_explicit_post_type_social_pattern_outside_singular_request(): void {
		register_post_type(
			'pwseo_embed',
			array(
				'public'   => true,
				'label'    => 'Embeds',
				'supports' => array( 'title', 'editor' ),
			)
		);
		update_option( 'pwseo_social_title_default_pattern', 'Default social: {post_title}' );
		update_option( 'pwseo_social_title_pattern_pwseo_embed', 'Embed social: {post_title}' );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Resolver Embed',
				'post_type'   => 'pwseo_embed',
			)
		);
		$this->go_to( home_url( '/?s=unrelated-oembed-request' ) );

		try {
			$data = get_oembed_response_data( $post_id, 640 );
		} finally {
			delete_option( 'pwseo_social_title_default_pattern' );
			delete_option( 'pwseo_social_title_pattern_pwseo_embed' );
			unregister_post_type( 'pwseo_embed' );
		}

		$this->assertFalse( is_singular() );
		$this->assertIsArray( $data );
		$this->assertSame( 'Embed social: Resolver Embed', $data['title'] );
	}

	public function test_oembed_discovery_links_remain_in_frontend_head(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Discoverable oEmbed Post',
			)
		);
		$permalink = get_permalink( $post_id );
		$this->assertIsString( $permalink );

		$this->assertTrue( has_action( 'wp_head', 'wp_oembed_add_discovery_links', 4 ) );
		if ( 0 === did_action( 'wp_head' ) ) {
			$this->assertTrue( has_action( 'wp_head', 'wp_oembed_add_discovery_links', 10 ) );
		} elseif ( ! has_action( 'wp_head', 'wp_oembed_add_discovery_links', 10 ) ) {
			add_action( 'wp_head', 'wp_oembed_add_discovery_links' );
		}
		$this->assertNotFalse( has_action( 'wp_head', 'wp_oembed_add_host_js' ) );

		$this->go_to( $permalink );

		ob_start();
		do_action( 'wp_head' );
		$output = (string) ob_get_clean();

		$json_endpoint = get_oembed_endpoint_url( $permalink );
		$this->assertIsString( $json_endpoint );
		$this->assertStringContainsString( 'type="application/json+oembed"', $output );
		$this->assertStringContainsString( esc_url( $json_endpoint ), $output );

		if ( class_exists( 'SimpleXMLElement' ) ) {
			$xml_endpoint = get_oembed_endpoint_url( $permalink, 'xml' );
			$this->assertIsString( $xml_endpoint );
			$this->assertStringContainsString( 'type="text/xml+oembed"', $output );
			$this->assertStringContainsString( esc_url( $xml_endpoint ), $output );
		}
	}

	public function test_wordpress_oembed_response_returns_seo_link_payload_after_core_filter(): void {
		$author_id = self::factory()->user->create(
			array(
				'display_name' => 'Original WordPress Author',
				'user_url'     => 'https://example.org/original-author/',
			)
		);
		$post_id   = self::factory()->post->create(
			array(
				'post_author' => $author_id,
				'post_status' => 'publish',
				'post_title'  => 'Core oEmbed Response Post',
			)
		);
		$permalink = get_permalink( $post_id );
		$this->assertIsString( $permalink );

		update_post_meta( $post_id, '_pwseo_title', 'Custom oEmbed SEO Title' );
		update_post_meta( $post_id, '_pwseo_schema_author_source', 'custom' );
		update_post_meta( $post_id, '_pwseo_schema_author_name', 'oEmbed Contract Author' );
		update_post_meta( $post_id, '_pwseo_schema_author_url', 'https://example.org/oembed-author/' );

		$this->get_feature();
		$this->go_to( $permalink );

		$data = get_oembed_response_data( $post_id, 640 );

		$this->assertIsArray( $data );
		$this->assertSame( 'link', $data['type'] );
		$this->assertSame( 'Custom oEmbed SEO Title', $data['title'] );
		$this->assertSame( 'oEmbed Contract Author', $data['author_name'] );
		$this->assertSame( 'https://example.org/oembed-author/', $data['author_url'] );
		$this->assertArrayNotHasKey( 'html', $data );
		$this->assertArrayNotHasKey( 'width', $data );
		$this->assertArrayNotHasKey( 'height', $data );
	}

	public function test_sanitizers_drop_invalid_audience_values(): void {
		$feature = $this->get_feature();

		$this->assertSame(
			array( 'problem-aware', 'solution-aware' ),
			$feature->sanitize_audience_awareness(
				array( 'problem-aware', 'bad', 'solution-aware', 'problem-aware', array( 'nope' ) )
			)
		);

		$this->assertSame( array(), $feature->sanitize_audience_awareness( 'not-array' ) );
	}

	public function test_sidebar_audiences_assignments_and_bulk_fields_contract(): void {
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

		$this->assertSame(
			array(
				array( 'id' => 'aud_1', 'name' => 'Founders Group' ),
				array( 'id' => 'aud_2', 'name' => 'Operators' ),
			),
			$feature->get_sidebar_audiences()
		);
		$this->assertSame( array( 'aud_1', 'aud_2' ), $feature->sanitize_audience_assignments( array( 'aud_1', 'aud_2', 'aud_1', 'missing', array() ) ) );
		$this->assertSame( array(), $feature->sanitize_audience_assignments( 'aud_1' ) );

		$fields = $feature->register_bulk_fields( array(), 'post' );
		$keys   = array_column( $fields, 'key' );

		$this->assertContains( '_pwseo_title', $keys );
		$this->assertContains( '_pwseo_audiences', $keys );
		$this->assertContains( '_pwseo_audience_awareness', $keys );

		$audience_field = $fields[ array_search( '_pwseo_audiences', $keys, true ) ];
		$this->assertSame( array( 'aud_1' => 'Founders Group', 'aud_2' => 'Operators' ), $audience_field['options'] );
		$this->assertTrue( $audience_field['validate']( array( 'aud_1' ), 0, $audience_field ) );
		$this->assertInstanceOf( WP_Error::class, $audience_field['validate']( array( 'missing' ), 0, $audience_field ) );

		$awareness_field = $fields[ array_search( '_pwseo_audience_awareness', $keys, true ) ];
		$this->assertTrue( $awareness_field['validate']( array( 'problem-aware' ), 0, $awareness_field ) );
		$this->assertInstanceOf( WP_Error::class, $awareness_field['validate']( array( 'bad-awareness' ), 0, $awareness_field ) );
	}

	public function test_settings_save_render_and_admin_bar_dashboard(): void {
		$feature = $this->get_feature();

		$feature->save_settings(
			array(
				'pwseo_robots_global_noindex'  => '1',
				'pwseo_robots_global_nofollow' => '',
				'pwseo_robots_post_index'      => 'noindex',
				'pwseo_robots_post_follow'     => 'invalid',
				'pwseo_robots_page_index'      => 'index',
				'pwseo_robots_page_follow'     => 'nofollow',
			)
		);

		$this->assertTrue( (bool) get_option( 'pwseo_robots_global_noindex' ) );
		$this->assertFalse( (bool) get_option( 'pwseo_robots_global_nofollow' ) );
		$this->assertSame( 'noindex', get_option( 'pwseo_robots_post_index' ) );
		$this->assertSame( 'global', get_option( 'pwseo_robots_post_follow' ) );
		$this->assertSame( 'index', get_option( 'pwseo_robots_page_index' ) );
		$this->assertSame( 'nofollow', get_option( 'pwseo_robots_page_follow' ) );

		ob_start();
		$feature->render_settings();
		$settings_html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Search Engine Defaults', $settings_html );
		$this->assertStringContainsString( 'pwseo_robots_post_index', $settings_html );

		$dashboard = new Admin_Bar_Dashboard(
			static fn( int $id ): bool => (bool) get_post_meta( $id, '_pwseo_noindex', true ),
			static fn( int $id ): bool => (bool) get_post_meta( $id, '_pwseo_nofollow', true ),
		);

		$this->assertSame( 100, $dashboard->calculate_seo_score( 'Title', str_repeat( 'd', 130 ), false ) );
		$this->assertSame( 40, $dashboard->calculate_seo_score( '', 'short', true ) );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Admin Bar Post',
			)
		);

		$html = $dashboard->render_dashboard(
			$post_id,
			'Custom Bar Title',
			str_repeat( 'x', 180 ),
			true,
			false,
			'article'
		);

		$this->assertStringContainsString( 'SEO Score', $html );
		$this->assertStringContainsString( 'Custom Bar Title', $html );
		$this->assertStringContainsString( 'pwseo-d__chars--over', $html );
		$this->assertStringContainsString( 'noindex', $html );

		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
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
	}

	public function test_connector_sync_import_and_bulk_validation_paths(): void {
		$feature   = $this->get_feature();
		$active    = new PWSEO_Seo_Meta_Test_Connector(
			true,
			array(
				'_pwseo_title'       => 'Imported Title',
				'_pwseo_description' => 'Imported description.',
				'_pwseo_noindex'     => false,
				'_pwseo_nofollow'    => true,
			)
		);
		$inactive  = new PWSEO_Seo_Meta_Test_Connector( false );
		$admin_id  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$post_id   = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Connector Sync Post',
			)
		);
		$post      = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );
		wp_set_current_user( $admin_id );

		try {
			$this->set_connector( $feature, $inactive );

			update_post_meta( $post_id, '_pwseo_title', 'Saved Title' );
			update_post_meta( $post_id, '_pwseo_description', 'Saved Description' );
			update_post_meta( $post_id, '_pwseo_noindex', true );
			update_post_meta( $post_id, '_pwseo_nofollow', false );

			$feature->handle_save_post( $post_id, $post );
			$this->assertSame( array(), $inactive->writes );

			$this->set_connector( $feature, $active );

			$feature->handle_save_post( $post_id, $post );
			$this->assertCount( 1, $active->writes );
			$this->assertSame( $post_id, $active->writes[0]['post_id'] );
			$this->assertSame( 'Saved Title', $active->writes[0]['data']['_pwseo_title'] );
			$this->assertTrue( (bool) $active->writes[0]['data']['_pwseo_noindex'] );

			$_GET['post'] = (string) $post_id;
			$feature->maybe_import_connector_data();
			$this->assertSame( 'Saved Title', get_post_meta( $post_id, '_pwseo_title', true ), 'Existing SEO meta should block connector import.' );

			$import_post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
			$_GET['post']   = (string) $import_post_id;
			$feature->maybe_import_connector_data();

			$this->assertSame( 'Imported Title', get_post_meta( $import_post_id, '_pwseo_title', true ) );
			$this->assertSame( 'Imported description.', get_post_meta( $import_post_id, '_pwseo_description', true ) );
			$this->assertFalse( metadata_exists( 'post', $import_post_id, '_pwseo_noindex' ), 'False connector values are intentionally filtered out.' );
			$this->assertSame( '1', get_post_meta( $import_post_id, '_pwseo_nofollow', true ) );

			$fields      = $feature->register_bulk_fields( array(), 'post' );
			$title_field = $fields[0];
			$this->assertTrue( $title_field['validate']( 'Bulk Title', $post_id, $title_field ) );
			$last_write = $active->writes[ count( $active->writes ) - 1 ];
			$this->assertSame( 'Bulk Title', $last_write['data']['_pwseo_title'] );

			$noindex_field = array_values( array_filter( $fields, static fn( array $field ): bool => '_pwseo_noindex' === $field['key'] ) )[0];
			$this->assertTrue( $noindex_field['validate']( false, $post_id, $noindex_field ) );
			$last_write = $active->writes[ count( $active->writes ) - 1 ];
			$this->assertFalse( $last_write['data']['_pwseo_noindex'] );

			$this->assertSame( array(), $feature->register_bulk_fields( array(), 'attachment' ) );
		} finally {
			$this->set_connector( $feature, new Jetpack_Connector() );
		}
	}

	public function test_enqueue_sidebar_outputs_script_configuration_with_ai_and_audience_data(): void {
		$feature = $this->get_feature();
		update_option( 'pwseo_schema_org_name_custom', true );
		update_option( 'pwseo_schema_org_name_en', 'Sidebar Site' );
		update_option( 'pwseo_title_separator', 'dash' );
		update_option(
			'pwseo_audiences',
			array(
				'aud_1' => array( 'name' => 'Editors' ),
			)
		);

		wp_register_script( 'react-jsx-runtime', false, array(), '1.0', true );
		wp_register_script( 'wp-components', false, array(), '1.0', true );
		wp_register_script( 'wp-core-data', false, array(), '1.0', true );
		wp_register_script( 'wp-data', false, array(), '1.0', true );
		wp_register_script( 'wp-editor', false, array(), '1.0', true );
		wp_register_script( 'wp-element', false, array(), '1.0', true );
		wp_register_script( 'wp-i18n', false, array(), '1.0', true );
		wp_register_script( 'wp-plugins', false, array(), '1.0', true );
		wp_register_script( 'pwai-gutenberg', false, array(), '1.0', true );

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

	public function test_admin_bar_dashboard_inline_css_is_gated_on_edit_posts(): void {
		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Admin Bar CSS Gate',
			)
		);
		$this->go_to( get_permalink( $post_id ) );

		if ( ! wp_style_is( 'admin-bar', 'registered' ) ) {
			wp_register_style( 'admin-bar', false, array(), PWSEO_VERSION );
		}
		wp_enqueue_style( 'admin-bar' );
		wp_styles()->add_data( 'admin-bar', 'after', array() );

		$dashboard = new Admin_Bar_Dashboard(
			static fn( int $id ): bool => false,
			static fn( int $id ): bool => false,
		);

		show_admin_bar( true );

		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber_id );
		$dashboard->enqueue_inline_css();
		$subscriber_after = wp_styles()->get_data( 'admin-bar', 'after' );
		$this->assertSame( array(), is_array( $subscriber_after ) ? $subscriber_after : array() );

		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );
		$dashboard->enqueue_inline_css();
		$editor_after = wp_styles()->get_data( 'admin-bar', 'after' );
		$css_text     = is_array( $editor_after ) ? implode( "\n", $editor_after ) : (string) $editor_after;
		$this->assertStringContainsString( '#wpadminbar #wp-admin-bar-pwseo', $css_text );

		wp_styles()->add_data( 'admin-bar', 'after', array() );
		wp_set_current_user( 0 );
	}
}
