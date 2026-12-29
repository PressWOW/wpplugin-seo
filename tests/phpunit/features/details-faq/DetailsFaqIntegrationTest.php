<?php
/**
 * Details FAQ integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Features\DetailsFaq\Feature as Details_Faq_Feature;
use PressWOW\SEO\Plugin;
use PressWOW\SEO\Services\Details_FAQ_Service;

final class DetailsFaqIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		wp_dequeue_style( 'pwseo-details-faq' );
		wp_deregister_style( 'pwseo-details-faq' );
		wp_dequeue_script( 'pwseo-details-block' );
		wp_deregister_script( 'pwseo-details-block' );
		wp_reset_postdata();

		parent::tear_down();
	}

	public function test_feature_enqueues_frontend_styles_only_when_current_post_has_decorated_details(): void {
		$feature    = new Details_Faq_Feature();
		$plain_id   = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Plain post.</p><!-- /wp:paragraph -->',
			)
		);
		$decorated  = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:details {"pwseoSummaryDecorator":"h3"} --><details class="wp-block-details"><summary>Question?</summary><p>Answer.</p></details><!-- /wp:details -->',
			)
		);

		$this->go_to( get_permalink( $plain_id ) );
		$feature->enqueue_frontend_styles();
		$this->assertFalse( wp_style_is( 'pwseo-details-faq', 'enqueued' ) );

		$this->go_to( get_permalink( $decorated ) );
		$GLOBALS['post'] = get_post( $decorated );
		setup_postdata( $GLOBALS['post'] );

		$feature->enqueue_frontend_styles();
		$this->assertTrue( wp_style_is( 'pwseo-details-faq', 'enqueued' ) );
	}

	public function test_feature_enqueues_editor_extension_when_build_asset_exists(): void {
		$feature = new Details_Faq_Feature();
		wp_register_style( 'wp-edit-blocks', false, array(), PWSEO_VERSION );

		$feature->enqueue_editor_extension();

		$this->assertTrue( wp_script_is( 'pwseo-details-block', 'enqueued' ) );
	}

	public function test_collect_items_from_post_extracts_flagged_details_and_saved_summary_fallback(): void {
		$flagged_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:details {"summary":"What is SEO?","pwseoIsFaqQuestion":true} --><details class="wp-block-details"><summary>What is SEO?</summary><p>Search visibility.</p></details><!-- /wp:details -->'
					. '<!-- wp:details {"summary":"Ignored"} --><details class="wp-block-details"><summary>Ignored</summary><p>No flag.</p></details><!-- /wp:details -->',
			)
		);
		$saved_id   = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:details {"pwseoIsFaqQuestion":true,"pwseoSummaryDecorator":"h3"} -->'
					. '<details class="wp-block-details"><summary>What did Gutenberg save?</summary>'
					. '<!-- wp:paragraph --><p>The question lives in summary markup.</p><!-- /wp:paragraph -->'
					. '</details><!-- /wp:details -->',
			)
		);

		$service       = new Details_FAQ_Service();
		$flagged_items = $service->collect_items_from_post( $flagged_id );
		$saved_items   = $service->collect_items_from_post( $saved_id );

		$this->assertCount( 1, $flagged_items );
		$this->assertSame( 'What is SEO?', $flagged_items[0]['question'] );
		$this->assertStringContainsString( 'Search visibility.', $flagged_items[0]['answer'] );

		$this->assertCount( 1, $saved_items );
		$this->assertSame( 'What did Gutenberg save?', $saved_items[0]['question'] );
		$this->assertStringContainsString( 'The question lives in summary markup.', $saved_items[0]['answer'] );
	}

	public function test_posts_without_details_marker_skip_block_parsing_and_clean_post_cache_invalidates_memo(): void {
		$parser_calls  = 0;
		$parser_filter = static function ( string $parser_class ) use ( &$parser_calls ): string {
			++$parser_calls;
			return $parser_class;
		};

		$plain_post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>No details block here.</p><!-- /wp:paragraph -->',
			)
		);
		$faq_post_id   = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:details {"pwseoIsFaqQuestion":true,"pwseoSummaryDecorator":"h3"} --><details class="wp-block-details"><summary>Initial question?</summary><p>Initial answer.</p></details><!-- /wp:details -->',
			)
		);

		$loaded_feature = Plugin::instance()->get_service( 'feature_loader' )?->get_feature( 'details-faq' );
		$this->assertInstanceOf( Details_Faq_Feature::class, $loaded_feature );
		$service = $loaded_feature->get_service();

		add_filter( 'block_parser_class', $parser_filter );
		try {
			$this->assertFalse( $service->post_has_decorated_details( $plain_post_id ) );
			$this->assertSame( array(), $service->collect_items_from_post( $plain_post_id ) );
			$this->assertSame( 0, $parser_calls, 'Posts without wp:details marker must bypass parse_blocks().' );

			$this->assertTrue( $service->post_has_decorated_details( $faq_post_id ) );
			$first_items = $service->collect_items_from_post( $faq_post_id );
			$this->assertCount( 1, $first_items );
			$this->assertSame( 'Initial question?', $first_items[0]['question'] );
			$this->assertSame( 1, $parser_calls );

			// Second read reuses memoized block parse without re-running WP_Block_Parser.
			$this->assertTrue( $service->post_has_decorated_details( $faq_post_id ) );
			$this->assertCount( 1, $service->collect_items_from_post( $faq_post_id ) );
			$this->assertSame( 1, $parser_calls );

			// Updating post fires clean_post_cache and invalidates memoized entries.
			wp_update_post(
				array(
					'ID'           => $faq_post_id,
					'post_content' => '<!-- wp:details {"pwseoIsFaqQuestion":true,"pwseoSummaryDecorator":"h3"} --><details class="wp-block-details"><summary>Updated question?</summary><p>Updated answer.</p></details><!-- /wp:details -->',
				)
			);

			$updated_items = $service->collect_items_from_post( $faq_post_id );
			$this->assertCount( 1, $updated_items );
			$this->assertSame( 'Updated question?', $updated_items[0]['question'] );
			$this->assertSame( 2, $parser_calls );
		} finally {
			remove_filter( 'block_parser_class', $parser_filter );
		}
	}
}
