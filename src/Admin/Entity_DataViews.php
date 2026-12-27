<?php
/**
 * WordPress 7.2 Entity Fields and Entity Actions integration.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types = 1 );

namespace PressWOW\SEO\Admin;

use PressWOW\SEO\Features\Cornerstone\Feature as Cornerstone_Feature;

/**
 * Registers DataViews entity fields, REST projections, and actions.
 */
final class Entity_DataViews {

	public const FIELD_CORNERSTONE = 'pwseo_is_cornerstone';

	public const ACTION_AUDIT = 'pwseo-audit';

	public const SCRIPT_MODULE_AUDIT = 'presswow-seo-entity-actions';

	public function __construct(
		private Feature_Manager $feature_manager,
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_script_modules' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_fields' ) );
		add_action( 'wp_entity_fields_api_init', array( $this, 'register_entity_fields' ) );
		add_action( 'wp_entity_actions_api_init', array( $this, 'register_entity_actions' ) );
	}

	/**
	 * Register the ES script module used by DataViews entity actions.
	 *
	 * @return void
	 */
	public function register_script_modules(): void {
		$path = PWSEO_PATH . 'assets/js/entity-actions.js';
		if ( ! is_file( $path ) ) {
			return;
		}

		wp_register_script_module(
			self::SCRIPT_MODULE_AUDIT,
			PWSEO_URL . 'assets/js/entity-actions.js',
			array(),
			PWSEO_VERSION
		);
	}

	/**
	 * Expose a read-only REST boolean field so DataViews can render cornerstone status.
	 *
	 * @return void
	 */
	public function register_rest_fields(): void {
		if ( ! $this->feature_manager->is_active( 'cornerstone' ) ) {
			return;
		}

		foreach ( $this->get_cornerstone_post_types() as $post_type ) {
			register_rest_field(
				$post_type,
				self::FIELD_CORNERSTONE,
				array(
					'get_callback' => static fn( mixed $data ): bool => is_array( $data ) && isset( $data['id'] ) && is_scalar( $data['id'] ) && has_term( '', Cornerstone_Feature::TAXONOMY, (int) $data['id'] ),
					'schema'       => array(
						'description' => __( 'Whether the post is marked as cornerstone content.', 'presswow-seo' ),
						'type'        => 'boolean',
						'context'     => array( 'view', 'edit' ),
						'readonly'    => true,
					),
				)
			);
		}
	}

	/**
	 * Register the read-only cornerstone DataViews field on supported post types.
	 *
	 * @return void
	 */
	public function register_entity_fields(): void {
		if ( ! $this->feature_manager->is_active( 'cornerstone' ) ) {
			return;
		}

		foreach ( $this->get_cornerstone_post_types() as $post_type ) {
			wp_register_entity_fields(
				'presswow-seo',
				'postType',
				$post_type,
				array(
					array(
						'id'            => self::FIELD_CORNERSTONE,
						'type'          => 'boolean',
						'label'         => __( 'Cornerstone', 'presswow-seo' ),
						'enableSorting' => false,
						'filterBy'      => false,
					),
				)
			);
		}
	}

	/**
	 * Register the SEO Audit DataViews action on viewable REST-exposed post types.
	 *
	 * @return void
	 */
	public function register_entity_actions(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$post_types = get_post_types( array( 'show_in_rest' => true ), 'objects' );
		foreach ( $post_types as $post_type ) {
			if ( ! is_post_type_viewable( $post_type ) ) {
				continue;
			}

			wp_register_entity_actions(
				'presswow-seo',
				'postType',
				$post_type->name,
				array(
					array(
						'id'           => self::ACTION_AUDIT,
						'label'        => __( 'SEO Audit', 'presswow-seo' ),
						'supportsBulk' => false,
					),
				),
				self::SCRIPT_MODULE_AUDIT
			);
		}
	}

	/**
	 * Return REST-exposed public post types supporting cornerstone taxonomy.
	 *
	 * @return array<int, string>
	 */
	private function get_cornerstone_post_types(): array {
		if ( ! taxonomy_exists( Cornerstone_Feature::TAXONOMY ) ) {
			return array();
		}

		$post_types = get_post_types( array( 'show_in_rest' => true ), 'names' );
		$matching   = array();

		foreach ( $post_types as $post_type ) {
			if ( is_object_in_taxonomy( $post_type, Cornerstone_Feature::TAXONOMY ) ) {
				$matching[] = $post_type;
			}
		}

		return $matching;
	}
}
