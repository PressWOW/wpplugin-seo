<?php
/**
 * Adds "SEO Audit" quick-action to post list tables.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

/**
 * Registers a row action link on viewable post list tables opening Tools > SEO Audit.
 */
class Post_Row_Actions {

	private const AUDIT_SLUG = 'pwseo-audit';

	private ?string $base_url = null;
	private ?string $label    = null;

	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'attach_row_action_filters' ) );
	}

	public function attach_row_action_filters(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		add_filter( 'post_row_actions', array( $this, 'add_audit_link' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'add_audit_link' ), 10, 2 );
	}

	/** @return array<string, string> */
	public function add_audit_link( mixed $actions, mixed $post ): array {
		$actions = is_array( $actions ) ? $actions : array();
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! current_user_can( 'edit_posts' ) || ! is_post_type_viewable( $post->post_type ) ) {
			return $actions;
		}

		$permalink = get_permalink( $post );
		if ( ! is_string( $permalink ) || '' === $permalink ) {
			return $actions;
		}

		$this->base_url       ??= add_query_arg( 'page', self::AUDIT_SLUG, admin_url( 'tools.php' ) ) . '&url=';
		$this->label          ??= esc_html__( 'SEO Audit', 'presswow-seo' );
		$actions['pwseo_audit'] = '<a href="' . esc_url( $this->base_url . rawurlencode( $permalink ) ) . '">' . $this->label . '</a>';

		return $actions;
	}
}
