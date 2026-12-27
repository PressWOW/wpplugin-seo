<?php
/**
 * Feed request context.
 *
 * @package PressWOW\SEO
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\Feeds;

/**
 * Immutable request facts used to classify a feed.
 */
final readonly class Feed_Request_Context {

	public function __construct(
		public bool $is_feed = false,
		public bool $is_comment_feed = false,
		public bool $is_singular = false,
		public bool $is_legacy_comments = false,
		public ?string $taxonomy = null,
		public ?string $post_type = null,
		public bool $is_author = false,
		public bool $is_search = false,
		public bool $is_date = false
	) {}
}
