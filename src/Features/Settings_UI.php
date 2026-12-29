<?php
/**
 * Shared settings UI and post-type helpers for SEO feature modules.
 *
 * @package PressWOW\SEO\Features
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features;

use PressWOW\SEO\Admin\Admin_UI;
use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Shared rendering and post-type helpers used across Settings > SEO feature sections.
 */
final class Settings_UI {

	/** @var array<string, array<string, \WP_Post_Type|string>> */
	private static array $post_types_cache = array();

	/**
	 * Return public content post types excluding attachments (memoized per request).
	 *
	 * @param string $output 'objects' or 'names'.
	 * @return array<string, \WP_Post_Type|string>
	 */
	public static function public_content_post_types( string $output = 'objects' ): array {
		if ( ! has_action( 'switch_blog', array( self::class, 'reset_cache' ) ) ) {
			foreach ( array( 'switch_blog', 'registered_post_type', 'unregistered_post_type' ) as $hook ) {
				add_action( $hook, array( self::class, 'reset_cache' ), 10, 0 );
			}
		}

		if ( ! isset( self::$post_types_cache[ $output ] ) ) {
			$post_types = get_post_types( array( 'public' => true ), $output );
			unset( $post_types['attachment'] );
			self::$post_types_cache[ $output ] = $post_types;
		}

		return self::$post_types_cache[ $output ];
	}

	public static function reset_cache(): void {
		self::$post_types_cache = array();
	}

	public static function section( string $title, bool $divider = true ): void {
		if ( $divider ) {
			echo '<hr class="pwseo-divider">';
		}
		echo '<div class="pwseo-section-heading">' . esc_html( $title ) . '</div>';
	}

