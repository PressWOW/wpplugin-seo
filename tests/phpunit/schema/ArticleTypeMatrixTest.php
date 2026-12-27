<?php
/**
 * End-to-end JSON-LD @graph matrix for the Article-family schema nodes.
 *
 * Renders the REAL combined wp_head output of the fully-booted plugin and
 * asserts the first-principles behaviour of the schema-article provider:
 * which post types emit an Article/BlogPosting/NewsArticle node, how that node
 * links into the rest of the graph (WebPage, publisher, author, primary image),
 * and how the maximal extras (description, articleSection, keywords, wordCount,
 * commentCount) populate or are omitted.
 *
 * Each scenario calls graph_for() then assertGraphInvariants() before any
 * targeted assertion, so structural integrity is verified for every case.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;

/**
 * Article-family node matrix.
 */
final class ArticleTypeMatrixTest extends Schema_Graph_TestCase {

	/**
	 * The Article-family @types this provider may emit.
	 *
	 * @var array<int, string>
	 */
	private const ARTICLE_FAMILY = array( 'Article', 'BlogPosting', 'NewsArticle' );

	/**
	 * The first Article-family node in a graph, or null when none is present.
	 *
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @return array<string, mixed>|null
	 */
	private function article_node( array $graph ): ?array {
		foreach ( self::ARTICLE_FAMILY as $type ) {
			$node = $this->node_of_type( $graph, $type );
			if ( null !== $node ) {
				return $node;
			}
		}

		return null;
	}

	/* --------------------------------------------------------------------- */
	/* Type selection per post type                                          */
	/* --------------------------------------------------------------------- */

	public function test_default_post_emits_blogposting_with_resolving_core_links(): void {
		$author_id = $this->make_author( array( 'display_name' => 'Default Writer' ) );
		$post_id   = $this->make_post(
			array(
				'post_title'  => 'Default Article',
				'post_author' => $author_id,
			)
		);

		$page  = get_permalink( $post_id );
		$home  = home_url( '/' );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->node_of_type( $graph, 'BlogPosting' );
		$this->assertNotNull( $node, 'A default post must emit a BlogPosting node.' );

		// Identity.
		$this->assertSame( Schema_Ids::node( $page, 'article' ), $node['@id'] );
		$this->assertSame( 'BlogPosting', $node['@type'] );
		$this->assertSame( 'Default Article', $node['headline'] );
		$this->assertSame( $page, $node['url'] );

		// Core links target real, present nodes (referential integrity).
		$webpage_id = Schema_Ids::webpage( $page );
		$this->assertSame( array( '@id' => $webpage_id ), $node['isPartOf'] );
		$this->assertSame( array( '@id' => $webpage_id ), $node['mainEntityOfPage'] );
		$this->assertNotNull( $this->node_by_id( $graph, $webpage_id ), 'WebPage node must exist.' );

		$this->assertSame( Site_Entity::ref( $home ), $node['publisher'] );
		$this->assertNotNull( $this->node_by_id( $graph, Site_Entity::id( $home ) ), 'Publisher node must exist.' );

		$author_ref = Schema_Ids::person_author( get_author_posts_url( $author_id ) );
		$this->assertSame( array( '@id' => $author_ref ), $node['author'] );
		$this->assertNotNull( $this->node_by_id( $graph, $author_ref ), 'Author Person node must exist.' );

		$this->assertArrayHasKey( 'inLanguage', $node );
		$this->assertNotSame( '', $node['inLanguage'] );
	}

	public function test_post_type_configured_article_emits_article_type(): void {
		update_option( 'pwseo_schema_article_post', 'Article' );

		$post_id = $this->make_post( array( 'post_title' => 'Plain Article' ) );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		$this->assertNotNull( $node );
		$this->assertSame( 'Article', $node['@type'] );
	}

	public function test_post_type_configured_newsarticle_emits_newsarticle_type(): void {
		update_option( 'pwseo_schema_article_post', 'NewsArticle' );

		$post_id = $this->make_post( array( 'post_title' => 'Breaking News' ) );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		$this->assertNotNull( $node );
		$this->assertSame( 'NewsArticle', $node['@type'] );
	}

