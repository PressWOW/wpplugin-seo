<?php
/**
 * Stable @id generation for graph nodes.
 *
 * @package PressWOW\SEO\Schema
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Schema;

/**
 * Pure helpers that turn URLs into stable, consistent JSON-LD `@id` strings.
 */
final class Schema_Ids {

	public static function website( string $home_url ): string {
		return self::node( $home_url, 'website' );
	}

	public static function organization( string $home_url ): string {
		return self::node( $home_url, 'organization' );
	}

	public static function logo( string $home_url ): string {
		return self::node( $home_url, 'logo' );
	}

	public static function site_person( string $home_url ): string {
		return self::node( $home_url, 'person' );
	}

	public static function webpage( string $url ): string {
		return self::node( $url, 'webpage' );
	}

	public static function primary_image( string $url ): string {
		return self::node( $url, 'primaryimage' );
	}

	public static function breadcrumb( string $url ): string {
		return self::node( $url, 'breadcrumb' );
	}

	public static function person_author( string $author_url ): string {
		return self::node( $author_url, 'person' );
	}

	public static function node( string $url, string $fragment ): string {
		$hash_pos = strpos( $url, '#' );
		if ( false !== $hash_pos ) {
			$url = substr( $url, 0, $hash_pos );
		}

		return $url . '#' . $fragment;
	}

	/**
	 * Build an inline `@id` reference array.
	 *
	 * @param string $id Node id.
	 * @return array{'@id': string}
	 */
	public static function ref( string $id ): array {
		return array( '@id' => $id );
	}
}
