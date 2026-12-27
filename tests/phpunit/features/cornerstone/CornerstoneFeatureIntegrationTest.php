<?php
/**
 * Cornerstone feature integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\Cornerstone\Feature as Cornerstone_Feature;
use PressWOW\SEO\Features\Cornerstone\Taxonomies\Cornerstone_Taxonomy;

final class CornerstoneFeatureIntegrationTest extends WP_UnitTestCase {

	private int $admin_id;

	public function set_up(): void {
		parent::set_up();

		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
		delete_option( 'pwseo_cornerstone_enabled' );

		if ( ! taxonomy_exists( Cornerstone_Feature::TAXONOMY ) ) {
			( new Cornerstone_Taxonomy() )->register();
		}
	}

	public function tear_down(): void {
		delete_option( 'pwseo_cornerstone_enabled' );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	public function test_settings_enable_feature_create_default_terms_and_render_manage_link(): void {
		$feature = new Cornerstone_Feature();

		$this->assertSame( 'Cornerstone Content', $feature->get_name() );
		$this->assertInstanceOf( Settings_Feature_Interface::class, $feature );
		$this->assertFalse( $feature->is_enabled() );

		ob_start();
		$feature->render_settings();
		$disabled_html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Enable cornerstone content feature', $disabled_html );
		$this->assertStringNotContainsString( 'Manage Cornerstone Categories', $disabled_html );

		$feature->save_settings( array( 'pwseo_cornerstone_enabled' => '1' ) );

		$this->assertTrue( $feature->is_enabled() );
		foreach ( array( 'Products', 'About Us', 'Articles' ) as $term_name ) {
			$this->assertNotNull( term_exists( $term_name, Cornerstone_Feature::TAXONOMY ), $term_name );
		}

		ob_start();
		$feature->render_settings();
		$enabled_html = (string) ob_get_clean();
		$this->assertStringContainsString( 'checked', $enabled_html );
		$this->assertStringContainsString( 'Manage Cornerstone Categories', $enabled_html );

		$feature->save_settings( array() );
		$this->assertFalse( $feature->is_enabled() );
	}

	public function test_enabled_feature_registers_hooks_and_row_action_behaviour(): void {
		$feature = new Cornerstone_Feature();
		$feature->save_settings( array( 'pwseo_cornerstone_enabled' => '1' ) );

		$feature->register_hooks();
		$feature->register_admin_hooks();
		$feature->attach_row_actions();

		$this->assertNotFalse( has_filter( 'pll_get_taxonomies', array( $feature, 'add_taxonomy_to_polylang' ) ) );
		$this->assertNotFalse( has_filter( 'pwmlang_post_taxonomy_assignments', array( $feature, 'register_multilanguage_taxonomy_assignment' ) ) );
		$this->assertNotFalse( has_filter( 'post_class', array( $feature, 'add_cornerstone_post_class' ) ) );
		$this->assertNotFalse( has_action( 'wp_ajax_pwseo_save_cornerstone', array( $feature, 'ajax_save_cornerstone' ) ) );
		$this->assertNotFalse( has_filter( 'post_row_actions', array( $feature, 'add_cornerstone_action' ) ) );
		$this->assertNotFalse( has_filter( 'page_row_actions', array( $feature, 'add_cornerstone_action' ) ) );

		$term    = wp_insert_term( 'Strategy', Cornerstone_Feature::TAXONOMY );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$post    = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );
		$this->assertIsArray( $term );
		wp_set_object_terms( $post_id, array( (int) $term['term_id'] ), Cornerstone_Feature::TAXONOMY );

		$classes = $feature->add_cornerstone_post_class( array( 'type-post' ), array(), $post_id );
		$this->assertContains( 'pwseo-is-cornerstone', $classes );

		$actions = $feature->add_cornerstone_action( array( 'edit' => '<a>Edit</a>' ), $post );
		$this->assertArrayHasKey( 'pwseo_cornerstone', $actions );
		$this->assertStringContainsString( 'data-post-id="' . $post_id . '"', $actions['pwseo_cornerstone'] );
		$this->assertStringContainsString( 'data-terms="' . (int) $term['term_id'] . '"', $actions['pwseo_cornerstone'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( array( 'edit' => '<a>Edit</a>' ), $feature->add_cornerstone_action( array( 'edit' => '<a>Edit</a>' ), $post ) );

		$this->assertSame(
			array( 'category' => 'category', Cornerstone_Feature::TAXONOMY => Cornerstone_Feature::TAXONOMY ),
			$feature->add_taxonomy_to_polylang( array( 'category' => 'category' ), false )
		);
		$this->assertSame(
			array( Cornerstone_Feature::TAXONOMY => array( 'copy' => true, 'link' => true ) ),
			$feature->register_multilanguage_taxonomy_assignment( array(), 'post' )
		);
		$this->assertSame( array(), $feature->register_multilanguage_taxonomy_assignment( array(), 'revision' ) );
	}

	public function test_admin_assets_enqueue_only_on_list_table_and_localize_terms(): void {
		$feature = new Cornerstone_Feature();
		$feature->save_settings( array( 'pwseo_cornerstone_enabled' => '1' ) );
		wp_insert_term( 'Localised Term', Cornerstone_Feature::TAXONOMY );

		$feature->enqueue_admin_assets( 'post.php' );
		$this->assertFalse( wp_style_is( 'pwseo-cornerstone-admin', 'enqueued' ) );

		$feature->enqueue_admin_assets( 'edit.php' );

		$this->assertTrue( wp_style_is( 'pwseo-cornerstone-admin', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'pwseo-cornerstone-admin', 'enqueued' ) );

		$localized = (string) wp_scripts()->get_data( 'pwseo-cornerstone-admin', 'data' );
		$this->assertStringContainsString( 'pwseoCornerstone', $localized );
		$this->assertStringContainsString( 'Localised Term', $localized );
		$this->assertStringContainsString( 'admin-ajax.php', $localized );
	}
}
