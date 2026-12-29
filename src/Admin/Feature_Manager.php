<?php
/**
 * Feature manager.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

/**
 * Loads generated feature manifests and exposes the always-active feature registry.
 */
class Feature_Manager {

	/** @var array<string, array<string, mixed>>|null */
	private static ?array $cached_registry = null;

	/** @var array<string, array<string, mixed>> */
	private array $features = array();

	public function __construct() {
		$this->features = self::$cached_registry ??= $this->load_registry();
	}

	/** @return array<string, array<string, mixed>> */
	private function load_registry(): array {
		$registry_file = PWSEO_PATH . 'generated/feature-registry.php';
		$raw           = is_file( $registry_file ) ? require $registry_file : null;
		if ( ! is_array( $raw ) ) {
			_doing_it_wrong( __METHOD__, 'The generated feature registry is missing or invalid. Run scripts/generate-metadata-registries from the engineering workspace.', esc_html( PWSEO_VERSION ) );
			return array();
		}

		$validated = array();
		foreach ( $raw as $slug => $data ) {
			if (
				! is_string( $slug )
				|| ! is_array( $data )
				|| ( $data['slug'] ?? null ) !== $slug
				|| ! is_string( $data['feature_class'] ?? null )
				|| '' === trim( $data['feature_class'] )
				|| ! is_string( $data['path'] ?? null )
				|| str_starts_with( $data['path'], '/' )
				|| in_array( '..', explode( '/', $data['path'] ), true )
			) {
				_doing_it_wrong( __METHOD__, 'The generated feature registry contains invalid metadata.', esc_html( PWSEO_VERSION ) );
				return array();
			}

			$data['path']       = PWSEO_PATH . $data['path'];
			$validated[ $slug ] = $data;
		}

		return $validated;
	}

	/** @return array<string, array<string, mixed>> */
	public function get_all_features(): array {
		return $this->features;
	}

	/** @return array<int, string> */
	public function get_active_slugs(): array {
		return array_keys( $this->features );
	}

	public function is_active( string $slug ): bool {
		return isset( $this->features[ $slug ] );
	}

	/** @return array<string, mixed>|null */
	public function get_feature( string $slug ): ?array {
		return $this->features[ $slug ] ?? null;
	}
}
