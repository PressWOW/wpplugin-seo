<?php
/**
 * Pure settings repository tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Options\Settings_Repository;

final class Settings_Repository_Test extends TestCase {

	public function test_reads_are_typed_and_preserve_false_and_missing_defaults(): void {
		$stored     = array(
			'pwseo_enabled'                => '1',
			'pwseo_limit'                  => '7',
			'pwseo_rows'                   => array( 'old' ),
			'pwseo_flag_false'             => false,
			'pwseo_robots_team-member_idx' => 'index',
		);
		$repository = new Settings_Repository(
			static fn ( string $name, mixed $default ): mixed => array_key_exists( $name, $stored ) ? $stored[ $name ] : $default
		);

		self::assertTrue( $repository->bool( 'pwseo_enabled' ) );
		self::assertSame( 7, $repository->int( 'pwseo_limit' ) );
		self::assertSame( array( 'old' ), $repository->array( 'pwseo_rows' ) );
		self::assertFalse( $repository->get( 'pwseo_flag_false', true ) );
		self::assertSame( 'fallback', $repository->string( 'pwseo_missing', 'fallback' ) );
		self::assertSame( 'index', $repository->string( 'pwseo_robots_team-member_idx', 'global' ) );
	}

	public function test_prime_deduplicates_names_and_skips_empty_batches(): void {
		$batches    = array();
		$repository = new Settings_Repository(
			static fn ( string $name, mixed $default ): mixed => $default,
			static function ( array $names ) use ( &$batches ): array {
				$batches[] = $names;
				return array();
			}
		);

		$repository->prime( array() );
		$repository->prime( array( 'pwseo_one', 'pwseo_two', 'pwseo_one' ) );

		self::assertSame( array( array( 'pwseo_one', 'pwseo_two' ) ), $batches );
	}

	public function test_update_add_and_delete_apply_sanitizer_and_autoload_policy(): void {
		$writes     = array();
		$adds       = array();
		$deleted    = array();
		$repository = new Settings_Repository(
			static fn ( string $name, mixed $default ): mixed => $default,
			null,
			static function ( string $name, mixed $value, bool $autoload ) use ( &$writes ): bool {
				$writes[] = compact( 'name', 'value', 'autoload' );
				return true;
			},
			static function ( string $name ) use ( &$deleted ): bool {
				$deleted[] = $name;
				return true;
			},
			static function ( string $name, mixed $value, bool $autoload ) use ( &$adds ): bool {
				$adds[] = compact( 'name', 'value', 'autoload' );
				return true;
			}
		);

		self::assertTrue( $repository->update( 'pwseo_title_separator', '<b>|</b>', 'sanitize_text_field' ) );
		self::assertTrue( $repository->update( 'pwseo_indexnow_api_key', 'secret' ) );
		self::assertTrue( $repository->update( 'pwseo_title_separator', '|', null, false ) );
		self::assertTrue( $repository->add( 'pwseo_audiences', array( 'devs' ) ) );
		self::assertTrue( $repository->delete( 'pwseo_title_separator' ) );

		self::assertSame(
			array(
				array( 'name' => 'pwseo_title_separator', 'value' => '|', 'autoload' => true ),
				array( 'name' => 'pwseo_indexnow_api_key', 'value' => 'secret', 'autoload' => false ),
				array( 'name' => 'pwseo_title_separator', 'value' => '|', 'autoload' => false ),
			),
			$writes
		);
		self::assertSame( array( array( 'name' => 'pwseo_audiences', 'value' => array( 'devs' ), 'autoload' => false ) ), $adds );
		self::assertSame( array( 'pwseo_title_separator' ), $deleted );
	}

	/**
	 * @dataProvider autoload_policy_provider
	 */
	public function test_should_autoload_classifies_hot_and_cold_options( string $name, bool $expected ): void {
		self::assertSame( $expected, Settings_Repository::should_autoload( $name ) );
	}

	/** @return array<string, array{string, bool}> */
	public function autoload_policy_provider(): array {
		return array(
			'title separator (hot)'  => array( 'pwseo_title_separator', true ),
			'api key (cold)'         => array( 'pwseo_indexnow_api_key', false ),
			'audiences (cold)'       => array( 'pwseo_audiences', false ),
			'locations (cold)'       => array( 'pwseo_locations', false ),
			'verification (cold)'    => array( 'pwseo_google_verification_file', false ),
			'llms content (cold)'    => array( 'pwseo_llms_txt_content', false ),
			'indexnow google (cold)' => array( 'pwseo_indexnow_google_queue', false ),
		);
	}

	/**
	 * @dataProvider invalid_option_names_provider
	 */
	public function test_rejects_unowned_or_malformed_option_names( string $invalid_name ): void {
		$repository = new Settings_Repository( static fn ( string $name, mixed $default ): mixed => $default );

		$this->expectException( InvalidArgumentException::class );
		$repository->get( $invalid_name );
	}

	/** @return array<string, array{string}> */
	public function invalid_option_names_provider(): array {
		return array(
			'missing prefix'  => array( 'home' ),
			'empty suffix'    => array( 'pwseo_' ),
			'space in name'   => array( 'pwseo_bad name' ),
			'trailing newline' => array( "pwseo_valid\n" ),
		);
	}
}
