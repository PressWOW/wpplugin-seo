<?php
/**
 * Settings repository WordPress integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Options\Settings_Repository;

final class SettingsRepositoryIntegrationTest extends WP_UnitTestCase {

	/** @var array<int, string> */
	private array $options = array(
		'pwseo_repository_old',
		'pwseo_repository_missing',
		'pwseo_audiences',
		'pwseo_locations',
	);

	public function tear_down(): void {
		foreach ( $this->options as $option ) {
			delete_option( $option );
		}
		parent::tear_down();
	}

	public function test_typed_reads_writes_autoload_policy_and_external_options_api_coherence(): void {
		global $wpdb;

		$repository = new Settings_Repository();
		$repository->update( 'pwseo_repository_old', '11', 'absint' );
		$repository->update( 'pwseo_audiences', array( 'one' ) );

		self::assertSame( 11, $repository->int( 'pwseo_repository_old' ) );
		self::assertSame( array( 'one' ), $repository->array( 'pwseo_audiences' ) );

		$is_autoloaded = static function ( string $name ) use ( $wpdb ): bool {
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) );

			return in_array( $value, wp_autoload_values_to_autoload(), true );
		};
		self::assertTrue( $is_autoloaded( 'pwseo_repository_old' ) );
		self::assertFalse( $is_autoloaded( 'pwseo_audiences' ) );

		// External Options API writes and deletes are visible immediately on reads.
		update_option( 'pwseo_repository_old', 'after', false );
		self::assertSame( 'after', $repository->string( 'pwseo_repository_old' ) );

		delete_option( 'pwseo_repository_old' );
		self::assertSame( 'missing', $repository->string( 'pwseo_repository_old', 'missing' ) );
	}

	public function test_prime_and_repeated_reads_stay_within_query_budget(): void {
		global $wpdb;
		add_option( 'pwseo_audiences', array( 'one' ), '', false );
		add_option( 'pwseo_locations', array( 'two' ), '', false );
		wp_cache_flush();

		$repository = new Settings_Repository();
		$before     = $wpdb->num_queries;
		$repository->prime( array( 'pwseo_audiences', 'pwseo_locations' ) );
		$after_prime = $wpdb->num_queries;
		$repository->array( 'pwseo_audiences' );
		$repository->array( 'pwseo_locations' );

		self::assertLessThanOrEqual( 2, $after_prime - $before );
		self::assertSame( $after_prime, $wpdb->num_queries );
	}

	public function test_delete_if_value_evicts_wp_option_cache_after_direct_sql_delete(): void {
		$option = 'pwseo_repository_old';
		add_option( $option, 'lock-token', '', false );

		// Warm WP's per-request options cache.
		self::assertSame( 'lock-token', get_option( $option ) );

		$repository = Settings_Repository::shared();

		// Mismatched observed value must keep the option and leave cache coherent.
		self::assertFalse( $repository->delete_if_value( $option, 'wrong-token' ) );
		self::assertSame( 'lock-token', get_option( $option ) );

		// Matching observed value deletes row and evicts object cache immediately.
		self::assertTrue( $repository->delete_if_value( $option, 'lock-token' ) );
		$missing = new stdClass();
		self::assertSame( $missing, get_option( $option, $missing ) );
	}

	public function test_prime_distinguishes_stored_false_from_missing_options(): void {
		$stored_false = 'pwseo_repository_old';
		$missing_key  = 'pwseo_repository_missing';
		add_option( $stored_false, false, '', false );
		delete_option( $missing_key );
		wp_cache_flush();

		$repository = new Settings_Repository();
		$repository->prime( array( $stored_false, $missing_key ) );

		// WordPress stores boolean false as empty string ''; missing option returns default sentinel.
		self::assertSame( '', $repository->get( $stored_false, 'missing-sentinel' ) );
		self::assertFalse( $repository->bool( $stored_false, true ) );
		self::assertSame( 'missing-sentinel', $repository->get( $missing_key, 'missing-sentinel' ) );
	}

	public function test_shared_repository_returns_singleton_instance(): void {
		$shared = Settings_Repository::shared();
		self::assertSame( $shared, Settings_Repository::shared() );
	}
}
