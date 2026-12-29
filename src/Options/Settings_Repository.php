<?php
/**
 * SEO settings persistence.
 *
 * @package PressWOW\SEO
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Options;

use InvalidArgumentException;

/**
 * Owns typed reads, writes, priming, and autoload policy for pwseo_* options.
 */
final class Settings_Repository {

	/** @var array<int, string> */
	private const COLD_MARKERS = array(
		'_api_key',
		'_verification_',
		'audiences',
		'locations',
		'llms_txt_content',
		'indexnow_google_',
		'indexnow_bing_',
	);

	private static ?self $shared       = null;
	private static ?\stdClass $missing = null;

	/** @var array<string, true> */
	private static array $valid_names = array();

	/** @var callable(string, mixed): mixed */
	private $reader;

	/** @var (callable(array<int, string>): array<string, mixed>)|null */
	private $batch_reader;

	/** @var callable(string, mixed, bool): bool */
	private $writer;

	/** @var callable(string): bool */
	private $deleter;

	/** @var callable(string, mixed, bool): bool */
	private $adder;

	/**
	 * @param (callable(string, mixed): mixed)|null                       $reader       Single option reader.
	 * @param (callable(array<int, string>): array<string, mixed>)|null   $batch_reader Batch option reader.
	 * @param (callable(string, mixed, bool): bool)|null                  $writer       Option writer.
	 * @param (callable(string): bool)|null                               $deleter      Option deleter.
	 * @param (callable(string, mixed, bool): bool)|null                  $adder        Atomic option creator.
	 */
	public function __construct(
		?callable $reader = null,
		?callable $batch_reader = null,
		?callable $writer = null,
		?callable $deleter = null,
		?callable $adder = null,
	) {
		$this->reader       = $reader ?? static fn ( string $name, mixed $default_value ): mixed => get_option( $name, $default_value );
		$this->batch_reader = $batch_reader;
		$this->writer       = $writer ?? static fn ( string $name, mixed $value, bool $autoload ): bool => update_option( $name, $value, $autoload );
		$this->deleter      = $deleter ?? static fn ( string $name ): bool => delete_option( $name );
		$this->adder        = $adder ?? static fn ( string $name, mixed $value, bool $autoload ): bool => add_option( $name, $value, '', $autoload );
	}

	public static function shared(): self {
		self::$shared ??= new self();

		return self::$shared;
	}

	public static function should_autoload( string $name ): bool {
		foreach ( self::COLD_MARKERS as $marker ) {
			if ( str_contains( $name, $marker ) ) {
				return false;
			}
		}

		return true;
	}

	public function get( string $name, mixed $default_value = null ): mixed {
		$this->assert_name( $name );
		self::$missing ??= new \stdClass();
		$value           = ( $this->reader )( $name, self::$missing );

		return self::$missing === $value ? $default_value : $value;
	}

	/**
	 * Prime known settings in one Options API batch.
	 *
	 * @param array<int, string> $names Option names.
	 */
	public function prime( array $names ): void {
		$names = array_values( array_unique( $names ) );
		foreach ( $names as $name ) {
			$this->assert_name( $name );
		}

		if ( array() === $names ) {
			return;
		}

		if ( null !== $this->batch_reader ) {
			( $this->batch_reader )( $names );
			return;
		}

		wp_prime_option_caches( $names );
	}

	public function string( string $name, string $default_value = '' ): string {
		$value = $this->get( $name, $default_value );

		return is_scalar( $value ) ? (string) $value : $default_value;
	}

	public function int( string $name, int $default_value = 0 ): int {
		$value = $this->get( $name, $default_value );

		return is_numeric( $value ) ? (int) $value : $default_value;
	}

	public function bool( string $name, bool $default_value = false ): bool {
		$value = $this->get( $name, $default_value );

		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( in_array( $value, array( 1, '1', 'yes', 'on', 'true' ), true ) ) {
			return true;
		}
		if ( in_array( $value, array( 0, '0', 'no', 'off', 'false', '' ), true ) ) {
			return false;
		}

		return $default_value;
	}

	/**
	 * @param array<mixed> $default_value Default value.
	 * @return array<mixed>
	 */
	public function array( string $name, array $default_value = array() ): array {
		$value = $this->get( $name, $default_value );

		return is_array( $value ) ? $value : $default_value;
	}

	/** @param (callable(mixed): mixed)|null $sanitizer Value sanitizer. */
	public function update( string $name, mixed $value, ?callable $sanitizer = null, ?bool $autoload = null ): bool {
		$this->assert_name( $name );
		$value = null === $sanitizer ? $value : $sanitizer( $value );

		return ( $this->writer )( $name, $value, $autoload ?? self::should_autoload( $name ) );
	}

	public function delete( string $name ): bool {
		$this->assert_name( $name );

		return ( $this->deleter )( $name );
	}

	public function add( string $name, mixed $value, ?bool $autoload = null ): bool {
		$this->assert_name( $name );

		return ( $this->adder )( $name, $value, $autoload ?? self::should_autoload( $name ) );
	}

	/** Delete job state only when its serialized value still matches. */
	public function delete_if_value( string $name, mixed $observed_value ): bool {
		$this->assert_name( $name );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-delete for lock state; object cache evicted immediately below.
		$deleted = 1 === $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$name,
				maybe_serialize( $observed_value )
			)
		);
		$this->evict_wp_option_cache( $name, $deleted );

		return $deleted;
	}

	private function evict_wp_option_cache( string $name, bool $deleted ): void {
		wp_cache_delete( $name, 'options' );

		$alloptions = wp_cache_get( 'alloptions', 'options' );
		if ( is_array( $alloptions ) && isset( $alloptions[ $name ] ) ) {
			unset( $alloptions[ $name ] );
			wp_cache_set( 'alloptions', $alloptions, 'options' );
		}

		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( $deleted ) {
			$notoptions          = is_array( $notoptions ) ? $notoptions : array();
			$notoptions[ $name ] = true;
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		} elseif ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
			unset( $notoptions[ $name ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
	}

	private function assert_name( string $name ): void {
		if ( isset( self::$valid_names[ $name ] ) ) {
			return;
		}

		if ( ! str_starts_with( $name, 'pwseo_' ) || 1 !== preg_match( '/^pwseo_[A-Za-z0-9_-]+$/D', $name ) ) {
			throw new InvalidArgumentException( 'SEO setting names must use the pwseo_ prefix.' );
		}

		self::$valid_names[ $name ] = true;
	}
}
