<?php
/**
 * End-to-end JSON-LD @graph coverage across every page/context type.
 *
 * Renders the REAL combined wp_head output of the fully-booted plugin for each
 * WordPress query context (front page variants, singular, hierarchy, CPT,
 * taxonomy, date, author, search, 404, pagination) and proves, from first
 * principles, that the unified @graph is structurally sound and carries the
 * exact page node the context demands.
 *
 * Extends the shared Schema_Graph_TestCase harness (auto-loaded by the test
 * bootstrap). Every test renders via graph_for() then runs assertGraphInvariants()
 * before any targeted node-shape assertion.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;

/**
 * Per-context @graph coverage suite.
 */
final class PageContextCoverageTest extends Schema_Graph_TestCase {

	/**
	 * Slug of the public custom post type registered for the CPT scenario.
	 *
	 * @var string
	 */
	private const CPT_SLUG = 'pwseo_doc';

	/**
	 * Slug of the public custom taxonomy registered for the taxonomy scenario.
	 *
	 * @var string
	 */
	private const TAX_SLUG = 'pwseo_topic';

	/**
	 * Restore front-page reading settings the scenarios mutate so suites stay
	 * order-independent.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		update_option( 'show_on_front', 'posts' );
		delete_option( 'page_on_front' );
		delete_option( 'page_for_posts' );
		update_option( 'posts_per_page', 10 );

		parent::tear_down();
	}

	/* --------------------------------------------------------------------- */
	/* Shared expectations                                                    */
	/* --------------------------------------------------------------------- */

	/**
	 * Assert the always-present site entities exist with the canonical @ids.
	 *
	 * Organization (default site representation) and WebSite are emitted on
	 * every page, and the WebSite publisher must route to the site entity.
	 *
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @return void
	 */
	private function assert_site_entities_present( array $graph ): void {
		$home = home_url( '/' );

		$this->assertNotNull(
			$this->node_by_id( $graph, Schema_Ids::organization( $home ) ),
			'Organization node must be present on every page.'
		);

		$website = $this->node_by_id( $graph, Schema_Ids::website( $home ) );
		$this->assertNotNull( $website, 'WebSite node must be present on every page.' );
		$this->assertArrayHasKey( 'inLanguage', $website, 'WebSite must declare inLanguage.' );
		$this->assertSame(
			Site_Entity::id( $home ),
			$website['publisher']['@id'] ?? null,
			'WebSite publisher must route to the site entity.'
		);
	}

	/**
	 * Assert the single page node has the expected @type, canonical @id, the
	 * WebSite isPartOf link, and a resolvable breadcrumb reference.
	 *
	 * @param array<int, array<string, mixed>> $graph         Graph nodes.
	 * @param string                           $expected_type Expected page @type.
	 * @param string                           $page_url      Canonical page URL.
	 * @return array<string, mixed> The asserted page node.
	 */
	private function assert_page_node( array $graph, string $expected_type, string $page_url ): array {
		$node = $this->node_of_type( $graph, $expected_type );
		$this->assertNotNull( $node, "Expected a {$expected_type} page node." );

		$home = home_url( '/' );
		$this->assertSame( Schema_Ids::webpage( $page_url ), $node['@id'], 'Page @id must be the canonical webpage anchor.' );
		$this->assertSame(
			array( '@id' => Schema_Ids::website( $home ) ),
			$node['isPartOf'],
			'Page node must be part of the WebSite.'
		);

		// Exactly one page node of any page family per page.
		$page_nodes = array_merge(
			$this->nodes_of_type( $graph, 'WebPage' ),
			$this->nodes_of_type( $graph, 'CollectionPage' ),
			$this->nodes_of_type( $graph, 'ProfilePage' )
		);
		$this->assertCount( 1, $page_nodes, 'Exactly one page node (WebPage/CollectionPage/ProfilePage) per page.' );

		return $node;
	}

