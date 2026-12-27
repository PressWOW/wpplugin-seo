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
 * Owns reads and writes for the existing pwseo_* option families.
 */
final class Settings_Repository {

	private static ?self $shared = null;

	/** @var array<string, mixed> */
	private array $memo = array();

	/** @var array<string, true> */
	private array $loaded = array();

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

	private bool $memoize;

	/**
	 * @param callable(string, mixed): mixed|null                         $reader       Single option reader.
	 * @param callable(array<int, string>): array<string, mixed>|null     $batch_reader Batch option reader.
	 * @param callable(string, mixed, bool): bool|null                    $writer       Option writer.
	 * @param callable(string): bool|null                                 $deleter      Option deleter.
	 * @param callable(string, mixed, bool): bool|null                     $adder        Atomic option creator.
	 * @param bool                                                        $memoize      Keep a repository-local request memo.
	 */
	public function __construct(
		?callable $reader = null,
		?callable $batch_reader = null,
		?callable $writer = null,
		?callable $deleter = null,
		?callable $adder = null,
		bool $memoize = true
	) {
		$this->reader       = $reader ?? static fn ( string $name, mixed $default_value ): mixed => get_option( $name, $default_value );
		$this->batch_reader = $batch_reader;
		$this->writer       = $writer ?? static fn ( string $name, mixed $value, bool $autoload ): bool => update_option( $name, $value, $autoload );
		$this->deleter      = $deleter ?? static fn ( string $name ): bool => delete_option( $name );
		$this->adder        = $adder ?? static fn ( string $name, mixed $value, bool $autoload ): bool => add_option( $name, $value, '', $autoload );
		$this->memoize      = $memoize;
	}

	/**
	 * Return the request-wide repository used by legacy constructor-free consumers.
	 */
	public static function shared(): self {
		if ( null === self::$shared ) {
			self::$shared = new self( memoize: false );
		}

		return self::$shared;
	}

	/**
	 * Keep the request memo coherent when WordPress or an integration writes.
	 */
	public function register_hooks(): void {
		if ( ! $this->memoize ) {
			return;
		}

		add_action( 'added_option', array( $this, 'handle_added_option' ), 10, 2 );
		add_action( 'updated_option', array( $this, 'handle_updated_option' ), 10, 3 );
		add_action( 'deleted_option', array( $this, 'handle_deleted_option' ) );
	}

	/**
	 * Read one setting with request-level memoization.
	 */
	public function get( string $name, mixed $default_value = null ): mixed {
		$this->assert_name( $name );
		if ( ! $this->memoize ) {
			$missing = new \stdClass();
			$value   = ( $this->reader )( $name, $missing );

			return $missing === $value ? $default_value : $value;
		}

		if ( ! isset( $this->loaded[ $name ] ) ) {
			$missing               = new \stdClass();
			$value                 = ( $this->reader )( $name, $missing );
			$this->memo[ $name ]   = $missing === $value ? null : $value;
			$this->loaded[ $name ] = true;
		}

		return null === $this->memo[ $name ] ? $default_value : $this->memo[ $name ];
	}

	/**
	 * Prime known settings in one Options API batch.
	 *
	 * @param array<int, string> $names Option names.
	 */
	public function prime( array $names ): void {
		$names = array_values( array_unique( $names ) );
		if ( ! $this->memoize ) {
			foreach ( $names as $name ) {
				$this->assert_name( $name );
			}
			if ( array() === $names ) {
				return;
			}
			if ( null !== $this->batch_reader ) {
				( $this->batch_reader )( $names );
			} elseif ( function_exists( 'wp_prime_option_caches' ) ) {
				wp_prime_option_caches( $names );
			}

			return;
		}
		$names = array_values(
			array_filter(
				$names,
				function ( string $name ): bool {
					$this->assert_name( $name );

					return ! isset( $this->loaded[ $name ] );
				}
			)
		);

		if ( array() === $names ) {
			return;
		}

		if ( null !== $this->batch_reader ) {
			$values = ( $this->batch_reader )( $names );
			foreach ( $names as $name ) {
				$this->memo[ $name ]   = is_array( $values ) && array_key_exists( $name, $values ) ? $values[ $name ] : null;
				$this->loaded[ $name ] = true;
			}

			return;
		}

		if ( function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( $names );
		}
		$missing = new \stdClass();
		foreach ( $names as $name ) {
			$value                 = ( $this->reader )( $name, $missing );
			$this->memo[ $name ]   = $missing === $value ? null : $value;
			$this->loaded[ $name ] = true;
		}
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
		if ( 1 === $value || '1' === $value || 'yes' === $value || 'on' === $value || 'true' === $value ) {
			return true;
		}
		if ( 0 === $value || '0' === $value || 'no' === $value || 'off' === $value || 'false' === $value || '' === $value ) {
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

	/**
	 * Sanitize and write a setting, then refresh the local memo.
	 *
	 * @param callable(mixed): mixed|null $sanitizer Value sanitizer.
	 */
	public function update( string $name, mixed $value, ?callable $sanitizer = null, ?bool $autoload = null ): bool {
		$this->assert_name( $name );
		$value    = null === $sanitizer ? $value : $sanitizer( $value );
		$autoload = $autoload ?? Settings_Autoload_Migration::should_autoload( $name );
		$updated  = ( $this->writer )( $name, $value, $autoload );
		if ( ! $this->memoize ) {
			return $updated;
		}

		if ( $updated ) {
			$this->memo[ $name ]   = $value;
			$this->loaded[ $name ] = true;
		} else {
			unset( $this->memo[ $name ], $this->loaded[ $name ] );
			$missing = new \stdClass();
			$stored  = ( $this->reader )( $name, $missing );
			if ( $missing !== $stored && $stored === $value ) {
				$this->memo[ $name ]   = $value;
				$this->loaded[ $name ] = true;
			}
		}

		return $updated;
	}

	/**
	 * Merge an array update over existing storage so unknown future keys survive.
	 *
	 * @param array<string, mixed>                   $values    Submitted known values.
	 * @param callable(array<string, mixed>): array<string, mixed> $sanitizer Array sanitizer.
	 */
	public function update_array( string $name, array $values, callable $sanitizer, ?bool $autoload = null ): bool {
		$stored    = $this->array( $name );
		$sanitized = $sanitizer( $values );

		return $this->update( $name, array_merge( $stored, $sanitized ), null, $autoload );
	}

	public function delete( string $name ): bool {
		$this->assert_name( $name );
		$deleted = ( $this->deleter )( $name );
		if ( $this->memoize ) {
			unset( $this->memo[ $name ], $this->loaded[ $name ] );
		}

		return $deleted;
	}

	/**
	 * Atomically create a setting or job-state option.
	 */
	public function add( string $name, mixed $value, ?bool $autoload = null ): bool {
		$this->assert_name( $name );
		$autoload = $autoload ?? Settings_Autoload_Migration::should_autoload( $name );
		$added    = ( $this->adder )( $name, $value, $autoload );
		if ( $added && $this->memoize ) {
			$this->memo[ $name ]   = $value;
			$this->loaded[ $name ] = true;
		}

		return $added;
	}

	/**
	 * Delete job state only when its serialized value still matches.
	 */
	public function delete_if_value( string $name, mixed $observed_value ): bool {
		$this->assert_name( $name );
		global $wpdb;
		$deleted = 1 === $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$name,
				maybe_serialize( $observed_value )
			)
		);
		$this->evict_wp_option_cache( $name, $deleted );
		$this->invalidate( $name );

		return $deleted;
	}

