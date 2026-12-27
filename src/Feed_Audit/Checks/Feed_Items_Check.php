<?php
/**
 * Feed item summary audit checks.
 *
 * @package PressWOW\SEO\Feed_Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Evaluates feed freshness, item count, uniqueness, and content mode.
 */
final class Feed_Items_Check extends Abstract_Feed_Check implements Audit_Check_Interface {

	public const RULE_NEWEST_ITEM           = 'feed-newest-item';
	public const RULE_ITEM_COUNT            = 'feed-item-count';
	public const RULE_DUPLICATE_IDENTIFIERS = 'feed-duplicate-identifiers';
	public const RULE_DUPLICATE_LINKS       = 'feed-duplicate-links';
	public const RULE_CONTENT_MODE          = 'feed-content-mode';

	private const RULES = array(
		self::RULE_NEWEST_ITEM,
		self::RULE_ITEM_COUNT,
		self::RULE_DUPLICATE_IDENTIFIERS,
		self::RULE_DUPLICATE_LINKS,
		self::RULE_CONTENT_MODE,
	);

	/**
	 * Constructor.
	 *
	 * @param string $rule_id Feed-items check rule identifier.
	 * @throws \InvalidArgumentException When an unknown rule ID is passed.
	 */
	public function __construct(
		private readonly string $rule_id,
	) {
		if ( ! in_array( $rule_id, self::RULES, true ) ) {
			throw new \InvalidArgumentException( sprintf( 'Unknown feed-items check rule: %s', esc_html( $rule_id ) ) );
		}
	}

	/**
	 * Return all feed-items check instances in registration order.
	 *
	 * @return array<int, self>
	 */
	public static function all(): array {
		return array_map(
			static fn( string $rule_id ): self => new self( $rule_id ),
			self::RULES
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_id(): string {
		return $this->rule_id;
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_category(): string {
		return 'feed-items';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return match ( $this->rule_id ) {
			self::RULE_NEWEST_ITEM           => __( 'Newest Item', 'presswow-seo' ),
			self::RULE_ITEM_COUNT            => __( 'Item Count', 'presswow-seo' ),
			self::RULE_DUPLICATE_IDENTIFIERS => __( 'Duplicate Identifiers', 'presswow-seo' ),
			self::RULE_DUPLICATE_LINKS       => __( 'Duplicate Article URLs', 'presswow-seo' ),
			self::RULE_CONTENT_MODE          => __( 'Feed Content Mode', 'presswow-seo' ),
			default                          => '',
		};
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description(): string {
		return match ( $this->rule_id ) {
			self::RULE_NEWEST_ITEM           => __( 'Checks whether the newest item date suggests an active feed.', 'presswow-seo' ),
			self::RULE_ITEM_COUNT            => __( 'Checks whether the feed contains items.', 'presswow-seo' ),
			self::RULE_DUPLICATE_IDENTIFIERS => __( 'Checks whether GUID/id values are unique.', 'presswow-seo' ),
			self::RULE_DUPLICATE_LINKS       => __( 'Checks whether multiple items point at the same article URL.', 'presswow-seo' ),
			self::RULE_CONTENT_MODE          => __( 'Indicates whether items include full content, summaries, or only links.', 'presswow-seo' ),
			default                          => '',
		};
	}

	/**
	 * {@inheritDoc}
	 */
	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		return match ( $this->rule_id ) {
			self::RULE_NEWEST_ITEM           => $this->run_newest_item( $fetcher, $url ),
			self::RULE_ITEM_COUNT            => $this->run_item_count( $fetcher, $url ),
			self::RULE_DUPLICATE_IDENTIFIERS => $this->run_duplicate_identifiers( $fetcher, $url ),
			self::RULE_DUPLICATE_LINKS       => $this->run_duplicate_links( $fetcher, $url ),
			self::RULE_CONTENT_MODE          => $this->run_content_mode( $fetcher, $url ),
			default                          => throw new \InvalidArgumentException( sprintf( 'Unknown feed-items check rule: %s', esc_html( $this->rule_id ) ) ),
		};
	}

	/**
	 * Check whether the newest item date suggests an active feed.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_newest_item( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed   = $this->parse_feed( $fetcher, $url );
		$newest = 0;

		foreach ( $feed['items'] as $item ) {
			$timestamp = strtotime( (string) ( $item['date'] ?? '' ) );
			if ( false !== $timestamp && $timestamp > $newest ) {
				$newest = $timestamp;
			}
		}

		if ( 0 === $newest ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				$this->detail_list(
					array(
						$this->badge( 'red', 'item dates' ) . esc_html__( 'No parseable item dates found.', 'presswow-seo' ) . $this->recommendation(
							__( 'Add item-level publication or update dates. RSS should use pubDate; Atom entries require updated and may include published; JSON Feed uses RFC 3339 date_published or date_modified.', 'presswow-seo' ),
							'RSS:  <pubDate>Mon, 18 May 2026 09:00:00 +0000</pubDate>' . "\n" . 'Atom: <updated>2026-05-18T09:00:00Z</updated>' . "\n" . 'JSON: "date_published": "2026-05-18T09:00:00Z"',
							'https://datatracker.ietf.org/doc/html/rfc4287'
						),
					)
				)
			);
		}

		$age_days = (int) floor( ( time() - $newest ) / DAY_IN_SECONDS );
		if ( $age_days <= 7 ) {
			/* translators: %d: age of the newest feed item in days. */
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'newest' ) . sprintf( esc_html__( 'Newest item is %d day(s) old.', 'presswow-seo' ), $age_days ) ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_YELLOW,
			$this->detail_list(
				array(
					/* translators: %d: age of the newest feed item in days. */
					$this->badge( 'yellow', 'newest' ) . sprintf( esc_html__( 'Newest item is %d day(s) old.', 'presswow-seo' ), $age_days ) . $this->recommendation(
						__( 'If this is a current feed, publish new content or ensure the latest item has the correct publication date. Feed readers commonly sort by item date.', 'presswow-seo' ),
						'RSS:  <pubDate>Mon, 18 May 2026 09:00:00 +0000</pubDate>' . "\n" . 'Atom: <published>2026-05-18T09:00:00Z</published>' . "\n" . 'JSON: "date_published": "2026-05-18T09:00:00Z"'
					),
				)
			)
		);
	}

