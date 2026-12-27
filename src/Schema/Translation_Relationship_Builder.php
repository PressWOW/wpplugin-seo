<?php
/**
 * Schema.org translation relationship builder.
 *
 * @package PressWOW\SEO\Schema
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Schema;

use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Builds source-to-translation relationships from provider-owned content data.
 */
final class Translation_Relationship_Builder {

	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {}

	/**
	 * Build translation relationships for one schema work.
	 *
	 * @param int    $post_id      Current post identifier.
	 * @param string $post_type    Current post type.
	 * @param string $node_fragment Stable Schema_Ids fragment for the work type.
	 * @return array<string, array{'@id': string}|array<int, array{'@id': string}>>
	 */
	public function build_for_post( int $post_id, string $post_type, string $node_fragment ): array {
		if ( $post_id <= 0
			|| '' === $post_type
			|| '' === $node_fragment
			|| 'linked' !== $this->language_provider->get_post_type_mode( $post_type )
		) {
			return array();
		}

		$default_language = $this->language_provider->get_default_language();
		$current_language = $this->language_provider->get_post_language( $post_id );
		$translations     = $this->language_provider->get_post_translations( $post_id );

		if ( ! $this->has_valid_membership(
			$translations,
			$default_language,
			$current_language,
			$post_id
		) ) {
			return array();
		}

		$source_id = $translations[ $default_language ];
		if ( $post_id !== $source_id ) {
			$source_url = $this->language_provider->get_exact_post_url( $source_id );
			if ( '' === $source_url ) {
				return array();
			}

			return array(
				'translationOfWork' => Schema_Ids::ref(
					Schema_Ids::node( $source_url, $node_fragment )
				),
			);
		}

		$translation_refs = array();
		foreach ( $translations as $translated_id ) {
			if ( $translated_id === $source_id ) {
				continue;
			}

			$translation_url = $this->language_provider->get_exact_post_url( $translated_id );
			if ( '' === $translation_url ) {
				continue;
			}

			$translation_refs[] = Schema_Ids::ref(
				Schema_Ids::node( $translation_url, $node_fragment )
			);
		}

		if ( array() === $translation_refs ) {
			return array();
		}

		return array( 'workTranslation' => $translation_refs );
	}

	/**
	 * Check that the provider map can support a source relationship.
	 *
	 * @param array<array-key, mixed> $translations     Provider map to validate at runtime.
	 * @param string                  $default_language Default language code.
	 * @param string                  $current_language Current post language code.
	 * @param int                     $post_id          Current post identifier.
	 * @return bool
	 */
	private function has_valid_membership(
		array $translations,
		string $default_language,
		string $current_language,
		int $post_id
	): bool {
		if ( '' === $default_language
			|| '' === $current_language
			|| ! isset( $translations[ $default_language ] )
			|| ! isset( $translations[ $current_language ] )
			|| $translations[ $current_language ] !== $post_id
		) {
			return false;
		}

		$seen_ids = array();
		foreach ( $translations as $language => $translated_id ) {
			if ( ! is_string( $language )
				|| '' === $language
				|| ! is_int( $translated_id )
				|| $translated_id <= 0
				|| isset( $seen_ids[ $translated_id ] )
			) {
				return false;
			}

			$seen_ids[ $translated_id ] = true;
		}

		return true;
	}
}
