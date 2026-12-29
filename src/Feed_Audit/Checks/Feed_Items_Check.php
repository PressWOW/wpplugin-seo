<?php
/**
 * Feed item summary audit checks.
 *
 * @package PressWOW\SEO\Feed_Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Checks\Multi_Rule_Check_Trait;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Evaluates feed freshness, item count, uniqueness, and content mode.
 */
final class Feed_Items_Check extends Abstract_Feed_Check {

	use Multi_Rule_Check_Trait;

	public const RULE_NEWEST_ITEM           = 'feed-newest-item';
	public const RULE_ITEM_COUNT            = 'feed-item-count';
	public const RULE_DUPLICATE_IDENTIFIERS = 'feed-duplicate-identifiers';
	public const RULE_DUPLICATE_LINKS       = 'feed-duplicate-links';
	public const RULE_CONTENT_MODE          = 'feed-content-mode';

	private const DATE_EXAMPLE = "RSS:  <pubDate>Mon, 18 May 2026 09:00:00 +0000</pubDate>\nAtom: <published>2026-05-18T09:00:00Z</published>\nJSON: \"date_published\": \"2026-05-18T09:00:00Z\"";

	protected static function rule_definitions(): array {
		return array(
			self::RULE_NEWEST_ITEM           => array( __( 'Newest Item', 'presswow-seo' ), __( 'Checks whether the newest item date suggests an active feed.', 'presswow-seo' ) ),
			self::RULE_ITEM_COUNT            => array( __( 'Item Count', 'presswow-seo' ), __( 'Checks whether the feed contains items.', 'presswow-seo' ) ),
			self::RULE_DUPLICATE_IDENTIFIERS => array( __( 'Duplicate Identifiers', 'presswow-seo' ), __( 'Checks whether GUID/id values are unique.', 'presswow-seo' ) ),
			self::RULE_DUPLICATE_LINKS       => array( __( 'Duplicate Article URLs', 'presswow-seo' ), __( 'Checks whether multiple items point at the same article URL.', 'presswow-seo' ) ),
			self::RULE_CONTENT_MODE          => array( __( 'Feed Content Mode', 'presswow-seo' ), __( 'Indicates whether items include full content, summaries, or only links.', 'presswow-seo' ) ),
		);
	}

	public function get_category(): string {
		return 'feed-items';
	}

	protected function run_rule( string $rule_id, Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed  = $this->parse_feed( $fetcher, $url );
		$items = is_array( $feed['items'] ?? null ) ? $feed['items'] : array();
		return match ( $rule_id ) {
			self::RULE_NEWEST_ITEM           => $this->run_newest_item( $items ),
			self::RULE_ITEM_COUNT            => $this->run_item_count( $items ),
			self::RULE_DUPLICATE_IDENTIFIERS,
			self::RULE_DUPLICATE_LINKS       => $this->check_duplicate_field( $items, $rule_id ),
			self::RULE_CONTENT_MODE          => $this->run_content_mode( $items ),
			default                          => throw new \InvalidArgumentException( sprintf( 'Unknown feed-items check rule: %s', esc_html( $rule_id ) ) ),
		};
	}

	/** @param array<int, array<string, mixed>> $items Feed items. */
	private function run_newest_item( array $items ): Audit_Result {
		$newest = 0;
		foreach ( $items as $item ) {
			$ts = strtotime( (string) ( $item['date'] ?? '' ) );
			if ( false !== $ts && $ts > $newest ) {
				$newest = $ts;
			}
		}
		if ( 0 === $newest ) {
			return $this->single_result( Audit_Result::STATUS_RED, 'item dates', esc_html__( 'No parseable item dates found.', 'presswow-seo' ) . $this->recommendation( __( 'Add item-level publication or update dates. RSS should use pubDate; Atom entries require updated and may include published; JSON Feed uses RFC 3339 date_published or date_modified.', 'presswow-seo' ), self::DATE_EXAMPLE, 'https://datatracker.ietf.org/doc/html/rfc4287' ) );
		}
		$age_days = (int) floor( ( time() - $newest ) / DAY_IN_SECONDS );
		/* translators: %d: age of the newest feed item in days. */
		$summary = sprintf( esc_html__( 'Newest item is %d day(s) old.', 'presswow-seo' ), $age_days );
		return $age_days <= 7
		? $this->single_result( Audit_Result::STATUS_GREEN, 'newest', $summary )
		: $this->single_result( Audit_Result::STATUS_YELLOW, 'newest', $summary . $this->recommendation( __( 'If this is a current feed, publish new content or ensure the latest item has the correct publication date. Feed readers commonly sort by item date.', 'presswow-seo' ), self::DATE_EXAMPLE ) );
	}

