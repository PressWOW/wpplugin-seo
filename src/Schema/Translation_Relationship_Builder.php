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

	/** @var array<string, array{kind: string, url?: string, urls?: array<int, string>}> */
	private array $resolved_cache = array();

	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {}

	/** @return array<string, array{'@id': string}|array<int, array{'@id': string}>> */
	public function build_for_post( int $post_id, string $post_type, string $node_fragment ): array {
		if ( $post_id <= 0 || '' === $post_type || '' === $node_fragment ) {
			return array();
		}

		$resolved = $this->resolve_post_urls( $post_id, $post_type );

		if ( 'translation' === $resolved['kind'] && isset( $resolved['url'] ) ) {
			return array(
				'translationOfWork' => Schema_Ids::ref( Schema_Ids::node( $resolved['url'], $node_fragment ) ),
			);
		}

		if ( 'source' === $resolved['kind'] && ! empty( $resolved['urls'] ) ) {
			return array(
				'workTranslation' => array_map(
					static fn( string $url ): array => Schema_Ids::ref( Schema_Ids::node( $url, $node_fragment ) ),
					$resolved['urls']
				),
			);
		}

		return array();
	}

	/** @return array{kind: string, url?: string, urls?: array<int, string>} */
	private function resolve_post_urls( int $post_id, string $post_type ): array {
		$cache_key = $post_id . ':' . $post_type;
		if ( isset( $this->resolved_cache[ $cache_key ] ) ) {
			return $this->resolved_cache[ $cache_key ];
		}

		$result = $this->compute_post_urls( $post_id, $post_type );

		$this->resolved_cache[ $cache_key ] = $result;

		return $result;
	}

	/** @return array{kind: string, url?: string, urls?: array<int, string>} */
	private function compute_post_urls( int $post_id, string $post_type ): array {
		$none = array( 'kind' => 'none' );

		if ( 'linked' !== $this->language_provider->get_post_type_mode( $post_type ) ) {
			return $none;
		}

		$default_language = $this->language_provider->get_default_language();
		$current_language = $this->language_provider->get_post_language( $post_id );
		$translations     = $this->language_provider->get_post_translations( $post_id );

		if ( ! $this->has_valid_membership( $translations, $default_language, $current_language, $post_id ) ) {
			return $none;
		}

		$source_id = $translations[ $default_language ];
		if ( $post_id !== $source_id ) {
			$source_url = $this->language_provider->get_exact_post_url( $source_id );

			return '' !== $source_url
			? array(
				'kind' => 'translation',
				'url'  => $source_url,
			)
			: $none;
		}

		$urls = array();
		foreach ( $translations as $translated_id ) {
			if ( $translated_id === $source_id ) {
				continue;
			}
			$url = $this->language_provider->get_exact_post_url( $translated_id );
			if ( '' !== $url ) {
				$urls[] = $url;
			}
		}

		return array() !== $urls
		? array(
			'kind' => 'source',
			'urls' => $urls,
		)
		: $none;
	}

	/** @param array<array-key, mixed> $translations */
	private function has_valid_membership(
		array $translations,
		string $default_language,
		string $current_language,
		int $post_id
	): bool {
		if ( '' === $default_language
			|| '' === $current_language
			|| ! isset( $translations[ $default_language ], $translations[ $current_language ] )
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
