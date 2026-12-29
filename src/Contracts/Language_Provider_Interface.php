<?php
/**
 * Language provider interface.
 *
 * @package PressWOW\SEO\Contracts
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Contracts;

/**
 * Provider-agnostic contract for multilingual plugins (e.g. PressWOW Multi-Language)
 * or the single-language fallback so features never call language plugin APIs directly.
 */
interface Language_Provider_Interface {

	/** @return array<string> Active language codes, e.g. ['en', 'de']. */
	public function get_active_languages(): array;

	public function get_current_language(): string;

	public function get_default_language(): string;

	public function get_language_name( string $locale ): string;

	public function get_language_flag( string $locale ): string;

	public function is_multilingual(): bool;

	public function get_language_locale( string $language ): string;

	public function get_language_home_url( string $language ): string;

	public function get_post_language( int $post_id ): string;

	/** Return 'linked', 'integrated', or 'off'. */
	public function get_post_type_mode( string $post_type ): string;

	/** @return array<string, int> Translated post IDs keyed by language code. */
	public function get_post_translations( int $post_id ): array;

	public function get_post_translation( int $post_id, string $language ): int;

	public function get_term_translation( int $term_id, string $taxonomy, string $language ): int;

	public function get_exact_post_url( int $post_id ): string;

	public function get_exact_term_url( int $term_id, string $taxonomy ): string;

	/**
	 * @param array<string, mixed> $args     Query arguments.
	 * @param string               $language Target language code.
	 * @return array<string, mixed>
	 */
	public function add_language_query_arg( array $args, string $language ): array;

	public function with_language( string $language, callable $callback ): mixed;
}
