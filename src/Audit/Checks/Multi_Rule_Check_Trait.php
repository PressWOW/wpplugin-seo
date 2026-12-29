<?php
/**
 * Reusable boilerplate for multi-rule audit check classes.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Eliminates duplicated __construct, all, get_id, get_name, get_description, and run wiring.
 */
trait Multi_Rule_Check_Trait {

	/** @var array<class-string, array<string, array{name: string, description: string}>> */
	private static array $defs_cache = array();

	private readonly string $rule_id;

	/**
	 * @return array<string, array{name: string, description: string}|array{0: string, 1: string}>
	 */
	abstract protected static function rule_definitions(): array;

	abstract protected function run_rule( string $rule_id, Url_Fetcher $fetcher, string $url ): Audit_Result;

	/** @return array<string, array{name: string, description: string}> */
	private static function resolved_rule_definitions(): array {
		if ( ! isset( self::$defs_cache[ static::class ] ) ) {
			$normalized = array();
			foreach ( static::rule_definitions() as $id => $spec ) {
				$normalized[ $id ] = isset( $spec['name'] )
				? array(
					'name'        => (string) $spec['name'],
					'description' => (string) ( $spec['description'] ?? '' ),
				)
				: array(
					'name'        => (string) ( $spec[0] ?? '' ),
					'description' => (string) ( $spec[1] ?? '' ),
				);
			}
			self::$defs_cache[ static::class ] = $normalized;
		}

		return self::$defs_cache[ static::class ];
	}

	/**
	 * @throws \InvalidArgumentException When an unknown rule ID is passed.
	 */
	public function __construct( string $rule_id ) {
		if ( ! isset( self::resolved_rule_definitions()[ $rule_id ] ) ) {
			throw new \InvalidArgumentException( sprintf( 'Unknown check rule: %s', esc_html( $rule_id ) ) );
		}
		$this->rule_id = $rule_id;
	}

	/** @return array<int, static> */
	public static function all(): array {
		return array_map( static fn ( string $rule_id ): static => new static( $rule_id ), array_keys( self::resolved_rule_definitions() ) );
	}

	public function get_id(): string {
		return $this->rule_id;
	}

	public function get_name(): string {
		return self::resolved_rule_definitions()[ $this->rule_id ]['name'] ?? '';
	}

	public function get_description(): string {
		return self::resolved_rule_definitions()[ $this->rule_id ]['description'] ?? '';
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		return $this->run_rule( $this->rule_id, $fetcher, $url );
	}
}