	/** @param array<int, array<string, mixed>> $items Feed items. */
	private function run_item_count( array $items ): Audit_Result {
		$count = count( $items );
		return $count > 0
		/* translators: %d: number of feed items. */
		? $this->single_result( Audit_Result::STATUS_GREEN, 'items', sprintf( esc_html__( 'Found %d feed item(s).', 'presswow-seo' ), $count ) )
		: $this->single_result( Audit_Result::STATUS_RED, 'items', esc_html__( 'Feed contains no items.', 'presswow-seo' ) . $this->recommendation( __( 'Include recent article entries in the feed. RSS uses item; Atom uses entry; JSON Feed uses objects in the items array.', 'presswow-seo' ), "<item>\n  <title>Example article</title>\n  <link>https://example.com/article</link>\n  <pubDate>Mon, 18 May 2026 09:00:00 +0000</pubDate>\n</item>" ) );
	}

	/** @param array<int, array<string, mixed>> $items Feed items. */
	private function check_duplicate_field( array $items, string $rule_id ): Audit_Result {
		$specs = array(
			/* translators: %d: number of duplicate feed identifier values. */
			self::RULE_DUPLICATE_IDENTIFIERS => array( 'id', 'duplicates', Audit_Result::STATUS_RED, __( 'No duplicate identifiers found.', 'presswow-seo' ), __( 'Found %d duplicate identifier value(s).', 'presswow-seo' ), __( 'Ensure each item has a unique stable identifier. Do not reuse the same guid/id for multiple articles; otherwise readers may hide new items as already seen.', 'presswow-seo' ), '<guid isPermaLink="true">https://example.com/articles/unique-story-url</guid>', 'https://www.rssboard.org/rss-specification' ),
			/* translators: %d: number of duplicate article URLs. */
			self::RULE_DUPLICATE_LINKS       => array( 'link', 'links', Audit_Result::STATUS_YELLOW, __( 'No duplicate article URLs found.', 'presswow-seo' ), __( 'Found %d duplicate article URL value(s).', 'presswow-seo' ), __( 'Each article item should normally point at its own canonical article URL. If multiple feed items intentionally discuss the same URL, use distinct stable ids so readers can distinguish them.', 'presswow-seo' ), '<link>https://example.com/articles/unique-story-url</link>', '' ),
		);
		list( $field, $badge, $dup_status, $clean_message, $dup_template, $rec_text, $rec_example, $rec_source ) = $specs[ $rule_id ];

		$counts = array();
		foreach ( $items as $item ) {
			$value = trim( (string) ( $item[ $field ] ?? '' ) );
			if ( '' !== $value ) {
				$counts[ $value ] = ( $counts[ $value ] ?? 0 ) + 1;
			}
		}
		$dup_count = count( array_filter( $counts, static fn( int $c ): bool => $c > 1 ) );
		return 0 === $dup_count
		? $this->single_result( Audit_Result::STATUS_GREEN, $badge, esc_html( $clean_message ) )
		: $this->single_result( $dup_status, $badge, sprintf( esc_html( $dup_template ), $dup_count ) . $this->recommendation( $rec_text, $rec_example, $rec_source ) );
	}

	/** @param array<int, array<string, mixed>> $items Feed items. */
	private function run_content_mode( array $items ): Audit_Result {
		$full_content = 0;
		$summary_only = 0;
		$link_only    = 0;
		foreach ( $items as $item ) {
			if ( '' !== trim( (string) ( $item['content'] ?? '' ) ) ) {
				++$full_content;
			} elseif ( '' !== trim( (string) ( $item['summary'] ?? '' ) ) ) {
				++$summary_only;
			} else {
				++$link_only;
			}
		}

		$details = array(
			/* translators: %d: number of feed items with full content. */
			$this->badge_line( 'green', __( 'Full content', 'presswow-seo' ), sprintf( esc_html__( '%d item(s) use content:encoded, Atom content, or JSON content_html/content_text.', 'presswow-seo' ), $full_content ) ),
			/* translators: %d: number of feed items with summary-only content. */
			$this->badge_line( 'green', __( 'Summary only', 'presswow-seo' ), sprintf( esc_html__( '%d item(s) use the description/summary field without a separate full-content field.', 'presswow-seo' ), $summary_only ) ),
			/* translators: %d: number of link-only feed items. */
			$this->badge_line( $link_only > 0 ? 'yellow' : 'green', __( 'Link only', 'presswow-seo' ), sprintf( esc_html__( '%d item(s)', 'presswow-seo' ), $link_only ) ),
		);
		if ( $link_only > 0 ) {
			$details[] = $this->recommendation( __( 'Prefer at least a useful summary for each item. Full content is optional, but link-only feeds are less useful for readers and automation.', 'presswow-seo' ), "RSS summary:   <description><![CDATA[Short article summary.]]></description>\nRSS full text: <content:encoded><![CDATA[<p>Full article text...</p>]]></content:encoded>\nJSON:          \"content_html\": \"<p>Full article text...</p>\"", 'https://www.rssboard.org/rss-specification' );
		}
		return new Audit_Result( $link_only > 0 ? Audit_Result::STATUS_YELLOW : Audit_Result::STATUS_GREEN, $this->detail_list( $details ) );
	}
}
