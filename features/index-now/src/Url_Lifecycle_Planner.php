<?php
/**
 * Plans IndexNow URL lifecycle events.
 *
 * @package PressWOW\SEO\Features\IndexNow
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\IndexNow;

/**
 * Converts post lifecycle changes into ordered IndexNow URL events.
 */
final class Url_Lifecycle_Planner {

	public const EVENT_PUBLISHED = 'published';

	public const EVENT_UPDATED = 'updated';

	public const EVENT_PERMALINK_ADDED = 'permalink_added';

	public const EVENT_REMOVED = 'removed';

	/**
	 * @return array<int, array{url: string, event: string}>
	 */
	public function plan_transition( string $new_status, string $old_status, string $before_url, string $after_url ): array {
		if ( 'publish' === $new_status && 'publish' !== $old_status ) {
			return $this->normalize(
				array(
					array(
						'url'   => $after_url,
						'event' => self::EVENT_PUBLISHED,
					),
				)
			);
		}

		if ( 'publish' === $old_status && 'publish' !== $new_status ) {
			return $this->normalize(
				array(
					array(
						'url'   => $before_url,
						'event' => self::EVENT_REMOVED,
					),
				)
			);
		}

		return array();
	}

	/**
	 * @return array<int, array{url: string, event: string}>
	 */
	public function plan_update( string $before_status, string $after_status, string $before_url, string $after_url ): array {
		if ( 'publish' !== $before_status || 'publish' !== $after_status ) {
			return array();
		}

		if ( $before_url === $after_url ) {
			return $this->normalize(
				array(
					array(
						'url'   => $after_url,
						'event' => self::EVENT_UPDATED,
					),
				)
			);
		}

		return $this->normalize(
			array(
				array(
					'url'   => $before_url,
					'event' => self::EVENT_REMOVED,
				),
				array(
					'url'   => $after_url,
					'event' => self::EVENT_PERMALINK_ADDED,
				),
			)
		);
	}

	/**
	 * @return array<int, array{url: string, event: string}>
	 */
	public function plan_deletion( string $status, string $url ): array {
		return 'publish' === $status
		? $this->normalize(
			array(
				array(
					'url'   => $url,
					'event' => self::EVENT_REMOVED,
				),
			)
		)
		: array();
	}

	/**
	 * Remove empty URLs and duplicate event records while preserving order.
	 *
	 * @param array<int, array{url: string, event: string}> $records Candidate records.
	 * @return array<int, array{url: string, event: string}>
	 */
	private function normalize( array $records ): array {
		$normalized = array();
		$seen       = array();

		foreach ( $records as $record ) {
			if ( '' === $record['url'] ) {
				continue;
			}

			$key = $record['event'] . "\0" . $record['url'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ] = true;
			$normalized[] = $record;
		}

		return $normalized;
	}
}