	/**
	 * Check whether the feed contains items.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_item_count( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$count = count( $this->parse_feed( $fetcher, $url )['items'] );
		if ( $count > 0 ) {
			/* translators: %d: number of feed items. */
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'items' ) . sprintf( esc_html__( 'Found %d feed item(s).', 'presswow-seo' ), $count ) ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_RED,
			$this->detail_list(
				array(
					$this->badge( 'red', 'items' ) . esc_html__( 'Feed contains no items.', 'presswow-seo' ) . $this->recommendation(
						__( 'Include recent article entries in the feed. RSS uses item; Atom uses entry; JSON Feed uses objects in the items array.', 'presswow-seo' ),
						'<item>' . "\n" . '  <title>Example article</title>' . "\n" . '  <link>https://example.com/article</link>' . "\n" . '  <pubDate>Mon, 18 May 2026 09:00:00 +0000</pubDate>' . "\n" . '</item>'
					),
				)
			)
		);
	}

	/**
	 * Check whether GUID/id values are unique.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_duplicate_identifiers( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$ids = array();
		foreach ( $this->parse_feed( $fetcher, $url )['items'] as $item ) {
			$id = trim( (string) ( $item['id'] ?? '' ) );
			if ( '' !== $id ) {
				$ids[ $id ] = ( $ids[ $id ] ?? 0 ) + 1;
			}
		}

		$duplicates = array_filter( $ids, static fn( int $count ): bool => $count > 1 );
		if ( empty( $duplicates ) ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'duplicates' ) . esc_html__( 'No duplicate identifiers found.', 'presswow-seo' ) ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_RED,
			$this->detail_list(
				array(
					/* translators: %d: number of duplicate feed identifier values. */
					$this->badge( 'red', 'duplicates' ) . sprintf( esc_html__( 'Found %d duplicate identifier value(s).', 'presswow-seo' ), count( $duplicates ) ) . $this->recommendation(
						__( 'Ensure each item has a unique stable identifier. Do not reuse the same guid/id for multiple articles; otherwise readers may hide new items as already seen.', 'presswow-seo' ),
						'<guid isPermaLink="true">https://example.com/articles/unique-story-url</guid>',
						'https://www.rssboard.org/rss-specification'
					),
				)
			)
		);
	}

	/**
	 * Check whether multiple items point at the same article URL.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_duplicate_links( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$links = array();
		foreach ( $this->parse_feed( $fetcher, $url )['items'] as $item ) {
			$link = trim( (string) ( $item['link'] ?? '' ) );
			if ( '' !== $link ) {
				$links[ $link ] = ( $links[ $link ] ?? 0 ) + 1;
			}
		}

		$duplicates = array_filter( $links, static fn( int $count ): bool => $count > 1 );
		if ( empty( $duplicates ) ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'links' ) . esc_html__( 'No duplicate article URLs found.', 'presswow-seo' ) ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_YELLOW,
			$this->detail_list(
				array(
					/* translators: %d: number of duplicate article URLs. */
					$this->badge( 'yellow', 'links' ) . sprintf( esc_html__( 'Found %d duplicate article URL value(s).', 'presswow-seo' ), count( $duplicates ) ) . $this->recommendation(
						__( 'Each article item should normally point at its own canonical article URL. If multiple feed items intentionally discuss the same URL, use distinct stable ids so readers can distinguish them.', 'presswow-seo' ),
						'<link>https://example.com/articles/unique-story-url</link>'
					),
				)
			)
		);
	}

	/**
	 * Check whether items include full content, summaries, or only links.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_content_mode( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$items        = $this->parse_feed( $fetcher, $url )['items'];
		$full_content = 0;
		$summary_only = 0;
		$link_only    = 0;

		foreach ( $items as $item ) {
			$content = trim( (string) ( $item['content'] ?? '' ) );
			$summary = trim( (string) ( $item['summary'] ?? '' ) );

			if ( '' !== $content ) {
				++$full_content;
			} elseif ( '' !== $summary ) {
				++$summary_only;
			} else {
				++$link_only;
			}
		}

		$status  = $link_only > 0 ? Audit_Result::STATUS_YELLOW : Audit_Result::STATUS_GREEN;
		$details = array(
			/* translators: %d: number of feed items with full content. */
			$this->badge( 'green', __( 'Full content', 'presswow-seo' ) ) . sprintf( esc_html__( '%d item(s) use content:encoded, Atom content, or JSON content_html/content_text.', 'presswow-seo' ), $full_content ),
			/* translators: %d: number of feed items with summary-only content. */
			$this->badge( 'green', __( 'Summary only', 'presswow-seo' ) ) . sprintf( esc_html__( '%d item(s) use the description/summary field without a separate full-content field.', 'presswow-seo' ), $summary_only ),
			/* translators: %d: number of link-only feed items. */
			$this->badge( $link_only > 0 ? 'yellow' : 'green', __( 'Link only', 'presswow-seo' ) ) . sprintf( esc_html__( '%d item(s)', 'presswow-seo' ), $link_only ),
		);

		if ( $link_only > 0 ) {
			$details[] = $this->recommendation(
				__( 'Prefer at least a useful summary for each item. Full content is optional, but link-only feeds are less useful for readers and automation.', 'presswow-seo' ),
				'RSS summary:   <description><![CDATA[Short article summary.]]></description>' . "\n" . 'RSS full text: <content:encoded><![CDATA[<p>Full article text...</p>]]></content:encoded>' . "\n" . 'JSON:          "content_html": "<p>Full article text...</p>"',
				'https://www.rssboard.org/rss-specification'
			);
		}

		return new Audit_Result( $status, $this->detail_list( $details ) );
	}
}