	public function test_post_type_set_to_none_emits_no_article_node_but_keeps_webpage(): void {
		update_option( 'pwseo_schema_article_post', 'none' );

		$post_id = $this->make_post( array( 'post_title' => 'No Article Here' ) );

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		// No Article-family node of any flavour.
		$this->assertNull( $this->node_of_type( $graph, 'Article' ) );
		$this->assertNull( $this->node_of_type( $graph, 'BlogPosting' ) );
		$this->assertNull( $this->node_of_type( $graph, 'NewsArticle' ) );

		// The WebPage still exists; the rest of the graph is unaffected.
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::webpage( $page ) ) );
	}

	public function test_page_post_type_defaults_to_none_and_emits_no_article_node(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'About',
			)
		);

		$graph = $this->graph_for( get_permalink( $page_id ) );
		$this->assertGraphInvariants();

		$this->assertNull( $this->article_node( $graph ), 'A page defaults to none and must not emit an Article node.' );
		$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::webpage( get_permalink( $page_id ) ) ) );
	}

	public function test_public_custom_post_type_configured_article_emits_article_node(): void {
		register_post_type(
			'pwseo_cpt',
			array(
				'public'      => true,
				'label'       => 'PWSEO CPT',
				'has_archive' => true,
				'rewrite'     => array( 'slug' => 'pwseo-cpt' ),
			)
		);
		// Refresh rewrite rules so the CPT permalink resolves during go_to().
		$this->set_permalink_structure( '/%postname%/' );

		update_option( 'pwseo_schema_article_pwseo_cpt', 'Article' );

		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'pwseo_cpt',
				'post_status' => 'publish',
				'post_title'  => 'CPT Article',
				'post_author' => $this->make_author(),
			)
		);

		// Rewrite-independent access so the CPT single resolves regardless of
		// rewrite-rule ordering across the full suite.
		$graph = $this->graph_for( home_url( '/?post_type=pwseo_cpt&p=' . $post_id ) );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		$this->assertNotNull( $node, 'A configured public CPT single must emit an Article node.' );
		$this->assertSame( 'Article', $node['@type'] );
		$this->assertSame( Schema_Ids::node( get_permalink( $post_id ), 'article' ), $node['@id'] );

		unregister_post_type( 'pwseo_cpt' );
	}

	/* --------------------------------------------------------------------- */
	/* Maximal extras: populate vs omit                                      */
	/* --------------------------------------------------------------------- */

	public function test_word_count_reflects_content_words_and_is_omitted_when_empty(): void {
		$post_id = $this->make_post(
			array(
				'post_title'   => 'Five Words',
				'post_content' => 'one two three four five',
			)
		);

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		$this->assertNotNull( $node );
		$this->assertSame( 5, $node['wordCount'] );

		// Empty content -> no wordCount key at all (never 0).
		$empty_id = $this->make_post(
			array(
				'post_title'   => 'Empty Body',
				'post_content' => '',
			)
		);

		$empty_graph = $this->graph_for( get_permalink( $empty_id ) );
		$this->assertGraphInvariants();

		$empty_node = $this->article_node( $empty_graph );
		$this->assertNotNull( $empty_node );
		$this->assertArrayNotHasKey( 'wordCount', $empty_node, 'wordCount must be omitted for empty content, not emitted as 0.' );
	}

	public function test_article_section_uses_first_category_and_is_omitted_without_one(): void {
		$cat_id  = self::factory()->category->create( array( 'name' => 'Guides' ) );
		$post_id = $this->make_post(
			array(
				'post_title'    => 'Categorised',
				'post_category' => array( $cat_id ),
			)
		);

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		$this->assertNotNull( $node );
		$this->assertSame( 'Guides', $node['articleSection'] );

		// A published post always carries the default category, and
		// wp_set_post_categories() re-applies it when handed an empty array, so to
		// test a genuine "no category" article we delete the term relationships
		// directly.
		$bare_id = $this->make_post( array( 'post_title' => 'Uncategorised Bare' ) );
		wp_delete_object_term_relationships( $bare_id, 'category' );
		clean_post_cache( $bare_id );

		$bare_graph = $this->graph_for( get_permalink( $bare_id ) );
		$this->assertGraphInvariants();

		$bare_node = $this->article_node( $bare_graph );
		$this->assertNotNull( $bare_node );
		$this->assertArrayNotHasKey( 'articleSection', $bare_node, 'articleSection must be omitted when the post has no category.' );
	}

	public function test_keywords_join_tag_names_and_are_omitted_without_tags(): void {
		$post_id = $this->make_post( array( 'post_title' => 'Tagged' ) );
		wp_set_post_tags( $post_id, array( 'alpha', 'beta' ) );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		$this->assertNotNull( $node );
		$this->assertArrayHasKey( 'keywords', $node );
		$this->assertStringContainsString( 'alpha', $node['keywords'] );
		$this->assertStringContainsString( 'beta', $node['keywords'] );

		// No tags -> no keywords key.
		$untagged_id = $this->make_post( array( 'post_title' => 'Untagged' ) );

		$untagged_graph = $this->graph_for( get_permalink( $untagged_id ) );
		$this->assertGraphInvariants();

		$untagged_node = $this->article_node( $untagged_graph );
		$this->assertNotNull( $untagged_node );
		$this->assertArrayNotHasKey( 'keywords', $untagged_node, 'keywords must be omitted when the post has no tags.' );
	}

	public function test_description_prefers_meta_then_excerpt_then_omitted(): void {
		// 1. Explicit SEO meta description wins.
		$meta_id = $this->make_post( array( 'post_title' => 'With Meta' ) );
		update_post_meta( $meta_id, '_pwseo_description', 'Exact meta description.' );

		$meta_graph = $this->graph_for( get_permalink( $meta_id ) );
		$this->assertGraphInvariants();

		$meta_node = $this->article_node( $meta_graph );
		$this->assertNotNull( $meta_node );
		$this->assertSame( 'Exact meta description.', $meta_node['description'] );

		// 2. No meta but an explicit excerpt -> excerpt text.
		$excerpt_id = $this->make_post(
			array(
				'post_title'   => 'With Excerpt',
				'post_excerpt' => 'A hand-written excerpt.',
			)
		);

		$excerpt_graph = $this->graph_for( get_permalink( $excerpt_id ) );
		$this->assertGraphInvariants();

		$excerpt_node = $this->article_node( $excerpt_graph );
		$this->assertNotNull( $excerpt_node );
		$this->assertSame( 'A hand-written excerpt.', $excerpt_node['description'] );

		// 3. Neither meta nor any content from which an excerpt can be derived ->
		// the description key is omitted entirely.
		$bare_id = $this->make_post(
			array(
				'post_title'   => 'No Description',
				'post_content' => '',
				'post_excerpt' => '',
			)
		);

		$bare_graph = $this->graph_for( get_permalink( $bare_id ) );
		$this->assertGraphInvariants();

		$bare_node = $this->article_node( $bare_graph );
		$this->assertNotNull( $bare_node );
		$this->assertArrayNotHasKey( 'description', $bare_node, 'description must be omitted when no meta and no excerpt source exist.' );
	}

	/* --------------------------------------------------------------------- */
	/* Image and author linking                                              */
	/* --------------------------------------------------------------------- */

	public function test_featured_image_links_primary_image_and_image_node_exists(): void {
		$post_id = $this->make_post( array( 'post_title' => 'Imaged Article' ) );
		$this->set_featured_image( $post_id );

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		$this->assertNotNull( $node );

		$image_id = Schema_Ids::primary_image( $page );
		$this->assertSame( array( '@id' => $image_id ), $node['image'] );
		$this->assertNotNull( $this->node_by_id( $graph, $image_id ), 'The referenced ImageObject node must exist.' );
	}

	public function test_no_featured_image_omits_image_key(): void {
		$post_id = $this->make_post( array( 'post_title' => 'Image-less Article' ) );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		$this->assertNotNull( $node );
		$this->assertArrayNotHasKey( 'image', $node, 'Without a featured image the Article must carry no image key.' );
	}

	public function test_wp_user_author_links_person_node_present_in_graph(): void {
		$author_id = $this->make_author( array( 'display_name' => 'Linked Person' ) );
		$post_id   = $this->make_post(
			array(
				'post_title'  => 'Authored Post',
				'post_author' => $author_id,
			)
		);

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		$this->assertNotNull( $node );

		$person_id = Schema_Ids::person_author( get_author_posts_url( $author_id ) );
		$this->assertSame( array( '@id' => $person_id ), $node['author'] );

		$person = $this->node_by_id( $graph, $person_id );
		$this->assertNotNull( $person, 'The Person provider must emit the referenced author node.' );

		$person_type = $person['@type'];
		$is_person   = 'Person' === $person_type || ( is_array( $person_type ) && in_array( 'Person', $person_type, true ) );
		$this->assertTrue( $is_person, 'The referenced author node must be a Person.' );
	}

	public function test_website_author_source_links_organization_not_person(): void {
		update_option( 'pwseo_schema_author_default', 'website' );

		$post_id = $this->make_post( array( 'post_title' => 'Org Authored Post' ) );

		$home  = home_url( '/' );
		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		$this->assertNotNull( $node );
		$this->assertArrayHasKey( 'author', $node );

		$author = $node['author'];
		$this->assertIsArray( $author );

		// It must resolve to the site organisation, never to an author Person ref.
		$person_id = Schema_Ids::person_author( get_author_posts_url( (int) get_post( $post_id )->post_author ) );
		$this->assertNotSame( array( '@id' => $person_id ), $author, 'website source must not produce an author Person reference.' );

		// The shape links to the organisation: either an @id ref to the site entity
		// or an inline Organization object.
		if ( array_key_exists( '@id', $author ) && 1 === count( $author ) ) {
			$this->assertSame( Site_Entity::id( $home ), $author['@id'], 'A reference author must target the site Organization @id.' );
		} else {
			$this->assertSame( 'Organization', $author['@type'] ?? null, 'An inline website author must be an Organization.' );
		}
	}

	public function test_custom_author_source_emits_inline_person_with_stable_id(): void {
		update_option( 'pwseo_schema_author_default', 'custom' );
		update_option( 'pwseo_schema_author_custom_name', 'Pseudonym' );

		$post_id = $this->make_post( array( 'post_title' => 'Pseudonymous Post' ) );

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		$this->assertNotNull( $node );

		$author = $node['author'];
		$this->assertIsArray( $author );
		$this->assertSame( 'Person', $author['@type'] );
		$this->assertSame( 'Pseudonym', $author['name'] );
		$this->assertSame( Schema_Ids::node( $page, 'author' ), $author['@id'] );
	}

	/* --------------------------------------------------------------------- */
	/* Dates and rich-type coexistence                                       */
	/* --------------------------------------------------------------------- */

	public function test_dates_are_present_and_valid_iso8601(): void {
		$post_id = $this->make_post( array( 'post_title' => 'Dated Post' ) );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		$this->assertNotNull( $node );

		$this->assertArrayHasKey( 'datePublished', $node );
		$this->assertArrayHasKey( 'dateModified', $node );

		foreach ( array( 'datePublished', 'dateModified' ) as $key ) {
			$value = $node[ $key ];
			$this->assertIsString( $value );
			$parsed = \DateTimeImmutable::createFromFormat( \DateTimeInterface::ATOM, $value );
			$this->assertInstanceOf(
				\DateTimeImmutable::class,
				$parsed,
				"{$key} must be a valid ISO-8601 'c' string, got: {$value}"
			);
		}
	}

	public function test_article_coexists_with_rich_product_both_linking_webpage(): void {
		$post_id = $this->make_post( array( 'post_title' => 'Article And Product' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Product' ),
			array(
				'Product' => array(
					'price'    => '19.99',
					'currency' => 'USD',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$article = $this->node_of_type( $graph, 'BlogPosting' );
		$product = $this->node_of_type( $graph, 'Product' );
		$this->assertNotNull( $article, 'The post-type default BlogPosting must still be emitted.' );
		$this->assertNotNull( $product, 'The rich Product node must be emitted alongside it.' );

		$webpage_id = Schema_Ids::webpage( $page );
		$this->assertSame( $webpage_id, $article['mainEntityOfPage']['@id'] );
		$this->assertSame( $webpage_id, $product['mainEntityOfPage']['@id'] );
	}
}
