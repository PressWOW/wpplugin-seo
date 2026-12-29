<?php
/**
 * Feed Audit runner.
 *
 * @package PressWOW\SEO\Feed_Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit;

use PressWOW\SEO\Audit\Abstract_Audit_Runner;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Orchestrates Feed Audit checks via AJAX.
 */
class Feed_Audit_Runner extends Abstract_Audit_Runner {

	protected const AJAX_PREFIX      = 'pwseo_feed_audit';
	protected const TRANSIENT_PREFIX = 'pwseo_feed_audit_';

	protected function runner_messages(): array {
		return array(
			'invalid_url' => __( 'Please provide a valid feed URL.', 'presswow-seo' ),
			/* translators: %s: error message */
			'fetch_error' => __( 'Could not fetch feed: %s', 'presswow-seo' ),
		);
	}

	/**
	 * @return array<string, Audit_Check_Interface>
	 */
	protected function build_checks(): array {
		$instances = array_merge(
			Checks\Delivery_Check::all(),
			Checks\Feed_Details_Check::all(),
			Checks\Feed_Items_Check::all(),
			Checks\Item_Html_Check::all()
		);

		$checks = array();
		foreach ( $instances as $check ) {
			$checks[ $check->get_id() ] = $check;
		}
		return $checks;
	}

	protected function build_init_response_data( string $url, array $fetch_result, Url_Fetcher $fetcher, string $session_id ): array {
		$feed                                    = ( new Feed_Parser() )->parse( $fetch_result['body'], $url );
		$this->init_extra_session['parsed_feed'] = $feed;

		$data           = parent::build_init_response_data( $url, $fetch_result, $fetcher, $session_id );
		$data['checks'] = array_merge( $data['checks'], $this->build_item_checks( $feed ) );

		return $data;
	}

	protected function is_valid_check_id( string $check_id ): bool {
		return 1 === preg_match( '/^feed-item-(\d+)$/', $check_id ) || parent::is_valid_check_id( $check_id );
	}

	protected function execute_check( string $check_id, Url_Fetcher $fetcher, string $url ): array {
		$parsed_feed = is_array( $this->current_session_payload['extra']['parsed_feed'] ?? null )
		? $this->current_session_payload['extra']['parsed_feed']
		: null;

		if ( 1 === preg_match( '/^feed-item-(\d+)$/', $check_id, $matches ) ) {
			$item_check = new Checks\Item_Details_Check();
			if ( null !== $parsed_feed ) {
				$item_check->set_parsed_feed( $url, $parsed_feed );
			}

			return array(
				'category' => 'linked-articles',
				'name'     => __( 'Linked Article', 'presswow-seo' ),
				'result'   => $item_check->run_item( $fetcher, $url, max( 0, absint( $matches[1] ) - 1 ) ),
			);
		}

		$check = $this->get_checks()[ $check_id ];
		if ( null !== $parsed_feed && $check instanceof Checks\Abstract_Feed_Check ) {
			$check->set_parsed_feed( $url, $parsed_feed );
		}

		return array(
			'category' => $check->get_category(),
			'name'     => $check->get_name(),
			'result'   => $check->run( $fetcher, $url ),
		);
	}

	/**
	 * @param array<string, mixed> $feed Parsed feed structure.
	 * @return array<int, array<string, string>>
	 */
	private function build_item_checks( array $feed ): array {
		$checks = array();
		$items  = is_array( $feed['items'] ?? null ) ? array_slice( $feed['items'], 0, 50 ) : array();

		foreach ( $items as $index => $item ) {
			$title = trim( (string) ( $item['title'] ?? '' ) );
			$parts = array_filter(
				array( trim( (string) ( $item['date'] ?? '' ) ), trim( (string) ( $item['link'] ?? '' ) ) ),
				static fn( string $part ): bool => '' !== $part
			);

			$checks[] = array(
				'id'          => 'feed-item-' . (string) ( $index + 1 ),
				'category'    => 'linked-articles',
				/* translators: %d: one-based feed item number. */
				'name'        => '' !== $title ? $title : sprintf( __( 'Feed item %d', 'presswow-seo' ), $index + 1 ),
				'description' => implode( ' | ', $parts ),
			);
		}

		return $checks;
	}
}