	public static function checkbox( string $name, string $label, bool $checked, string $desc = '', string $input_class = '' ): void {
		$class_attr = '' !== $input_class ? ' class="' . esc_attr( $input_class ) . '"' : '';
		echo '<div class="pwseo-field"><label class="pwseo-field__label">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $class_attr is escaped above; checked() outputs safe attribute.
		echo '<input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . $class_attr . ' ' . checked( $checked, true, false ) . '> ' . esc_html( $label );
		echo '</label>';
		if ( '' !== $desc ) {
			echo '<p class="pwseo-field__description">' . esc_html( $desc ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Render a text/url/email/tel/number/date input or textarea inside `.pwseo-field`.
	 *
	 * @param array{id?: string, type?: string, class?: string, placeholder?: string, desc?: string, attrs?: array<string, string|int>} $opts
	 */
	public static function input( string $name, string $label, string $value, array $opts = array() ): void {
		$id    = $opts['id'] ?? '';
		$type  = $opts['type'] ?? 'text';
		$class = $opts['class'] ?? ( 'textarea' === $type ? 'pwseo-field__input large-text' : 'pwseo-field__input regular-text' );
		$attrs = '';

		if ( '' !== $id ) {
			$attrs .= ' id="' . esc_attr( $id ) . '"';
		}
		if ( isset( $opts['placeholder'] ) && '' !== $opts['placeholder'] ) {
			$attrs .= ' placeholder="' . esc_attr( $opts['placeholder'] ) . '"';
		}
		foreach ( $opts['attrs'] ?? array() as $attr_key => $attr_val ) {
			$attrs .= ' ' . esc_attr( $attr_key ) . '="' . esc_attr( (string) $attr_val ) . '"';
		}

		echo '<div class="pwseo-field">';
		echo '<label class="pwseo-field__label"' . ( '' !== $id ? ' for="' . esc_attr( $id ) . '"' : '' ) . '>' . esc_html( $label ) . '</label>';
		if ( 'textarea' === $type ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs keys/values escaped above.
			echo '<textarea name="' . esc_attr( $name ) . '" class="' . esc_attr( $class ) . '"' . $attrs . '>' . esc_textarea( $value ) . '</textarea>';
		} else {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $attrs keys/values escaped above.
			echo '<input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" class="' . esc_attr( $class ) . '" value="' . esc_attr( $value ) . '"' . $attrs . '>';
		}
		if ( ! empty( $opts['desc'] ) ) {
			echo '<p class="pwseo-field__description">' . esc_html( $opts['desc'] ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Render a `<select>` override table (e.g. per-post-type or per-schema-type exceptions).
	 *
	 * @param array<string, string> $rows    Row key => row label.
	 * @param array<string, string> $options Option value => option label.
	 * @param callable(string): string $current_value Returns saved value for a row key.
	 */
	public static function override_table(
		string $heading,
		string $desc,
		string $option_prefix,
		array $rows,
		array $options,
		callable $current_value,
		string $default_label = '',
		string $select_class = '',
	): void {
		echo '<div class="pwseo-field"><span class="pwseo-field__label">' . esc_html( $heading ) . '</span>';
		if ( '' !== $desc ) {
			echo '<p class="pwseo-field__description">' . esc_html( $desc ) . '</p>';
		}
		echo '<table class="pwseo-post-type-overrides">';
		$class_attr = '' !== $select_class ? ' class="' . esc_attr( $select_class ) . '"' : '';
		foreach ( $rows as $row_key => $row_label ) {
			$selected = $current_value( $row_key );
			echo '<tr><td>' . esc_html( $row_label ) . '</td><td>';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $class_attr escaped above.
			echo '<select name="' . esc_attr( $option_prefix . $row_key ) . '"' . $class_attr . '>';
			if ( '' !== $default_label ) {
				echo '<option value=""' . selected( $selected, '', false ) . '>' . esc_html( $default_label ) . '</option>';
			}
			foreach ( $options as $opt_val => $opt_label ) {
				echo '<option value="' . esc_attr( $opt_val ) . '"' . selected( $selected, $opt_val, false ) . '>' . esc_html( $opt_label ) . '</option>';
			}
			echo '</select></td></tr>';
		}
		echo '</table></div>';
	}

	/**
	 * Render a multilingual tab bar and per-language panels.
	 *
	 * @param callable(string): void $render_panel Renders inner content for one language code.
	 */
	public static function render_lang_tabs( Language_Provider_Interface $language_provider, callable $render_panel ): void {
		$languages = $language_provider->get_active_languages();
		echo '<div class="pwseo-lang-tabs">';
		foreach ( $languages as $index => $lang ) {
			$active = 0 === $index ? ' pwseo-lang-tab--active' : '';
			$flag   = $language_provider->get_language_flag( $lang );
			echo '<button type="button" class="pwseo-lang-tab' . esc_attr( $active ) . '" data-lang="' . esc_attr( $lang ) . '">';
			if ( '' !== $flag ) {
				echo '<img src="' . esc_url( $flag ) . '" alt="" class="pwseo-lang-tab__flag" width="16" height="11">';
			}
			echo esc_html( strtoupper( $lang ) ) . '</button>';
		}
		echo '</div><div class="pwseo-lang-panels">';
		foreach ( $languages as $index => $lang ) {
			$active = 0 === $index ? ' pwseo-lang-panel--active' : '';
			echo '<div class="pwseo-lang-panel' . esc_attr( $active ) . '" data-lang="' . esc_attr( $lang ) . '">';
			$render_panel( $lang );
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * Render a separator radio picker with optional extra preset options and custom input.
	 *
	 * @param array<string, string> $presets Preset key => display label pairs.
	 * @param array<string, string> $extra   Optional extra radio key => display label pairs before custom.
	 */
	public static function render_separator_picker(
		string $option_name,
		string $custom_name,
		string $id_prefix,
		string $current,
		string $custom_value,
		array $presets,
		array $extra = array(),
	): void {
		echo '<div class="pwseo-separator-options">';
		foreach ( array_merge( $presets, $extra ) as $key => $label ) {
			$id = "{$id_prefix}-{$key}";
			echo '<span class="pwseo-separator-option">';
			echo '<input type="radio" name="' . esc_attr( $option_name ) . '" id="' . esc_attr( $id ) . '" value="' . esc_attr( $key ) . '"' . checked( $current, $key, false ) . '>';
			echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></span>';
		}
		$custom_id = "{$id_prefix}-custom";
		echo '<span class="pwseo-separator-custom">';
		echo '<input type="radio" name="' . esc_attr( $option_name ) . '" id="' . esc_attr( $custom_id ) . '" value="custom"' . checked( $current, 'custom', false ) . '>';
		echo '<label for="' . esc_attr( $custom_id ) . '">' . esc_html__( 'Custom:', 'presswow-seo' ) . '</label>';
		echo '<input type="text" name="' . esc_attr( $custom_name ) . '" value="' . esc_attr( $custom_value ) . '" maxlength="10">';
		echo '</span></div>';
	}

	public static function render_media_picker( string $field_id, string $option_name, int $attachment_id, string $select_label ): void {
		Admin_UI::media_picker( $option_name, $field_id, $attachment_id, null, $select_label );
	}
}
