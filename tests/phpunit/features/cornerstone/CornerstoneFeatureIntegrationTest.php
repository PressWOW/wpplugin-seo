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

final class CornerstoneFeatureIntegrationTest extends WP_Ajax_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->_setRole( 'administrator' );
		delete_option( 'pwseo_cornerstone_enabled' );
		$_POST    = array();
		$_REQUEST = array();

		if ( ! taxonomy_exists( Cornerstone_Feature::TAXONOMY ) ) {
			( new Cornerstone_Taxonomy() )->register();
		}
	}

	public function tear_down(): void {
		delete_option( 'pwseo_cornerstone_enabled' );
		if ( post_type_exists( 'pwseo_hidden_cornerstone' ) ) {
			unregister_post_type( 'pwseo_hidden_cornerstone' );
		}
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	/**
	 * @param callable(): void $callback AJAX callback.
	 * @return array<string, mixed>
	 */
	private function capture_ajax_json( callable $callback ): array {
		$this->_last_response = '';
		$buffer_level         = ob_get_level();
		ob_start();

		try {
			$callback();
		} catch ( WPAjaxDieContinueException ) {
			// Expected for wp_send_json_* responses.
		} finally {
			if ( ob_get_level() > $buffer_level ) {
				$buffer = (string) ob_get_clean();
				if ( '' !== $buffer ) {
					$this->_last_response .= $buffer;
				}
			}
		}

		$decoded = json_decode( $this->_last_response, true );
		$this->assertIsArray( $decoded, $this->_last_response );

		return $decoded;
	}

	public function test_settings_enable_feature_create_default_terms_and_toggle_manage_link(): void {
		$feature = new Cornerstone_Feature();
		$this->assertInstanceOf( Settings_Feature_Interface::class, $feature );
		$this->assertFalse( $feature->is_enabled() );

		ob_start();
		$feature->render_settings();
		$disabled_html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="pwseo_cornerstone_enabled"', $disabled_html );
		$this->assertStringNotContainsString( 'edit-tags.php?taxonomy=' . Cornerstone_Feature::TAXONOMY, $disabled_html );

		$feature->save_settings( array( 'pwseo_cornerstone_enabled' => '1' ) );
		$this->assertTrue( $feature->is_enabled() );

		$terms = get_terms(
			array(
				'taxonomy'   => Cornerstone_Feature::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'names',
			)
		);
		$this->assertIsArray( $terms );
		$this->assertGreaterThanOrEqual( 3, count( $terms ) );

		ob_start();
		$feature->render_settings();
		$enabled_html = (string) ob_get_clean();
		$this->assertStringContainsString( 'checked', $enabled_html );
		$this->assertStringContainsString( 'edit-tags.php?taxonomy=' . Cornerstone_Feature::TAXONOMY, $enabled_html );

		$feature->save_settings( array() );
		$this->assertFalse( $feature->is_enabled() );
	}

	public function test_post_class_row_action_permissions_and_multilanguage_registration(): void {
		$feature = new Cornerstone_Feature();
		$feature->save_settings( array( 'pwseo_cornerstone_enabled' => '1' ) );

		$term    = wp_insert_term( 'Strategy', Cornerstone_Feature::TAXONOMY );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$post    = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );
		$this->assertIsArray( $term );
		wp_set_object_terms( $post_id, array( (int) $term['term_id'] ), Cornerstone_Feature::TAXONOMY );

		$this->assertContains( 'pwseo-is-cornerstone', $feature->add_cornerstone_post_class( array( 'type-post' ), array(), $post_id ) );

		$actions = $feature->add_cornerstone_action( array( 'edit' => '<a>Edit</a>' ), $post );
		$this->assertArrayHasKey( 'pwseo_cornerstone', $actions );
		$this->assertStringContainsString( 'data-post-id="' . $post_id . '"', $actions['pwseo_cornerstone'] );
		$this->assertStringContainsString( 'data-terms="' . (int) $term['term_id'] . '"', $actions['pwseo_cornerstone'] );

		$this->_setRole( 'subscriber' );
		$this->assertSame( array( 'edit' => '<a>Edit</a>' ), $feature->add_cornerstone_action( array( 'edit' => '<a>Edit</a>' ), $post ) );

		$this->assertSame(
			array( Cornerstone_Feature::TAXONOMY => array( 'copy' => true, 'link' => true ) ),
			$feature->register_multilanguage_taxonomy_assignment( array(), 'post' )
		);
		$this->assertSame( array(), $feature->register_multilanguage_taxonomy_assignment( array(), 'revision' ) );
	}

	public function test_ajax_save_cornerstone_enforces_nonce_capability_post_validity_and_updates_terms(): void {
		$feature = new Cornerstone_Feature();
		$feature->save_settings( array( 'pwseo_cornerstone_enabled' => '1' ) );

		$term    = wp_insert_term( 'Pillar', Cornerstone_Feature::TAXONOMY );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->assertIsArray( $term );
		$term_id = (int) $term['term_id'];

		// Invalid nonce is rejected before mutating post terms.
		$_POST    = array(
			'nonce'    => 'invalid-nonce',
			'post_id'  => (string) $post_id,
			'term_ids' => array( (string) $term_id ),
		);
		$_REQUEST = $_POST;
		$level    = ob_get_level();
		ob_start();
		try {
			$feature->ajax_save_cornerstone();
			$this->fail( 'Expected invalid nonce to terminate AJAX handler.' );
		} catch ( WPAjaxDieStopException $e ) {
			$this->assertSame( '-1', $e->getMessage() );
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
		$this->assertFalse( has_term( $term_id, Cornerstone_Feature::TAXONOMY, $post_id ) );

		// Subscriber lacking edit_post is denied.
		$this->_setRole( 'subscriber' );
		$_POST    = array(
			'nonce'    => wp_create_nonce( 'pwseo_cornerstone' ),
			'post_id'  => (string) $post_id,
			'term_ids' => array( (string) $term_id ),
		);
		$_REQUEST = $_POST;
		$denied   = $this->capture_ajax_json( array( $feature, 'ajax_save_cornerstone' ) );
		$this->assertFalse( $denied['success'] );
		$this->assertFalse( has_term( $term_id, Cornerstone_Feature::TAXONOMY, $post_id ) );

		// Admin with invalid post ID and non-viewable post type are rejected.
		$this->_setRole( 'administrator' );
		$_POST    = array(
			'nonce'    => wp_create_nonce( 'pwseo_cornerstone' ),
			'post_id'  => '0',
			'term_ids' => array( (string) $term_id ),
		);
		$_REQUEST = $_POST;
		$zero_id  = $this->capture_ajax_json( array( $feature, 'ajax_save_cornerstone' ) );
		$this->assertFalse( $zero_id['success'] );

		register_post_type(
			'pwseo_hidden_cpt',
			array(
				'public'             => false,
				'publicly_queryable' => false,
			)
		);
		try {
			$hidden_post_id = self::factory()->post->create(
				array(
					'post_type'   => 'pwseo_hidden_cpt',
					'post_status' => 'publish',
				)
			);
			$_POST          = array(
				'nonce'    => wp_create_nonce( 'pwseo_cornerstone' ),
				'post_id'  => (string) $hidden_post_id,
				'term_ids' => array( (string) $term_id ),
			);
			$_REQUEST       = $_POST;
			$non_viewable   = $this->capture_ajax_json( array( $feature, 'ajax_save_cornerstone' ) );
			$this->assertFalse( $non_viewable['success'] );
		} finally {
			unregister_post_type( 'pwseo_hidden_cpt' );
		}

		// Valid assignment persists term and returns updated IDs.
		$_POST    = array(
			'nonce'    => wp_create_nonce( 'pwseo_cornerstone' ),
			'post_id'  => (string) $post_id,
			'term_ids' => array( (string) $term_id ),
		);
		$_REQUEST = $_POST;
		$assigned = $this->capture_ajax_json( array( $feature, 'ajax_save_cornerstone' ) );
		$this->assertTrue( $assigned['success'] );
		$this->assertSame( array( $term_id ), $assigned['data']['term_ids'] );
		$this->assertTrue( has_term( $term_id, Cornerstone_Feature::TAXONOMY, $post_id ) );

		// Clearing terms removes assignments.
		$_POST    = array(
			'nonce'    => wp_create_nonce( 'pwseo_cornerstone' ),
			'post_id'  => (string) $post_id,
			'term_ids' => array(),
		);
		$_REQUEST = $_POST;
		$cleared  = $this->capture_ajax_json( array( $feature, 'ajax_save_cornerstone' ) );
		$this->assertTrue( $cleared['success'] );
		$this->assertSame( array(), $cleared['data']['term_ids'] );
		$this->assertFalse( has_term( $term_id, Cornerstone_Feature::TAXONOMY, $post_id ) );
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
