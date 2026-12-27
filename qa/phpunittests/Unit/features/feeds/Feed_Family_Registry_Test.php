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

	public function test_lists_built_in_and_eligible_dynamic_families_in_stable_order(): void {
		$registry = new Feed_Family_Registry(
			static fn (): array => array(
				(object) array(
					'name'               => 'topic',
					'label'              => 'Topics',
					'labels'             => (object) array( 'singular_name' => 'Topic' ),
					'public'             => true,
					'publicly_queryable' => true,
					'rewrite'            => false,
					'query_var'          => 'topic',
				),
				(object) array(
					'name'               => 'category',
					'label'              => 'Ignored category label',
					'public'             => true,
					'publicly_queryable' => true,
					'rewrite'            => true,
					'query_var'          => false,
				),
				(object) array(
					'name'               => 'post_tag',
					'label'              => 'Ignored tag label',
					'public'             => true,
					'publicly_queryable' => true,
					'rewrite'            => true,
					'query_var'          => false,
				),
				(object) array(
					'name'               => 'private-topic',
					'label'              => 'Private topic',
					'public'             => false,
					'publicly_queryable' => true,
					'rewrite'            => true,
					'query_var'          => 'private-topic',
				),
			),
			static fn (): array => array(
				(object) array(
					'name'               => 'press-release',
					'label'              => 'Press releases',
					'public'             => true,
					'publicly_queryable' => true,
					'has_archive'        => true,
				),
				(object) array(
					'name'               => 'post',
					'label'              => 'Posts',
					'public'             => true,
					'publicly_queryable' => true,
					'has_archive'        => true,
				),
				(object) array(
					'name'               => 'event',
					'label'              => 'Events',
					'public'             => true,
					'publicly_queryable' => true,
					'has_archive'        => false,
				),
			)
		);

		self::assertSame(
			array(
				array(
					'id'    => 'general',
					'label' => 'General Feed',
					'group' => 'general',
				),
				array(
					'id'    => 'global_comments',
					'label' => 'Global Comments Feed',
					'group' => 'general',
				),
				array(
					'id'    => 'post_comments',
					'label' => 'Individual Post Comment Feeds',
					'group' => 'general',
				),
				array(
					'id'    => 'author',
					'label' => 'Author Feeds',
					'group' => 'general',
				),
				array(
					'id'    => 'search',
					'label' => 'Search Feeds',
					'group' => 'general',
				),
				array(
					'id'    => 'date',
					'label' => 'Date Archive Feeds',
					'group' => 'general',
				),
				array(
					'id'    => 'taxonomy__category',
					'label' => 'Category Feeds',
					'group' => 'taxonomy',
				),
				array(
					'id'    => 'taxonomy__post_tag',
					'label' => 'Tag Feeds',
					'group' => 'taxonomy',
				),
				array(
					'id'    => 'taxonomy__topic',
					'label' => 'Topic Feeds',
					'group' => 'taxonomy',
				),
				array(
					'id'    => 'post_type__press-release',
					'label' => 'Press releases Feeds',
					'group' => 'post_type',
				),
			),
			$registry->get_families()
		);
	}

	public function test_sorts_dynamic_families_by_label_then_identifier(): void {
		$registry = new Feed_Family_Registry(
			static fn (): array => array(
				(object) array(
					'name'               => 'zebra',
					'label'              => 'Aardvarks',
					'labels'             => (object) array( 'singular_name' => 'Zebra' ),
					'public'             => true,
					'publicly_queryable' => true,
					'rewrite'            => true,
					'query_var'          => false,
				),
				(object) array(
					'name'               => 'alpha',
					'label'              => 'Zebras',
					'labels'             => (object) array( 'singular_name' => 'Alpha' ),
					'public'             => true,
					'publicly_queryable' => true,
					'rewrite'            => true,
					'query_var'          => false,
				),
				(object) array(
					'name'               => 'first',
					'label'              => 'Firsts',
					'labels'             => (object) array( 'singular_name' => 'First' ),
					'public'             => true,
					'publicly_queryable' => true,
					'rewrite'            => true,
					'query_var'          => false,
				),
				(object) array(
					'name'               => 'zeta',
					'label'              => 'Zeta entries',
					'labels'             => (object) array( 'singular_name' => 'Equal' ),
					'public'             => true,
					'publicly_queryable' => true,
					'rewrite'            => true,
					'query_var'          => false,
				),
				(object) array(
					'name'               => 'beta',
					'label'              => 'Beta entries',
					'labels'             => (object) array( 'singular_name' => 'Equal' ),
					'public'             => true,
					'publicly_queryable' => true,
					'rewrite'            => true,
					'query_var'          => false,
				),
			),
			static fn (): array => array()
		);

		self::assertSame(
			array( 'taxonomy__alpha', 'taxonomy__beta', 'taxonomy__zeta', 'taxonomy__first', 'taxonomy__zebra' ),
			array_column( array_slice( $registry->get_families(), 6 ), 'id' )
		);
	}

	public function test_requires_a_publicly_queryable_taxonomy_route_and_public_post_type_archive(): void {
		$registry = new Feed_Family_Registry(
			static fn (): array => array(
				(object) array(
					'name'               => 'no-route',
					'label'              => 'No route',
					'public'             => true,
					'publicly_queryable' => true,
					'rewrite'            => false,
					'query_var'          => false,
				),
				(object) array(
					'name'               => 'not-queryable',
					'label'              => 'Not queryable',
					'public'             => true,
					'publicly_queryable' => false,
					'rewrite'            => true,
					'query_var'          => 'not-queryable',
				),
				(object) array(
					'name'               => 'routed',
					'label'              => 'Routed',
					'public'             => true,
					'publicly_queryable' => true,
					'rewrite'            => array( 'slug' => 'routed' ),
					'query_var'          => false,
				),
			),
			static fn (): array => array(
				(object) array(
					'name'               => 'no-archive',
					'label'              => 'No archive',
					'public'             => true,
					'publicly_queryable' => true,
					'has_archive'        => false,
				),
				(object) array(
					'name'               => 'private',
					'label'              => 'Private',
					'public'             => false,
					'publicly_queryable' => true,
					'has_archive'        => true,
				),
				(object) array(
					'name'               => 'not-queryable-type',
					'label'              => 'Not queryable type',
					'public'             => true,
					'publicly_queryable' => false,
					'has_archive'        => true,
				),
				(object) array(
					'name'               => 'routed-type',
					'label'              => 'Routed type',
					'public'             => true,
					'publicly_queryable' => true,
					'has_archive'        => 'archive',
				),
			)
		);

		self::assertTrue( $registry->has( 'taxonomy__routed' ) );
		self::assertTrue( $registry->has( 'post_type__routed-type' ) );
		self::assertFalse( $registry->has( 'taxonomy__no-route' ) );
		self::assertFalse( $registry->has( 'post_type__no-archive' ) );
		self::assertFalse( $registry->has( 'post_type__not-queryable-type' ) );
	}

	public function test_exposes_identifier_helpers_and_storable_identifier_validation(): void {
		$registry = new Feed_Family_Registry( static fn (): array => array(), static fn (): array => array() );

		self::assertSame( 'taxonomy__press-topic', $registry->taxonomy_identifier( 'press-topic' ) );
		self::assertSame( 'post_type__press-release', $registry->post_type_identifier( 'press-release' ) );
		self::assertSame( $registry->get_identifiers(), array_column( $registry->get_families(), 'id' ) );
		self::assertTrue( Feed_Family_Registry::is_storable_identifier( 'general' ) );
		self::assertTrue( Feed_Family_Registry::is_storable_identifier( 'taxonomy__press-topic' ) );
		self::assertTrue( Feed_Family_Registry::is_storable_identifier( 'post_type__press-release' ) );
		self::assertFalse( Feed_Family_Registry::is_storable_identifier( 'taxonomy__' ) );
		self::assertFalse( Feed_Family_Registry::is_storable_identifier( 'taxonomy__bad name' ) );
		self::assertFalse( Feed_Family_Registry::is_storable_identifier( 'unknown' ) );
	}
}
