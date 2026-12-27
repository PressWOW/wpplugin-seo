<?php
/**
 * Polylang language provider.
 *
 * @package PressWOW\SEO\Language
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Language;

use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Polylang language provider.
 *
 * Wraps Polylang's pll_* functions behind the Language_Provider_Interface.
 */
class Polylang_Provider implements Language_Provider_Interface {

	/**
	 * Get active languages.
	 *
	 * @return array<string> Language slugs configured in Polylang.
	 */
	public function get_active_languages(): array {
		if ( ! function_exists( 'pll_languages_list' ) ) {
			return array();
		}

		return pll_languages_list( array( 'fields' => 'slug' ) );
	}

	/**
	 * Get current language.
	 *
	 * @return string Current language slug.
	 */
	public function get_current_language(): string {
		if ( ! function_exists( 'pll_current_language' ) ) {
			return '';
		}

		$current_language = pll_current_language( 'slug' );

		return false !== $current_language ? $current_language : '';
	}

	/**
	 * Get default language.
	 *
	 * @return string Default language slug.
	 */
	public function get_default_language(): string {
		if ( ! function_exists( 'pll_default_language' ) ) {
			return '';
		}

		$default_language = pll_default_language( 'slug' );

		return false !== $default_language ? $default_language : '';
	}

	/**
	 * Get language name.
	 *
	 * @param string $locale Language slug.
	 * @return string Language name from Polylang.
	 */
	public function get_language_name( string $locale ): string {
		return $this->get_language_field( $locale, 'name', $locale );
	}

	public function get_language_locale( string $language ): string {
		return $this->get_language_field( $language, 'locale', '' );
	}

	/**
	 * Get language flag URL.
	 *
	 * @param string $locale Language slug.
	 * @return string Flag URL from Polylang.
	 */
	public function get_language_flag( string $locale ): string {
		return $this->get_language_field( $locale, 'flag_url', '' );
	}

	/**
	 * Get a public Polylang language field by slug.
	 *
	 * @param string $locale Language slug.
	 * @param string $field    Supported pll_languages_list field.
	 * @param string $fallback Fallback value.
	 * @return string
	 */
	private function get_language_field( string $locale, string $field, string $fallback ): string {
		if ( ! function_exists( 'pll_languages_list' ) ) {
			return $fallback;
		}

		$slugs  = pll_languages_list( array( 'fields' => 'slug' ) );
		$values = pll_languages_list( array( 'fields' => $field ) );
		$index  = array_search( $locale, $slugs, true );

		return false !== $index && isset( $values[ $index ] ) ? $values[ $index ] : $fallback;
	}

	/**
	 * Check if multilingual.
	 *
	 * @return bool True if more than one language is active in Polylang.
	 */
	public function is_multilingual(): bool {
		return count( $this->get_active_languages() ) > 1;
	}

	public function get_language_home_url( string $language ): string {
		if ( ! function_exists( 'pll_home_url' ) ) {
			return '';
		}

		return pll_home_url( $language );
	}

	public function get_post_language( int $post_id ): string {
		if ( ! function_exists( 'pll_get_post_language' ) ) {
			return '';
		}

		$language = pll_get_post_language( $post_id, 'slug' );
		return is_string( $language ) ? $language : '';
	}

	public function get_term_language( int $term_id ): string {
		if ( ! function_exists( 'pll_get_term_language' ) ) {
			return '';
		}

		$language = pll_get_term_language( $term_id, 'slug' );
		return is_string( $language ) ? $language : '';
	}

	public function get_post_type_mode( string $post_type ): string {
		return function_exists( 'pll_is_translated_post_type' ) && pll_is_translated_post_type( $post_type ) ? 'linked' : 'off';
	}

	public function get_taxonomy_mode( string $taxonomy ): string {
		return function_exists( 'pll_is_translated_taxonomy' ) && pll_is_translated_taxonomy( $taxonomy ) ? 'linked' : 'off';
	}

	public function get_post_translations( int $post_id ): array {
		if ( ! function_exists( 'pll_get_post_translations' ) ) {
			return array();
		}

		return $this->normalize_translation_map( pll_get_post_translations( $post_id ) );
	}

	public function get_term_translations( int $term_id, string $taxonomy ): array {
		if ( ! function_exists( 'pll_get_term_translations' ) ) {
			return array();
		}

		return $this->normalize_translation_map( pll_get_term_translations( $term_id ) );
	}

	public function get_post_translation( int $post_id, string $language ): int {
		return function_exists( 'pll_get_post' ) ? (int) pll_get_post( $post_id, $language ) : 0;
	}

	public function get_term_translation( int $term_id, string $taxonomy, string $language ): int {
		return function_exists( 'pll_get_term' ) ? (int) pll_get_term( $term_id, $language ) : 0;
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
		$args['lang'] = $language;
		return $args;
	}

	public function with_language( string $language, callable $callback ): mixed {
		return $callback();
	}

	public function with_all_languages( callable $callback ): mixed {
		return $callback();
	}

	public function sync_post_taxonomy_assignments( int $post_id, string $taxonomy, array $term_ids ): void {
		foreach ( $this->get_post_translations( $post_id ) as $language => $translated_post_id ) {
			if ( $translated_post_id === $post_id ) {
				continue;
			}

			$translated_term_ids = array();
			foreach ( $term_ids as $term_id ) {
				$translated_term_id = $this->get_term_translation( $term_id, $taxonomy, $language );
				if ( $translated_term_id > 0 ) {
					$translated_term_ids[] = $translated_term_id;
				}
			}

			wp_set_object_terms( $translated_post_id, $translated_term_ids, $taxonomy );
		}
	}

	/**
	 * @param mixed $translations Translation map.
	 * @return array<string, int>
	 */
	private function normalize_translation_map( mixed $translations ): array {
		if ( ! is_array( $translations ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $translations as $language => $object_id ) {
			if ( is_string( $language ) && (int) $object_id > 0 ) {
				$normalized[ $language ] = (int) $object_id;
			}
		}

		return $normalized;
	}
}
