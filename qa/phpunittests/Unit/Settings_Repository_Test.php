<?php
/**
 * Pure settings repository tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Options\Settings_Autoload_Migration;
use PressWOW\SEO\Options\Settings_Repository;

final class Settings_Repository_Test extends TestCase {

	public function test_reads_are_typed_and_memoized_including_missing_values(): void {
		$reads      = 0;
		$stored     = array(
			'pwseo_enabled' => '1',
			'pwseo_limit'   => '7',
			'pwseo_rows'    => array( 'old' ),
		);
		$repository = new Settings_Repository(
			static function ( string $name, mixed $default ) use ( &$reads, $stored ): mixed {
				++$reads;
				return $stored[ $name ] ?? $default;
			},
			static fn ( array $names ): array => array(),
			static fn ( string $name, mixed $value, bool $autoload ): bool => true,
			static fn ( string $name ): bool => true
		);

		self::assertTrue( $repository->bool( 'pwseo_enabled' ) );
		self::assertSame( 7, $repository->int( 'pwseo_limit' ) );
		self::assertSame( array( 'old' ), $repository->array( 'pwseo_rows' ) );
		self::assertSame( 'fallback', $repository->string( 'pwseo_missing', 'fallback' ) );
		self::assertSame( 'other', $repository->string( 'pwseo_missing', 'other' ) );
		self::assertSame( 4, $reads );
	}

	public function test_prime_batches_unloaded_names_once(): void {
		$batches    = array();
		$repository = new Settings_Repository(
			static fn ( string $name, mixed $default ): mixed => $default,
			static function ( array $names ) use ( &$batches ): array {
				$batches[] = $names;
				return array(
					'pwseo_one' => 'first',
					'pwseo_two' => 'second',
				);
			},
			static fn ( string $name, mixed $value, bool $autoload ): bool => true,
			static fn ( string $name ): bool => true
		);

		$repository->prime( array( 'pwseo_one', 'pwseo_two', 'pwseo_one' ) );
		$repository->prime( array( 'pwseo_two' ) );

		self::assertSame( array( array( 'pwseo_one', 'pwseo_two' ) ), $batches );
		self::assertSame( 'first', $repository->string( 'pwseo_one' ) );
	}

	public function test_update_array_preserves_unknown_keys_and_refreshes_memo(): void {
		$written    = array();
		$repository = new Settings_Repository(
			static fn ( string $name, mixed $default ): mixed => array(
				'known'  => 'old',
				'future' => 'keep',
			),
			static fn ( array $names ): array => array(),
			static function ( string $name, mixed $value, bool $autoload ) use ( &$written ): bool {
				$written = compact( 'name', 'value', 'autoload' );
				return true;
			},
			static fn ( string $name ): bool => true
		);

		$repository->update_array(
			'pwseo_records',
			array( 'known' => '<b>new</b>' ),
			static fn ( array $values ): array => array( 'known' => sanitize_text_field( $values['known'] ) ),
			false
		);

		self::assertSame(
			array(
				'known'  => 'new',
				'future' => 'keep',
			),
			$written['value']
		);
		self::assertFalse( $written['autoload'] );
		self::assertSame( $written['value'], $repository->array( 'pwseo_records' ) );
	}

	public function test_option_names_and_autoload_policy_are_explicit(): void {
		self::assertSame( 'pwseo_schema_org_name_de', Settings_Repository::language_name( 'pwseo_schema_org_name', 'de' ) );
		self::assertSame( 'pwseo_title_pattern_press_release', Settings_Repository::post_type_name( 'pwseo_title_pattern', 'press_release' ) );
		self::assertFalse( Settings_Autoload_Migration::should_autoload( 'pwseo_indexnow_api_key' ) );
		self::assertFalse( Settings_Autoload_Migration::should_autoload( 'pwseo_audiences' ) );
		self::assertTrue( Settings_Autoload_Migration::should_autoload( 'pwseo_title_separator' ) );

		$this->expectException( InvalidArgumentException::class );
		Settings_Repository::language_name( 'home', 'de' );
	}

	public function test_hyphenated_post_type_option_names_remain_supported(): void {
		$repository = new Settings_Repository(
			static fn ( string $name, mixed $default ): mixed => 'pwseo_robots_team-member_index' === $name ? 'index' : $default,
			static fn ( array $names ): array => array(),
			static fn ( string $name, mixed $value, bool $autoload ): bool => true,
			static fn ( string $name ): bool => true
		);

		self::assertSame( 'index', $repository->string( 'pwseo_robots_team-member_index', 'global' ) );
		self::assertSame(
			'pwseo_title_pattern_team-member',
			Settings_Repository::post_type_name( 'pwseo_title_pattern', 'team-member' )
		);
	}

	public function test_option_events_replace_or_invalidate_the_memo(): void {
		$stored     = array( 'pwseo_event_value' => 'old' );
		$repository = new Settings_Repository(
			static function ( string $name, mixed $default ) use ( &$stored ): mixed {
				return $stored[ $name ] ?? $default;
			},
			static fn ( array $names ): array => array(),
			static fn ( string $name, mixed $value, bool $autoload ): bool => true,
			static fn ( string $name ): bool => true
		);

		self::assertSame( 'old', $repository->string( 'pwseo_event_value' ) );
		$repository->handle_updated_option( 'pwseo_event_value', 'old', 'new' );
		self::assertSame( 'new', $repository->string( 'pwseo_event_value' ) );
		$stored = array();
		$repository->handle_deleted_option( 'pwseo_event_value' );
		self::assertSame( 'fallback', $repository->string( 'pwseo_event_value', 'fallback' ) );
	}

	public function test_memoize_false_skips_hooks_and_local_memo(): void {
		$stored     = array( 'pwseo_stateless' => 'one' );
		$reads      = 0;
		$repository = new Settings_Repository(
			static function ( string $name, mixed $default ) use ( &$stored, &$reads ): mixed {
				++$reads;
				return $stored[ $name ] ?? $default;
			},
			null,
			static function ( string $name, mixed $value ) use ( &$stored ): bool {
				$stored[ $name ] = $value;
				return true;
			},
			static function ( string $name ) use ( &$stored ): bool {
				unset( $stored[ $name ] );
				return true;
			},
			static function ( string $name, mixed $value ) use ( &$stored ): bool {
				$stored[ $name ] = $value;
				return true;
			},
			false
		);

		$repository->register_hooks();

		self::assertSame( 'one', $repository->string( 'pwseo_stateless' ) );
		$stored['pwseo_stateless'] = 'two';
		self::assertSame( 'two', $repository->string( 'pwseo_stateless' ) );
		self::assertSame( 2, $reads );

		$repository->update( 'pwseo_stateless', 'three', null, false );
		$repository->add( 'pwseo_stateless_added', 'added', false );
		$repository->delete( 'pwseo_stateless' );

		$memo_prop   = new \ReflectionProperty( Settings_Repository::class, 'memo' );
		$loaded_prop = new \ReflectionProperty( Settings_Repository::class, 'loaded' );
		self::assertSame( array(), $memo_prop->getValue( $repository ) );
		self::assertSame( array(), $loaded_prop->getValue( $repository ) );
	}

	public function test_prime_preserves_stored_false_and_missing_sentinel_when_memoized(): void {
		$stored     = array( 'pwseo_flag_false' => false );
		$repository = new Settings_Repository(
			static fn ( string $name, mixed $default ): mixed => array_key_exists( $name, $stored ) ? $stored[ $name ] : $default,
			null,
			static fn ( string $name, mixed $value, bool $autoload ): bool => true,
			static fn ( string $name ): bool => true
		);

		$repository->prime( array( 'pwseo_flag_false', 'pwseo_flag_missing' ) );

		self::assertFalse( $repository->get( 'pwseo_flag_false', true ) );
		self::assertSame( 'missing-sentinel', $repository->get( 'pwseo_flag_missing', 'missing-sentinel' ) );
	}
}
