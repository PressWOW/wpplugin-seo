<?php
/**
 * Admin action integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Admin\Bulk_Edit_AI;
use PressWOW\SEO\Admin\Post_Row_Actions;

if ( ! function_exists( 'pwai_render_field_button' ) ) {
	/**
	 * Capture PressWOW AI button render calls during tests.
	 *
	 * @param array<string, mixed> $args Button arguments.
	 * @return void
	 */
	function pwai_render_field_button( array $args ): void {
		$GLOBALS['pwseo_test_pwai_buttons'][] = $args;
	}
}

final class AdminActionsIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		unset( $GLOBALS['pwseo_test_pwai_buttons'] );
		if ( post_type_exists( 'pwseo_internal_item' ) ) {
			unregister_post_type( 'pwseo_internal_item' );
		}
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	public function test_post_row_action_adds_audit_link_only_for_published_viewable_posts_with_edit_posts(): void {
		$editor_id     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$service       = new Post_Row_Actions();

		register_post_type(
			'pwseo_internal_item',
			array(
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => true,
			)
		);

		$published_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$draft_id     = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$private_id   = self::factory()->post->create(
			array(
				'post_type'   => 'pwseo_internal_item',
				'post_status' => 'publish',
			)
		);

		wp_set_current_user( $editor_id );
		$published_actions = $service->add_audit_link( array( 'edit' => '<a>Edit</a>' ), get_post( $published_id ) );
		$draft_actions     = $service->add_audit_link( array(), get_post( $draft_id ) );
		$private_actions   = $service->add_audit_link( array(), get_post( $private_id ) );

		$this->assertArrayHasKey( 'pwseo_audit', $published_actions );
		$this->assertStringContainsString( 'tools.php', $published_actions['pwseo_audit'] );
		$this->assertStringContainsString( 'page=pwseo-audit', $published_actions['pwseo_audit'] );
		$this->assertArrayNotHasKey( 'pwseo_audit', $draft_actions );
		$this->assertArrayNotHasKey( 'pwseo_audit', $private_actions );

		wp_set_current_user( $subscriber_id );
		$this->assertArrayNotHasKey( 'pwseo_audit', $service->add_audit_link( array(), get_post( $published_id ) ) );

		wp_set_current_user( 0 );
		$this->assertArrayNotHasKey( 'pwseo_audit', $service->add_audit_link( array(), get_post( $published_id ) ) );
	}

	public function test_bulk_edit_ai_renders_buttons_for_supported_seo_fields(): void {
		$service = new Bulk_Edit_AI();
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$service->maybe_render_button(
			get_post( $post_id ),
			array(
				'key'        => '_pwseo_title',
				'field_type' => 'meta',
			)
		);

		$this->assertCount( 1, $GLOBALS['pwseo_test_pwai_buttons'] );
		$this->assertSame( $post_id, $GLOBALS['pwseo_test_pwai_buttons'][0]['post_id'] );
		$this->assertSame(
			'/plugins/presswow-seo/prompt-templates/field-seo-title',
			$GLOBALS['pwseo_test_pwai_buttons'][0]['template_path']
		);
		$this->assertSame(
			'[data-post-id="' . $post_id . '"][data-field-key="_pwseo_title"][data-field-type="meta"]',
			$GLOBALS['pwseo_test_pwai_buttons'][0]['target']
		);
	}

	public function test_bulk_edit_ai_ignores_unrelated_bulk_fields(): void {
		$service = new Bulk_Edit_AI();
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		$service->maybe_render_button(
			get_post( $post_id ),
			array(
				'key'        => '_thumbnail_id',
				'field_type' => 'meta',
			)
		);

		$this->assertArrayNotHasKey( 'pwseo_test_pwai_buttons', $GLOBALS );
	}
}
