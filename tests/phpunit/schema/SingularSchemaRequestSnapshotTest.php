<?php
/**
 * Singular schema request snapshot integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Features\SchemaArticle\Feature as Schema_Article_Feature;
use PressWOW\SEO\Features\SchemaPost\Feature as Schema_Post_Feature;
use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Providers\WebPage_Provider;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Services\Details_FAQ_Service;

final class SingularSchemaRequestSnapshotTest extends WP_UnitTestCase {

	/**
	 * @param array<int, array<string, mixed>> $nodes Graph nodes.
	 * @return array<string, mixed>|null
	 */
	private function node_by_id( array $nodes, string $id ): ?array {
		foreach ( $nodes as $node ) {
			if ( ( $node['@id'] ?? '' ) === $id ) {
				return $node;
			}
		}

		return null;
	}

	public function test_context_reuses_one_singular_snapshot_and_archives_have_none(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->go_to( get_permalink( $post_id ) );

		$context = Schema_Context::for_current_request( new Null_Provider() );
		$first   = $context->get_singular_snapshot();

		$this->assertNotNull( $first );
		$this->assertSame( $first, $context->get_singular_snapshot() );
		$this->assertSame( $post_id, $first->get_post_id() );

		$category_id = self::factory()->category->create( array( 'name' => 'Snapshot Archive' ) );
		$this->go_to( get_category_link( $category_id ) );

		$this->assertNull( Schema_Context::for_current_request( new Null_Provider() )->get_singular_snapshot() );
	}

	public function test_combined_graph_reuses_meta_base_data_image_and_faq_inputs(): void {
		update_option( 'pwseo_schema_article_post', 'BlogPosting' );
		update_option( 'pwseo_schema_post_enabled', array( 'Product', 'Event' ) );

		$content = '<!-- wp:details {"pwseoIsFaqQuestion":true,"summary":"Block question?"} -->'
			. '<details class="wp-block-details"><summary>Block question?</summary>'
			. '<p>Block answer.</p></details><!-- /wp:details -->';

		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Shared Singular Input',
				'post_excerpt' => 'Explicit fallback excerpt.',
				'post_content' => $content,
			)
		);

		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		set_post_thumbnail( $post_id, $attachment_id );

		update_post_meta( $post_id, '_pwseo_description', 'Shared SEO description.' );
		update_post_meta( $post_id, '_pwseo_schema_types', array( 'Product', 'Event' ) );
		update_post_meta(
			$post_id,
			'_pwseo_schema_data',
			array(
				'Product' => array( 'price' => '24.00', 'currency' => 'CHF' ),
				'Event'   => array( 'startDate' => '2026-08-20T10:00' ),
			)
		);

		$details = new class() extends Details_FAQ_Service {
			public int $collection_calls = 0;

			public function collect_items_from_post( int $post_id ): array {
				++$this->collection_calls;

				return parent::collect_items_from_post( $post_id );
			}
		};

		$lang        = new Null_Provider();
		$schema_post = new Schema_Post_Feature( $lang );
		$schema_post->set_details_faq_service( $details );

		$article = new Schema_Article_Feature( $lang );
		$article->set_schema_post_feature( $schema_post );

		$collector = new Graph_Collector( $lang );
		$collector->register_provider( new WebPage_Provider( $lang ), 30 );
		$collector->register_provider( $article, 50 );
		$collector->register_provider( $schema_post, 60 );

		$this->go_to( get_permalink( $post_id ) );

		$meta_reads      = array( '_pwseo_description' => 0, '_pwseo_schema_data' => 0, '_thumbnail_id' => 0 );
		$title_reads     = 0;
		$permalink_reads = 0;

		$count_meta      = static function ( mixed $value, int $object_id, string $meta_key ) use ( &$meta_reads, $post_id ): mixed {
			if ( $post_id === $object_id && array_key_exists( $meta_key, $meta_reads ) ) {
				++$meta_reads[ $meta_key ];
			}
			return $value;
		};
		$count_title     = static function ( string $title, int $object_id ) use ( &$title_reads, $post_id ): string {
			if ( $post_id === $object_id ) {
				++$title_reads;
			}
			return $title;
		};
		$count_permalink = static function ( string $permalink, \WP_Post $post ) use ( &$permalink_reads, $post_id ): string {
			if ( $post_id === $post->ID ) {
				++$permalink_reads;
			}
			return $permalink;
		};

		add_filter( 'get_post_metadata', $count_meta, 10, 3 );
		add_filter( 'the_title', $count_title, 10, 2 );
		add_filter( 'post_link', $count_permalink, 10, 2 );
		try {
			$graph = $collector->build_graph( Schema_Context::for_current_request( $lang ) )['@graph'];
		} finally {
			remove_filter( 'get_post_metadata', $count_meta, 10 );
			remove_filter( 'the_title', $count_title, 10 );
			remove_filter( 'post_link', $count_permalink, 10 );
		}

		$page         = (string) get_permalink( $post_id );
		$webpage      = $this->node_by_id( $graph, Schema_Ids::webpage( $page ) );
		$article_node = $this->node_by_id( $graph, Schema_Ids::node( $page, 'article' ) );
		$product      = $this->node_by_id( $graph, Schema_Ids::node( $page, 'product' ) );
		$event        = $this->node_by_id( $graph, Schema_Ids::node( $page, 'event' ) );
		$faq          = $this->node_by_id( $graph, Schema_Ids::node( $page, 'faqpage' ) );

		$this->assertNotNull( $webpage );
		$this->assertNotNull( $article_node );
		$this->assertNotNull( $product );
		$this->assertNotNull( $event );
		$this->assertNotNull( $faq );

		foreach ( array( $webpage, $article_node, $product, $event ) as $node ) {
			$this->assertSame( 'Shared SEO description.', $node['description'] ?? null );
		}

		$image_id = Schema_Ids::primary_image( $page );
		$this->assertSame( array( '@id' => $image_id ), $webpage['image'] );
		$this->assertSame( array( '@id' => $image_id ), $article_node['image'] );
		$this->assertNotSame( '', (string) ( $product['image'] ?? '' ) );
		$this->assertSame( $product['image'], $event['image'] );

		$this->assertSame( array( 'Block question?' ), array_column( $faq['mainEntity'], 'name' ) );
		$this->assertSame( 1, $details->collection_calls );
		$this->assertSame( 1, $meta_reads['_pwseo_description'] );
		$this->assertSame( 1, $meta_reads['_pwseo_schema_data'] );
		$this->assertSame( 1, $meta_reads['_thumbnail_id'] );
		$this->assertSame( 1, $title_reads );
		$this->assertSame( 1, $permalink_reads );
	}
}
