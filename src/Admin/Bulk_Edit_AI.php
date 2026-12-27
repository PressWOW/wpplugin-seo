<?php
/**
 * SEO Bulk Edit AI button injection.
 *
 * Hooks into the PressWOW Bulk Editor to render AI generate buttons
 * for the SEO title and description fields using SEO-owned prompt templates.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

/**
 * Injects AI generate buttons next to SEO fields in the bulk editor.
 */
class Bulk_Edit_AI {

	/**
	 * Template paths for SEO fields, relative to WP_CONTENT_DIR (no .md extension).
	 *
	 * @var array<string, string>
	 */
	private const TEMPLATE_PATHS = array(
		'_pwseo_title'       => '/plugins/presswow-seo/prompt-templates/field-seo-title',
		'_pwseo_keywords'    => '/plugins/presswow-seo/prompt-templates/field-seo-keywords',
		'_pwseo_description' => '/plugins/presswow-seo/prompt-templates/field-seo-description',
	);

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		if ( ! defined( 'PWBULK_VERSION' ) ) {
			return;
		}

		add_action( 'pwbulk_after_field_input', array( $this, 'maybe_render_button' ), 10, 2 );
	}

	/**
	 * Render an AI button for SEO fields if presswow-ai is available.
	 *
	 * @param mixed $post  The post object.
	 * @param mixed $field The field definition.
	 * @return void
	 */
	public function maybe_render_button( mixed $post, mixed $field ): void {
		if ( ! $post instanceof \WP_Post || ! is_array( $field ) ) {
			return;
		}

		$field_key     = is_string( $field['key'] ?? null ) ? $field['key'] : '';
		$template_path = self::TEMPLATE_PATHS[ $field_key ] ?? '';

		if ( '' === $template_path ) {
			return;
		}

		if ( ! function_exists( 'pwai_render_field_button' ) ) {
			return;
		}

		$field_type = sanitize_key( is_string( $field['field_type'] ?? null ) ? $field['field_type'] : 'meta' );
		$target     = sprintf(
			'[data-post-id="%d"][data-field-key="%s"][data-field-type="%s"]',
			$post->ID,
			sanitize_key( $field_key ),
			$field_type
		);

		pwai_render_field_button(
			array(
				'post_id'       => $post->ID,
				'template_path' => $template_path,
				'target'        => $target,
			)
		);
	}
}