	/**
	 * Evict WordPress option object-cache entries after a direct DELETE query.
	 */
	private function evict_wp_option_cache( string $name, bool $deleted ): void {
		if ( ! function_exists( 'wp_cache_delete' ) || ! function_exists( 'wp_cache_get' ) || ! function_exists( 'wp_cache_set' ) ) {
			return;
		}

		wp_cache_delete( $name, 'options' );

		$alloptions = wp_cache_get( 'alloptions', 'options' );
		if ( is_array( $alloptions ) && isset( $alloptions[ $name ] ) ) {
			unset( $alloptions[ $name ] );
			wp_cache_set( 'alloptions', $alloptions, 'options' );
		}

		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( $deleted ) {
			if ( ! is_array( $notoptions ) ) {
				$notoptions = array();
			}
			$notoptions[ $name ] = true;
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		} elseif ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
			unset( $notoptions[ $name ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
	}

	public function invalidate( ?string $name = null ): void {
		if ( null === $name ) {
			$this->memo   = array();
			$this->loaded = array();
			return;
		}

		$this->assert_name( $name );
		unset( $this->memo[ $name ], $this->loaded[ $name ] );
	}

	public function handle_added_option( mixed $name, mixed $value ): void {
		if ( $this->memoize && is_string( $name ) && $this->is_owned_name( $name ) ) {
			$this->memo[ $name ]   = $value;
			$this->loaded[ $name ] = true;
		}
	}

	public function handle_updated_option( mixed $name, mixed $old_value, mixed $value ): void {
		unset( $old_value );
		$this->handle_added_option( $name, $value );
	}

	public function handle_deleted_option( mixed $name ): void {
		if ( $this->memoize && is_string( $name ) && $this->is_owned_name( $name ) ) {
			unset( $this->memo[ $name ], $this->loaded[ $name ] );
		}
	}

	public static function language_name( string $base, string $language ): string {
		$base     = self::sanitize_fragment( $base );
		$language = self::sanitize_fragment( $language );
		if ( ! str_starts_with( $base, 'pwseo_' ) ) {
			throw new InvalidArgumentException( 'SEO setting name bases must use the pwseo_ prefix.' );
		}

		return $base . '_' . $language;
	}

	public static function post_type_name( string $base, string $post_type ): string {
		$base      = self::sanitize_fragment( $base );
		$post_type = self::sanitize_fragment( $post_type );
		if ( ! str_starts_with( $base, 'pwseo_' ) ) {
			throw new InvalidArgumentException( 'SEO setting name bases must use the pwseo_ prefix.' );
		}

		return $base . '_' . $post_type;
	}

	private function assert_name( string $name ): void {
		if ( ! $this->is_owned_name( $name ) ) {
			throw new InvalidArgumentException( 'SEO setting names must use the pwseo_ prefix.' );
		}
	}

	private function is_owned_name( string $name ): bool {
		return 1 === preg_match( '/^pwseo_[A-Za-z0-9_-]+$/D', $name );
	}

	private static function sanitize_fragment( string $fragment ): string {
		if ( '' === $fragment || 1 !== preg_match( '/^[A-Za-z0-9_-]+$/D', $fragment ) ) {
			throw new InvalidArgumentException( 'SEO setting name fragments may contain only letters, numbers, hyphens, and underscores.' );
		}

		return $fragment;
	}
}