	/**
	 * Assert a non-front page carries a breadcrumb reference AND that the
	 * referenced BreadcrumbList node exists with the matching @id.
	 *
	 * @param array<int, array<string, mixed>> $graph    Graph nodes.
	 * @param array<string, mixed>             $node     Page node.
	 * @param string                           $page_url Canonical page URL.
	 * @return array<string, mixed> The BreadcrumbList node.
	 */
	private function assert_breadcrumb_present( array $graph, array $node, string $page_url ): array {
		$breadcrumb_id = Schema_Ids::breadcrumb( $page_url );

		$this->assertSame(
			array( '@id' => $breadcrumb_id ),
			$node['breadcrumb'] ?? null,
			'Non-front page must reference its BreadcrumbList.'
		);

		$crumb = $this->node_by_id( $graph, $breadcrumb_id );
		$this->assertNotNull( $crumb, 'Referenced BreadcrumbList node must exist.' );
		$this->assertSame( 'BreadcrumbList', $crumb['@type'] );
		$this->assertNotEmpty( $crumb['itemListElement'], 'BreadcrumbList must carry list items.' );

		return $crumb;
	}

	/**
	 * Assert breadcrumb ListItem positions are a 1-based contiguous sequence.
	 *
	 * @param array<string, mixed> $crumb BreadcrumbList node.
	 * @return array<int, array<string, mixed>> The list items.
	 */
	private function assert_breadcrumb_positions( array $crumb ): array {
		$items = $crumb['itemListElement'];
		$position = 1;
		foreach ( $items as $item ) {
			$this->assertSame( 'ListItem', $item['@type'] );
			$this->assertSame( $position, $item['position'], 'ListItem positions must be 1-based and contiguous.' );
			$this->assertNotSame( '', (string) $item['name'], 'ListItem must carry a name.' );
			++$position;
		}

		return $items;
	}

	/* --------------------------------------------------------------------- */
	/* 1-2. Front-page variants                                               */
	/* --------------------------------------------------------------------- */

