<?php
/**
 * Feed request enforcement and discovery integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Features\Feeds\Feature as Feeds_Feature;
use PressWOW\SEO\Features\Feature_Loader;
use PressWOW\SEO\Plugin;

final class FeedsFeatureIntegrationTest extends WP_UnitTestCase {

	private Feeds_Feature $feature;

	private int $author_id;

	private int $post_id;

	private int $page_id;

	private int $release_id;

	private int $category_id;

	private int $tag_id;

	private int $topic_id;

	private int $empty_category_id;

	/** @var array<string, string> */
	private array $captured_headers = array();

	private ?int $captured_status = null;

	public function set_up(): void {
		parent::set_up();

		$loader = Plugin::instance()->get_service( 'feature_loader' );
		$this->assertInstanceOf( Feature_Loader::class, $loader );

		$feature = $loader->get_feature( 'feeds' );
		$this->assertInstanceOf( Feeds_Feature::class, $feature );
		$this->feature = $feature;

		delete_option( 'pwseo_disabled_feed_families' );
		$this->initialize_test_permalinks();
		$this->register_test_content_types();
		$this->register_custom_feed();
		$this->install_test_rewrite_rules();
		$this->seed_content();
	}

	public function tear_down(): void {
		delete_option( 'pwseo_disabled_feed_families' );
		remove_action( 'do_feed_pwseo-custom', '__return_empty_string' );
		unregister_taxonomy( 'pwseo_topic' );
		unregister_taxonomy( 'pwseo_query_topic' );
		unregister_post_type( 'pwseo_release' );
		unregister_post_type( 'pwseo_query_release' );
		parent::tear_down();
	}

	public function test_registers_runtime_and_autodiscovery_hooks(): void {
		$this->assertSame( 10, has_filter( 'pre_handle_404', array( $this->feature, 'maybe_disable_feed' ) ) );
		$this->assertSame( 10, has_filter( 'redirect_canonical', array( $this->feature, 'prevent_disabled_feed_redirect' ) ) );

		$callbacks = array(
			'feed_links_show_posts_feed'                   => 'show_posts_feed_link',
			'feed_links_show_comments_feed'                => 'show_comments_feed_link',
			'feed_links_extra_show_post_comments_feed'     => 'show_post_comments_feed_link',
			'feed_links_extra_show_post_type_archive_feed' => 'show_post_type_archive_feed_link',
			'feed_links_extra_show_category_feed'          => 'show_category_feed_link',
			'feed_links_extra_show_tag_feed'               => 'show_tag_feed_link',
			'feed_links_extra_show_tax_feed'               => 'show_tax_feed_link',
			'feed_links_extra_show_author_feed'            => 'show_author_feed_link',
			'feed_links_extra_show_search_feed'            => 'show_search_feed_link',
		);

		foreach ( $callbacks as $hook => $callback ) {
			$this->assertNotFalse( has_filter( $hook, array( $this->feature, $callback ) ), $hook );
		}
	}

	public function test_enabled_feed_requests_are_untouched(): void {
		$result = $this->request( home_url( '/feed/' ) );

		$this->assertTrue( $result['is_feed'] );
		$this->assertFalse( $result['is_404'] );
		$this->assertNotSame( '', $result['query_feed'] );
		$this->assertSame( '', $result['query_error'] );
		$this->assertNotSame( 404, $result['status'] );
		$this->assertNotSame( false, apply_filters( 'redirect_canonical', home_url( '/feed/' ), home_url( '/feed' ) ) );
	}

	public function test_disabled_feed_uses_core_404_header_path_and_suppresses_canonical_redirect(): void {
		$this->disable( 'general' );

		$result = $this->request( home_url( '/feed/' ) );

		$this->assertFalse( $result['is_feed'] );
		$this->assertFalse( $result['is_comment_feed'] );
		$this->assertTrue( $result['is_404'] );
		$this->assertSame( '', $result['query_feed'] );
		$this->assertSame( '404', $result['query_error'] );
		$this->assertSame( '', $result['wp_feed'] );
		$this->assertSame( '404', $result['wp_error'] );
		$this->assertSame( 404, $result['status'] );
		$this->assertStringStartsWith( 'text/html;', $result['headers']['Content-Type'] ?? '' );
		$this->assertStringContainsString( 'no-cache', $result['headers']['Cache-Control'] ?? '' );
		$this->assertFalse( $result['headers']['Last-Modified'] ?? null );
		$this->assertArrayNotHasKey( 'ETag', $result['headers'] );
		$this->assertArrayNotHasKey( 'Location', $result['headers'] );
		$this->assertFalse( apply_filters( 'redirect_canonical', home_url( '/feed/' ), home_url( '/feed' ) ) );
	}

	public function test_earlier_pre_handle_404_preemption_is_preserved(): void {
		$this->disable( 'general' );
		$preempt = static fn (): string => 'claimed';
		add_filter( 'pre_handle_404', $preempt, 1 );

		$result = $this->request( home_url( '/feed/' ) );

		remove_filter( 'pre_handle_404', $preempt, 1 );
		$this->assertTrue( $result['is_feed'] );
		$this->assertFalse( $result['is_404'] );
		$this->assertNotSame( '', $result['query_feed'] );
		$this->assertNotSame( false, apply_filters( 'redirect_canonical', home_url( '/feed/' ), home_url( '/feed' ) ) );
	}

	public function test_request_marker_resets_and_reenabled_feed_is_untouched(): void {
		$this->disable( 'general' );
		$this->request( home_url( '/feed/' ) );
		$this->assertFalse( apply_filters( 'redirect_canonical', home_url( '/feed/' ), home_url( '/feed' ) ) );

		delete_option( 'pwseo_disabled_feed_families' );
		$result = $this->request( home_url( '/?feed=rss2' ) );

		$this->assertTrue( $result['is_feed'] );
		$this->assertFalse( $result['is_404'] );
		$this->assertNotSame( false, apply_filters( 'redirect_canonical', home_url( '/?feed=rss2' ), home_url( '/?feed=rss2' ) ) );
	}

	public function test_non_main_feed_query_does_not_reset_the_disabled_main_request_marker(): void {
		$this->disable( 'general' );
		$this->request( home_url( '/feed/' ) );
		delete_option( 'pwseo_disabled_feed_families' );
		$secondary_query = new WP_Query( array( 'feed' => 'rss2' ) );

		$result = $this->feature->maybe_disable_feed( false, $secondary_query );

		$this->assertFalse( $result );
		$this->assertTrue( $secondary_query->is_feed );
		$this->assertFalse( $secondary_query->is_404 );
		$this->assertSame( 'rss2', $secondary_query->get( 'feed' ) );
		$this->assertFalse( apply_filters( 'redirect_canonical', home_url( '/feed/' ), home_url( '/feed' ) ) );
	}

	public function test_non_main_disabled_feed_query_is_not_mutated(): void {
		$this->disable( 'general' );
		$this->request( home_url( '/feed/' ) );
		$secondary_query = new WP_Query( array( 'feed' => 'rss2' ) );

		$result = $this->feature->maybe_disable_feed( false, $secondary_query );

		$this->assertFalse( $result );
		$this->assertTrue( $secondary_query->is_feed );
		$this->assertFalse( $secondary_query->is_404 );
		$this->assertSame( 'rss2', $secondary_query->get( 'feed' ) );
		$this->assertSame( '', $secondary_query->get( 'error' ) );
		$this->assertFalse( apply_filters( 'redirect_canonical', home_url( '/feed/' ), home_url( '/feed' ) ) );
	}

	/**
	 * @dataProvider feed_format_provider
	 */
	public function test_disables_every_feed_format_for_pretty_and_query_requests( string $format, bool $pretty ): void {
		$this->disable( 'general' );
		$url = $pretty
		? home_url( '/feed/' . ( 'rss2' === $format ? '' : $format . '/' ) )
		: add_query_arg( 'feed', $format, home_url( '/' ) );

		$this->assertDisabledRequest( $url );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function feed_format_provider(): array {
		return array(
			'rss pretty'    => array( 'rss', true ),
			'rss query'     => array( 'rss', false ),
			'rss2 pretty'   => array( 'rss2', true ),
			'rss2 query'    => array( 'rss2', false ),
			'rdf pretty'    => array( 'rdf', true ),
			'rdf query'     => array( 'rdf', false ),
			'atom pretty'   => array( 'atom', true ),
			'atom query'    => array( 'atom', false ),
			'custom pretty' => array( 'pwseo-custom', true ),
			'custom query'  => array( 'pwseo-custom', false ),
		);
	}

	/**
	 * @dataProvider built_in_family_provider
	 */
	public function test_disables_each_built_in_family( string $family, string $route ): void {
		$this->disable( $family );
		$this->assertDisabledRequest( $this->route_url( $route ) );
	}

	public function test_general_family_disables_a_builtin_singular_withoutcomments_feed(): void {
		$this->disable( 'general' );

		$this->assertDisabledRequest( $this->singular_posts_feed_url( $this->post_id ) );
	}

	public function test_general_family_disables_a_custom_singular_withoutcomments_feed(): void {
		$this->disable( 'general' );

		$this->assertDisabledRequest( $this->singular_posts_feed_url( $this->release_id, 'pwseo_release' ) );
	}

	public function test_post_type_archive_family_does_not_disable_a_custom_singular_withoutcomments_feed(): void {
		$this->disable( 'post_type__pwseo_release' );

		$result = $this->request( $this->singular_posts_feed_url( $this->release_id, 'pwseo_release' ) );

		$this->assertTrue( $result['is_feed'] );
		$this->assertTrue( $result['is_singular'] );
		$this->assertFalse( $result['is_comment_feed'] );
		$this->assertFalse( $result['is_404'] );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function built_in_family_provider(): array {
		return array(
			'general'                  => array( 'general', 'general' ),
			'global comments'          => array( 'global_comments', 'global_comments' ),
			'post comments'            => array( 'post_comments', 'post_comments' ),
			'page comments'            => array( 'post_comments', 'page_comments' ),
			'author'                   => array( 'author', 'author' ),
			'search'                   => array( 'search', 'search' ),
			'year'                     => array( 'date', 'year' ),
			'month'                    => array( 'date', 'month' ),
			'day'                      => array( 'date', 'day' ),
			'deprecated comments file' => array( 'global_comments', 'legacy_comments' ),
		);
	}

	/**
	 * @dataProvider contextual_family_provider
	 */
	public function test_dynamic_families_are_independent( string $disabled_family, string $disabled_route, string $enabled_route ): void {
		$this->disable( $disabled_family );

		$this->assertDisabledRequest( $this->route_url( $disabled_route ) );
		$enabled = $this->request( $this->route_url( $enabled_route ) );
		$this->assertTrue( $enabled['is_feed'] );
		$this->assertFalse( $enabled['is_404'] );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function contextual_family_provider(): array {
		return array(
			'category versus tag'        => array( 'taxonomy__category', 'category', 'tag' ),
			'tag versus category'        => array( 'taxonomy__post_tag', 'tag', 'category' ),
			'custom tax versus category' => array( 'taxonomy__pwseo_topic', 'topic', 'category' ),
			'post type versus general'   => array( 'post_type__pwseo_release', 'post_type', 'general' ),
		);
	}

	public function test_query_only_dynamic_routes_are_enforced_without_rewrite_feeds(): void {
		$this->disable( 'taxonomy__pwseo_query_topic', 'post_type__pwseo_query_release' );

		$this->assertDisabledRequest( home_url( '/?pwseo_query_topic=query-topic&feed=rss2' ) );
		$this->assertDisabledRequest( home_url( '/?post_type=pwseo_query_release&feed=rss2' ) );
	}

	public function test_combined_taxonomy_and_post_type_feed_requires_both_families(): void {
		$url = home_url( '/?post_type=pwseo_release&pwseo_topic=announcements&feed=rss2' );

		$enabled = $this->request( $url );
		$this->assertTrue( $enabled['is_feed'] );
		$this->assertTrue( $enabled['is_tax'] );
		$this->assertTrue( $enabled['is_post_type_archive'] );
		$this->assertFalse( $enabled['is_404'] );

		$this->disable( 'taxonomy__pwseo_topic' );
		$this->assertDisabledRequest( $url );

		$this->disable( 'post_type__pwseo_release' );
		$this->assertDisabledRequest( $url );
	}

	public function test_ignores_disabled_dynamic_identifiers_that_are_not_currently_eligible(): void {
		$this->disable( 'taxonomy__missing', 'post_type__missing' );

		$result = $this->request( home_url( '/feed/' ) );
		$this->assertTrue( $result['is_feed'] );
		$this->assertFalse( $result['is_404'] );
	}

	public function test_empty_archive_feed_is_disabled_from_resolved_archive_context(): void {
		$this->disable( 'taxonomy__category' );

		$this->assertDisabledRequest( get_category_feed_link( $this->empty_category_id, 'rss2' ) );
	}

	public function test_search_comment_feed_requires_both_global_comments_and_search(): void {
		$url = home_url( '/?s=needle&feed=comments-rss2' );

		$this->disable( 'global_comments' );
		$this->assertDisabledRequest( $url );

		$this->disable( 'search' );
		$this->assertDisabledRequest( $url );

		delete_option( 'pwseo_disabled_feed_families' );
		$result = $this->request( $url );
		$this->assertTrue( $result['is_feed'] );
		$this->assertTrue( $result['is_comment_feed'] );
		$this->assertTrue( $result['is_search'] );
	}

	public function test_autodiscovery_filters_each_family_in_its_resolved_context(): void {
		$cases = array(
			array( 'general', 'general', 'feed_links' ),
			array( 'post_comments', 'post', 'feed_links_extra' ),
			array( 'taxonomy__category', 'category_archive', 'feed_links_extra' ),
			array( 'taxonomy__post_tag', 'tag_archive', 'feed_links_extra' ),
			array( 'taxonomy__pwseo_topic', 'topic_archive', 'feed_links_extra' ),
			array( 'post_type__pwseo_release', 'post_type_archive', 'feed_links_extra' ),
			array( 'author', 'author_archive', 'feed_links_extra' ),
			array( 'search', 'search_archive', 'feed_links_extra' ),
		);

		foreach ( $cases as list( $family, $route, $renderer ) ) {
			delete_option( 'pwseo_disabled_feed_families' );
			$this->go_to( $this->route_url( $route ) );
			$feed_url       = esc_url( $this->discovery_feed_url( $family ) );
			$enabled_output = $this->capture_discovery( $renderer );
			$this->assertStringContainsString( 'href="' . $feed_url . '"', $enabled_output, $family . ' enabled' );

			$this->disable( $family );
			$this->go_to( $this->route_url( $route ) );
			$disabled_output = $this->capture_discovery( $renderer );
			$this->assertStringNotContainsString( 'href="' . $feed_url . '"', $disabled_output, $family . ' disabled' );
		}
	}

	public function test_date_archives_have_no_extra_autodiscovery_link(): void {
		$this->go_to( $this->route_url( 'year_archive' ) );
		$this->assertSame( '', $this->capture_discovery( 'feed_links_extra' ) );
	}

	/**
	 * @dataProvider comment_discovery_provider
	 */
	public function test_global_and_post_comment_autodiscovery_are_independent(
		bool $global_enabled,
		bool $post_enabled,
		bool $expect_global,
		bool $expect_post
	): void {
		$disabled = array();
		if ( ! $global_enabled ) {
			$disabled[] = 'global_comments';
		}
		if ( ! $post_enabled ) {
			$disabled[] = 'post_comments';
		}
		$this->disable( ...$disabled );

		$this->go_to( home_url( '/' ) );
		$general_links = $this->capture_discovery( 'feed_links' );
		$this->assertSame( $expect_global, str_contains( $general_links, 'Comments Feed' ) );

		$this->go_to( get_permalink( $this->post_id ) );
		$post_link = $this->capture_discovery( 'feed_links_extra' );
		$this->assertSame(
			$expect_post,
			str_contains( $post_link, 'Comments Feed' ),
			$post_link . ' | singular=' . ( is_singular() ? '1' : '0' ) . ' comments=' . ( comments_open( $this->post_id ) ? '1' : '0' )
		);
	}

	/**
	 * @return array<string, array{0: bool, 1: bool, 2: bool, 3: bool}>
	 */
	public function comment_discovery_provider(): array {
		return array(
			'both enabled'    => array( true, true, true, true ),
			'global disabled' => array( false, true, false, true ),
			'post disabled'   => array( true, false, true, false ),
			'both disabled'   => array( false, false, false, false ),
		);
	}

	public function test_post_comments_filter_preserves_an_unrelated_false_result(): void {
		$this->disable( 'global_comments' );
		$third_party = static fn (): bool => false;
		add_filter( 'feed_links_show_comments_feed', $third_party, 20 );

		$this->go_to( get_permalink( $this->post_id ) );
		$output = $this->capture_discovery( 'feed_links_extra' );

		remove_filter( 'feed_links_show_comments_feed', $third_party, 20 );
		$this->assertSame( '', $output );
	}

	public function test_post_comments_filter_preserves_an_earlier_post_filter_false_result(): void {
		$this->disable( 'global_comments' );
		$third_party = static fn (): bool => false;
		add_filter( 'feed_links_extra_show_post_comments_feed', $third_party, 5 );

		$this->go_to( get_permalink( $this->post_id ) );
		$output = $this->capture_discovery( 'feed_links_extra' );

		remove_filter( 'feed_links_extra_show_post_comments_feed', $third_party, 5 );
		$this->assertSame( '', $output );
	}

	public function test_requests_do_not_flush_rewrite_rules(): void {
		$flushes = 0;
		$counter = static function ( bool $hard ) use ( &$flushes ): bool {
			++$flushes;

			return $hard;
		};
		add_filter( 'flush_rewrite_rules_hard', $counter );
		$this->disable( 'general' );

		$this->request( home_url( '/feed/' ) );

		remove_filter( 'flush_rewrite_rules_hard', $counter );
		$this->assertSame( 0, $flushes );
	}

	private function register_test_content_types(): void {
		register_post_type(
			'pwseo_release',
			array(
				'public'       => true,
				'has_archive'  => 'releases',
				'rewrite'      => array(
					'slug'       => 'releases',
					'feeds'      => true,
					'with_front' => true,
				),
				'supports'     => array( 'title', 'editor', 'comments' ),
				'show_in_rest' => true,
				'label'        => 'Releases',
			)
		);

		register_post_type(
			'pwseo_query_release',
			array(
				'public'      => true,
				'has_archive' => true,
				'rewrite'     => array(
					'slug'       => 'query-releases',
					'feeds'      => false,
					'with_front' => true,
				),
				'supports'    => array( 'title', 'editor' ),
				'label'       => 'Query releases',
			)
		);

		register_taxonomy(
			'pwseo_topic',
			array( 'post', 'pwseo_release' ),
			array(
				'public'  => true,
				'rewrite' => array(
					'slug'  => 'topics',
					'feeds' => true,
				),
				'label'   => 'Topics',
			)
		);

		register_taxonomy(
			'pwseo_query_topic',
			'post',
			array(
				'public'  => true,
				'rewrite' => array(
					'slug'  => 'query-topics',
					'feeds' => false,
				),
				'label'   => 'Query topics',
			)
		);
	}

	private function register_custom_feed(): void {
		add_feed( 'pwseo-custom', '__return_empty_string' );
	}

	private function initialize_test_permalinks(): void {
		global $wp_rewrite;

		$wp_rewrite->init();
		$wp_rewrite->set_permalink_structure( '/%postname%/' );

		foreach ( array( 'category', 'post_tag' ) as $taxonomy_name ) {
			$taxonomy = get_taxonomy( $taxonomy_name );
			if ( $taxonomy instanceof WP_Taxonomy ) {
				$taxonomy->add_rewrite_rules();
			}
		}
	}

	private function install_test_rewrite_rules(): void {
		global $wp_rewrite;

		$wp_rewrite->matches = 'matches';
		$rules               = $wp_rewrite->rewrite_rules();
		$wp_rewrite->matches = '';
		add_filter( 'pre_option_rewrite_rules', static fn (): array => $rules );
	}

	private function seed_content(): void {
		$this->author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->post_id   = self::factory()->post->create(
			array(
				'post_author'    => $this->author_id,
				'post_date'      => '2026-03-14 10:30:00',
				'post_status'    => 'publish',
				'post_title'     => 'Needle release',
				'post_content'   => 'A needle in searchable content.',
				'comment_status' => 'open',
			)
		);
		$this->page_id   = self::factory()->post->create(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_title'     => 'Needle page',
				'comment_status' => 'open',
			)
		);

		$this->release_id = self::factory()->post->create(
			array(
				'post_type'   => 'pwseo_release',
				'post_status' => 'publish',
				'post_title'  => 'Needle custom release',
			)
		);
		self::factory()->post->create(
			array(
				'post_type'   => 'pwseo_query_release',
				'post_status' => 'publish',
				'post_title'  => 'Query release',
			)
		);

		$this->category_id       = self::factory()->category->create( array( 'slug' => 'news' ) );
		$this->empty_category_id = self::factory()->category->create( array( 'slug' => 'empty-news' ) );
		$this->tag_id            = self::factory()->tag->create( array( 'slug' => 'featured' ) );
		$this->topic_id          = self::factory()->term->create(
			array(
				'taxonomy' => 'pwseo_topic',
				'slug'     => 'announcements',
			)
		);
		$query_topic_id          = self::factory()->term->create(
			array(
				'taxonomy' => 'pwseo_query_topic',
				'slug'     => 'query-topic',
			)
		);

		wp_set_post_categories( $this->post_id, array( $this->category_id ) );
		wp_set_post_tags( $this->post_id, array( $this->tag_id ) );
		wp_set_object_terms( $this->post_id, array( $this->topic_id ), 'pwseo_topic' );
		wp_set_object_terms( $this->release_id, array( $this->topic_id ), 'pwseo_topic' );
		wp_set_object_terms( $this->post_id, array( $query_topic_id ), 'pwseo_query_topic' );
	}

	private function disable( string ...$families ): void {
		update_option( 'pwseo_disabled_feed_families', $families );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function request( string $url ): array {
		$this->captured_headers = array();
		$this->captured_status  = null;
		add_filter( 'status_header', array( $this, 'capture_status' ), 10, 2 );
		add_filter( 'wp_headers', array( $this, 'capture_headers' ) );

		$this->go_to( $url );

		remove_filter( 'status_header', array( $this, 'capture_status' ) );
		remove_filter( 'wp_headers', array( $this, 'capture_headers' ) );

		return array(
			'is_feed'              => $GLOBALS['wp_query']->is_feed,
			'is_comment_feed'      => $GLOBALS['wp_query']->is_comment_feed,
			'is_singular'          => $GLOBALS['wp_query']->is_singular,
			'is_search'            => $GLOBALS['wp_query']->is_search,
			'is_tax'               => $GLOBALS['wp_query']->is_tax,
			'is_post_type_archive' => $GLOBALS['wp_query']->is_post_type_archive,
			'is_404'               => $GLOBALS['wp_query']->is_404,
			'query_feed'           => $GLOBALS['wp_query']->get( 'feed' ),
			'query_error'          => $GLOBALS['wp_query']->get( 'error' ),
			'wp_feed'              => $GLOBALS['wp']->query_vars['feed'] ?? null,
			'wp_error'             => $GLOBALS['wp']->query_vars['error'] ?? null,
			'status'               => $this->captured_status,
			'headers'              => $this->captured_headers,
		);
	}

	public function capture_status( string $status_header, int $status_code ): string {
		$this->captured_status = $status_code;

		return $status_header;
	}

	/**
	 * @param array<string, string> $headers Headers emitted by WordPress.
	 * @return array<string, string>
	 */
	public function capture_headers( array $headers ): array {
		$this->captured_headers = $headers;

		return $headers;
	}

	private function assertDisabledRequest( string $url ): void {
		$result = $this->request( $url );

		$this->assertTrue( $result['is_404'], $url . ' ' . wp_json_encode( $result ) );
		$this->assertFalse( $result['is_feed'], $url );
		$this->assertSame( 404, $result['status'], $url );
	}

	private function route_url( string $route ): string {
		return match ( $route ) {
			'general'           => home_url( '/feed/' ),
			'global_comments'   => home_url( '/comments/feed/' ),
			'post_comments'     => get_post_comments_feed_link( $this->post_id, 'rss2' ),
			'page_comments'     => get_post_comments_feed_link( $this->page_id, 'rss2' ),
			'author'            => get_author_feed_link( $this->author_id, 'rss2' ),
			'search'            => get_search_feed_link( 'needle', 'rss2' ),
			'year'              => home_url( '/?year=2026&feed=rss2' ),
			'month'             => home_url( '/?year=2026&monthnum=3&feed=rss2' ),
			'day'               => home_url( '/?year=2026&monthnum=3&day=14&feed=rss2' ),
			'legacy_comments'   => home_url( '/wp-commentsrss2.php' ),
			'category'          => get_category_feed_link( $this->category_id, 'rss2' ),
			'tag'               => get_tag_feed_link( $this->tag_id, 'rss2' ),
			'topic'             => get_term_feed_link( $this->topic_id, 'pwseo_topic', 'rss2' ),
			'post_type'         => get_post_type_archive_feed_link( 'pwseo_release', 'rss2' ),
			'post'              => get_permalink( $this->post_id ),
			'category_archive'  => get_category_link( $this->category_id ),
			'tag_archive'       => get_tag_link( $this->tag_id ),
			'topic_archive'     => get_term_link( $this->topic_id, 'pwseo_topic' ),
			'post_type_archive' => get_post_type_archive_link( 'pwseo_release' ),
			'author_archive'    => get_author_posts_url( $this->author_id ),
			'search_archive'    => get_search_link( 'needle' ),
			'year_archive'      => get_year_link( 2026 ),
		};
	}

	private function discovery_feed_url( string $family ): string {
		return (string) match ( $family ) {
			'general'                    => get_feed_link(),
			'post_comments'              => get_post_comments_feed_link( $this->post_id ),
			'taxonomy__category'         => get_category_feed_link( $this->category_id ),
			'taxonomy__post_tag'         => get_tag_feed_link( $this->tag_id ),
			'taxonomy__pwseo_topic'      => get_term_feed_link( $this->topic_id, 'pwseo_topic' ),
			'post_type__pwseo_release'   => get_post_type_archive_feed_link( 'pwseo_release' ),
			'author'                     => get_author_feed_link( $this->author_id ),
			'search'                     => get_search_feed_link( 'needle' ),
		};
	}

	private function singular_posts_feed_url( int $post_id, string $post_type = 'post' ): string {
		$query_args = array(
			'p'               => $post_id,
			'feed'            => 'rss2',
			'withoutcomments' => 1,
		);

		if ( 'post' !== $post_type ) {
			$query_args['post_type'] = $post_type;
		}

		return add_query_arg( $query_args, home_url( '/' ) );
	}

	private function capture_discovery( string $renderer ): string {
		add_theme_support( 'automatic-feed-links' );
		ob_start();
		$renderer();

		return trim( (string) ob_get_clean() );
	}
}
