<?php
/**
 * PressWOW Multi-Language provider.
 *
 * @package PressWOW\SEO\Language
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Language;

use PressWOW\SEO\Contracts\Language_Provider_Interface;

/** Uses only the documented guarded PressWOW Multi-Language PHP API. */
final class PressWOW_Multilanguage_Provider implements Language_Provider_Interface {

	public function get_active_languages(): array {
		if ( ! function_exists( 'pwmlang_get_languages' ) ) {
			return array();
		}

		$codes = array();
		foreach ( pwmlang_get_languages() as $language ) {
			if ( is_array( $language ) && isset( $language['code'] ) && is_string( $language['code'] ) ) {
				$codes[] = $language['code'];
			}
		}

		return $codes;
	}

	public function get_current_language(): string {
		return function_exists( 'pwmlang_get_current_language' ) ? pwmlang_get_current_language() : '';
	}

	public function get_default_language(): string {
		return function_exists( 'pwmlang_get_default_language' ) ? pwmlang_get_default_language() : '';
	}

	public function get_language_name( string $locale ): string {
		$language = $this->get_language_record( $locale );
		return isset( $language['name'] ) && is_string( $language['name'] ) ? $language['name'] : $locale;
	}

	public function get_language_locale( string $language ): string {
		$record = $this->get_language_record( $language );
		return isset( $record['locale'] ) && is_string( $record['locale'] ) ? $record['locale'] : '';
	}

	public function get_language_flag( string $locale ): string {
		$language = $this->get_language_record( $locale );
		return isset( $language['flag_url'] ) && is_string( $language['flag_url'] ) ? $language['flag_url'] : '';
	}

	public function get_language_home_url( string $language ): string {
		return function_exists( 'pwmlang_get_language_home_url' ) ? pwmlang_get_language_home_url( $language ) : '';
	}

	public function is_multilingual(): bool {
		return count( $this->get_active_languages() ) > 1;
	}

	public function get_post_language( int $post_id ): string {
		return function_exists( 'pwmlang_get_post_language' ) ? pwmlang_get_post_language( $post_id ) : '';
	}

	public function get_term_language( int $term_id ): string {
		return function_exists( 'pwmlang_get_term_language' ) ? pwmlang_get_term_language( $term_id ) : '';
	}

	public function get_post_type_mode( string $post_type ): string {
		return function_exists( 'pwmlang_get_post_type_mode' ) ? pwmlang_get_post_type_mode( $post_type ) : 'off';
	}

	public function get_taxonomy_mode( string $taxonomy ): string {
		return function_exists( 'pwmlang_get_taxonomy_mode' ) ? pwmlang_get_taxonomy_mode( $taxonomy ) : 'off';
	}

	public function get_post_translations( int $post_id ): array {
		return function_exists( 'pwmlang_get_post_translations' ) ? $this->normalize_translation_map( pwmlang_get_post_translations( $post_id ) ) : array();
	}

	public function get_term_translations( int $term_id, string $taxonomy ): array {
		return function_exists( 'pwmlang_get_term_translations' ) ? $this->normalize_translation_map( pwmlang_get_term_translations( $term_id, $taxonomy ) ) : array();
	}

	public function get_post_translation( int $post_id, string $language ): int {
		return function_exists( 'pwmlang_get_post_translation' ) ? pwmlang_get_post_translation( $post_id, $language ) : 0;
	}

	public function get_term_translation( int $term_id, string $taxonomy, string $language ): int {
		return function_exists( 'pwmlang_get_term_translation' ) ? pwmlang_get_term_translation( $term_id, $taxonomy, $language ) : 0;
	}

	public function get_exact_post_url( int $post_id ): string {
		return function_exists( 'pwmlang_get_exact_post_url' ) ? pwmlang_get_exact_post_url( $post_id ) : '';
	}

	public function get_exact_term_url( int $term_id, string $taxonomy ): string {
		return function_exists( 'pwmlang_get_exact_term_url' ) ? pwmlang_get_exact_term_url( $term_id, $taxonomy ) : '';
	}

	/**
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<string, mixed>
	 */
	public function add_language_query_arg( array $args, string $language ): array {
		$args['language'] = $language;
		return $args;
	}

	public function with_language( string $language, callable $callback ): mixed {
		return function_exists( 'pwmlang_with_language' ) ? pwmlang_with_language( $language, $callback ) : $callback();
	}

	public function with_all_languages( callable $callback ): mixed {
		return function_exists( 'pwmlang_with_all_languages' ) ? pwmlang_with_all_languages( $callback ) : $callback();
	}

	public function sync_post_taxonomy_assignments( int $post_id, string $taxonomy, array $term_ids ): void {
		// Multi-Language observes registered core taxonomy writes itself.
	}

	/** @return array<string, mixed> */
	private function get_language_record( string $code ): array {
		if ( ! function_exists( 'pwmlang_get_language' ) ) {
			return array();
		}

		$language = pwmlang_get_language( $code );
		return is_array( $language ) ? $language : array();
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
