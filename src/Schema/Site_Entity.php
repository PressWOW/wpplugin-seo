<?php
/**
 * Site representation helper (Organization vs Person).
 *
 * @package PressWOW\SEO\Schema
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Schema;

use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Options\Settings_Repository;

/**
 * Resolves the site-level publishing entity and canonical Organization identity.
 */
final class Site_Entity {

	private static ?int $fallback_admin_id = null;

	/** @var array<string, array{name: string, url: string, logo_id: int, logo_url: string}> */
	private static array $org_identity_cache = array();

	public static function is_person(): bool {
		return 'person' === self::represents();
	}

	public static function represents(): string {
		return 'person' === Settings_Repository::shared()->string( 'pwseo_schema_site_represents', 'organization' ) ? 'person' : 'organization';
	}

	public static function id( string $home_url ): string {
		return self::is_person() ? Schema_Ids::site_person( $home_url ) : Schema_Ids::organization( $home_url );
	}

	/** @return array{'@id': string} */
	public static function ref( string $home_url ): array {
		return Schema_Ids::ref( self::id( $home_url ) );
	}

	/** @return array{name: string, url: string, logo_id: int, logo_url: string} */
	public static function org_identity( Language_Provider_Interface $language_provider ): array {
		self::ensure_invalidation_hooks();

		$repo = Settings_Repository::shared();
		$lang = $language_provider->get_current_language();
		$key  = $lang . '|' . (string) get_bloginfo( 'name' ) . '|' . home_url( '/' ) . '|' . (int) get_theme_mod( 'custom_logo', 0 );

		if ( isset( self::$org_identity_cache[ $key ] ) ) {
			return self::$org_identity_cache[ $key ];
		}

		$name = $repo->bool( 'pwseo_schema_org_name_custom' ) ? $repo->string( "pwseo_schema_org_name_{$lang}" ) : '';
		if ( '' === $name ) {
			$name = (string) get_bloginfo( 'name' );
		}

		$url = $repo->bool( 'pwseo_schema_org_url_custom' ) ? $repo->string( "pwseo_schema_org_url_{$lang}" ) : '';
		if ( '' === $url ) {
			$url = home_url( '/' );
		}

		$logo_id      = $repo->bool( 'pwseo_schema_org_logo_custom' ) ? $repo->int( 'pwseo_schema_org_logo' ) : (int) get_theme_mod( 'custom_logo', 0 );
		$raw_logo_url = $logo_id > 0 ? wp_get_attachment_url( $logo_id ) : false;

		$identity = array(
			'name'     => $name,
			'url'      => $url,
			'logo_id'  => $logo_id,
			'logo_url' => is_string( $raw_logo_url ) ? $raw_logo_url : '',
		);

		self::$org_identity_cache[ $key ] = $identity;

		return $identity;
	}

	public static function person_user_id(): int {
		self::ensure_invalidation_hooks();

		$configured = Settings_Repository::shared()->int( 'pwseo_schema_site_person_user' );
		if ( $configured > 0 ) {
			return $configured;
		}

		if ( null === self::$fallback_admin_id ) {
			$admins                  = get_users(
				array(
					'role'    => 'administrator',
					'number'  => 1,
					'orderby' => 'ID',
					'order'   => 'ASC',
					'fields'  => 'ID',
				)
			);
			self::$fallback_admin_id = ! empty( $admins ) ? (int) $admins[0] : 0;
		}

		return self::$fallback_admin_id;
	}

	public static function handle_option_change( mixed $option ): void {
		if ( is_string( $option ) && ( str_starts_with( $option, 'pwseo_schema_org_' ) || in_array( $option, array( 'blogname', 'home', 'siteurl', 'theme_mods_' . get_stylesheet() ), true ) ) ) {
			self::$org_identity_cache = array();
		}
	}

	public static function reset_cache(): void {
		self::$fallback_admin_id  = null;
		self::$org_identity_cache = array();
	}

	private static function ensure_invalidation_hooks(): void {
		if ( has_action( 'switch_blog', array( self::class, 'reset_cache' ) ) ) {
			return;
		}

		foreach ( array( 'switch_blog', 'set_user_role', 'add_user_to_blog', 'remove_user_from_blog', 'deleted_user' ) as $hook ) {
			add_action( $hook, array( self::class, 'reset_cache' ), 10, 0 );
		}
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, array( self::class, 'handle_option_change' ), 10, 1 );
		}
	}
}
