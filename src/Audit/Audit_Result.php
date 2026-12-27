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

	/**
	 * Status constants.
	 */
	public const STATUS_GREEN   = 'green';
	public const STATUS_YELLOW  = 'yellow';
	public const STATUS_RED     = 'red';
	public const STATUS_HIDDEN  = 'hidden';
	public const STATUS_RUNNING = 'running';

	/**
	 * Constructor.
	 *
	 * @param string $status One of green, yellow, red, hidden, running.
	 * @param string $html   HTML output with details.
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $html,
	) {}

	/**
	 * Get the numeric score for this result.
	 *
	 * Hidden and running statuses do not contribute to the score.
	 *
	 * @return int|null 100 for green, 50 for yellow, 0 for red, null for hidden/running.
	 */
	public function get_score(): ?int {
		return match ( $this->status ) {
			self::STATUS_GREEN  => 100,
			self::STATUS_YELLOW => 50,
			self::STATUS_RED    => 0,
			default             => null,
		};
	}

	/**
	 * Convert to array for JSON response.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'status' => $this->status,
			'html'   => $this->html,
			'score'  => $this->get_score(),
		);
	}
}
