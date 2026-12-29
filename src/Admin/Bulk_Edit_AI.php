<?php
/**
 * SEO Bulk Edit AI button injection.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

/**
 * Injects AI generate buttons next to SEO fields in the PressWOW Bulk Editor.
 */
class Bulk_Edit_AI {

	private const TEMPLATE_PREFIX = '/plugins/presswow-seo/prompt-templates/field-seo-';

	/** @var array<string, string> */
	private const FIELD_TEMPLATES = array(
		'_pwseo_title'       => 'title',
		'_pwseo_keywords'    => 'keywords',
		'_pwseo_description' => 'description',
	);

	public function register_hooks(): void {
		if ( defined( 'PWBULK_VERSION' ) ) {
			add_action( 'pwbulk_after_field_input', array( $this, 'maybe_render_button' ), 10, 2 );
		}
	}

	public function maybe_render_button( mixed $post, mixed $field ): void {
		if ( ! $post instanceof \WP_Post || ! is_array( $field ) || ! function_exists( 'pwai_render_field_button' ) ) {
			return;
		}

		$field_key = is_string( $field['key'] ?? null ) ? $field['key'] : '';
		$suffix    = self::FIELD_TEMPLATES[ $field_key ] ?? '';
		if ( '' === $suffix ) {
			return;
		}

		$field_type = sanitize_key( is_string( $field['field_type'] ?? null ) ? $field['field_type'] : 'meta' );

		pwai_render_field_button(
			array(
				'post_id'       => $post->ID,
				'template_path' => self::TEMPLATE_PREFIX . $suffix,
				'target'        => sprintf( '[data-post-id="%d"][data-field-key="%s"][data-field-type="%s"]', $post->ID, sanitize_key( $field_key ), $field_type ),
			)
		);
	}
}
