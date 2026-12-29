<?php
/**
 * Feed settings tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Tests\Unit\Features\Feeds;

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Features\Feeds\Feed_Settings;
use PressWOW\SEO\Options\Settings_Repository;

final class Feed_Settings_Test extends TestCase {

	public function test_reads_only_well_formed_disabled_identifiers(): void {
		$settings = $this->settings_with( array( 'search', 'taxonomy__press-topic', 'bad identifier', 17, 'search' ) );

		self::assertSame( array( 'search', 'taxonomy__press-topic' ), $settings->get_disabled() );
		self::assertTrue( $settings->is_disabled( 'search' ) );
		self::assertFalse( $settings->is_disabled( 'general' ) );
	}

	/**
	 * @dataProvider invalid_stored_values_provider
	 */
	public function test_treats_absent_or_malformed_option_as_no_disabled_families( mixed $stored ): void {
		self::assertSame( array(), $this->settings_with( $stored )->get_disabled() );
	}

	/** @return array<string, array{mixed}> */
	public function invalid_stored_values_provider(): array {
		return array(
			'missing'    => array( '__missing__' ),
			'scalar'     => array( 'search' ),
			'null value' => array( null ),
		);
	}

	/**
	 * @dataProvider save_enabled_provider
	 *
	 * @param array<int, mixed>  $initial   Initially stored disabled IDs.
	 * @param array<int, mixed>  $visible   Visible family IDs.
	 * @param mixed              $submitted Submitted enabled IDs.
	 * @param array<int, string> $expected  Persisted disabled IDs.
	 */
	public function test_save_enabled_computes_sorted_disabled_set_and_preserves_hidden_ids(
		array $initial,
		array $visible,
		mixed $submitted,
		array $expected
	): void {
		$store    = (object) array( 'value' => $initial, 'written' => null );
		$settings = $this->settings_with(
			$store,
			static function ( string $name, mixed $value, bool $autoload ) use ( $store ): bool {
				$store->written = compact( 'name', 'value', 'autoload' );
				$store->value   = $value;
				return true;
			}
		);

		$settings->save_enabled( $visible, $submitted );

		self::assertSame( Feed_Settings::OPTION_NAME, $store->written['name'] );
		self::assertTrue( $store->written['autoload'] );
		self::assertSame( $expected, $store->written['value'] );
		self::assertSame( $expected, $settings->get_disabled() );
	}

	/** @return array<string, array{array<int, mixed>, array<int, mixed>, mixed, array<int, string>}> */
	public function save_enabled_provider(): array {
		return array(
			'preserves unavailable dynamic IDs' => array(
				array( 'search', 'taxonomy__retired-topic', 'malformed value' ),
				array( 'general', 'search', 'taxonomy__active-topic', 'bad identifier' ),
				array( 'general', 'taxonomy__active-topic', 'unavailable' ),
				array( 'search', 'taxonomy__retired-topic' ),
			),
			'ignores non-visible & sorts unique' => array(
				array(),
				array( 'search', 'date', 'post_type__press-release', 'search' ),
				array( 'date', 'date', 'post_type__not-visible', 'invalid' ),
				array( 'post_type__press-release', 'search' ),
			),
			'non-array disables all visible' => array(
				array(),
				array( 'general', 'post_type__press-release' ),
				'general',
				array( 'general', 'post_type__press-release' ),
			),
		);
	}

	public function test_failed_save_leaves_stored_disabled_set_unchanged(): void {
		$store    = (object) array( 'value' => array() );
		$settings = $this->settings_with(
			$store,
			static fn ( string $name, mixed $value, bool $autoload ): bool => false
		);

		$settings->save_enabled( array( 'general', 'search' ), array( 'general' ) );

		self::assertSame( array(), $settings->get_disabled() );
	}

	private function settings_with( mixed $stored, ?callable $writer = null ): Feed_Settings {
		$box        = is_object( $stored ) ? $stored : (object) array( 'value' => $stored );
		$repository = new Settings_Repository(
			static function ( string $name, mixed $default ) use ( $box ): mixed {
				if ( Feed_Settings::OPTION_NAME !== $name || '__missing__' === $box->value ) {
					return $default;
				}
				return $box->value;
			},
			null,
			$writer ?? static fn ( string $name, mixed $value, bool $autoload ): bool => true
		);

		return new Feed_Settings( $repository );
	}
}
