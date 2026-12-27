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
 *
 * Convention: short URL-fragment anchors (e.g. `https://example.com/#website`,
 * `https://example.com/post/#webpage`). The same entity must always resolve to
 * the same `@id` across every page so crawlers reconcile it into one node.
 */
final class Schema_Ids {

	/**
	 * Site WebSite node id.
	 *
	 * @param string $home_url Site home URL.
	 * @return string
	 */
	public static function website( string $home_url ): string {
		return self::fragment( $home_url, 'website' );
	}

	/**
	 * Site Organization node id.
	 *
	 * @param string $home_url Site home URL.
	 * @return string
	 */
	public static function organization( string $home_url ): string {
		return self::fragment( $home_url, 'organization' );
	}

	/**
	 * Organization logo ImageObject id.
	 *
	 * @param string $home_url Site home URL.
	 * @return string
	 */
	public static function logo( string $home_url ): string {
		return self::fragment( $home_url, 'logo' );
	}

	/**
	 * Site-level Person node id (used when the site represents a person).
	 *
	 * @param string $home_url Site home URL.
	 * @return string
	 */
	public static function site_person( string $home_url ): string {
		return self::fragment( $home_url, 'person' );
	}

	/**
	 * WebPage node id for a page URL.
	 *
	 * @param string $url Page canonical URL.
	 * @return string
	 */
	public static function webpage( string $url ): string {
		return self::fragment( $url, 'webpage' );
	}

	/**
	 * Primary ImageObject id for a page URL.
	 *
	 * @param string $url Page canonical URL.
	 * @return string
	 */
	public static function primary_image( string $url ): string {
		return self::fragment( $url, 'primaryimage' );
	}

	/**
	 * BreadcrumbList id for a page URL.
	 *
	 * @param string $url Page canonical URL.
	 * @return string
	 */
	public static function breadcrumb( string $url ): string {
		return self::fragment( $url, 'breadcrumb' );
	}

	/**
	 * Author Person node id, anchored to the author archive URL.
	 *
	 * @param string $author_url Author archive URL.
	 * @return string
	 */
	public static function person_author( string $author_url ): string {
		return self::fragment( $author_url, 'person' );
	}

	/**
	 * Generic node id for a URL + fragment (e.g. 'article', 'product', 'blog').
	 *
	 * @param string $url      Base URL.
	 * @param string $fragment Fragment name without the leading hash.
	 * @return string
	 */
	public static function node( string $url, string $fragment ): string {
		return self::fragment( $url, $fragment );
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

	/**
	 * Append a `#fragment` anchor to a URL, replacing any existing fragment.
	 *
	 * @param string $url      Base URL.
	 * @param string $fragment Fragment name without the leading hash.
	 * @return string
	 */
	private static function fragment( string $url, string $fragment ): string {
		$hash_pos = strpos( $url, '#' );
		if ( false !== $hash_pos ) {
			$url = substr( $url, 0, $hash_pos );
		}

		return $url . '#' . $fragment;
	}
}
