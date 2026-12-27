<?php
/**
 * Adds "SEO Audit" quick-action to post list tables.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

/**
 * Registers a row action link on all public post type list tables
 * that opens the SEO Audit page for that post's permalink.
 */
class Post_Row_Actions {

	/**
	 * Audit page menu slug.
	 */
	private const AUDIT_SLUG = 'pwseo-audit';

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'attach_row_action_filters' ) );
	}

	/**
	 * Attach row_actions filters for every public post type.
	 *
	 * @return void
	 */
	public function attach_row_action_filters(): void {
		$post_types = get_post_types( array( 'public' => true ), 'names' );

		foreach ( $post_types as $post_type ) {
			$filter = 'page' === $post_type ? 'page_row_actions' : 'post_row_actions';
			add_filter( $filter, array( $this, 'add_audit_link' ), 10, 2 );
		}
	}

	/**
	 * Append the "SEO Audit" link to row actions.
	 *
	 * @param mixed $actions Existing row actions.
	 * @param mixed $post    Current post object.
	 * @return array<string, string>
	 */
	public function add_audit_link( mixed $actions, mixed $post ): array {
		$actions = is_array( $actions ) ? $actions : array();

		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return $actions;
		}

		$permalink = get_permalink( $post );

		if ( ! $permalink ) {
			return $actions;
		}

		$audit_url = add_query_arg(
			array(
				'page' => self::AUDIT_SLUG,
				'url'  => rawurlencode( $permalink ),
			),
			admin_url( 'tools.php' )
		);

		$actions['pwseo_audit'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $audit_url ),
			esc_html__( 'SEO Audit', 'presswow-seo' )
		);

		return $actions;
	}
}
