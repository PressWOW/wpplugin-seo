<?php
/**
 * Language provider interface.
 *
 * @package PressWOW\SEO\Contracts
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Contracts;

/**
 * Contract for language plugin providers.
 *
 * Abstracts language plugin functionality (PressWOW Multi-Language, Polylang,
 * or single-language fallback) so features never call language plugin functions directly.
 */
interface Language_Provider_Interface {

	/**
	 * Get all active language codes.
	 *
	 * @return array<string> Language codes, e.g. ['en', 'de', 'fr'].
	 */
	public function get_active_languages(): array;

	/**
	 * Get the current language code for the active request.
	 *
	 * @return string Language code, e.g. 'en'.
	 */
	public function get_current_language(): string;

	/**
	 * Get the default language code.
	 *
	 * @return string Language code, e.g. 'en'.
	 */
	public function get_default_language(): string;

	/**
	 * Get the human-readable name for a language code.
	 *
	 * @param string $locale Language code.
	 * @return string Language name, e.g. 'English'.
	 */
	public function get_language_name( string $locale ): string;

	/**
	 * Get the flag URL for a language code.
	 *
	 * @param string $locale Language code.
	 * @return string Flag image URL, or empty string if unavailable.
	 */
	public function get_language_flag( string $locale ): string;

	/**
	 * Check if multiple languages are active.
	 *
	 * @return bool True if more than one language is configured.
	 */
	public function is_multilingual(): bool;

	/**
	 * Get the full WordPress locale for a language code.
	 *
	 * @param string $language Language code.
	 * @return string Locale, e.g. 'en_US'.
	 */
	public function get_language_locale( string $language ): string;

	/**
	 * Get the home URL for a language code.
	 *
	 * @param string $language Language code.
	 * @return string Home URL or empty string if unavailable.
	 */
	public function get_language_home_url( string $language ): string;

	/**
	 * Get the language code assigned to a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string Language code or empty string.
	 */
	public function get_post_language( int $post_id ): string;

	/**
	 * Get the language code assigned to a term.
	 *
	 * @param int $term_id Term ID.
	 * @return string Language code or empty string.
	 */
	public function get_term_language( int $term_id ): string;

	/**
	 * Get the translation mode for a post type ('linked', 'integrated', or 'off').
	 *
	 * @param string $post_type Post type slug.
	 * @return string
	 */
	public function get_post_type_mode( string $post_type ): string;

	/**
	 * Get the translation mode for a taxonomy ('linked', 'integrated', or 'off').
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return string
	 */
	public function get_taxonomy_mode( string $taxonomy ): string;

	/**
	 * Get all translated post IDs keyed by language code.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, int>
	 */
	public function get_post_translations( int $post_id ): array;

	/**
	 * Get all translated term IDs keyed by language code.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return array<string, int>
	 */
	public function get_term_translations( int $term_id, string $taxonomy ): array;

	/**
	 * Get the translated post ID for a target language.
	 *
	 * @param int    $post_id  Source post ID.
	 * @param string $language Target language code.
	 * @return int Translated post ID, or 0 if unavailable.
	 */
	public function get_post_translation( int $post_id, string $language ): int;

	/**
	 * Get the translated term ID for a target language.
	 *
	 * @param int    $term_id  Source term ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @param string $language Target language code.
	 * @return int Translated term ID, or 0 if unavailable.
	 */
	public function get_term_translation( int $term_id, string $taxonomy, string $language ): int;

	/**
	 * Get the exact canonical permalink for a post without ambient language rewriting.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	public function get_exact_post_url( int $post_id ): string;

	/**
	 * Get the exact canonical URL for a term without ambient language rewriting.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return string
	 */
	public function get_exact_term_url( int $term_id, string $taxonomy ): string;

	/**
	 * Attach a provider-specific language filter parameter to WP_Query / get_pages args.
	 *
	 * @param array<string, mixed> $args     Query arguments.
	 * @param string               $language Target language code.
	 * @return array<string, mixed>
	 */
	public function add_language_query_arg( array $args, string $language ): array;

	/**
	 * Execute a callback scoped to a specific language context.
	 *
	 * @param string   $language Language code.
	 * @param callable $callback Callback to run.
	 * @return mixed
	 */
	public function with_language( string $language, callable $callback ): mixed;

	/**
	 * Execute a callback with cross-language filtering bypassed.
	 *
	 * @param callable $callback Callback to run.
	 * @return mixed
	 */
	public function with_all_languages( callable $callback ): mixed;

	/**
	 * Sync assigned taxonomy terms across linked post translations.
	 *
	 * @param int             $post_id  Post ID.
	 * @param string          $taxonomy Taxonomy slug.
	 * @param array<int, int> $term_ids Assigned term IDs.
	 * @return void
	 */
	public function sync_post_taxonomy_assignments( int $post_id, string $taxonomy, array $term_ids ): void;
}
