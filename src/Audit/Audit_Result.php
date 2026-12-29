<?php
/**
 * Audit result value object.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

/**
 * Immutable result of a single audit check.
 */
final class Audit_Result {

	public const STATUS_GREEN   = 'green';
	public const STATUS_YELLOW  = 'yellow';
	public const STATUS_RED     = 'red';
	public const STATUS_HIDDEN  = 'hidden';
	public const STATUS_RUNNING = 'running';

	private const SEVERITY = array(
		self::STATUS_GREEN  => 0,
		self::STATUS_YELLOW => 1,
		self::STATUS_RED    => 2,
	);

	public function __construct(
		public readonly string $status,
		public readonly string $html,
	) {}

	public static function worst( string ...$statuses ): string {
		$worst        = self::STATUS_GREEN;
		$worst_weight = 0;

		foreach ( $statuses as $status ) {
			$weight = self::SEVERITY[ $status ] ?? 0;
			if ( $weight > $worst_weight ) {
				$worst        = $status;
				$worst_weight = $weight;
			}
		}

		return $worst;
	}

	public static function from_counts( int $errors, int $warnings ): string {
		return $errors > 0 ? self::STATUS_RED : ( $warnings > 0 ? self::STATUS_YELLOW : self::STATUS_GREEN );
	}

	public function get_score(): ?int {
		return match ( $this->status ) {
			self::STATUS_GREEN  => 100,
			self::STATUS_YELLOW => 50,
			self::STATUS_RED    => 0,
			default             => null,
		};
	}

	/**
	 * @return array{status: string, html: string, score: int|null}
	 */
	public function to_array(): array {
		return array(
			'status' => $this->status,
			'html'   => $this->html,
			'score'  => $this->get_score(),
		);
	}
}
