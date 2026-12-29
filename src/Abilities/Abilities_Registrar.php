<?php
/**
 * Registers WordPress 7.2 Abilities API categories and SEO abilities.
 *
 * @package PressWOW\SEO\Abilities
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Abilities;

use PressWOW\SEO\Features\Cornerstone\Feature as Cornerstone_Feature;
use PressWOW\SEO\Options\Settings_Repository;
use PressWOW\SEO\Services\Indexability_Policy;
use PressWOW\SEO\Services\Title_Resolver;
use WP_Error;
use WP_Post;

/**
 * Exposes read-only PressWOW SEO abilities via the core Abilities API.
 */
final class Abilities_Registrar {

	public const CATEGORY = 'presswow-seo';

	private const READONLY_META = array(
		'annotations'  => array(
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		),
		'public'       => true,
		'show_in_rest' => true,
	);

	public function __construct(
		private Settings_Repository $settings,
		private Title_Resolver $title_resolver,
		private Indexability_Policy $indexability_policy,
	) {}

	public function register_hooks(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	public function register_categories(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'PressWOW SEO', 'presswow-seo' ),
				'description' => __( 'Abilities for reading PressWOW SEO metadata and indexability decisions.', 'presswow-seo' ),
			)
		);
	}

	public function register_abilities(): void {
		$shared = array(
			'category'              => self::CATEGORY,
			'permission_callback'   => array( $this, 'can_read_post' ),
			'required_capabilities' => array( 'edit_posts' ),
			'meta'                  => self::READONLY_META,
		);

		wp_register_ability(
			'presswow-seo/get-post-seo',
			$shared + array(
				'label'            => __( 'Get Post SEO', 'presswow-seo' ),
				'description'      => __( 'Returns resolved SEO title, meta description, robots directives, indexability, and cornerstone status for a post.', 'presswow-seo' ),
				'execute_callback' => array( $this, 'execute_get_post_seo' ),
				'input_schema'     => array(
					'type'                 => 'object',
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
					'properties'           => array(
						'post_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Target post ID.', 'presswow-seo' ),
						),
					),
				),
				'output_schema'    => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'post_id'          => array( 'type' => 'integer' ),
						'seo_title'        => array( 'type' => 'string' ),
						'meta_title'       => array( 'type' => 'string' ),
						'meta_description' => array( 'type' => 'string' ),
						'noindex'          => array( 'type' => 'boolean' ),
						'nofollow'         => array( 'type' => 'boolean' ),
						'indexable'        => array( 'type' => 'boolean' ),
						'is_cornerstone'   => array( 'type' => 'boolean' ),
						'permalink'        => array( 'type' => 'string' ),
					),
				),
			)
		);

		wp_register_ability(
			'presswow-seo/get-indexability',
			$shared + array(
				'label'            => __( 'Get Indexability', 'presswow-seo' ),
				'description'      => __( 'Resolves indexability for a post, a post type, or the global SEO default.', 'presswow-seo' ),
				'execute_callback' => array( $this, 'execute_get_indexability' ),
				'input_schema'     => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'post_id'   => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Optional post ID to evaluate.', 'presswow-seo' ),
						),
						'post_type' => array(
							'type'        => 'string',
							'minLength'   => 1,
							'description' => __( 'Optional post type slug to evaluate when post_id is omitted.', 'presswow-seo' ),
						),
					),
				),
				'output_schema'    => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'scope'          => array(
							'type' => 'string',
							'enum' => array( 'post', 'post_type', 'global' ),
						),
						'indexable'      => array( 'type' => 'boolean' ),
						'post_id'        => array( 'type' => array( 'integer', 'null' ) ),
						'post_type'      => array( 'type' => array( 'string', 'null' ) ),
						'global_noindex' => array( 'type' => 'boolean' ),
					),
				),
			)
		);
	}

	public function can_read_post( mixed $input = null ): bool {
		if ( ! is_array( $input ) || ! isset( $input['post_id'] ) ) {
			return true;
		}

		$post_id = is_scalar( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
		$post    = $post_id > 0 ? get_post( $post_id ) : null;

		return ! $post instanceof WP_Post || current_user_can( 'edit_post', $post->ID );
	}

	/** @return array<string, mixed>|WP_Error */
	public function execute_get_post_seo( mixed $input = array() ): array|WP_Error {
		$input = is_array( $input ) ? $input : array();
		$post  = $this->resolve_post_or_404( $input['post_id'] ?? 0 );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$noindex = ! $this->indexability_policy->is_indexable( $post );

		return array(
			'post_id'          => $post->ID,
			'seo_title'        => $this->title_resolver->resolve( $post->ID, 'title' ),
			'meta_title'       => (string) get_post_meta( $post->ID, '_pwseo_title', true ),
			'meta_description' => (string) get_post_meta( $post->ID, '_pwseo_description', true ),
			'noindex'          => $noindex,
			'nofollow'         => $this->indexability_policy->is_nofollow( $post ),
			'indexable'        => ! $noindex,
			'is_cornerstone'   => taxonomy_exists( Cornerstone_Feature::TAXONOMY ) && has_term( '', Cornerstone_Feature::TAXONOMY, $post ),
			'permalink'        => (string) get_permalink( $post ),
		);
	}

	/** @return array<string, mixed>|WP_Error */
	public function execute_get_indexability( mixed $input = array() ): array|WP_Error {
		$input          = is_array( $input ) ? $input : array();
		$global_noindex = $this->settings->bool( 'pwseo_robots_global_noindex' );

		if ( isset( $input['post_id'] ) ) {
			$post = $this->resolve_post_or_404( $input['post_id'] );
			if ( is_wp_error( $post ) ) {
				return $post;
			}

			return array(
				'scope'          => 'post',
				'indexable'      => $this->indexability_policy->is_indexable( $post ),
				'post_id'        => $post->ID,
				'post_type'      => $post->post_type,
				'global_noindex' => $global_noindex,
			);
		}

		if ( isset( $input['post_type'] ) && is_string( $input['post_type'] ) ) {
			$post_type = sanitize_key( $input['post_type'] );
			if ( '' === $post_type || ! post_type_exists( $post_type ) ) {
				return new WP_Error( 'pwseo_post_type_not_found', __( 'The requested post type was not found.', 'presswow-seo' ), array( 'status' => 404 ) );
			}

			return array(
				'scope'          => 'post_type',
				'indexable'      => $this->indexability_policy->is_post_type_indexable( $post_type ),
				'post_id'        => null,
				'post_type'      => $post_type,
				'global_noindex' => $global_noindex,
			);
		}

		return array(
			'scope'          => 'global',
			'indexable'      => ! $global_noindex,
			'post_id'        => null,
			'post_type'      => null,
			'global_noindex' => $global_noindex,
		);
	}

	private function resolve_post_or_404( mixed $raw_post_id ): WP_Post|WP_Error {
		$post_id = is_scalar( $raw_post_id ) ? absint( $raw_post_id ) : 0;
		$post    = $post_id > 0 ? get_post( $post_id ) : null;

		return $post instanceof WP_Post
		? $post
		: new WP_Error( 'pwseo_post_not_found', __( 'The requested post was not found.', 'presswow-seo' ), array( 'status' => 404 ) );
	}
}
