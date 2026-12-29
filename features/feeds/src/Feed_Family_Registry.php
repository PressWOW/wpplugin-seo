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

	/** @var array<string, true> */
	private const BUILT_IN_MAP = array(
		'general'         => true,
		'global_comments' => true,
		'post_comments'   => true,
		'author'          => true,
		'search'          => true,
		'date'            => true,
	);

	/** @var callable(): array<int|string, object> */
	private $taxonomy_provider;

	/** @var callable(): array<int|string, object> */
	private $post_type_provider;

	/**
	 * @param (callable(): array<int|string, object>)|null $taxonomy_provider  Taxonomy provider.
	 * @param (callable(): array<int|string, object>)|null $post_type_provider Post-type provider.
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
		return array_merge(
			self::built_in_families(),
			$this->dynamic_taxonomy_families(),
			$this->dynamic_post_type_families()
		);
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
	 * Determine whether an identifier is currently available without sorting or translating all families.
	 */
	public function has( string $identifier ): bool {
		if ( isset( self::BUILT_IN_MAP[ $identifier ] ) ) {
			return true;
		}

		if ( str_starts_with( $identifier, 'taxonomy__' ) ) {
			$taxonomy = $this->find_object( ( $this->taxonomy_provider )(), substr( $identifier, 10 ) );

			return null !== $taxonomy && $this->is_eligible_taxonomy( $taxonomy );
		}

		if ( str_starts_with( $identifier, 'post_type__' ) ) {
			$post_type = $this->find_object( ( $this->post_type_provider )(), substr( $identifier, 11 ) );

			return null !== $post_type && $this->is_eligible_post_type( $post_type );
		}

		return false;
	}

	public static function taxonomy_identifier( string $taxonomy ): string {
		return 'taxonomy__' . $taxonomy;
	}

	public static function post_type_identifier( string $post_type ): string {
		return 'post_type__' . $post_type;
	}

	public static function is_storable_identifier( string $identifier ): bool {
		if ( isset( self::BUILT_IN_MAP[ $identifier ] ) ) {
			return true;
		}

		return 1 === preg_match( '/^(?:taxonomy|post_type)__[A-Za-z0-9_-]+$/D', $identifier );
	}

	/** @return array<int, array{id: string, label: string, group: string}> */
	private static function built_in_families(): array {
		$labels = array(
			'general'         => __( 'General Feed', 'presswow-seo' ),
			'global_comments' => __( 'Global Comments Feed', 'presswow-seo' ),
			'post_comments'   => __( 'Individual Post Comment Feeds', 'presswow-seo' ),
			'author'          => __( 'Author Feeds', 'presswow-seo' ),
			'search'          => __( 'Search Feeds', 'presswow-seo' ),
			'date'            => __( 'Date Archive Feeds', 'presswow-seo' ),
		);

		$families = array();
		foreach ( $labels as $id => $label ) {
			$families[] = array(
				'id'    => $id,
				'label' => $label,
				'group' => 'general',
			);
		}

		return $families;
	}

	/** @return array<int, array{id: string, label: string, group: string}> */
	private function dynamic_taxonomy_families(): array {
		$families = array();
		foreach ( ( $this->taxonomy_provider )() as $taxonomy ) {
			if ( ! $this->is_eligible_taxonomy( $taxonomy ) ) {
				continue;
			}
			$families[] = array(
				'id'    => self::taxonomy_identifier( (string) $taxonomy->name ),
				'label' => $this->taxonomy_label( $taxonomy ),
				'group' => 'taxonomy',
			);
		}
		$this->sort_dynamic_families( $families );

		return $families;
	}

	/** @return array<int, array{id: string, label: string, group: string}> */
	private function dynamic_post_type_families(): array {
		$families = array();
		foreach ( ( $this->post_type_provider )() as $post_type ) {
			if ( ! $this->is_eligible_post_type( $post_type ) ) {
				continue;
			}
			$families[] = array(
				'id'    => self::post_type_identifier( (string) $post_type->name ),
				'label' => $this->feeds_label( $this->object_label( $post_type ) ),
				'group' => 'post_type',
			);
		}
		$this->sort_dynamic_families( $families );

		return $families;
	}

	/** @param array<int|string, object> $objects Registered objects. */
	private function find_object( array $objects, string $slug ): ?object {
		if ( isset( $objects[ $slug ] ) ) {
			return $objects[ $slug ];
		}

		foreach ( $objects as $object ) {
			if ( isset( $object->name ) && (string) $object->name === $slug ) {
				return $object;
			}
		}

		return null;
	}

	private function is_eligible_taxonomy( object $taxonomy ): bool {
		$name = isset( $taxonomy->name ) ? (string) $taxonomy->name : '';

		return self::is_valid_object_name( $name )
		&& ! empty( $taxonomy->public )
		&& ! empty( $taxonomy->publicly_queryable )
		&& ( ! empty( $taxonomy->rewrite ) || ! empty( $taxonomy->query_var ) );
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

		$singular = isset( $taxonomy->labels ) && is_object( $taxonomy->labels ) && isset( $taxonomy->labels->singular_name )
		? trim( (string) $taxonomy->labels->singular_name )
		: '';

		return $this->feeds_label( '' === $singular ? $this->object_label( $taxonomy ) : $singular );
	}

	private function feeds_label( string $label ): string {
		/* translators: %s: taxonomy or post type label. */
		return sprintf( __( '%s Feeds', 'presswow-seo' ), $label );
	}

	private function object_label( object $definition ): string {
		$label = isset( $definition->label ) ? trim( (string) $definition->label ) : '';

		return '' === $label ? (string) $definition->name : $label;
	}

	/** @param array<int, array{id: string, label: string, group: string}> $families Families to sort. */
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
