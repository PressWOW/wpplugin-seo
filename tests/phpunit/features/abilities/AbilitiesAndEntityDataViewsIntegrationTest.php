<?php
/**
 * Integration tests for WordPress 7.2 Abilities API and Entity DataViews registrations.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types = 1 );

use PressWOW\SEO\Abilities\Abilities_Registrar;
use PressWOW\SEO\Admin\Entity_DataViews;
use PressWOW\SEO\Admin\Feature_Manager;
use PressWOW\SEO\Features\Cornerstone\Feature as Cornerstone_Feature;
use PressWOW\SEO\Features\Cornerstone\Taxonomies\Cornerstone_Taxonomy;

final class AbilitiesAndEntityDataViewsIntegrationTest extends WP_UnitTestCase {

	private int $admin_id = 0;

	private int $subscriber_id = 0;

	public function set_up(): void {
		parent::set_up();
		$this->admin_id      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->subscriber_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->admin_id );
		$this->reset_entity_registries();
	}

	public function tear_down(): void {
		delete_option( 'pwseo_cornerstone_enabled' );
		$this->reset_entity_registries();
		parent::tear_down();
	}

	private function reset_entity_registries(): void {
		foreach ( array( \WP_Entity_Fields_Registry::class, \WP_Entity_Actions_Registry::class ) as $registry_class ) {
			if ( class_exists( $registry_class ) ) {
				$instance = new ReflectionProperty( $registry_class, 'instance' );
				$instance->setValue( null, null );
			}
		}
	}

	public function test_seo_abilities_are_registered_and_enforce_permissions(): void {
		$category = wp_get_ability_category( Abilities_Registrar::CATEGORY );
		self::assertInstanceOf( \WP_Ability_Category::class, $category );

		$post_seo     = wp_get_ability( 'presswow-seo/get-post-seo' );
		$indexability = wp_get_ability( 'presswow-seo/get-indexability' );
		self::assertInstanceOf( \WP_Ability::class, $post_seo );
		self::assertInstanceOf( \WP_Ability::class, $indexability );

		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Ability Check Post',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $post_id, '_pwseo_title', 'Custom Ability Title' );
		update_post_meta( $post_id, '_pwseo_description', 'Custom Ability Description' );
		update_post_meta( $post_id, '_pwseo_noindex', '1' );

		$result = $post_seo->execute( array( 'post_id' => $post_id ) );
		self::assertIsArray( $result );
		self::assertSame( $post_id, $result['post_id'] );
		self::assertSame( 'Custom Ability Title', $result['meta_title'] );
		self::assertSame( 'Custom Ability Description', $result['meta_description'] );
		self::assertTrue( $result['noindex'] );
		self::assertFalse( $result['indexable'] );

		$post_idx = $indexability->execute( array( 'post_id' => $post_id ) );
		self::assertIsArray( $post_idx );
		self::assertSame( 'post', $post_idx['scope'] );
		self::assertFalse( $post_idx['indexable'] );

		$global_idx = $indexability->execute( array() );
		self::assertIsArray( $global_idx );
		self::assertSame( 'global', $global_idx['scope'] );
		self::assertTrue( $global_idx['indexable'] );

		$type_idx = $indexability->execute( array( 'post_type' => 'post' ) );
		self::assertIsArray( $type_idx );
		self::assertSame( 'post_type', $type_idx['scope'] );
		self::assertSame( 'post', $type_idx['post_type'] );
		self::assertTrue( $type_idx['indexable'] );

		$unknown_type = $indexability->execute( array( 'post_type' => 'does_not_exist' ) );
		self::assertInstanceOf( \WP_Error::class, $unknown_type );
		self::assertSame( 'pwseo_post_type_not_found', $unknown_type->get_error_code() );

		$missing = $post_seo->execute( array( 'post_id' => 99999999 ) );
		self::assertInstanceOf( \WP_Error::class, $missing );
		self::assertSame( 'pwseo_post_not_found', $missing->get_error_code() );

		// Cross-author denial: Author B cannot read Author A's draft or private post.
		$author_a   = self::factory()->user->create( array( 'role' => 'author' ) );
		$author_b   = self::factory()->user->create( array( 'role' => 'author' ) );
		$draft_id   = self::factory()->post->create( array( 'post_author' => $author_a, 'post_status' => 'draft' ) );
		$private_id = self::factory()->post->create( array( 'post_author' => $author_a, 'post_status' => 'private' ) );

		wp_set_current_user( $author_b );
		foreach ( array( $draft_id, $private_id ) as $other_post_id ) {
			self::assertInstanceOf( \WP_Error::class, $post_seo->execute( array( 'post_id' => $other_post_id ) ) );
			self::assertInstanceOf( \WP_Error::class, $indexability->execute( array( 'post_id' => $other_post_id ) ) );
		}

		wp_set_current_user( $author_a );
		self::assertIsArray( $post_seo->execute( array( 'post_id' => $draft_id ) ) );

		wp_set_current_user( $this->subscriber_id );
		self::assertInstanceOf( \WP_Error::class, $post_seo->execute( array( 'post_id' => $post_id ) ) );
		self::assertInstanceOf( \WP_Error::class, $indexability->execute( array( 'post_id' => $post_id ) ) );
		self::assertInstanceOf( \WP_Error::class, $indexability->execute( array() ) );
	}

	public function test_cornerstone_entity_field_rest_field_and_audit_entity_action_register(): void {
		global $wp_rest_additional_fields;

		update_option( 'pwseo_cornerstone_enabled', '1' );
		if ( ! taxonomy_exists( Cornerstone_Feature::TAXONOMY ) ) {
			( new Cornerstone_Taxonomy() )->register();
		}
		if ( isset( $wp_rest_additional_fields['post'][ Entity_DataViews::FIELD_CORNERSTONE ] ) ) {
			unset( $wp_rest_additional_fields['post'][ Entity_DataViews::FIELD_CORNERSTONE ] );
		}

		$dataviews = new Entity_DataViews( new Feature_Manager() );
		$dataviews->register_rest_fields();

		self::assertArrayHasKey( Entity_DataViews::FIELD_CORNERSTONE, $wp_rest_additional_fields['post'] );

		$term    = self::factory()->term->create_and_get( array( 'taxonomy' => Cornerstone_Feature::TAXONOMY ) );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_set_object_terms( $post_id, array( (int) $term->term_id ), Cornerstone_Feature::TAXONOMY );

		$callback = $wp_rest_additional_fields['post'][ Entity_DataViews::FIELD_CORNERSTONE ]['get_callback'];
		self::assertTrue( $callback( array( 'id' => $post_id ) ) );

		$fields  = wp_get_registered_entity_fields( 'postType', 'post' );
		$actions = wp_get_registered_entity_actions( 'postType', 'post' );
		$modules = wp_get_registered_entity_action_modules( 'postType', 'post' );

		self::assertContains( Entity_DataViews::FIELD_CORNERSTONE, array_column( $fields, 'id' ) );
		self::assertContains( Entity_DataViews::ACTION_AUDIT, array_column( $actions, 'id' ) );
		self::assertContains( Entity_DataViews::SCRIPT_MODULE_AUDIT, array_column( $modules, 'id' ) );
	}

	public function test_get_post_seo_ability_routes_nofollow_through_indexability_policy(): void {
		$post_seo = wp_get_ability( 'presswow-seo/get-post-seo' );
		self::assertInstanceOf( \WP_Ability::class, $post_seo );

		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		update_option( 'pwseo_robots_post_follow', 'nofollow' );

		try {
			$result = $post_seo->execute( array( 'post_id' => $post_id ) );
			self::assertIsArray( $result );
			self::assertTrue( $result['nofollow'] );

			update_post_meta( $post_id, '_pwseo_nofollow', false );
			$override = $post_seo->execute( array( 'post_id' => $post_id ) );
			self::assertIsArray( $override );
			self::assertFalse( $override['nofollow'] );
		} finally {
			delete_option( 'pwseo_robots_post_follow' );
		}
	}
}
