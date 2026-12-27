<?php
/**
 * Site representation helper (Organization vs Person).
 *
 * @package PressWOW\SEO\Schema
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Schema;

/**
 * Resolves the site-level publishing entity based on the
 * `pwseo_schema_site_represents` setting.
 *
 * When the site represents an organization (default), the publishing entity is
 * the Organization node. When it represents a person, it is the site Person
 * node. All publisher/author site references should route through here so the
 * choice is consistent across every node.
 */
final class Site_Entity {

	/**
	 * Whether the site represents a person rather than an organization.
	 *
	 * @return bool
	 */
	public static function is_person(): bool {
		return 'person' === self::represents();
	}

	/**
	 * Get the configured representation: 'organization' (default) or 'person'.
	 *
	 * @return string
	 */
	public static function represents(): string {
		$value = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_schema_site_represents', 'organization' );

		return 'person' === $value ? 'person' : 'organization';
	}

	/**
	 * The `@id` of the site publishing entity.
	 *
	 * @param string $home_url Site home URL.
	 * @return string
	 */
	public static function id( string $home_url ): string {
		return self::is_person()
		? Schema_Ids::site_person( $home_url )
		: Schema_Ids::organization( $home_url );
	}

	/**
	 * An inline `@id` reference to the site publishing entity.
	 *
	 * @param string $home_url Site home URL.
	 * @return array{'@id': string}
	 */
	public static function ref( string $home_url ): array {
		return Schema_Ids::ref( self::id( $home_url ) );
	}

	/**
	 * The WordPress user id backing the site Person node.
	 *
	 * Defaults to the configured user, falling back to the first administrator.
	 *
	 * @return int User ID, or 0 when none can be resolved.
	 */
	public static function person_user_id(): int {
		$configured = \PressWOW\SEO\Options\Settings_Repository::shared()->int( 'pwseo_schema_site_person_user' );
		if ( $configured > 0 ) {
			return $configured;
		}

		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			)
		);

		return ! empty( $admins ) ? (int) $admins[0] : 0;
	}
}
