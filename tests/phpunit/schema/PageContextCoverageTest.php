<?php
/**
 * End-to-end JSON-LD @graph coverage across WordPress page and query contexts.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Features\SchemaArticle\Feature as Schema_Article_Feature;
use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Schema\Providers\WebPage_Provider;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;

final class PageContextCoverageTest extends Schema_Graph_TestCase {

	private const CPT_SLUG = 'pwseo_doc';
	private const TAX_SLUG = 'pwseo_topic';

	public function tear_down(): void {
		if ( taxonomy_exists( self::TAX_SLUG ) ) {
			unregister_taxonomy( self::TAX_SLUG );
		}
		if ( post_type_exists( self::CPT_SLUG ) ) {
			unregister_post_type( self::CPT_SLUG );
		}
		update_option( 'show_on_front', 'posts' );
		delete_option( 'page_on_front' );
		delete_option( 'page_for_posts' );
		update_option( 'posts_per_page', 10 );

		parent::tear_down();
	}

	/**
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 */
	private function assert_site_entities_present( array $graph ): void {
		$home = home_url( '/' );
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::organization( $home ) ) );

		$website = $this->node_by_id( $graph, Schema_Ids::website( $home ) );
		$this->assertNotNull( $website );
		$this->assertArrayHasKey( 'inLanguage', $website );
		$this->assertSame( Site_Entity::id( $home ), $website['publisher']['@id'] ?? null );
	}

	/**
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @return array<string, mixed>
	 */
	private function assert_page_node( array $graph, string $expected_type, string $page_url ): array {
		$node = $this->node_of_type( $graph, $expected_type );
		$this->assertNotNull( $node, "Expected a {$expected_type} page node." );
		$this->assertSame( Schema_Ids::webpage( $page_url ), $node['@id'] );
		$this->assertSame( array( '@id' => Schema_Ids::website( home_url( '/' ) ) ), $node['isPartOf'] );

		$page_nodes = array_merge(
			$this->nodes_of_type( $graph, 'WebPage' ),
			$this->nodes_of_type( $graph, 'CollectionPage' ),
			$this->nodes_of_type( $graph, 'ProfilePage' )
		);
		$this->assertCount( 1, $page_nodes, 'Exactly one page node per page.' );

		return $node;
	}

	/**
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @param array<string, mixed>             $node  Page node.
	 * @return array<int, array<string, mixed>> Validated ListItems.
	 */
	private function assert_breadcrumb( array $graph, array $node, string $page_url ): array {
		$breadcrumb_id = Schema_Ids::breadcrumb( $page_url );
		$this->assertSame( array( '@id' => $breadcrumb_id ), $node['breadcrumb'] ?? null );

		$crumb = $this->node_by_id( $graph, $breadcrumb_id );
		$this->assertNotNull( $crumb );
		$this->assertSame( 'BreadcrumbList', $crumb['@type'] );
		$this->assertNotEmpty( $crumb['itemListElement'] );

		$pos = 1;
		foreach ( $crumb['itemListElement'] as $item ) {
			$this->assertSame( 'ListItem', $item['@type'] );
			$this->assertSame( $pos, $item['position'] );
			$this->assertNotSame( '', (string) $item['name'] );
			++$pos;
		}

		return $crumb['itemListElement'];
	}

	public function test_static_front_page_emits_root_webpage_without_breadcrumb(): void {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Welcome Home' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page_id );

		$home  = home_url( '/' );
		$graph = $this->graph_for( $home );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'WebPage', $home );
		$this->assertArrayNotHasKey( 'breadcrumb', $node );
		$this->assertNull( $this->node_of_type( $graph, 'BreadcrumbList' ) );
	}

	public function test_blog_index_front_page_emits_collection_and_blog_without_breadcrumb(): void {
		update_option( 'show_on_front', 'posts' );
		$this->make_post( array( 'post_title' => 'Front Blog Post' ) );

		$home  = home_url( '/' );
		$graph = $this->graph_for( $home );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'CollectionPage', $home );
		$this->assertArrayNotHasKey( 'breadcrumb', $node );
		$this->assertNull( $this->node_of_type( $graph, 'BreadcrumbList' ) );

		$blog = $this->node_of_type( $graph, 'Blog' );
		$this->assertNotNull( $blog );
		$this->assertSame( array( '@id' => Schema_Ids::website( $home ) ), $blog['isPartOf'] );
		$this->assertSame( Site_Entity::ref( $home ), $blog['publisher'] );
		$this->assertNotEmpty( $blog['blogPost'] ?? array() );
	}

	public function test_separate_posts_page_emits_collection_blog_and_breadcrumb(): void {
		$front_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Front' ) );
		$posts_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Journal' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front_id );
		update_option( 'page_for_posts', $posts_id );
		$this->make_post( array( 'post_title' => 'Journal Entry' ) );

		$posts_url = (string) get_permalink( $posts_id );
		$graph     = $this->graph_for( $posts_url );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'CollectionPage', $posts_url );
		$this->assertNotNull( $this->node_of_type( $graph, 'Blog' ) );
		$this->assertGreaterThanOrEqual( 2, count( $this->assert_breadcrumb( $graph, $node, $posts_url ) ) );
	}

	public function test_single_post_emits_webpage_primary_image_article_person_and_breadcrumb(): void {
		$author_id = $this->make_author( array( 'display_name' => 'Post Author' ) );
		$post_id   = $this->make_post( array( 'post_title' => 'Standard Post', 'post_author' => $author_id ) );
		$this->set_featured_image( $post_id );

		$page  = (string) get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node     = $this->assert_page_node( $graph, 'WebPage', $page );
		$image_id = Schema_Ids::primary_image( $page );
		$this->assertArrayHasKey( 'datePublished', $node );
		$this->assertArrayHasKey( 'dateModified', $node );
		$this->assertSame( array( '@id' => $image_id ), $node['primaryImageOfPage'] );
		$this->assertSame( array( '@id' => $image_id ), $node['image'] );

		$image = $this->node_by_id( $graph, $image_id );
		$this->assertNotNull( $image );
		$this->assertSame( 'ImageObject', $image['@type'] );
		$this->assertArrayHasKey( 'contentUrl', $image );

		$article    = $this->node_of_type( $graph, 'BlogPosting' );
		$author_ref = Schema_Ids::person_author( get_author_posts_url( $author_id ) );
		$this->assertNotNull( $article );
		$this->assertSame( Schema_Ids::webpage( $page ), $article['mainEntityOfPage']['@id'] );
		$this->assertSame( $author_ref, $article['author']['@id'] );
		$this->assertNotNull( $this->node_by_id( $graph, $author_ref ) );

		$this->assert_breadcrumb( $graph, $node, $page );
	}

	public function test_single_page_hierarchical_breadcrumb_and_cpt_without_article(): void {
		$parent_id = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Parent Section' ) );
		$child_id  = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Child Page', 'post_parent' => $parent_id ) );

		$child_url = (string) get_permalink( $child_id );
		$graph     = $this->graph_for( $child_url );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'WebPage', $child_url );
		foreach ( array( 'Article', 'BlogPosting', 'NewsArticle' ) as $article_type ) {
			$this->assertNull( $this->node_of_type( $graph, $article_type ) );
		}

		$items      = $this->assert_breadcrumb( $graph, $node, $child_url );
		$names      = array_column( $items, 'name' );
		$parent_pos = array_search( 'Parent Section', $names, true );
		$child_pos  = array_search( 'Child Page', $names, true );
		$this->assertGreaterThanOrEqual( 3, count( $items ) );
		$this->assertNotFalse( $parent_pos );
		$this->assertNotFalse( $child_pos );
		$this->assertLessThan( $child_pos, $parent_pos );

		$this->register_doc_cpt();
		$cpt_id  = self::factory()->post->create( array( 'post_type' => self::CPT_SLUG, 'post_status' => 'publish', 'post_title' => 'Doc Entry' ) );
		$cpt_url = (string) get_permalink( $cpt_id );

		$cpt_graph = $this->graph_for( home_url( '/?post_type=' . self::CPT_SLUG . '&p=' . $cpt_id ) );
		$this->assertGraphInvariants();
		$cpt_node = $this->assert_page_node( $cpt_graph, 'WebPage', $cpt_url );
		$this->assertNull( $this->node_of_type( $cpt_graph, 'BlogPosting' ) );
		$this->assert_breadcrumb( $cpt_graph, $cpt_node, $cpt_url );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function archive_context_provider(): array {
		return array(
			'category'        => array( 'category' ),
			'tag'             => array( 'tag' ),
			'custom taxonomy' => array( 'custom_taxonomy' ),
			'date year'       => array( 'date_year' ),
			'date month'      => array( 'date_month' ),
			'date day'        => array( 'date_day' ),
		);
	}

	/**
	 * @dataProvider archive_context_provider
	 */
	public function test_archive_contexts_emit_collection_page( string $kind ): void {
		$canonical = '';
		$request   = '';

		if ( 'category' === $kind ) {
			$cat_id = self::factory()->category->create( array( 'name' => 'Announcements' ) );
			$this->make_post( array( 'post_category' => array( $cat_id ) ) );
			$canonical = (string) get_category_link( $cat_id );
			$request   = $canonical;
		} elseif ( 'tag' === $kind ) {
			$tag_id  = self::factory()->tag->create( array( 'name' => 'launch' ) );
			$post_id = $this->make_post();
			wp_set_post_tags( $post_id, array( 'launch' ) );
			$canonical = (string) get_tag_link( $tag_id );
			$request   = $canonical;
		} elseif ( 'custom_taxonomy' === $kind ) {
			$this->register_doc_cpt();
			$this->register_topic_taxonomy();
			$term_id = (int) self::factory()->term->create( array( 'taxonomy' => self::TAX_SLUG, 'name' => 'Performance' ) );
			$cpt_id  = self::factory()->post->create( array( 'post_type' => self::CPT_SLUG, 'post_status' => 'publish' ) );
			wp_set_object_terms( $cpt_id, array( $term_id ), self::TAX_SLUG );
			$term_url = get_term_link( $term_id, self::TAX_SLUG );
			$this->assertNotWPError( $term_url );
			$canonical = (string) $term_url;
			$request   = home_url( '/?taxonomy=' . self::TAX_SLUG . '&term=' . get_term( $term_id, self::TAX_SLUG )->slug );
		} else {
			$this->make_post( array( 'post_date' => '2024-03-09 08:30:00' ) );
			$canonical = match ( $kind ) {
				'date_year'  => (string) get_year_link( 2024 ),
				'date_month' => (string) get_month_link( 2024, 3 ),
				default      => (string) get_day_link( 2024, 3, 9 ),
			};
			$request = $canonical;
		}

		$graph = $this->graph_for( $request );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node = $this->assert_page_node( $graph, 'CollectionPage', $canonical );
		$this->assertSame( $canonical, $node['url'] );
		if ( 'category' === $kind ) {
			$this->assertArrayNotHasKey( 'mainEntity', $node );
		}
		$this->assert_breadcrumb( $graph, $node, $canonical );
	}

	public function test_author_archive_emits_profile_page_with_main_entity_person(): void {
		$author_id = $this->make_author( array( 'display_name' => 'Archived Author' ) );
		$this->make_post( array( 'post_author' => $author_id ) );

		$author_url = get_author_posts_url( $author_id );
		$graph      = $this->graph_for( $author_url );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph );

		$node      = $this->assert_page_node( $graph, 'ProfilePage', $author_url );
		$person_id = Schema_Ids::person_author( $author_url );
		$this->assertSame( array( '@id' => $person_id ), $node['mainEntity'] );
		$this->assertSame( 'Archived Author', $this->node_by_id( $graph, $person_id )['name'] ?? null );
		$this->assert_breadcrumb( $graph, $node, $author_url );
	}

	public function test_search_404_paginated_and_cross_page_website_reconciliation(): void {
		update_option( 'show_on_front', 'posts' );
		update_option( 'posts_per_page', 2 );
		$first_post = 0;
		for ( $i = 1; $i <= 5; $i++ ) {
			$id = $this->make_post( array( 'post_title' => "Needle Post {$i}" ) );
			if ( 1 === $i ) {
				$first_post = $id;
			}
		}

		// Search results -> WebPage + breadcrumb, no rich nodes.
		$search_graph = $this->graph_for( (string) get_search_link( 'needle' ) );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $search_graph );
		$search_node = $this->node_of_type( $search_graph, 'WebPage' );
		$this->assertNotNull( $search_node );
		$this->assertNull( $this->node_of_type( $search_graph, 'CollectionPage' ) );
		$this->assertNull( $this->node_of_type( $search_graph, 'BlogPosting' ) );
		$this->assertNull( $this->node_of_type( $search_graph, 'Blog' ) );
		$this->assertGreaterThanOrEqual( 2, count( $this->assert_breadcrumb( $search_graph, $search_node, (string) $search_node['url'] ) ) );

		// 404 -> no page node of any family, site entities intact.
		$graph_404 = $this->graph_for( home_url( '/?p=99999999' ) );
		$this->assertGraphInvariants();
		$this->assert_site_entities_present( $graph_404 );
		foreach ( array( 'WebPage', 'CollectionPage', 'ProfilePage' ) as $page_type ) {
			$this->assertNull( $this->node_of_type( $graph_404, $page_type ) );
		}

		// Paginated page 2 -> self-referencing CollectionPage.
		$paged_graph = $this->graph_for( home_url( '/?paged=2' ) );
		$this->assertGraphInvariants();
		$paged_node = $this->node_of_type( $paged_graph, 'CollectionPage' );
		$expected   = (string) get_pagenum_link( 2, false );
		$this->assertSame( $expected, $paged_node['url'] ?? null );
		$this->assertSame( Schema_Ids::webpage( $expected ), $paged_node['@id'] ?? null );

		// Cross-page WebSite @id reconciliation (front page vs single post).
		$website_id = Schema_Ids::website( home_url( '/' ) );
		$front_site = $this->node_by_id( $this->graph_for( home_url( '/' ) ), $website_id );
		$post_site  = $this->node_by_id( $this->graph_for( (string) get_permalink( $first_post ) ), $website_id );
		$this->assertNotNull( $front_site );
		$this->assertSame( $front_site['@id'], $post_site['@id'] ?? null );
	}

	public function test_multilingual_translation_wiring_for_webpage_and_article(): void {
		update_option( 'pwseo_schema_article_post', 'BlogPosting' );

		$source_id = $this->make_post();
		$de_id     = $this->make_post();
		$fr_id     = $this->make_post();
		$map       = array( 'en' => $source_id, 'de' => $de_id, 'fr' => $fr_id );
		$urls      = array(
			$source_id => home_url( '/exact/en/source/' ),
			$de_id     => home_url( '/exact/de/translation/' ),
			$fr_id     => home_url( '/exact/fr/translation/' ),
		);

		// Linked mode, source language -> workTranslation refs for both #webpage and #article.
		$this->go_to( (string) get_permalink( $source_id ) );
		$source_lang = $this->make_translation_provider( 'linked', 'en', $map, $urls );
		$source_ctx  = Schema_Context::for_current_request( $source_lang );
		$wp_source   = ( new WebPage_Provider( $source_lang ) )->provide_nodes( $source_ctx )[0];
		$art_source  = ( new Schema_Article_Feature( $source_lang ) )->provide_nodes( $source_ctx )[0];

		$this->assertSame(
			array( Schema_Ids::ref( Schema_Ids::webpage( $urls[ $de_id ] ) ), Schema_Ids::ref( Schema_Ids::webpage( $urls[ $fr_id ] ) ) ),
			$wp_source['workTranslation'] ?? array()
		);
		$this->assertArrayNotHasKey( 'translationOfWork', $wp_source );
		$this->assertSame(
			array( Schema_Ids::ref( Schema_Ids::node( $urls[ $de_id ], 'article' ) ), Schema_Ids::ref( Schema_Ids::node( $urls[ $fr_id ], 'article' ) ) ),
			$art_source['workTranslation'] ?? array()
		);
		$this->assertArrayNotHasKey( 'translationOfWork', $art_source );

		// Linked mode, translation language -> translationOfWork ref pointing to source.
		$this->go_to( (string) get_permalink( $de_id ) );
		$de_lang = $this->make_translation_provider( 'linked', 'de', $map, $urls );
		$de_ctx  = Schema_Context::for_current_request( $de_lang );
		$wp_de   = ( new WebPage_Provider( $de_lang ) )->provide_nodes( $de_ctx )[0];
		$art_de  = ( new Schema_Article_Feature( $de_lang ) )->provide_nodes( $de_ctx )[0];

		$this->assertSame( Schema_Ids::ref( Schema_Ids::webpage( $urls[ $source_id ] ) ), $wp_de['translationOfWork'] ?? array() );
		$this->assertArrayNotHasKey( 'workTranslation', $wp_de );
		$this->assertSame( Schema_Ids::ref( Schema_Ids::node( $urls[ $source_id ], 'article' ) ), $art_de['translationOfWork'] ?? array() );
		$this->assertArrayNotHasKey( 'workTranslation', $art_de );

		// Integrated mode -> no translation links on either node.
		$this->go_to( (string) get_permalink( $source_id ) );
		$int_lang = $this->make_translation_provider( 'integrated', 'en', $map, $urls );
		$int_ctx  = Schema_Context::for_current_request( $int_lang );
		$wp_int   = ( new WebPage_Provider( $int_lang ) )->provide_nodes( $int_ctx )[0];
		$art_int  = ( new Schema_Article_Feature( $int_lang ) )->provide_nodes( $int_ctx )[0];

		foreach ( array( $wp_int, $art_int ) as $node ) {
			$this->assertArrayNotHasKey( 'translationOfWork', $node );
			$this->assertArrayNotHasKey( 'workTranslation', $node );
		}
	}

	/**
	 * @param array<string, int> $translations Language-to-post map.
	 * @param array<int, string> $exact_urls   Exact URLs keyed by post ID.
	 */
	private function make_translation_provider( string $mode, string $current, array $translations, array $exact_urls ): Language_Provider_Interface {
		return new class( $mode, $current, $translations, $exact_urls ) extends Null_Provider {
			/**
			 * @param array<string, int> $translations Map.
			 * @param array<int, string> $exact_urls   URLs.
			 */
			public function __construct(
				private string $mode,
				private string $current,
				private array $translations,
				private array $exact_urls
			) {}

			public function get_active_languages(): array { return array_keys( $this->translations ); }
			public function get_current_language(): string { return $this->current; }
			public function get_default_language(): string { return 'en'; }
			public function is_multilingual(): bool { return true; }
			public function get_language_locale( string $language ): string { return $language . '_CH'; }
			public function get_language_home_url( string $language ): string { return home_url( '/' . $language . '/' ); }
			public function get_post_language( int $post_id ): string { return $this->current; }
			public function get_post_type_mode( string $post_type ): string { return $this->mode; }
			public function get_post_translations( int $post_id ): array { return $this->translations; }
			public function get_post_translation( int $post_id, string $language ): int { return $this->translations[ $language ] ?? 0; }
			public function get_exact_post_url( int $post_id ): string { return $this->exact_urls[ $post_id ] ?? ''; }
		};
	}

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
