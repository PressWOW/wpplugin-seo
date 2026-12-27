<?php
/**
 * Central indexability policy.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

use PressWOW\SEO\Options\Settings_Repository;

/**
 * Resolves whether public content is eligible for indexing and discovery.
 */
final class Indexability_Policy {

	/**
	 * @param Settings_Repository $settings SEO settings repository.
	 */
	public function __construct(
		private Settings_Repository $settings,
	) {}

	/**
	 * Resolve one content object's indexability.
	 *
	 * Explicit metadata overrides the post-type setting, which overrides the
	 * global default.
	 *
	 * @param int|\WP_Post $post Post ID or object.
	 * @return bool True when the object may be indexed.
	 */
	public function is_indexable( int|\WP_Post $post ): bool {
		$post = is_int( $post ) ? get_post( $post ) : $post;

		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		if ( metadata_exists( 'post', $post->ID, '_pwseo_noindex' ) ) {
			return ! (bool) get_post_meta( $post->ID, '_pwseo_noindex', true );
		}

		return $this->is_post_type_indexable( $post->post_type );
	}

	/**
	 * Resolve the default indexability for a post type.
	 *
	 * @param string $post_type Post type slug.
	 * @return bool True when objects without explicit metadata may be indexed.
	 */
	public function is_post_type_indexable( string $post_type ): bool {
		$setting = $this->settings->string( "pwseo_robots_{$post_type}_index", 'global' );

		if ( 'index' === $setting ) {
			return true;
		}

		if ( 'noindex' === $setting ) {
			return false;
		}

		return ! $this->settings->bool( 'pwseo_robots_global_noindex' );
	}

	/**
	 * Resolve one content object's nofollow directive.
	 *
	 * Explicit metadata overrides the post-type setting, which overrides the
	 * global default.
	 *
	 * @param int|\WP_Post $post Post ID or object.
	 * @return bool True when links on the object should carry nofollow.
	 */
	public function is_nofollow( int|\WP_Post $post ): bool {
		$post = is_int( $post ) ? get_post( $post ) : $post;

		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		if ( metadata_exists( 'post', $post->ID, '_pwseo_nofollow' ) ) {
			return (bool) get_post_meta( $post->ID, '_pwseo_nofollow', true );
		}

		return $this->is_post_type_nofollow( $post->post_type );
	}

	/**
	 * Resolve the default nofollow directive for a post type.
	 *
	 * @param string $post_type Post type slug.
	 * @return bool True when objects without explicit metadata carry nofollow.
	 */
	public function is_post_type_nofollow( string $post_type ): bool {
		$setting = $this->settings->string( "pwseo_robots_{$post_type}_follow", 'global' );

		if ( 'nofollow' === $setting ) {
			return true;
		}

		if ( 'follow' === $setting ) {
			return false;
		}

		return $this->settings->bool( 'pwseo_robots_global_nofollow' );
	}

	/**
	 * Resolve indexability for the current frontend request.
	 *
	 * Singular requests use object precedence. Non-singular requests have no
	 * object or post-type override, so the global default applies directly.
	 *
	 * @return bool True when the request may be indexed.
	 */
	public function is_current_request_indexable(): bool {
		if ( is_singular() ) {
			return $this->is_indexable( get_queried_object_id() );
		}

		return ! $this->settings->bool( 'pwseo_robots_global_noindex' );
	}

	/**
	 * Build the post-meta clause that represents this policy for one post type.
	 *
	 * @param string $post_type Post type slug already scoped by the caller.
	 * @return array<int|string, mixed> WP_Query meta-query clause.
	 */
	public function get_sitemap_meta_query( string $post_type ): array {
		$explicit_index = array(
			'key'     => '_pwseo_noindex',
			'value'   => array( '', '0' ),
			'compare' => 'IN',
		);

		if ( ! $this->is_post_type_indexable( $post_type ) ) {
			return $explicit_index;
		}

		return array(
			'relation' => 'OR',
			array(
				'key'     => '_pwseo_noindex',
				'compare' => 'NOT EXISTS',
			),
			$explicit_index,
		);
	}
}
