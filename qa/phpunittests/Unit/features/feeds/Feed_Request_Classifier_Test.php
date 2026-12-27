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

	private Feed_Request_Classifier $classifier;

	protected function setUp(): void {
		parent::setUp();

		$this->classifier = new Feed_Request_Classifier();
	}

	public function test_ignores_non_feed_requests(): void {
		self::assertSame( array(), $this->classifier->classify( new Feed_Request_Context( is_author: true ) ) );
	}

	public function test_classifies_singular_comment_feeds_only_as_post_comments(): void {
		self::assertSame(
			array( 'post_comments' ),
			$this->classifier->classify(
				new Feed_Request_Context(
					is_feed: true,
					is_comment_feed: true,
					is_singular: true,
					taxonomy: 'category',
					post_type: 'post'
				)
			)
		);
	}

	public function test_classifies_non_singular_comment_feeds_with_context(): void {
		self::assertSame(
			array( 'global_comments', 'taxonomy__press-topic', 'post_type__press-release' ),
			$this->classifier->classify(
				new Feed_Request_Context(
					is_feed: true,
					is_comment_feed: true,
					taxonomy: 'press-topic',
					post_type: 'press-release'
				)
			)
		);
	}

	public function test_maps_legacy_comment_feeds_to_global_comments(): void {
		self::assertSame(
			array( 'global_comments' ),
			$this->classifier->classify(
				new Feed_Request_Context(
					is_feed: true,
					is_legacy_comments: true,
					taxonomy: 'category'
				)
			)
		);
	}

	public function test_classifies_all_non_comment_contextual_families_once(): void {
		self::assertSame(
			array( 'taxonomy__topic', 'post_type__press-release', 'author', 'search', 'date' ),
			$this->classifier->classify(
				new Feed_Request_Context(
					is_feed: true,
					taxonomy: 'topic',
					post_type: 'press-release',
					is_author: true,
					is_search: true,
					is_date: true
				)
			)
		);
	}

	public function test_classifies_unmatched_feed_as_general(): void {
		self::assertSame( array( 'general' ), $this->classifier->classify( new Feed_Request_Context( is_feed: true ) ) );
	}

	public function test_context_is_readonly(): void {
		$context = new Feed_Request_Context( is_feed: true, post_type: 'press-release' );

		self::assertTrue( $context->is_feed );
		self::assertSame( 'press-release', $context->post_type );
	}
}
