<?php
/**
 * Schema_Post_Feature admin settings, author resolution, and Bulk Editor tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Features\SchemaPost\Feature as Schema_Post_Feature;
use PressWOW\SEO\Plugin;

final class SchemaPostAdminAndAuthorTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		$_GET  = array();
		$_POST = array();
		update_option( 'pwseo_schema_post_enabled', array( 'Product', 'Event' ) );
		delete_option( 'pwseo_schema_post_default_post' );
		delete_option( 'pwseo_schema_post_default_page' );
		delete_option( 'pwseo_schema_author_default' );
		delete_option( 'pwseo_schema_author_custom_name' );
		delete_option( 'pwseo_schema_author_custom_url' );
		delete_option( 'pwseo_schema_author_custom_image' );
		delete_option( 'pwseo_schema_author_pt_post' );
		delete_option( 'pwseo_schema_author_type_Recipe' );
		delete_option( 'pwseo_schema_author_type_' );
	}

	private function get_feature(): Schema_Post_Feature {
		$loader  = Plugin::instance()->get_service( 'feature_loader' );
		$feature = $loader?->get_feature( 'schema-post' );
		$this->assertInstanceOf( Schema_Post_Feature::class, $feature );

		return $feature;
	}

	public function test_settings_save_enabled_types_and_post_type_defaults(): void {
		$feature       = $this->get_feature();
		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );

		$feature->save_settings(
			array(
				'pwseo_schema_post_enabled'        => array( 'Product', 'Recipe', 'LocalBusiness', 'Bad' ),
				'pwseo_schema_post_default_post'   => 'Recipe',
				'pwseo_schema_post_default_page'   => 'Event',
				'pwseo_schema_author_default'      => 'custom',
				'pwseo_schema_author_custom_name'  => '<b>Global Author</b>',
				'pwseo_schema_author_custom_url'   => 'https://example.org/global-author/?x=<bad>',
				'pwseo_schema_author_custom_image' => (string) $attachment_id,
			)
		);

		$this->assertSame( array( 'Product', 'Recipe', 'LocalBusiness' ), get_option( 'pwseo_schema_post_enabled' ) );
		$this->assertSame( 'Recipe', $feature->get_default_type( 'post' ) );
		$this->assertSame( '', $feature->get_default_type( 'page' ), 'Disabled default type must clear.' );
		$this->assertArrayHasKey( 'Recipe', $feature->get_enabled_types() );
		$this->assertArrayNotHasKey( 'Event', $feature->get_enabled_types() );
		$this->assertSame( 'custom', get_option( 'pwseo_schema_author_default' ) );
		$this->assertSame( 'Global Author', get_option( 'pwseo_schema_author_custom_name' ) );
		$this->assertSame( $attachment_id, (int) get_option( 'pwseo_schema_author_custom_image' ) );

		ob_start();
		$feature->render_settings();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="pwseo_schema_post_enabled[]"', $html );
		$this->assertStringContainsString( 'name="pwseo_schema_post_default_post"', $html );
		$this->assertStringContainsString( 'name="pwseo_schema_author_default"', $html );
	}

	public function test_resolved_author_precedence_empty_type_guard_and_open_graph(): void {
		$feature   = $this->get_feature();
		$author_id = self::factory()->user->create( array( 'role' => 'author', 'display_name' => 'WP Author' ) );
		$post_id   = self::factory()->post->create( array( 'post_status' => 'publish', 'post_author' => $author_id ) );

		// 1. Global default.
		update_option( 'pwseo_schema_author_default', 'custom' );
		update_option( 'pwseo_schema_author_custom_name', 'Global Author' );
		update_option( 'pwseo_schema_author_custom_url', 'https://example.org/global/' );

		$global = $feature->get_resolved_author( $post_id, 'Recipe' );
		$this->assertSame( 'custom', $global['source'] );
		$this->assertSame( 'Global Author', $global['author']['name'] );

		// Empty $schema_type guard skips pwseo_schema_author_type_ lookup.
		update_option( 'pwseo_schema_author_type_', 'website' );
		$guarded = $feature->get_resolved_author( $post_id, '' );
		$this->assertSame( 'custom', $guarded['source'] );

		// 2. Per-schema-type overrides global.
		update_option( 'pwseo_schema_author_type_Recipe', 'user' );
		$by_type = $feature->get_resolved_author( $post_id, 'Recipe' );
		$this->assertSame( 'user', $by_type['source'] );
		$this->assertSame( 'WP Author', $by_type['author']['name'] );

		// 3. Per-post-type overrides per-schema-type.
		update_option( 'pwseo_schema_author_pt_post', 'website' );
		$by_pt = $feature->get_resolved_author( $post_id, 'Recipe' );
		$this->assertSame( 'website', $by_pt['source'] );
		$this->assertSame( 'Organization', $by_pt['author']['@type'] );

		// 4. Per-post overrides per-post-type and flows to Open Graph author.
		update_post_meta( $post_id, '_pwseo_schema_author_source', 'custom' );
		update_post_meta( $post_id, '_pwseo_schema_author_name', 'Per Post Author' );
		update_post_meta( $post_id, '_pwseo_schema_author_url', 'https://example.org/per-post/' );

		$per_post = $feature->get_resolved_author( $post_id, 'Recipe' );
		$this->assertSame( 'custom', $per_post['source'] );
		$this->assertSame( 'Per Post Author', $per_post['author']['name'] );
		$this->assertSame( 'https://example.org/per-post/', $feature->get_open_graph_author( $post_id )['url'] ?? null );
	}

	public function test_bulk_editor_registers_multi_select_schema_types_field(): void {
		$feature = $this->get_feature();
		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );

		update_option( 'pwseo_schema_post_enabled', array( 'Product', 'Event' ) );

		$fields = $feature->register_bulk_fields( array(), 'post' );
		$this->assertCount( 1, $fields );

		$field = $fields[0];
		$this->assertSame( '_pwseo_schema_types', $field['key'] );
		$this->assertSame( 'multi_select', $field['type'] );
		$this->assertSame( 'meta', $field['field_type'] );
		$this->assertSame( array( 'Product', 'Event' ), array_keys( $field['options'] ) );

		$this->assertTrue( $field['validate']( array(), $post_id, $field ) );
		$this->assertTrue( $field['validate']( array( 'Product' ), $post_id, $field ) );
		$this->assertTrue( $field['validate']( array( 'Product', 'Event' ), $post_id, $field ) );
		$this->assertInstanceOf( WP_Error::class, $field['validate']( array( 'BadType' ), $post_id, $field ) );
		$this->assertInstanceOf( WP_Error::class, $field['validate']( array( 'Product', 'BadType' ), $post_id, $field ) );

		$this->assertSame( array(), $feature->register_bulk_fields( array(), 'attachment' ) );
		$this->assertSame( array(), $feature->register_bulk_fields( array(), '' ) );
	}
}
