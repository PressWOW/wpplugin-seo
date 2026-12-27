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

	public function test_treats_absent_or_malformed_option_as_no_disabled_families(): void {
		$repository = new Settings_Repository(
			static fn ( string $name, mixed $default_value ): mixed => $default_value,
			static fn ( array $names ): array => array(),
			static fn ( string $name, mixed $value, bool $autoload ): bool => true,
			static fn ( string $name ): bool => true
		);

		self::assertSame( array(), ( new Feed_Settings( $repository ) )->get_disabled() );
		self::assertSame( array(), $this->settings_with( 'search' )->get_disabled() );
		self::assertSame( array(), $this->settings_with( null )->get_disabled() );
	}

	public function test_saves_unchecked_visible_families_and_preserves_unavailable_dynamic_identifiers(): void {
		$written  = null;
		$settings = $this->settings_with(
			array( 'search', 'taxonomy__retired-topic', 'malformed value' ),
			static function ( string $name, mixed $value, bool $autoload ) use ( &$written ): bool {
				$written = compact( 'name', 'value', 'autoload' );
				return true;
			}
		);

		$settings->save_enabled(
			array( 'general', 'search', 'taxonomy__active-topic', 'bad identifier' ),
			array( 'general', 'taxonomy__active-topic', 'unavailable' )
		);

		self::assertSame( 'pwseo_disabled_feed_families', $written['name'] );
		self::assertSame( array( 'search', 'taxonomy__retired-topic' ), $written['value'] );
		self::assertTrue( $written['autoload'] );
		self::assertSame( array( 'search', 'taxonomy__retired-topic' ), $settings->get_disabled() );
	}

	public function test_uses_only_submitted_visible_identifiers_and_sorts_unique_output(): void {
		$written  = null;
		$settings = $this->settings_with(
			array(),
			static function ( string $name, mixed $value, bool $autoload ) use ( &$written ): bool {
				$written = $value;
				return true;
			}
		);

		$settings->save_enabled(
			array( 'search', 'date', 'post_type__press-release', 'search' ),
			array( 'date', 'date', 'post_type__not-visible', 'invalid' )
		);

		self::assertSame( array( 'post_type__press-release', 'search' ), $written );
		self::assertSame( $written, $settings->get_disabled() );
	}

	public function test_non_array_submission_means_no_visible_family_was_enabled(): void {
		$written  = null;
		$settings = $this->settings_with(
			array(),
			static function ( string $name, mixed $value, bool $autoload ) use ( &$written ): bool {
				$written = $value;
				return true;
			}
		);

		$settings->save_enabled( array( 'general', 'post_type__press-release' ), 'general' );

		self::assertSame( array( 'general', 'post_type__press-release' ), $written );
		self::assertSame( $written, $settings->get_disabled() );
	}

	public function test_successful_save_refreshes_the_repository_memo_immediately(): void {
		$stored     = array();
		$repository = new Settings_Repository(
			static fn ( string $name, mixed $default_value ): mixed => $stored[ $name ] ?? $default_value,
			static fn ( array $names ): array => array(),
			static function ( string $name, mixed $value, bool $autoload ) use ( &$stored ): bool {
				$stored[ $name ] = $value;
				return true;
			},
			static fn ( string $name ): bool => true
		);
		$settings   = new Feed_Settings( $repository );

		self::assertSame( array(), $settings->get_disabled() );
		$settings->save_enabled( array( 'general', 'search' ), array( 'general' ) );
		self::assertSame( array( 'search' ), $stored[ Feed_Settings::OPTION_NAME ] );
		self::assertSame( array( 'search' ), $settings->get_disabled() );
	}

	public function test_failed_save_does_not_imply_a_persisted_disabled_set(): void {
		$repository = new Settings_Repository(
			static fn ( string $name, mixed $default_value ): mixed => $default_value,
			static fn ( array $names ): array => array(),
			static fn ( string $name, mixed $value, bool $autoload ): bool => false,
			static fn ( string $name ): bool => true
		);
		$settings   = new Feed_Settings( $repository );

		$settings->save_enabled( array( 'general', 'search' ), array( 'general' ) );

		self::assertSame( array(), $settings->get_disabled() );
	}

	private function settings_with( mixed $stored, ?callable $writer = null ): Feed_Settings {
		$repository = new Settings_Repository(
			static fn ( string $name, mixed $default ): mixed => 'pwseo_disabled_feed_families' === $name ? $stored : $default,
			static fn ( array $names ): array => array(),
			$writer ?? static fn ( string $name, mixed $value, bool $autoload ): bool => true,
			static fn ( string $name ): bool => true
		);

		return new Feed_Settings( $repository );
	}
}
