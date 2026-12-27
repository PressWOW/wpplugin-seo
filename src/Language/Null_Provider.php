<?php
/**
 * Null language provider.
 *
 * Fallback when no language plugin is active.
 * Returns the site's locale as the single language.
 *
 * @package PressWOW\SEO\Language
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Language;

use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Single-language fallback provider.
 */
class Null_Provider implements Language_Provider_Interface {

	/**
	 * Get active languages.
	 *
	 * @return array<string> Single-element array with site locale prefix.
	 */
	public function get_active_languages(): array {
		return array( $this->get_site_language() );
	}

	/**
	 * Get current language.
	 *
	 * @return string Site locale prefix.
	 */
	public function get_current_language(): string {
		return $this->get_site_language();
	}

	/**
	 * Get default language.
	 *
	 * @return string Site locale prefix.
	 */
	public function get_default_language(): string {
		return $this->get_site_language();
	}

	/**
	 * Get language name.
	 *
	 * @param string $locale Language code.
	 * @return string Language name or the code itself.
	 */
	public function get_language_name( string $locale ): string {
		$language_name = locale_get_display_language( $locale, $locale );

		return false !== $language_name ? $language_name : $locale;
	}

	/**
	 * Get language flag URL.
	 *
	 * @param string $locale Language code.
	 * @return string Always empty — no flags without a language plugin.
	 */
	public function get_language_flag( string $locale ): string {
		return '';
	}

	public function get_language_locale( string $language ): string {
		return get_locale();
	}

	public function get_language_home_url( string $language ): string {
		return home_url( '/' );
	}

	public function get_post_language( int $post_id ): string {
		return $this->get_current_language();
	}

	public function get_term_language( int $term_id ): string {
		return $this->get_current_language();
	}

	public function get_post_type_mode( string $post_type ): string {
		return 'off';
	}

	public function get_taxonomy_mode( string $taxonomy ): string {
		return 'off';
	}

	public function get_post_translations( int $post_id ): array {
		return array();
	}

	public function get_term_translations( int $term_id, string $taxonomy ): array {
		return array();
	}

	public function get_post_translation( int $post_id, string $language ): int {
		return 0;
	}

	public function get_term_translation( int $term_id, string $taxonomy, string $language ): int {
		return 0;
	}

	public function get_exact_post_url( int $post_id ): string {
		$url = get_permalink( $post_id );
		return is_string( $url ) ? $url : '';
	}

	public function get_exact_term_url( int $term_id, string $taxonomy ): string {
		$url = get_term_link( $term_id, $taxonomy );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<string, mixed>
	 */
	public function add_language_query_arg( array $args, string $language ): array {
		return $args;
	}

	public function with_language( string $language, callable $callback ): mixed {
		return $callback();
	}

	public function with_all_languages( callable $callback ): mixed {
		return $callback();
	}

	public function sync_post_taxonomy_assignments( int $post_id, string $taxonomy, array $term_ids ): void {
		// Single-language content has no sibling assignments.
	}

	/**
	 * Check if multilingual.
	 *
	 * @return bool Always false — single language.
	 */
	public function is_multilingual(): bool {
		return false;
	}

	/**
	 * Extract language prefix from site locale.
	 *
	 * @return string Two-letter language code (e.g. 'en' from 'en_US').
	 */
	private function get_site_language(): string {
		$locale = get_locale();

		if ( '' === $locale ) {
			return 'en';
		}

		return substr( $locale, 0, 2 );
	}
}