	public function test_static_page_as_front_page_emits_root_webpage_without_breadcrumb(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Welcome Home',
			)
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page_id );

		$home  = home_url( '/' );
		$graph = $this->graph_for( $home );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->node_of_type( $graph, 'WebPage' );
		$this->assertNotNull( $node );
		$this->assertSame( Schema_Ids::webpage( $home ), $node['@id'] );
		$this->assertSame(
			array( '@id' => Schema_Ids::website( $home ) ),
			$node['isPartOf']
		);

		// Front-page root: no breadcrumb reference and no BreadcrumbList node.
		$this->assertArrayNotHasKey( 'breadcrumb', $node, 'Front-page root must not reference a breadcrumb.' );
		$this->assertNull( $this->node_of_type( $graph, 'BreadcrumbList' ), 'Front-page root must not emit a BreadcrumbList.' );
	}

	public function test_blog_index_as_front_page_emits_collection_and_blog_without_breadcrumb(): void {
		// Base set_up leaves show_on_front = posts; ensure it for clarity.
		update_option( 'show_on_front', 'posts' );
		$this->make_post( array( 'post_title' => 'Front Blog Post' ) );

		$home  = home_url( '/' );
		$graph = $this->graph_for( $home );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->node_of_type( $graph, 'CollectionPage' );
		$this->assertNotNull( $node );
		$this->assertSame( Schema_Ids::webpage( $home ), $node['@id'] );

		// Blog node present and linked to the WebSite + this page.
		$blog = $this->node_of_type( $graph, 'Blog' );
		$this->assertNotNull( $blog, 'Posts index must emit a Blog node.' );
		$this->assertSame( array( '@id' => Schema_Ids::website( $home ) ), $blog['isPartOf'] );
		$this->assertSame( Site_Entity::ref( $home ), $blog['publisher'] );

		// Front-page root: no breadcrumb.
		$this->assertArrayNotHasKey( 'breadcrumb', $node );
		$this->assertNull( $this->node_of_type( $graph, 'BreadcrumbList' ) );
	}

	/* --------------------------------------------------------------------- */
	/* 3. Separate posts page                                                 */
	/* --------------------------------------------------------------------- */

	public function test_separate_posts_page_emits_collection_blog_and_breadcrumb(): void {
		$front_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Front',
			)
		);
		$posts_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Journal',
			)
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front_id );
		update_option( 'page_for_posts', $posts_id );

		$this->make_post( array( 'post_title' => 'A Journal Entry' ) );

		$posts_url = (string) get_permalink( $posts_id );
		$graph     = $this->graph_for( $posts_url );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'CollectionPage', $posts_url );

		// Blog node present on the posts index even when it is a separate page.
		$this->assertNotNull( $this->node_of_type( $graph, 'Blog' ), 'Separate posts page must emit a Blog node.' );

		// Breadcrumb: Home + the posts page.
		$crumb = $this->assert_breadcrumb_present( $graph, $node, $posts_url );
		$items = $this->assert_breadcrumb_positions( $crumb );
		$this->assertGreaterThanOrEqual( 2, count( $items ), 'Posts-page breadcrumb should include Home and the posts page.' );
	}

	/* --------------------------------------------------------------------- */
	/* 4. Single standard post                                                */
	/* --------------------------------------------------------------------- */

	public function test_single_standard_post_emits_webpage_blogposting_person_and_breadcrumb(): void {
		$author_id = $this->make_author( array( 'display_name' => 'Post Author' ) );
		$post_id   = $this->make_post(
			array(
				'post_title'  => 'A Standard Post',
				'post_author' => $author_id,
			)
		);

		$page  = (string) get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'WebPage', $page );
		$this->assertArrayHasKey( 'datePublished', $node );
		$this->assertArrayHasKey( 'dateModified', $node );

		// post-type default article schema is BlogPosting -> Article-family node present.
		$article = $this->node_of_type( $graph, 'BlogPosting' );
		$this->assertNotNull( $article, 'A standard post defaults to a BlogPosting node.' );
		$this->assertSame( Schema_Ids::webpage( $page ), $article['mainEntityOfPage']['@id'] );

		// Author Person node exists and is referenced by the article.
		$author_url = get_author_posts_url( $author_id );
		$this->assertNotNull(
			$this->node_by_id( $graph, Schema_Ids::person_author( $author_url ) ),
			'Author Person node must exist.'
		);
		$this->assertSame(
			Schema_Ids::person_author( $author_url ),
			$article['author']['@id']
		);

		// Breadcrumb present.
		$crumb = $this->assert_breadcrumb_present( $graph, $node, $page );
		$this->assert_breadcrumb_positions( $crumb );
	}

	/* --------------------------------------------------------------------- */
	/* 5. Single page (no article node by default)                            */
	/* --------------------------------------------------------------------- */

	public function test_single_page_emits_webpage_without_article_node(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'About Us',
			)
		);

		$page  = (string) get_permalink( $page_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'WebPage', $page );

		// 'page' post type defaults to article type 'none' -> no Article-family node.
		$this->assertNull( $this->node_of_type( $graph, 'Article' ), 'A page must not emit an Article node by default.' );
		$this->assertNull( $this->node_of_type( $graph, 'BlogPosting' ), 'A page must not emit a BlogPosting node by default.' );
		$this->assertNull( $this->node_of_type( $graph, 'NewsArticle' ), 'A page must not emit a NewsArticle node by default.' );

		// Breadcrumb present even for a top-level page (Home + current).
		$crumb = $this->assert_breadcrumb_present( $graph, $node, $page );
		$this->assert_breadcrumb_positions( $crumb );
	}

	/* --------------------------------------------------------------------- */
	/* 6. Hierarchical page parent/child                                      */
	/* --------------------------------------------------------------------- */

	public function test_hierarchical_child_page_breadcrumb_contains_home_parent_child(): void {
		$parent_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Parent Section',
			)
		);
		$child_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Child Page',
				'post_parent' => $parent_id,
			)
		);

		$page  = (string) get_permalink( $child_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'WebPage', $page );

		$crumb = $this->assert_breadcrumb_present( $graph, $node, $page );
		$items = $this->assert_breadcrumb_positions( $crumb );

		// Trail must be Home + Parent + Child (>= 3 items), names in order.
		$this->assertGreaterThanOrEqual( 3, count( $items ), 'Child-page breadcrumb must include Home, Parent and Child.' );

		$names = array_map( static fn( array $item ): string => (string) $item['name'], $items );
		$parent_pos = array_search( 'Parent Section', $names, true );
		$child_pos  = array_search( 'Child Page', $names, true );
		$this->assertNotFalse( $parent_pos, 'Breadcrumb must contain the parent page name.' );
		$this->assertNotFalse( $child_pos, 'Breadcrumb must contain the child page name.' );
		$this->assertLessThan( $child_pos, $parent_pos, 'Parent must precede child in the trail.' );
	}

	/* --------------------------------------------------------------------- */
	/* 7. Custom post type single                                             */
	/* --------------------------------------------------------------------- */

	public function test_custom_post_type_single_emits_webpage_without_article_node(): void {
		$this->register_doc_cpt();

		$cpt_id = self::factory()->post->create(
			array(
				'post_type'   => self::CPT_SLUG,
				'post_status' => 'publish',
				'post_title'  => 'A Documentation Entry',
			)
		);

		$page = (string) get_permalink( $cpt_id );
		// Rewrite-independent access; the canonical @id still resolves to $page.
		$graph = $this->graph_for( home_url( '/?post_type=' . self::CPT_SLUG . '&p=' . $cpt_id ) );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'WebPage', $page );

		// A CPT defaults to article type 'none' -> no Article-family node, graph valid.
		$this->assertNull( $this->node_of_type( $graph, 'Article' ) );
		$this->assertNull( $this->node_of_type( $graph, 'BlogPosting' ) );
		$this->assertNull( $this->node_of_type( $graph, 'NewsArticle' ) );

		// Singular CPT still gets a breadcrumb.
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::breadcrumb( $page ) ) );
		unset( $node );
	}

	/* --------------------------------------------------------------------- */
	/* 8-10. Taxonomy archives                                                */
	/* --------------------------------------------------------------------- */

	public function test_category_archive_emits_collection_page_with_breadcrumb_no_main_entity(): void {
		$cat_id = self::factory()->category->create( array( 'name' => 'Announcements' ) );
		$this->make_post(
			array(
				'post_title'    => 'Categorised Post',
				'post_category' => array( $cat_id ),
			)
		);

		$cat_url = (string) get_category_link( $cat_id );
		$graph   = $this->graph_for( $cat_url );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'CollectionPage', $cat_url );
		$this->assertArrayNotHasKey( 'mainEntity', $node, 'Category archive must not carry mainEntity.' );

		$crumb = $this->assert_breadcrumb_present( $graph, $node, $cat_url );
		$this->assert_breadcrumb_positions( $crumb );
	}

	public function test_tag_archive_emits_collection_page_with_breadcrumb(): void {
		$tag_id = self::factory()->tag->create( array( 'name' => 'launch' ) );
		$post_id = $this->make_post( array( 'post_title' => 'Tagged Post' ) );
		wp_set_post_tags( $post_id, array( 'launch' ) );

		$tag_url = (string) get_tag_link( $tag_id );
		$graph   = $this->graph_for( $tag_url );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'CollectionPage', $tag_url );

		$crumb = $this->assert_breadcrumb_present( $graph, $node, $tag_url );
		$this->assert_breadcrumb_positions( $crumb );
	}

	public function test_custom_taxonomy_archive_emits_collection_page(): void {
		$this->register_doc_cpt();
		$this->register_topic_taxonomy();

		$term = self::factory()->term->create(
			array(
				'taxonomy' => self::TAX_SLUG,
				'name'     => 'Performance',
			)
		);
		$cpt_id = self::factory()->post->create(
			array(
				'post_type'   => self::CPT_SLUG,
				'post_status' => 'publish',
				'post_title'  => 'Tuning Guide',
			)
		);
		wp_set_object_terms( $cpt_id, array( (int) $term ), self::TAX_SLUG );

		$term_url = get_term_link( (int) $term, self::TAX_SLUG );
		$this->assertNotWPError( $term_url );
		$term_url = (string) $term_url;

		$term_obj = get_term( (int) $term, self::TAX_SLUG );
		// Rewrite-independent access; the canonical @id still resolves to $term_url.
		$graph = $this->graph_for( home_url( '/?taxonomy=' . self::TAX_SLUG . '&term=' . $term_obj->slug ) );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'CollectionPage', $term_url );

		$crumb = $this->assert_breadcrumb_present( $graph, $node, $term_url );
		$this->assert_breadcrumb_positions( $crumb );
	}

	/* --------------------------------------------------------------------- */
	/* 11. Date archives (year / month / day)                                 */
	/* --------------------------------------------------------------------- */

	/**
	 * @dataProvider date_archive_provider
	 *
	 * @param string $granularity One of 'year', 'month', 'day'.
	 * @return void
	 */
	public function test_date_archive_emits_collection_page( string $granularity ): void {
		$post_date = '2024-03-09 08:30:00';
		$this->make_post(
			array(
				'post_title' => "Dated {$granularity} Post",
				'post_date'  => $post_date,
			)
		);

		switch ( $granularity ) {
			case 'year':
				$url = (string) get_year_link( 2024 );
				break;
			case 'month':
				$url = (string) get_month_link( 2024, 3 );
				break;
			default:
				$url = (string) get_day_link( 2024, 3, 9 );
				break;
		}

		$graph = $this->graph_for( $url );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'CollectionPage', $url );
		$this->assertSame( $url, $node['url'], 'Canonical URL must reflect the date archive URL.' );

		$crumb = $this->assert_breadcrumb_present( $graph, $node, $url );
		$this->assert_breadcrumb_positions( $crumb );
	}

	/**
	 * Date-archive granularities.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function date_archive_provider(): array {
		return array(
			'year'  => array( 'year' ),
			'month' => array( 'month' ),
			'day'   => array( 'day' ),
		);
	}

	/* --------------------------------------------------------------------- */
	/* 12. Author archive                                                     */
	/* --------------------------------------------------------------------- */

	public function test_author_archive_emits_profile_page_with_main_entity_person(): void {
		$author_id = $this->make_author( array( 'display_name' => 'Archived Author' ) );
		$this->make_post(
			array(
				'post_title'  => 'Authored Post',
				'post_author' => $author_id,
			)
		);

		$author_url = get_author_posts_url( $author_id );
		$graph      = $this->graph_for( $author_url );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'ProfilePage', $author_url );

		// mainEntity references the author Person @id, which exists in the graph.
		$person_id = Schema_Ids::person_author( $author_url );
		$this->assertSame( array( '@id' => $person_id ), $node['mainEntity'] );
		$this->assertNotNull(
			$this->node_by_id( $graph, $person_id ),
			'Author Person node referenced by mainEntity must exist.'
		);

		$crumb = $this->assert_breadcrumb_present( $graph, $node, $author_url );
		$this->assert_breadcrumb_positions( $crumb );
	}

	/* --------------------------------------------------------------------- */
	/* 13. Search results                                                     */
	/* --------------------------------------------------------------------- */

	public function test_search_results_emit_webpage_with_breadcrumb_no_rich_nodes(): void {
		$this->make_post( array( 'post_title' => 'Findable Needle Post' ) );

		$search_url = (string) get_search_link( 'needle' );
		$graph      = $this->graph_for( $search_url );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		// Search is neither archive nor home -> WebPage, not CollectionPage.
		$node = $this->node_of_type( $graph, 'WebPage' );
		$this->assertNotNull( $node, 'Search results must use a WebPage node.' );
		$this->assertNull( $this->node_of_type( $graph, 'CollectionPage' ), 'Search results must not be a CollectionPage.' );

		// No article / blog rich nodes on a search page.
		$this->assertNull( $this->node_of_type( $graph, 'BlogPosting' ) );
		$this->assertNull( $this->node_of_type( $graph, 'Article' ) );
		$this->assertNull( $this->node_of_type( $graph, 'Blog' ) );

		// Breadcrumb present (Home + search label).
		$page_url = $node['url'];
		$crumb    = $this->assert_breadcrumb_present( $graph, $node, $page_url );
		$items    = $this->assert_breadcrumb_positions( $crumb );
		$this->assertGreaterThanOrEqual( 2, count( $items ), 'Search breadcrumb should include Home and the search label.' );
	}

	/* --------------------------------------------------------------------- */
	/* 14. 404                                                                */
	/* --------------------------------------------------------------------- */

	public function test_404_graph_has_no_page_node_but_satisfies_invariants(): void {
		// A non-existent post id forces a genuine 404 in the test environment.
		$graph = $this->graph_for( home_url( '/?p=99999999' ) );
		$this->assertGraphInvariants();

		// Org + WebSite still present; referential integrity already proven by invariants.
		$this->assert_site_entities_present( $graph );

		// No page node of any family on a 404.
		$this->assertNull( $this->node_of_type( $graph, 'WebPage' ) );
		$this->assertNull( $this->node_of_type( $graph, 'CollectionPage' ) );
		$this->assertNull( $this->node_of_type( $graph, 'ProfilePage' ) );
	}

	/* --------------------------------------------------------------------- */
	/* 15. Paginated archive                                                  */
	/* --------------------------------------------------------------------- */

	public function test_paginated_blog_index_page_two_is_self_referencing_collection_page(): void {
		update_option( 'show_on_front', 'posts' );
		update_option( 'posts_per_page', 2 );

		// Five posts over two-per-page -> at least three pages.
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->make_post( array( 'post_title' => "Paged Post {$i}" ) );
		}

		// Use the rewrite-independent ?paged=2 form so the test reliably lands on a
		// paginated view regardless of rewrite-rule state in the test environment.
		$graph = $this->graph_for( home_url( '/?paged=2' ) );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		// Page node is the page-2 CollectionPage, self-referencing the paged canonical.
		$node = $this->node_of_type( $graph, 'CollectionPage' );
		$this->assertNotNull( $node );

		$expected = (string) get_pagenum_link( 2, false );
		$this->assertSame( $expected, $node['url'], 'Paged page node url must be the page-2 canonical.' );
		$this->assertSame( Schema_Ids::webpage( $expected ), $node['@id'], 'Paged page node @id must self-reference page 2.' );
	}

	/* --------------------------------------------------------------------- */
	/* 16. WebSite reconciliation across contexts                             */
	/* --------------------------------------------------------------------- */

	public function test_website_id_is_identical_on_front_page_and_single_post(): void {
		update_option( 'show_on_front', 'posts' );
		$post_id = $this->make_post( array( 'post_title' => 'Reconciled Post' ) );

		$home    = home_url( '/' );
		$home_id = Schema_Ids::website( $home );

		// Front page.
		$front_graph = $this->graph_for( $home );
		$this->assertGraphInvariants();
		$front_website = $this->node_by_id( $front_graph, $home_id );
		$this->assertNotNull( $front_website );
		$this->assertSame( $home_id, $front_website['@id'] );

		// Single post.
		$post_graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();
		$post_website = $this->node_by_id( $post_graph, $home_id );
		$this->assertNotNull( $post_website );
		$this->assertSame( $home_id, $post_website['@id'] );

		// Same site entity @id reconciles across both contexts.
		$this->assertSame( $front_website['@id'], $post_website['@id'] );
	}

	/* --------------------------------------------------------------------- */
	/* CPT / taxonomy registration helpers                                    */
	/* --------------------------------------------------------------------- */

	/**
	 * Register a public custom post type for CPT scenarios and flush rewrites.
	 *
	 * @return void
	 */
	private function register_doc_cpt(): void {
		register_post_type(
			self::CPT_SLUG,
			array(
				'label'       => 'Docs',
				'public'      => true,
				'has_archive' => true,
				'rewrite'     => array( 'slug' => 'docs' ),
				'supports'    => array( 'title', 'editor', 'author', 'thumbnail' ),
			)
		);

		flush_rewrite_rules( false );
	}

	/**
	 * Register a public custom taxonomy bound to the doc CPT and flush rewrites.
	 *
	 * @return void
	 */
	private function register_topic_taxonomy(): void {
		register_taxonomy(
			self::TAX_SLUG,
			array( self::CPT_SLUG ),
			array(
				'label'        => 'Topics',
				'public'       => true,
				'hierarchical' => false,
				'rewrite'      => array( 'slug' => 'topic' ),
			)
		);

		flush_rewrite_rules( false );
	}
}
