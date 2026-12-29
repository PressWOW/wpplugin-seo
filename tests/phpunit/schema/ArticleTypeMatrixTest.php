<?php
/**
 * End-to-end JSON-LD @graph matrix for Article-family schema nodes.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;

final class ArticleTypeMatrixTest extends Schema_Graph_TestCase {

	private const ARTICLE_FAMILY = array( 'Article', 'BlogPosting', 'NewsArticle' );

	/**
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

	/**
	 * @return array<string, array{0: string|null, 1: string|null}>
	 */
	public static function article_type_provider(): array {
		return array(
			'default BlogPosting' => array( null, 'BlogPosting' ),
			'Article'             => array( 'Article', 'Article' ),
			'NewsArticle'         => array( 'NewsArticle', 'NewsArticle' ),
			'none'                => array( 'none', null ),
		);
	}

	/**
	 * @dataProvider article_type_provider
	 */
	public function test_post_type_article_selection( ?string $option_value, ?string $expected_type ): void {
		if ( null === $option_value ) {
			delete_option( 'pwseo_schema_article_post' );
		} else {
			update_option( 'pwseo_schema_article_post', $option_value );
		}

		$author_id = $this->make_author( array( 'display_name' => 'Default Writer' ) );
		$post_id   = $this->make_post( array( 'post_title' => 'Matrix Article', 'post_author' => $author_id ) );
		$page      = (string) get_permalink( $post_id );
		$home      = home_url( '/' );

		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		if ( null === $expected_type ) {
			$this->assertNull( $node );
			$this->assertNotNull( $this->node_by_id( $graph, Schema_Ids::webpage( $page ) ) );
			return;
		}

		$this->assertNotNull( $node );
		$this->assertSame( $expected_type, $node['@type'] );
		$this->assertSame( Schema_Ids::node( $page, 'article' ), $node['@id'] );
		$this->assertSame( 'Matrix Article', $node['headline'] );
		$this->assertSame( $page, $node['url'] );
		$this->assertSame( array( '@id' => Schema_Ids::webpage( $page ) ), $node['isPartOf'] );
		$this->assertSame( array( '@id' => Schema_Ids::webpage( $page ) ), $node['mainEntityOfPage'] );
		$this->assertSame( Site_Entity::ref( $home ), $node['publisher'] );
		$this->assertSame( array( '@id' => Schema_Ids::person_author( get_author_posts_url( $author_id ) ) ), $node['author'] );
		$this->assertArrayHasKey( 'inLanguage', $node );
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
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'pwseo_schema_article_pwseo_cpt', 'Article' );

		try {
			$post_id = self::factory()->post->create(
				array(
					'post_type'   => 'pwseo_cpt',
					'post_status' => 'publish',
					'post_title'  => 'CPT Article',
					'post_author' => $this->make_author(),
				)
			);

			$graph = $this->graph_for( home_url( '/?post_type=pwseo_cpt&p=' . $post_id ) );
			$this->assertGraphInvariants();

			$node = $this->article_node( $graph );
			$this->assertNotNull( $node );
			$this->assertSame( 'Article', $node['@type'] );
			$this->assertSame( Schema_Ids::node( (string) get_permalink( $post_id ), 'article' ), $node['@id'] );
		} finally {
			unregister_post_type( 'pwseo_cpt' );
		}
	}

	public function test_word_count_article_section_and_keywords_populate_and_omit(): void {
		$cat_id  = self::factory()->category->create( array( 'name' => 'Guides' ) );
		$post_id = $this->make_post(
			array(
				'post_title'    => 'Populated',
				'post_content'  => 'one two three four five',
				'post_category' => array( $cat_id ),
			)
		);
		wp_set_post_tags( $post_id, array( 'alpha', 'beta' ) );

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();
		$node = $this->article_node( $graph );
		$this->assertSame( 5, $node['wordCount'] );
		$this->assertSame( 'Guides', $node['articleSection'] );
		$this->assertStringContainsString( 'alpha', (string) $node['keywords'] );
		$this->assertStringContainsString( 'beta', (string) $node['keywords'] );

		$bare_id = $this->make_post( array( 'post_title' => 'Bare', 'post_content' => '', 'post_excerpt' => '' ) );
		wp_delete_object_term_relationships( $bare_id, 'category' );
		clean_post_cache( $bare_id );

		$bare_graph = $this->graph_for( (string) get_permalink( $bare_id ) );
		$this->assertGraphInvariants();
		$bare_node = $this->article_node( $bare_graph );
		$this->assertArrayNotHasKey( 'wordCount', $bare_node );
		$this->assertArrayNotHasKey( 'articleSection', $bare_node );
		$this->assertArrayNotHasKey( 'keywords', $bare_node );
		$this->assertArrayNotHasKey( 'description', $bare_node );
	}

	public function test_description_prefers_meta_then_excerpt(): void {
		$meta_id = $this->make_post( array( 'post_title' => 'With Meta', 'post_excerpt' => 'Ignored excerpt.' ) );
		update_post_meta( $meta_id, '_pwseo_description', 'Exact meta description.' );
		$graph = $this->graph_for( (string) get_permalink( $meta_id ) );
		$this->assertGraphInvariants();
		$this->assertSame( 'Exact meta description.', $this->article_node( $graph )['description'] );

		$excerpt_id = $this->make_post( array( 'post_title' => 'With Excerpt', 'post_excerpt' => 'A hand-written excerpt.' ) );
		$graph2     = $this->graph_for( (string) get_permalink( $excerpt_id ) );
		$this->assertGraphInvariants();
		$this->assertSame( 'A hand-written excerpt.', $this->article_node( $graph2 )['description'] );
	}

	public function test_featured_image_links_primary_image_or_omits_key(): void {
		$imaged_id = $this->make_post( array( 'post_title' => 'Imaged' ) );
		$this->set_featured_image( $imaged_id );
		$page  = (string) get_permalink( $imaged_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$image_id = Schema_Ids::primary_image( $page );
		$this->assertSame( array( '@id' => $image_id ), $this->article_node( $graph )['image'] );
		$this->assertNotNull( $this->node_by_id( $graph, $image_id ) );

		$plain_id = $this->make_post( array( 'post_title' => 'Plain' ) );
		$graph2   = $this->graph_for( (string) get_permalink( $plain_id ) );
		$this->assertGraphInvariants();
		$this->assertArrayNotHasKey( 'image', $this->article_node( $graph2 ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function author_mode_provider(): array {
		return array(
			'user'    => array( 'user' ),
			'website' => array( 'website' ),
			'custom'  => array( 'custom' ),
		);
	}

	/**
	 * @dataProvider author_mode_provider
	 */
	public function test_author_modes( string $mode ): void {
		update_option( 'pwseo_schema_author_default', $mode );
		if ( 'custom' === $mode ) {
			update_option( 'pwseo_schema_author_custom_name', 'Pseudonym' );
		}

		$author_id = $this->make_author( array( 'display_name' => 'WP Writer' ) );
		$post_id   = $this->make_post( array( 'post_author' => $author_id ) );
		$page      = (string) get_permalink( $post_id );
		$home      = home_url( '/' );

		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$author = $this->article_node( $graph )['author'] ?? null;
		$this->assertIsArray( $author );

		if ( 'user' === $mode ) {
			$person_id = Schema_Ids::person_author( get_author_posts_url( $author_id ) );
			$this->assertSame( array( '@id' => $person_id ), $author );
			$this->assertSame( 'Person', $this->node_by_id( $graph, $person_id )['@type'] ?? null );
		} elseif ( 'website' === $mode ) {
			$this->assertNotSame( array( '@id' => Schema_Ids::person_author( get_author_posts_url( $author_id ) ) ), $author );
			if ( 1 === count( $author ) && array_key_exists( '@id', $author ) ) {
				$this->assertSame( Site_Entity::id( $home ), $author['@id'] );
			} else {
				$this->assertSame( 'Organization', $author['@type'] ?? null );
			}
		} else {
			$this->assertSame( 'Person', $author['@type'] );
			$this->assertSame( 'Pseudonym', $author['name'] );
			$this->assertSame( Schema_Ids::node( $page, 'author' ), $author['@id'] );
		}
	}

	public function test_dates_are_valid_iso8601(): void {
		$post_id = $this->make_post( array( 'post_title' => 'Dated Post' ) );
		$graph   = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$node = $this->article_node( $graph );
		foreach ( array( 'datePublished', 'dateModified' ) as $key ) {
			$this->assertIsString( $node[ $key ] ?? null );
			$this->assertInstanceOf( \DateTimeImmutable::class, \DateTimeImmutable::createFromFormat( \DateTimeInterface::ATOM, $node[ $key ] ) );
		}
	}
}
