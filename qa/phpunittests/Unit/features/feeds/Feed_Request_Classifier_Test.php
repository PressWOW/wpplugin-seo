<?php
/**
 * Feed request classifier tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Tests\Unit\Features\Feeds;

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Features\Feeds\Feed_Request_Classifier;
use PressWOW\SEO\Features\Feeds\Feed_Request_Context;

final class Feed_Request_Classifier_Test extends TestCase {

	/**
	 * @dataProvider context_provider
	 *
	 * @param array<int, string> $expected Expected feed family IDs.
	 */
	public function test_classifies_feed_requests( Feed_Request_Context $context, array $expected ): void {
		self::assertSame( $expected, ( new Feed_Request_Classifier() )->classify( $context ) );
	}

	/** @return array<string, array{Feed_Request_Context, array<int, string>}> */
	public function context_provider(): array {
		return array(
			'non-feed ignored'         => array( new Feed_Request_Context( is_author: true ), array() ),
			'singular comment feed'    => array(
				new Feed_Request_Context( is_feed: true, is_comment_feed: true, is_singular: true, taxonomy: 'category', post_type: 'post' ),
				array( 'post_comments' ),
			),
			'non-singular comment'     => array(
				new Feed_Request_Context( is_feed: true, is_comment_feed: true, taxonomy: 'press-topic', post_type: 'press-release' ),
				array( 'global_comments', 'taxonomy__press-topic', 'post_type__press-release' ),
			),
			'legacy comments feed'     => array(
				new Feed_Request_Context( is_feed: true, is_legacy_comments: true, taxonomy: 'category' ),
				array( 'global_comments' ),
			),
			'all contextual families'  => array(
				new Feed_Request_Context( is_feed: true, taxonomy: 'topic', post_type: 'press-release', is_author: true, is_search: true, is_date: true ),
				array( 'taxonomy__topic', 'post_type__press-release', 'author', 'search', 'date' ),
			),
			'unmatched falls back'     => array( new Feed_Request_Context( is_feed: true ), array( 'general' ) ),
		);
	}
}
