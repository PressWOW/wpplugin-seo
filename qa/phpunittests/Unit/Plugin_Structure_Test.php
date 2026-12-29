<?php
/**
 * Behavioral bootstrap test for the plugin kernel and updater boundary.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

namespace PressWOW\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class Plugin_Structure_Test extends TestCase {

	public function test_plugin_bootstrap_loads_console_client_without_composer_below_wp_minimum(): void {
		$plugin_dir = dirname( __DIR__, 3 );
		$fixture    = sys_get_temp_dir() . '/pwseo-bootstrap-' . bin2hex( random_bytes( 6 ) );
		$generated  = $fixture . '/src/Generated';

		self::assertTrue( mkdir( $generated, 0775, true ) );
		self::assertTrue( copy( $plugin_dir . '/presswow-seo.php', $fixture . '/presswow-seo.php' ) );
		self::assertTrue( copy( $plugin_dir . '/src/Generated/Plugin_Kernel.php', $generated . '/Plugin_Kernel.php' ) );
		self::assertTrue( copy( $plugin_dir . '/src/Generated/Console_Update_Client.php', $generated . '/Console_Update_Client.php' ) );

		$probe = <<<'PHP'
<?php
declare( strict_types=1 );
define( 'ABSPATH', __DIR__ . '/' );
$wp_version         = '7.1';
$GLOBALS['actions'] = array();
$GLOBALS['filters'] = array();
function plugin_dir_path( string $f ): string { return dirname( $f ) . '/'; }
function plugin_dir_url( string $f ): string { return ''; }
function plugin_basename( string $f ): string { return 'presswow-seo/' . basename( $f ); }
function add_action( string $h, callable $cb, int $p = 10 ): void { $GLOBALS['actions'][ $h ][] = array( $cb, $p ); }
function add_filter( string $h, callable $cb, int $p = 10 ): void { $GLOBALS['filters'][ $h ][] = array( $cb, $p ); }
function register_activation_hook( string $f, callable $cb ): void {}
function register_deactivation_hook( string $f, callable $cb ): void {}
function __( string $m ): string { return $m; }
function esc_html( string $m ): string { return $m; }
function esc_html__( string $m ): string { return $m; }
function flush_rewrite_rules(): void {}
require __DIR__ . '/presswow-seo.php';
foreach ( array( 'plugins_loaded', 'init' ) as $hook ) {
	usort( $GLOBALS['actions'][ $hook ], static fn ( array $l, array $r ): int => $l[1] <=> $r[1] );
	foreach ( $GLOBALS['actions'][ $hook ] as $reg ) {
		$reg[0]();
	}
}
printf(
	'loaded:%d;filters:%d;notices:%d',
	class_exists( PressWOW\SEO\Generated\Console_Update_Client::class, false ) ? 1 : 0,
	count( $GLOBALS['filters'] ),
	count( $GLOBALS['actions']['admin_notices'] ?? array() )
);
exit( file_exists( __DIR__ . '/vendor/autoload.php' ) ? 1 : 0 );
PHP;

		try {
			self::assertIsInt( file_put_contents( $fixture . '/probe.php', $probe ) );
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture . '/probe.php' ) . ' 2>&1', $output, $code );
			self::assertSame( 0, $code, implode( "\n", $output ) );
			self::assertSame( 'loaded:1;filters:3;notices:1', implode( "\n", $output ) );
		} finally {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $fixture, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $it as $entry ) {
				$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
			}
			rmdir( $fixture );
		}
	}
}
