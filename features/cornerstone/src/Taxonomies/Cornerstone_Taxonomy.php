<?php
/**
 * Cornerstone taxonomy registration.
 *
 * @package PressWOW\SEO\Features\Cornerstone\Taxonomies
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\Cornerstone\Taxonomies;

use PressWOW\SEO\Features\Cornerstone\Feature;

/**
 * Registers the cornerstone taxonomy.
 */
final class Cornerstone_Taxonomy {

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register' ), 5 );
	}

	/**
	 * Register the cornerstone taxonomy for all public post types.
	 *
	 * @return void
	 */
	public function register(): void {
		$post_types = get_post_types( array( 'public' => true ), 'names' );

		register_taxonomy(
			Feature::TAXONOMY,
			array_values( $post_types ),
			array(
				'multilanguage'      => true,
				'labels'             => array(
					'name'          => __( 'Cornerstone Categories', 'presswow-seo' ),
					'singular_name' => __( 'Cornerstone Category', 'presswow-seo' ),
					'add_new_item'  => __( 'Add New Cornerstone Category', 'presswow-seo' ),
					'new_item_name' => __( 'New Cornerstone Category Name', 'presswow-seo' ),
					'edit_item'     => __( 'Edit Cornerstone Category', 'presswow-seo' ),
					'update_item'   => __( 'Update Cornerstone Category', 'presswow-seo' ),
					'search_items'  => __( 'Search Cornerstone Categories', 'presswow-seo' ),
					'not_found'     => __( 'No cornerstone categories found.', 'presswow-seo' ),
					'all_items'     => __( 'All Cornerstone Categories', 'presswow-seo' ),
					'menu_name'     => __( 'Cornerstone Categories', 'presswow-seo' ),
				),
				'hierarchical'       => false,
				'public'             => false,
				'show_ui'            => true,
				'show_in_menu'       => false,
				'show_in_nav_menus'  => false,
				'show_in_rest'       => false,
				'show_admin_column'  => false,
				'show_in_quick_edit' => false,
				'rewrite'            => false,
				'query_var'          => false,
				'meta_box_cb'        => false,
			)
		);
	}
}
