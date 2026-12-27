<?php
/**
 * PHPUnit bootstrap for PressWOW SEO WordPress integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

if ( ! defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ) {
	define( 'WP_TESTS_CONFIG_FILE_PATH', dirname( __DIR__ ) . '/tests/wp-config.php' );
}

$wp_phpunit_dir        = getenv( 'WP_TESTS_DIR' ) ?: getenv( 'WP_PHPUNIT_DIR' ) ?: '';
$vendor_wp_phpunit_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';

if ( ! $wp_phpunit_dir || ! is_readable( $wp_phpunit_dir . '/includes/functions.php' ) ) {
	$wp_phpunit_dir = $vendor_wp_phpunit_dir;
}

require_once $wp_phpunit_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__ ) . '/presswow-seo.php';
	}
);

require $wp_phpunit_dir . '/includes/bootstrap.php';

// Shared base test case for end-to-end JSON-LD @graph suites. Loaded after the
// WordPress test bootstrap so WP_UnitTestCase is defined. The file has no `Test`
// suffix, so PHPUnit never collects it as a test on its own.
require_once __DIR__ . '/phpunit/schema/Schema_Graph_TestCase.php';
