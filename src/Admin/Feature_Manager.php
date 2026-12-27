<?php
/**
 * Feature manager.
 *
 * Loads generated SEO feature metadata. SEO features are always
 * active; there is intentionally no admin activation list.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

/**
 * Discovers feature manifests and exposes an always-active feature list.
 */
class Feature_Manager {

	/**
	 * Discovered features keyed by slug.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $features = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->discover_features();
	}

	/**
	 * Load the committed feature registry.
	 *
	 * @return void
	 */
	private function discover_features(): void {
		$registry_file = PWSEO_PATH . 'generated/feature-registry.php';
		if ( ! is_file( $registry_file ) ) {
			_doing_it_wrong( __METHOD__, 'The generated feature registry is missing. Run scripts/generate-metadata-registries from the engineering workspace.', esc_html( PWSEO_VERSION ) );
			return;
		}

		$features = require $registry_file;
		if ( ! is_array( $features ) ) {
			_doing_it_wrong( __METHOD__, 'The generated feature registry is invalid. Run scripts/generate-metadata-registries from the engineering workspace.', esc_html( PWSEO_VERSION ) );
			return;
		}

		foreach ( $features as $slug => $data ) {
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
				$this->features = array();
				return;
			}

			$data['path']            = PWSEO_PATH . $data['path'];
			$this->features[ $slug ] = $data;
		}
	}

	/**
	 * Get all discovered features.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_all_features(): array {
		return $this->features;
	}

	/**
	 * Get active feature slugs. SEO treats every valid feature manifest as active.
	 *
	 * @return array<string>
	 */
	public function get_active_slugs(): array {
		return array_keys( $this->features );
	}

	/**
	 * Check if a feature is active.
	 *
	 * @param string $slug Feature slug.
	 * @return bool
	 */
	public function is_active( string $slug ): bool {
		return isset( $this->features[ $slug ] );
	}

	/**
	 * Get a single feature's data.
	 *
	 * @param string $slug Feature slug.
	 * @return array<string, mixed>|null
	 */
	public function get_feature( string $slug ): ?array {
		return $this->features[ $slug ] ?? null;
	}
}
