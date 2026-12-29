<?php
/**
 * Feed family registry tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Tests\Unit\Features\Feeds;

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Features\Feeds\Feed_Family_Registry;

final class Feed_Family_Registry_Test extends TestCase {

	private function taxonomy(
		string $name,
		string $label,
		?string $singular = null,
		bool $public = true,
		bool $publicly_queryable = true,
		bool|array $rewrite = true,
		string|bool $query_var = false,
	): object {
		$tax = array(
			'name'               => $name,
			'label'              => $label,
			'public'             => $public,
			'publicly_queryable' => $publicly_queryable,
			'rewrite'            => $rewrite,
			'query_var'          => $query_var,
		);
		if ( null !== $singular ) {
			$tax['labels'] = (object) array( 'singular_name' => $singular );
		}
		return (object) $tax;
	}

	private function post_type(
		string $name,
		string $label,
		bool $public = true,
		bool $publicly_queryable = true,
		bool|string $has_archive = true,
	): object {
		return (object) compact( 'name', 'label', 'public', 'publicly_queryable', 'has_archive' );
	}

	public function test_lists_built_in_and_eligible_dynamic_families_in_stable_group_order(): void {
		$registry = new Feed_Family_Registry(
			fn (): array => array(
				$this->taxonomy( 'topic', 'Topics', 'Topic', rewrite: false, query_var: 'topic' ),
				$this->taxonomy( 'category', 'Ignored category' ),
				$this->taxonomy( 'post_tag', 'Ignored tag' ),
				$this->taxonomy( 'private-topic', 'Private', public: false, query_var: 'private-topic' ),
			),
			fn (): array => array(
				$this->post_type( 'press-release', 'Press releases' ),
				$this->post_type( 'post', 'Posts' ),
				$this->post_type( 'event', 'Events', has_archive: false ),
			)
		);

		$actual = array_map(
			static fn ( array $f ): array => array( 'id' => $f['id'], 'group' => $f['group'] ),
			$registry->get_families()
		);

		self::assertSame(
			array(
				array( 'id' => 'general', 'group' => 'general' ),
				array( 'id' => 'global_comments', 'group' => 'general' ),
				array( 'id' => 'post_comments', 'group' => 'general' ),
				array( 'id' => 'author', 'group' => 'general' ),
				array( 'id' => 'search', 'group' => 'general' ),
				array( 'id' => 'date', 'group' => 'general' ),
				array( 'id' => 'taxonomy__category', 'group' => 'taxonomy' ),
				array( 'id' => 'taxonomy__post_tag', 'group' => 'taxonomy' ),
				array( 'id' => 'taxonomy__topic', 'group' => 'taxonomy' ),
				array( 'id' => 'post_type__press-release', 'group' => 'post_type' ),
			),
			$actual
		);
	}

	public function test_sorts_dynamic_families_by_label_then_identifier(): void {
		$registry = new Feed_Family_Registry(
			fn (): array => array(
				$this->taxonomy( 'zebra', 'Aardvarks', 'Zebra' ),
				$this->taxonomy( 'alpha', 'Zebras', 'Alpha' ),
				$this->taxonomy( 'first', 'Firsts', 'First' ),
				$this->taxonomy( 'zeta', 'Zeta entries', 'Equal' ),
				$this->taxonomy( 'beta', 'Beta entries', 'Equal' ),
			),
			static fn (): array => array()
		);

		self::assertSame(
			array( 'taxonomy__alpha', 'taxonomy__beta', 'taxonomy__zeta', 'taxonomy__first', 'taxonomy__zebra' ),
			array_column( array_slice( $registry->get_families(), 6 ), 'id' )
		);
	}

	public function test_requires_publicly_queryable_taxonomy_route_and_public_post_type_archive(): void {
		$registry = new Feed_Family_Registry(
			fn (): array => array(
				$this->taxonomy( 'no-route', 'No route', rewrite: false, query_var: false ),
				$this->taxonomy( 'not-queryable', 'Not queryable', publicly_queryable: false, query_var: 'not-queryable' ),
				$this->taxonomy( 'routed', 'Routed', rewrite: array( 'slug' => 'routed' ) ),
			),
			fn (): array => array(
				$this->post_type( 'no-archive', 'No archive', has_archive: false ),
				$this->post_type( 'private', 'Private', public: false ),
				$this->post_type( 'not-queryable-type', 'Not queryable', publicly_queryable: false ),
				$this->post_type( 'routed-type', 'Routed', has_archive: 'archive' ),
			)
		);

		self::assertTrue( $registry->has( 'taxonomy__routed' ) );
		self::assertTrue( $registry->has( 'post_type__routed-type' ) );
		self::assertFalse( $registry->has( 'taxonomy__no-route' ) );
		self::assertFalse( $registry->has( 'taxonomy__not-queryable' ) );
		self::assertFalse( $registry->has( 'post_type__no-archive' ) );
		self::assertFalse( $registry->has( 'post_type__private' ) );
		self::assertFalse( $registry->has( 'post_type__not-queryable-type' ) );
	}

	/**
	 * @dataProvider storable_identifier_provider
	 */
	public function test_validates_storable_identifiers( string $identifier, bool $expected ): void {
		self::assertSame( $expected, Feed_Family_Registry::is_storable_identifier( $identifier ) );
	}

	/** @return array<string, array{string, bool}> */
	public function storable_identifier_provider(): array {
		return array(
			'built-in'      => array( 'general', true ),
			'taxonomy'      => array( 'taxonomy__press-topic', true ),
			'post type'     => array( 'post_type__press-release', true ),
			'empty suffix'  => array( 'taxonomy__', false ),
			'space in slug' => array( 'taxonomy__bad name', false ),
			'unknown'       => array( 'unknown', false ),
		);
	}

	public function test_exposes_identifier_helpers(): void {
		$registry = new Feed_Family_Registry( static fn (): array => array(), static fn (): array => array() );

		self::assertSame( 'taxonomy__press-topic', $registry->taxonomy_identifier( 'press-topic' ) );
		self::assertSame( 'post_type__press-release', $registry->post_type_identifier( 'press-release' ) );
		self::assertSame( $registry->get_identifiers(), array_column( $registry->get_families(), 'id' ) );
	}
}
