<?php
/**
 * WordPress 7.2 Entity Fields and Entity Actions integration.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

use PressWOW\SEO\Features\Cornerstone\Feature as Cornerstone_Feature;

/**
 * Registers DataViews entity fields, REST projections, and actions.
 */
final class Entity_DataViews {

	public const FIELD_CORNERSTONE   = 'pwseo_is_cornerstone';
	public const ACTION_AUDIT        = 'pwseo-audit';
	public const SCRIPT_MODULE_AUDIT = 'presswow-seo-entity-actions';

	public function __construct(
		private Feature_Manager $feature_manager,
	) {}

	public function register_hooks(): void {
		if ( is_admin() ) {
			add_action( 'init', array( $this, 'register_script_modules' ) );
		}
		add_action( 'rest_api_init', array( $this, 'register_rest_fields' ) );
		add_action( 'wp_entity_fields_api_init', array( $this, 'register_entity_fields' ) );
		add_action( 'wp_entity_actions_api_init', array( $this, 'register_entity_actions' ) );
	}

	public function register_script_modules(): void {
		if ( ! current_user_can( 'edit_posts' ) || ! is_file( PWSEO_PATH . 'assets/js/entity-actions.js' ) ) {
			return;
		}

		wp_register_script_module( self::SCRIPT_MODULE_AUDIT, PWSEO_URL . 'assets/js/entity-actions.js', array(), PWSEO_VERSION );
	}

	public function register_rest_fields(): void {
		$field_args = array(
			'get_callback' => static fn( mixed $data ): bool => is_array( $data ) && is_scalar( $data['id'] ?? null ) && has_term( '', Cornerstone_Feature::TAXONOMY, (int) $data['id'] ),
			'schema'       => array(
				'description' => __( 'Whether the post is marked as cornerstone content.', 'presswow-seo' ),
				'type'        => 'boolean',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);

		$this->for_cornerstone_post_types(
			static fn( string $post_type ) => register_rest_field( $post_type, self::FIELD_CORNERSTONE, $field_args )
		);
	}

	public function register_entity_fields(): void {
		$fields = array(
			array(
				'id'            => self::FIELD_CORNERSTONE,
				'type'          => 'boolean',
				'label'         => __( 'Cornerstone', 'presswow-seo' ),
				'enableSorting' => false,
				'filterBy'      => false,
			),
		);

		$this->for_cornerstone_post_types(
			static fn( string $post_type ) => wp_register_entity_fields( 'presswow-seo', 'postType', $post_type, $fields )
		);
	}

	public function register_entity_actions(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$this->register_script_modules();
		$actions = array(
			array(
				'id'           => self::ACTION_AUDIT,
				'label'        => __( 'SEO Audit', 'presswow-seo' ),
				'supportsBulk' => false,
			),
		);

		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $post_type ) {
			if ( is_post_type_viewable( $post_type ) ) {
				wp_register_entity_actions( 'presswow-seo', 'postType', $post_type->name, $actions, self::SCRIPT_MODULE_AUDIT );
			}
		}
	}

	/** @param callable(string): mixed $callback Callback invoked per supported post type. */
	private function for_cornerstone_post_types( callable $callback ): void {
		if ( ! $this->feature_manager->is_active( 'cornerstone' ) || ! taxonomy_exists( Cornerstone_Feature::TAXONOMY ) ) {
			return;
		}

		foreach ( get_post_types( array( 'show_in_rest' => true ), 'names' ) as $post_type ) {
			if ( is_object_in_taxonomy( $post_type, Cornerstone_Feature::TAXONOMY ) ) {
				$callback( $post_type );
			}
		}
	}
}
