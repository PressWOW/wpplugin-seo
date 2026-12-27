<?php
/**
 * Feed family registry.
 *
 * @package PressWOW\SEO
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\Feeds;

/**
 * Lists the feed families that can be configured for the current site.
 */
final class Feed_Family_Registry {

	/** @var array<int, string> */
	private const BUILT_IN_IDENTIFIERS = array(
		'general',
		'global_comments',
		'post_comments',
		'author',
		'search',
		'date',
	);

	/** @var callable(): array<int, object> */
	private $taxonomy_provider;

	/** @var callable(): array<int, object> */
	private $post_type_provider;

	/**
	 * @param callable(): array<int, object>|null $taxonomy_provider Taxonomy provider.
	 * @param callable(): array<int, object>|null $post_type_provider Post-type provider.
	 */
	public function __construct( ?callable $taxonomy_provider = null, ?callable $post_type_provider = null ) {
		$this->taxonomy_provider  = $taxonomy_provider ?? static fn (): array => get_taxonomies( array(), 'objects' );
		$this->post_type_provider = $post_type_provider ?? static fn (): array => get_post_types( array(), 'objects' );
	}

	/**
	 * Return all available families, with built-ins first.
	 *
	 * @return array<int, array{id: string, label: string, group: string}>
	 */
	public function get_families(): array {
		$families = self::built_in_families();

		$taxonomy_families  = $this->dynamic_taxonomy_families();
		$post_type_families = $this->dynamic_post_type_families();

		return array_merge( $families, $taxonomy_families, $post_type_families );
	}

	/**
	 * Return the identifiers for every available family.
	 *
	 * @return array<int, string>
	 */
	public function get_identifiers(): array {
		return array_column( $this->get_families(), 'id' );
	}

	/**
	 * Determine whether an identifier is currently available.
	 */
	public function has( string $identifier ): bool {
		return in_array( $identifier, $this->get_identifiers(), true );
	}

	/**
	 * Build a stable taxonomy family identifier.
	 */
	public static function taxonomy_identifier( string $taxonomy ): string {
		return 'taxonomy__' . $taxonomy;
	}

	/**
	 * Build a stable post-type family identifier.
	 */
	public static function post_type_identifier( string $post_type ): string {
		return 'post_type__' . $post_type;
	}

	/**
	 * Determine whether a family identifier may be retained in settings.
	 */
	public static function is_storable_identifier( string $identifier ): bool {
		if ( in_array( $identifier, self::BUILT_IN_IDENTIFIERS, true ) ) {
			return true;
		}

		return 1 === preg_match( '/^(?:taxonomy|post_type)__[A-Za-z0-9_-]+$/D', $identifier );
	}

	/**
	 * @return array<int, array{id: string, label: string, group: string}>
	 */
	private static function built_in_families(): array {
		return array(
			array(
				'id'    => 'general',
				'label' => __( 'General Feed', 'presswow-seo' ),
				'group' => 'general',
			),
			array(
				'id'    => 'global_comments',
				'label' => __( 'Global Comments Feed', 'presswow-seo' ),
				'group' => 'general',
			),
			array(
				'id'    => 'post_comments',
				'label' => __( 'Individual Post Comment Feeds', 'presswow-seo' ),
				'group' => 'general',
			),
			array(
				'id'    => 'author',
				'label' => __( 'Author Feeds', 'presswow-seo' ),
				'group' => 'general',
			),
			array(
				'id'    => 'search',
				'label' => __( 'Search Feeds', 'presswow-seo' ),
				'group' => 'general',
			),
			array(
				'id'    => 'date',
				'label' => __( 'Date Archive Feeds', 'presswow-seo' ),
				'group' => 'general',
			),
		);
	}

	/**
	 * @return array<int, array{id: string, label: string, group: string}>
	 */
	private function dynamic_taxonomy_families(): array {
		$families = array();

		foreach ( ( $this->taxonomy_provider )() as $taxonomy ) {
			if ( ! $this->is_eligible_taxonomy( $taxonomy ) ) {
				continue;
			}

			$name       = (string) $taxonomy->name;
			$families[] = array(
				'id'    => self::taxonomy_identifier( $name ),
				'label' => $this->taxonomy_label( $taxonomy ),
				'group' => 'taxonomy',
			);
		}

		$this->sort_dynamic_families( $families );

		return $families;
	}

	/**
	 * @return array<int, array{id: string, label: string, group: string}>
	 */
	private function dynamic_post_type_families(): array {
		$families = array();

		foreach ( ( $this->post_type_provider )() as $post_type ) {
			if ( ! $this->is_eligible_post_type( $post_type ) ) {
				continue;
			}

			$name       = (string) $post_type->name;
			$families[] = array(
				'id'    => self::post_type_identifier( $name ),
				'label' => $this->feeds_label( $this->object_label( $post_type ) ),
				'group' => 'post_type',
			);
		}

		$this->sort_dynamic_families( $families );

		return $families;
	}

	private function is_eligible_taxonomy( object $taxonomy ): bool {
		$name            = isset( $taxonomy->name ) ? (string) $taxonomy->name : '';
		$route_available = ! empty( $taxonomy->rewrite ) || ! empty( $taxonomy->query_var );

		return self::is_valid_object_name( $name )
		&& ! empty( $taxonomy->public )
		&& ! empty( $taxonomy->publicly_queryable )
		&& $route_available;
	}

	private function is_eligible_post_type( object $post_type ): bool {
		$name = isset( $post_type->name ) ? (string) $post_type->name : '';

		return 'post' !== $name
		&& self::is_valid_object_name( $name )
		&& ! empty( $post_type->public )
		&& ! empty( $post_type->publicly_queryable )
		&& ! empty( $post_type->has_archive );
	}

	private function taxonomy_label( object $taxonomy ): string {
		if ( 'category' === $taxonomy->name ) {
			return __( 'Category Feeds', 'presswow-seo' );
		}
		if ( 'post_tag' === $taxonomy->name ) {
			return __( 'Tag Feeds', 'presswow-seo' );
		}

		return $this->feeds_label( $this->taxonomy_singular_label( $taxonomy ) );
	}

	private function feeds_label( string $label ): string {
		/* translators: %s: taxonomy or post type label. */
		return sprintf( __( '%s Feeds', 'presswow-seo' ), $label );
	}

	private function taxonomy_singular_label( object $taxonomy ): string {
		$singular_name = isset( $taxonomy->labels ) && is_object( $taxonomy->labels ) && isset( $taxonomy->labels->singular_name )
		? trim( (string) $taxonomy->labels->singular_name )
		: '';

		return '' === $singular_name ? $this->object_label( $taxonomy ) : $singular_name;
	}

	private function object_label( object $definition ): string {
		$label = isset( $definition->label ) ? trim( (string) $definition->label ) : '';

		return '' === $label ? (string) $definition->name : $label;
	}

	/**
	 * @param array<int, array{id: string, label: string, group: string}> $families Families to sort.
	 */
	private function sort_dynamic_families( array &$families ): void {
		usort(
			$families,
			static function ( array $left, array $right ): int {
				$by_label = strnatcasecmp( $left['label'], $right['label'] );

				return 0 !== $by_label ? $by_label : strcmp( $left['id'], $right['id'] );
			}
		);
	}

	private static function is_valid_object_name( string $name ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]+$/D', $name );
	}
}
