<?php
/**
 * Settings repository WordPress integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Options\Settings_Autoload_Migration;
use PressWOW\SEO\Options\Settings_Repository;

final class SettingsRepositoryIntegrationTest extends WP_UnitTestCase {

	/** @var array<int, string> */
	private array $options = array(
		'pwseo_repository_old',
		'pwseo_repository_missing',
		'pwseo_schema_org_name_en',
		'pwseo_schema_org_name_de',
		'pwseo_audiences',
		'pwseo_disabled_feed_families',
		'pwseo_locations',
		'pwseo_route_manifest',
		Settings_Autoload_Migration::VERSION_OPTION,
	);

	public function tear_down(): void {
		foreach ( $this->options as $option ) {
			delete_option( $option );
		}
		parent::tear_down();
	}

	public function test_old_values_multilingual_values_and_write_invalidation(): void {
		add_option( 'pwseo_repository_old', '9', '', false );
		add_option( 'pwseo_schema_org_name_en', 'English', '', false );
		add_option( 'pwseo_schema_org_name_de', 'Deutsch', '', false );
		$repository = new Settings_Repository();

		self::assertSame( 9, $repository->int( 'pwseo_repository_old' ) );
		self::assertSame( 'English', $repository->string( Settings_Repository::language_name( 'pwseo_schema_org_name', 'en' ) ) );
		self::assertSame( 'Deutsch', $repository->string( Settings_Repository::language_name( 'pwseo_schema_org_name', 'de' ) ) );

		$repository->update( 'pwseo_repository_old', '11', 'absint', false );
		self::assertSame( 11, $repository->int( 'pwseo_repository_old' ) );
		self::assertSame( 11, get_option( 'pwseo_repository_old' ) );
	}

	public function test_external_options_api_writes_refresh_registered_repository(): void {
		add_option( 'pwseo_repository_old', 'before', '', false );
		$repository = new Settings_Repository();
		$repository->register_hooks();
		self::assertSame( 'before', $repository->string( 'pwseo_repository_old' ) );

		update_option( 'pwseo_repository_old', 'after', false );
		self::assertSame( 'after', $repository->string( 'pwseo_repository_old' ) );

		delete_option( 'pwseo_repository_old' );
		self::assertSame( 'missing', $repository->string( 'pwseo_repository_old', 'missing' ) );
	}

	public function test_typed_array_reads_refresh_after_external_feed_settings_writes(): void {
		add_option( 'pwseo_disabled_feed_families', array( 'search' ), '', false );
		$repository = new Settings_Repository();
		$repository->register_hooks();

		self::assertSame( array( 'search' ), $repository->array( 'pwseo_disabled_feed_families' ) );

		update_option( 'pwseo_disabled_feed_families', array( 'general', 'search' ), false );
		self::assertSame( array( 'general', 'search' ), $repository->array( 'pwseo_disabled_feed_families' ) );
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

	public function test_autoload_migration_changes_metadata_without_values(): void {
		global $wpdb;
		add_option( 'pwseo_audiences', array( 'keep' ), '', true );
		add_option( 'pwseo_repository_old', 'hot', '', false );

		( new Settings_Autoload_Migration() )->migrate();

		self::assertSame( array( 'keep' ), get_option( 'pwseo_audiences' ) );
		self::assertSame( 'hot', get_option( 'pwseo_repository_old' ) );
		$autoload = static function ( string $name ) use ( $wpdb ): bool {
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) );

			return in_array( $value, wp_autoload_values_to_autoload(), true );
		};
		self::assertFalse( $autoload( 'pwseo_audiences' ) );
		self::assertTrue( $autoload( 'pwseo_repository_old' ) );
		self::assertFalse( $autoload( Settings_Autoload_Migration::VERSION_OPTION ) );
		self::assertSame( Settings_Autoload_Migration::VERSION, (int) get_option( Settings_Autoload_Migration::VERSION_OPTION ) );
		self::assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", 'pwseo_audiences' ) ) );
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

	public function test_shared_repository_skips_dead_memo_hooks(): void {
		$shared = Settings_Repository::shared();
		$shared->register_hooks();

		self::assertFalse( has_action( 'added_option', array( $shared, 'handle_added_option' ) ) );
		self::assertFalse( has_action( 'updated_option', array( $shared, 'handle_updated_option' ) ) );
		self::assertFalse( has_action( 'deleted_option', array( $shared, 'handle_deleted_option' ) ) );
	}
}
