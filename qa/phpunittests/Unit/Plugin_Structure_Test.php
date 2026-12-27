<?php
/**
 * Behavioral bootstrap tests for the plugin kernel and updater boundary.
 */

declare( strict_types=1 );

namespace PressWOW\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class Plugin_Structure_Test extends TestCase {
	private string $plugin_dir;

	protected function setUp(): void {
		$this->plugin_dir = dirname( __DIR__, 3 );
	}

	public function test_plugin_bootstrap_loads_console_client_without_composer_after_requirements_fail(): void {
		$result = $this->run_bootstrap_probe( true );

		self::assertSame( 0, $result['code'], $result['output'] );
		self::assertSame( 'loaded:1;filters:3;notices:1', $result['output'] );
	}

	public function test_plugin_bootstrap_fails_safe_when_console_client_is_missing(): void {
		$result = $this->run_bootstrap_probe( false );

		self::assertSame( 0, $result['code'], $result['output'] );
		self::assertSame( 'loaded:0;filters:0;notices:1', $result['output'] );
	}

	public function test_uninstall_script_has_guards_and_multisite_cleanup_and_no_eager_textdomain_call(): void {
		$uninstall_path = $this->plugin_dir . '/uninstall.php';
		self::assertFileExists( $uninstall_path );

		$uninstall_source = file_get_contents( $uninstall_path );
		self::assertIsString( $uninstall_source );
		self::assertStringContainsString( "defined( 'WP_UNINSTALL_PLUGIN' )", $uninstall_source );
		self::assertStringContainsString( 'get_sites(', $uninstall_source );
		self::assertStringContainsString( 'switch_to_blog(', $uninstall_source );

		$plugin_source = file_get_contents( $this->plugin_dir . '/src/Plugin.php' );
		self::assertIsString( $plugin_source );
		self::assertStringNotContainsString( 'load_plugin_textdomain', $plugin_source );
	}

	/**
	 * Run an isolated PHP subprocess boot with WP 6.9 and no Composer vendor dir.
	 *
	 * @param bool $include_console_client Whether to copy Console_Update_Client.php into the fixture.
	 * @return array{code: int, output: string}
	 */
	private function run_bootstrap_probe( bool $include_console_client ): array {
		$fixture   = sys_get_temp_dir() . '/pwseo-bootstrap-' . bin2hex( random_bytes( 6 ) );
		$generated = $fixture . '/src/Generated';

		self::assertTrue( mkdir( $generated, 0775, true ) );
		self::assertTrue( copy( $this->plugin_dir . '/presswow-seo.php', $fixture . '/presswow-seo.php' ) );
		self::assertTrue( copy( $this->plugin_dir . '/src/Generated/Plugin_Kernel.php', $generated . '/Plugin_Kernel.php' ) );

		if ( $include_console_client ) {
			self::assertTrue( copy( $this->plugin_dir . '/src/Generated/Console_Update_Client.php', $generated . '/Console_Update_Client.php' ) );
		}

		$probe = <<<'PHP'
<?php
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );
$wp_version         = '6.9';
$GLOBALS['actions'] = array();
$GLOBALS['filters'] = array();

function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function plugin_dir_url( string $file ): string { return ''; }
function plugin_basename( string $file ): string { return 'presswow-seo/' . basename( $file ); }
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['actions'][ $hook ][] = array( $callback, $priority, $accepted_args );
}
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['filters'][ $hook ][] = array( $callback, $priority, $accepted_args );
}
function register_activation_hook( string $file, callable $callback ): void {}
function register_deactivation_hook( string $file, callable $callback ): void {}
function __( string $message ): string { return $message; }
function esc_html( string $message ): string { return $message; }
function esc_html__( string $message ): string { return $message; }
function flush_rewrite_rules(): void {}

require __DIR__ . '/presswow-seo.php';
foreach ( array( 'plugins_loaded', 'init' ) as $hook ) {
	usort( $GLOBALS['actions'][ $hook ], static fn ( array $left, array $right ): int => $left[1] <=> $right[1] );
	foreach ( $GLOBALS['actions'][ $hook ] as $registration ) {
		$registration[0]();
	}
}

$loaded  = class_exists( PressWOW\SEO\Generated\Console_Update_Client::class, false ) ? 1 : 0;
$filters = count( $GLOBALS['filters'] );
$notices = count( $GLOBALS['actions']['admin_notices'] ?? array() );

printf( "loaded:%d;filters:%d;notices:%d", $loaded, $filters, $notices );
exit( file_exists( __DIR__ . '/vendor/autoload.php' ) ? 1 : 0 );
PHP;

		try {
			self::assertIsInt( file_put_contents( $fixture . '/probe.php', $probe ) );
			$output = array();
			$code   = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture . '/probe.php' ) . ' 2>&1', $output, $code );

			return array(
				'code'   => $code,
				'output' => implode( "\n", $output ),
			);
		} finally {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $fixture, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $iterator as $entry ) {
				$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
			}
			rmdir( $fixture );
		}
	}
}
