<?php
/**
 * Generated metadata registry tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads canonical plugin-local metadata fixtures.

use PHPUnit\Framework\TestCase;

final class Generated_Registry_Test extends TestCase {

	public function test_feature_registry_matches_all_canonical_manifests(): void {
		$root     = dirname( __DIR__, 3 );
		$registry = require $root . '/generated/feature-registry.php';
		$sources  = glob( $root . '/features/*/feature.json' );
		$sources  = false === $sources ? array() : $sources;
		sort( $sources, SORT_STRING );
		$expected = array();

		foreach ( $sources as $source ) {
			$feature                      = json_decode( (string) file_get_contents( $source ), true, 512, JSON_THROW_ON_ERROR );
			$feature['path']              = 'features/' . basename( dirname( $source ) ) . '/';
			$expected[ $feature['slug'] ] = $feature;
		}

		self::assertCount( 14, $registry );
		self::assertSame( $expected, $registry );
	}

	public function test_breadcrumb_block_registry_matches_canonical_metadata(): void {
		$root       = dirname( __DIR__, 3 );
		$registry   = require $root . '/generated/block-registry.php';
		$collection = $registry['collections'][0] ?? array();
		$sources    = glob( $root . '/blocks/*/block.json' );
		$sources    = false === $sources ? array() : $sources;
		$metadata   = require $root . '/' . $collection['manifest'];
		$block      = $collection['blocks'][0] ?? array();
		$source     = $root . '/' . ( $block['source'] ?? '' );
		$canonical  = json_decode(
			(string) file_get_contents( $source ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);

		self::assertSame( 'presswow-seo/breadcrumb', $block['name'] ?? null );
		self::assertSame( $sources, array( $source ) );
		self::assertSame( array( 'feature' ), $block['owners'] ?? null );
		self::assertSame( $canonical, $metadata['breadcrumb'] ?? null );
	}
}
