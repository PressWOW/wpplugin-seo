<?php
/**
 * Breadcrumb service integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Features\Breadcrumbs\Feature as Breadcrumbs_Feature;
use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Services\Breadcrumb_Service;

final class BreadcrumbServiceIntegrationTest extends WP_UnitTestCase {

	private function breadcrumb_node(): ?array {
		$lang      = new Null_Provider();
		$collector = new Graph_Collector( $lang );
		$collector->register_provider( new Breadcrumbs_Feature( $lang ) );

		$graph = $collector->build_graph( Schema_Context::for_current_request( $lang ) );
		foreach ( $graph['@graph'] as $node ) {
			if ( isset( $node['@type'] ) && 'BreadcrumbList' === $node['@type'] ) {
				return $node;
			}
		}
		return null;
	}

	public function set_up(): void {
		parent::set_up();

		update_option( 'pwseo_breadcrumb_show_home', '1' );
		update_option( 'pwseo_breadcrumb_include_current', '1' );
		foreach ( array( 'min_visible_items', 'max_visible_levels', 'home_title_en', 'search_label_en', '404_label_en', 'author_label_en', 'date_levels_post', 'taxonomies_post' ) as $suffix ) {
			delete_option( 'pwseo_breadcrumb_' . $suffix );
		}
	}

	private function make_block( int $post_id ): WP_Block {
		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( 'presswow-seo/breadcrumb' ) ) {
			register_block_type( PWSEO_PATH . 'blocks/breadcrumb/' );
		}
		$block          = new WP_Block( array( 'blockName' => 'presswow-seo/breadcrumb', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
		$block->context = array( 'postId' => $post_id );
		return $block;
	}

	/** @param object{count: int} $counter */
	private function make_counting_service( object $counter ): Breadcrumb_Service {
		return new class( new Null_Provider(), $counter ) extends Breadcrumb_Service {
			public function __construct( Null_Provider $provider, private object $counter ) {
				parent::__construct( $provider );
			}

			protected function build_resolved_trail( array $resolved_context ): ?array {
				++$this->counter->count;
				return parent::build_resolved_trail( $resolved_context );
			}
		};
	}

	private function render_settings_html( Breadcrumbs_Feature $feature ): string {
		ob_start();
		$feature->render_settings();
		return (string) ob_get_clean();
	}

	public function test_build_singular_trail_includes_home_parent_and_current_items(): void {
		update_option( 'pwseo_breadcrumb_home_title_en', 'Start' );

		$parent_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Parent Page' ) );
		$child_id  = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Child Page', 'post_parent' => $parent_id ) );

		$this->go_to( get_permalink( $child_id ) );
		$trail = ( new Breadcrumb_Service( new Null_Provider() ) )->build_canonical_trail( array() );

		$this->assertIsArray( $trail );
		$this->assertSame( 'page:' . $child_id, $trail['context_key'] );
		$this->assertSame( array( 'Start', 'Parent Page', 'Child Page' ), array_column( $trail['items'], 'label' ) );
		$this->assertTrue( $trail['items'][2]['is_current'] );
	}

	public function test_canonical_trail_memo_reuses_resolved_context_and_separates_explicit_ids(): void {
		$current_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Current memo post' ) );
		$other_id   = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Other memo post' ) );
		$this->go_to( get_permalink( $current_id ) );

		$counter = (object) array( 'count' => 0 );
		$service = $this->make_counting_service( $counter );

		$implicit = $service->build_canonical_trail( array() );
		$explicit = $service->build_canonical_trail( array( 'postId' => $current_id ) );

		$this->assertSame( $implicit, $explicit );
		$this->assertSame( 1, $counter->count );

		$other = $service->build_canonical_trail( array( 'postId' => $other_id ) );
		$this->assertSame( 'post:' . $other_id, $other['context_key'] );
		$this->assertSame( 2, $counter->count );

		$service->build_canonical_trail( array( 'postId' => $other_id ) );
		$this->assertSame( 2, $counter->count );
	}

	public function test_canonical_trail_memo_keeps_override_clones_isolated_and_reusable(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Override memo post' ) );
		$counter = (object) array( 'count' => 0 );
		$service = $this->make_counting_service( $counter );

		$shown  = $service->build_canonical_trail( array( 'postId' => $post_id ) );
		$hidden = $service->with_include_current( false )->build_canonical_trail( array( 'postId' => $post_id ) );

		$this->assertContains( 'Override memo post', array_column( $shown['items'], 'label' ) );
		$this->assertNotContains( 'Override memo post', array_column( $hidden['items'], 'label' ) );
		$this->assertSame( 2, $counter->count );

		$hidden_again = $service->with_include_current( false )->build_canonical_trail( array( 'postId' => $post_id ) );
		$shown_again  = $service->with_include_current( true )->build_canonical_trail( array( 'postId' => $post_id ) );

		$this->assertSame( $hidden, $hidden_again );
		$this->assertSame( $shown, $shown_again );
		$this->assertSame( 2, $counter->count );
	}

	public function test_canonical_trail_memo_caches_null_and_protects_cached_arrays_from_mutation(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Mutation-safe memo post' ) );
		$counter = (object) array( 'count' => 0 );
		$service = $this->make_counting_service( $counter );

		$this->assertNull( $service->build_canonical_trail( array( 'postId' => 999999999 ) ) );
		$this->assertNull( $service->build_canonical_trail( array( 'postId' => 999999999 ) ) );
		$this->assertSame( 1, $counter->count );

		$trail                         = $service->build_canonical_trail( array( 'postId' => $post_id ) );
		$original_current_label        = $trail['items'][1]['label'];
		$trail['items'][1]['label']    = 'Caller mutation';
		$trail['items'][1]['is_link']  = true;
		$trail['items'][1]['extraKey'] = 'Caller-only value';

		$again = $service->build_canonical_trail( array( 'postId' => $post_id ) );

		$this->assertSame( $original_current_label, $again['items'][1]['label'] );
		$this->assertFalse( $again['items'][1]['is_link'] );
		$this->assertArrayNotHasKey( 'extraKey', $again['items'][1] );
		$this->assertSame( 2, $counter->count );
	}

	public function test_schema_and_multiple_matching_blocks_reuse_one_canonical_trail_build(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Shared schema and block memo' ) );
		$this->go_to( get_permalink( $post_id ) );

		$counting_provider = new class() extends Null_Provider {
			public int $post_url_lookups = 0;

			public function get_exact_post_url( int $post_id ): string {
				++$this->post_url_lookups;
				return parent::get_exact_post_url( $post_id );
			}
		};

		$feature                            = new Breadcrumbs_Feature( $counting_provider );
		$nodes                              = $feature->provide_nodes( Schema_Context::for_current_request( $counting_provider ) );
		$previous_block_supports_context    = WP_Block_Supports::$block_to_render;
		WP_Block_Supports::$block_to_render = array( 'blockName' => 'presswow-seo/breadcrumb', 'attrs' => array() );

		try {
			$first  = $feature->render_breadcrumb_block( array(), '', $this->make_block( $post_id ) );
			$second = $feature->render_breadcrumb_block( array(), '', $this->make_block( $post_id ) );
		} finally {
			WP_Block_Supports::$block_to_render = $previous_block_supports_context;
		}

		$this->assertCount( 1, $nodes );
		$this->assertStringContainsString( 'Shared schema and block memo', $first );
		$this->assertSame( $first, $second );
		$this->assertSame( 1, $counting_provider->post_url_lookups );
	}

	public function test_post_trail_uses_posts_page_date_levels_and_deepest_term_path(): void {
		$home_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Front' ) );
		$blog_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Journal' ) );
		$parent  = self::factory()->category->create( array( 'name' => 'Parent Topic' ) );
		$child   = self::factory()->category->create( array( 'name' => 'Child Topic', 'parent' => $parent ) );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Breadcrumb Article', 'post_date' => '2026-05-03 10:00:00' ) );

		wp_set_post_categories( $post_id, array( $parent, $child ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home_id );
		update_option( 'page_for_posts', $blog_id );
		update_option( 'pwseo_breadcrumb_date_levels_post', array( 'year', 'month' ) );
		update_option( 'pwseo_breadcrumb_taxonomies_post', array( 'category' ) );

		$trail = ( new Breadcrumb_Service( new Null_Provider() ) )->build_canonical_trail( array( 'postId' => $post_id ) );

		$this->assertIsArray( $trail );
		$this->assertSame( 'singular:post', $trail['context_type'] );
		$this->assertSame( array( 'Home', 'Journal', '2026', 'May 2026', 'Parent Topic', 'Child Topic', 'Breadcrumb Article' ), array_column( $trail['items'], 'label' ) );
	}

	public function test_taxonomy_author_search_404_and_front_page_contexts(): void {
		$service  = new Breadcrumb_Service( new Null_Provider() );
		$front_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Welcome' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front_id );
		$this->assertSame( 'front-page', $service->build_canonical_trail( array( 'postId' => $front_id ) )['context_key'] );

		$parent = self::factory()->category->create( array( 'name' => 'Root Category' ) );
		$child  = self::factory()->category->create( array( 'name' => 'Nested Category', 'parent' => $parent ) );
		$this->go_to( get_category_link( $child ) );
		$category_trail = $service->build_canonical_trail( array() );
		$this->assertSame( 'taxonomy_archive:category', $category_trail['context_type'] );
		$this->assertSame( array( 'Home', 'Root Category', 'Nested Category' ), array_column( $category_trail['items'], 'label' ) );

		$user_id = self::factory()->user->create( array( 'display_name' => 'Ada Author' ) );
		update_option( 'pwseo_breadcrumb_author_label_en', 'Posts by' );
		$this->go_to( get_author_posts_url( $user_id ) );
		$this->assertSame( array( 'Home', 'Posts by Ada Author' ), array_column( $service->build_canonical_trail( array() )['items'], 'label' ) );

		update_option( 'pwseo_breadcrumb_search_label_en', 'Looking for' );
		$this->go_to( '/?s=structured+data' );
		$this->assertSame( 'search:structured%20data', $service->build_canonical_trail( array() )['context_key'] );
		$this->assertSame( array( 'Home', 'Looking for: structured data' ), array_column( $service->build_canonical_trail( array() )['items'], 'label' ) );

		update_option( 'pwseo_breadcrumb_404_label_en', 'Lost page' );
		$this->go_to( '/not-a-real-page/' );
		$GLOBALS['wp_query']->set_404();
		$this->assertSame( array( 'Home', 'Lost page' ), array_column( $service->build_canonical_trail( array() )['items'], 'label' ) );
	}

	public function test_feature_settings_defaults_sanitization_and_render_inputs(): void {
		$feature = new Breadcrumbs_Feature( new Null_Provider() );
		foreach ( array( 'show_home', 'include_current', 'max_visible_levels', 'min_visible_items' ) as $suffix ) {
			delete_option( 'pwseo_breadcrumb_' . $suffix );
		}

		$this->assertTrue( $feature->get_show_home() );
		$this->assertTrue( $feature->get_include_current() );
		$this->assertSame( 0, $feature->get_max_visible_levels() );
		$this->assertSame( 2, $feature->get_min_visible_items() );
		$this->assertMatchesRegularExpression( '/name="pwseo_breadcrumb_min_visible_items"[^>]*value=""/s', $this->render_settings_html( $feature ) );

		$feature->save_settings(
			array(
				'pwseo_breadcrumb_separator'          => 'custom',
				'pwseo_breadcrumb_separator_custom'   => '<b>></b>',
				'pwseo_breadcrumb_include_current'    => '1',
				'pwseo_breadcrumb_max_visible_levels' => '3',
				'pwseo_breadcrumb_min_visible_items'  => '2',
				'pwseo_breadcrumb_home_title_en'      => 'Start <b>Here</b>',
				'pwseo_breadcrumb_date_levels_post'   => array( 'year', 'month', 'script' ),
				'pwseo_breadcrumb_taxonomies_post'    => array( 'category', 'post_format', 'missing_tax' ),
			)
		);

		$this->assertSame( 'custom', get_option( 'pwseo_breadcrumb_separator' ) );
		$this->assertSame( '>', get_option( 'pwseo_breadcrumb_separator_custom' ) );
		$this->assertSame( '0', get_option( 'pwseo_breadcrumb_show_home' ) );
		$this->assertSame( '1', get_option( 'pwseo_breadcrumb_include_current' ) );
		$this->assertSame( 3, (int) get_option( 'pwseo_breadcrumb_max_visible_levels' ) );
		$this->assertSame( 2, (int) get_option( 'pwseo_breadcrumb_min_visible_items' ) );
		$this->assertSame( 'Start Here', get_option( 'pwseo_breadcrumb_home_title_en' ) );
		$this->assertSame( array( 'year', 'month' ), get_option( 'pwseo_breadcrumb_date_levels_post' ) );
		$this->assertSame( array( 'category' ), get_option( 'pwseo_breadcrumb_taxonomies_post' ) );

		$html = $this->render_settings_html( $feature );
		$this->assertStringContainsString( 'pwseo_breadcrumb_separator', $html );
		$this->assertStringContainsString( 'pwseo_breadcrumb_date_levels_post', $html );
		$this->assertStringContainsString( 'pwseo_breadcrumb_taxonomies_post', $html );
	}

	public function test_breadcrumb_block_render_honors_overrides_and_sanitizes_style_values(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Rendered Breadcrumb' ) );
		$this->go_to( get_permalink( $post_id ) );
		$GLOBALS['post'] = get_post( $post_id );
		setup_postdata( $GLOBALS['post'] );

		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( 'presswow-seo/breadcrumb' ) ) {
			register_block_type( PWSEO_PATH . 'blocks/breadcrumb/' );
		}

		$html = do_blocks( '<!-- wp:presswow-seo/breadcrumb {"includeCurrent":"hide","separatorOverride":"pipe","linkColor":"red;background:url(javascript:alert(1))","separatorColor":"#123456","currentColor":"rgb(1, 2, 3);"} /-->' );
		wp_reset_postdata();

		$this->assertStringContainsString( 'pwseo-breadcrumb', $html );
		$this->assertStringContainsString( '--pwseo-breadcrumb-separator-color:#123456', $html );
		$this->assertStringContainsString( '>|</span>', $html );
		$this->assertStringNotContainsString( 'javascript:alert', $html );
		$this->assertStringNotContainsString( 'Rendered Breadcrumb', $html );
	}

	public function test_schema_node_decouples_display_limits_strips_markup_and_omits_front_page(): void {
		$parent_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Parent Page' ) );
		$child_id  = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Child <script>alert(1)</script>', 'post_parent' => $parent_id ) );

		// Display limits that would collapse/hide the visual block must not gate or truncate schema.
		update_option( 'pwseo_breadcrumb_max_visible_levels', 1 );
		update_option( 'pwseo_breadcrumb_min_visible_items', 99 );

		$this->go_to( get_permalink( $child_id ) );
		$node = $this->breadcrumb_node();

		$this->assertIsArray( $node );
		$this->assertSame( 'BreadcrumbList', $node['@type'] );
		$this->assertSame( Schema_Ids::breadcrumb( get_permalink( $child_id ) ), $node['@id'] );
		$this->assertSame( array( 1, 2, 3 ), array_column( $node['itemListElement'], 'position' ) );
		$this->assertSame( 'Parent Page', $node['itemListElement'][1]['name'] );
		$this->assertArrayHasKey( 'item', $node['itemListElement'][0] );
		$this->assertArrayHasKey( 'item', $node['itemListElement'][2] );

		$json = (string) wp_json_encode( $node, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );
		$this->assertStringNotContainsString( '<script>', $json );
		$this->assertStringNotContainsString( '\\u003Cscript\\u003E', $json );
		$this->assertStringNotContainsString( '…', $json );

		// Structure settings still shape BreadcrumbList schema.
		update_option( 'pwseo_breadcrumb_include_current', '0' );
		$without_current = $this->breadcrumb_node();
		$this->assertIsArray( $without_current );
		$this->assertCount( 2, $without_current['itemListElement'] );

		// Front-page root emits no BreadcrumbList node.
		$front_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Welcome' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front_id );
		$this->go_to( get_permalink( $front_id ) );
		$this->assertNull( $this->breadcrumb_node() );
	}
}
