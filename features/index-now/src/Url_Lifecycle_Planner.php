<?php
/**
 * Plans IndexNow URL lifecycle events.
 *
 * @package PressWOW\SEO
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\IndexNow;

/**
 * Converts post lifecycle changes into ordered IndexNow URL events.
 */
final class Url_Lifecycle_Planner {

	/** @var string Published event name. */
	public const EVENT_PUBLISHED = 'published';

	/** @var string Updated event name. */
	public const EVENT_UPDATED = 'updated';

	/** @var string Permalink-added event name. */
	public const EVENT_PERMALINK_ADDED = 'permalink_added';

	/** @var string Removed event name. */
	public const EVENT_REMOVED = 'removed';

	/**
	 * Plans the events caused by a post status transition.
	 *
	 * @param string $new_status New post status.
	 * @param string $old_status Previous post status.
	 * @param string $before_url Previous post URL.
	 * @param string $after_url Current post URL.
	 * @return array<int, array{url: string, event: string}> Ordered lifecycle events.
	 */
	public function plan_transition( string $new_status, string $old_status, string $before_url, string $after_url ): array {
		$records = array();

		if ( 'publish' === $new_status && 'publish' !== $old_status ) {
			$records[] = $this->record( $after_url, self::EVENT_PUBLISHED );
		} elseif ( 'publish' === $old_status && 'publish' !== $new_status ) {
			$records[] = $this->record( $before_url, self::EVENT_REMOVED );
		}

		return $this->normalize( $records );
	}

	/**
	 * Plans the events caused by an update to an already published post.
	 *
	 * @param string $before_status Previous post status.
	 * @param string $after_status Current post status.
	 * @param string $before_url Previous post URL.
	 * @param string $after_url Current post URL.
	 * @return array<int, array{url: string, event: string}> Ordered lifecycle events.
	 */
	public function plan_update( string $before_status, string $after_status, string $before_url, string $after_url ): array {
		if ( 'publish' !== $before_status || 'publish' !== $after_status ) {
			return array();
		}

		$records = array();

		if ( $before_url === $after_url ) {
			$records[] = $this->record( $after_url, self::EVENT_UPDATED );
		} else {
			$records[] = $this->record( $before_url, self::EVENT_REMOVED );
			$records[] = $this->record( $after_url, self::EVENT_PERMALINK_ADDED );
		}

		return $this->normalize( $records );
	}

	/**
	 * Plans the event caused by deleting a published post.
	 *
	 * @param string $status Post status at deletion.
	 * @param string $url Post URL.
	 * @return array<int, array{url: string, event: string}> Ordered lifecycle events.
	 */
	public function plan_deletion( string $status, string $url ): array {
		if ( 'publish' !== $status ) {
			return array();
		}

		return $this->normalize( array( $this->record( $url, self::EVENT_REMOVED ) ) );
	}

	/**
	 * Creates a lifecycle event record.
	 *
	 * @param string $url URL associated with the event.
	 * @param string $event Event name.
	 * @return array{url: string, event: string} Lifecycle event record.
	 */
	private function record( string $url, string $event ): array {
		return array(
			'url'   => $url,
			'event' => $event,
		);
	}

	/**
	 * Removes empty URLs and duplicate event records while preserving order.
	 *
	 * @param array<int, array{url: string, event: string}> $records Candidate records.
	 * @return array<int, array{url: string, event: string}> Normalized records.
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
