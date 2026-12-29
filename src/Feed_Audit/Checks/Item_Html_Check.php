<?php
/**
 * Feed item HTML structure audit checks.
 *
 * @package PressWOW\SEO\Feed_Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Checks\Multi_Rule_Check_Trait;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Feed_Audit\Feed_Html_Analyzer;

/**
 * Evaluates description and full-content HTML fragments across feed items.
 */
final class Item_Html_Check extends Abstract_Feed_Check {

	use Multi_Rule_Check_Trait;

	public const RULE_DESCRIPTION_HTML  = 'feed-description-html';
	public const RULE_FULL_CONTENT_HTML = 'feed-full-content-html';

	protected static function rule_definitions(): array {
		return array(
			self::RULE_DESCRIPTION_HTML  => array( __( 'Description HTML Structure', 'presswow-seo' ), __( 'Checks whether item descriptions use clean, feed-safe HTML fragments.', 'presswow-seo' ) ),
			self::RULE_FULL_CONTENT_HTML => array( __( 'Full Content HTML Structure', 'presswow-seo' ), __( 'Checks whether full-content fields use clean, feed-safe HTML fragments when present.', 'presswow-seo' ) ),
		);
	}

	public function get_category(): string {
		return 'feed-items';
	}

	protected function run_rule( string $rule_id, Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed  = $this->parse_feed( $fetcher, $url );
		$items = is_array( $feed['items'] ?? null ) ? $feed['items'] : array();
		$count = count( $items );
		if ( 0 === $count ) {
			return $this->single_result( Audit_Result::STATUS_RED, __( 'Items', 'presswow-seo' ), esc_html__( 'Feed contains no items to inspect.', 'presswow-seo' ) );
		}

		$is_desc    = self::RULE_DESCRIPTION_HTML === $rule_id;
		$html_key   = $is_desc ? 'summary_html' : 'content_html';
		$text_key   = $is_desc ? 'summary' : 'content';
		$field_name = $is_desc ? __( 'description HTML', 'presswow-seo' ) : __( 'full-content HTML', 'presswow-seo' );
		$issue_rows = array(
			/* translators: %d: item count */
			'plain_text_only'    => array( 'yellow', __( 'Plain text', 'presswow-seo' ), __( '%d item(s) contain plain text only.', 'presswow-seo' ) ),
			/* translators: %d: issue count */
			'full_document'      => array( 'red', __( 'Document tags', 'presswow-seo' ), __( '%d full-document tag(s) found. Feed item HTML should be a fragment, not a complete HTML page.', 'presswow-seo' ) ),
			/* translators: %d: issue count */
			'unsafe_tags'        => array( 'red', __( 'Unsafe tags', 'presswow-seo' ), __( '%d interactive or unsafe tag(s) found.', 'presswow-seo' ) ),
			/* translators: %d: issue count */
			'relative_links'     => array( 'yellow', __( 'Links', 'presswow-seo' ), __( '%d relative link(s) found. Feed readers and syndication systems work best with absolute URLs.', 'presswow-seo' ) ),
			/* translators: %d: issue count */
			'relative_images'    => array( 'yellow', __( 'Images', 'presswow-seo' ), __( '%d relative image URL(s) found.', 'presswow-seo' ) ),
			/* translators: %d: issue count */
			'images_without_alt' => array( 'yellow', __( 'Image alt', 'presswow-seo' ), __( '%d image(s) are missing alt text.', 'presswow-seo' ) ),
			/* translators: %d: issue count */
			'h1_headings'        => array( 'yellow', __( 'Headings', 'presswow-seo' ), __( '%d H1 heading(s) found. The feed item title normally acts as the top heading.', 'presswow-seo' ) ),
			/* translators: %d: item count */
			'unstructured_long'  => array( 'yellow', __( 'Structure', 'presswow-seo' ), __( '%d long item(s) do not use paragraphs, lists, headings, quotes, figures, or tables.', 'presswow-seo' ) ),
		);

		$with_field     = 0;
		$html_fragments = 0;
		$sample_issue   = '';
		$counts         = array_fill_keys( array_keys( $issue_rows ), 0 );
		$metrics        = array_slice( array_keys( $issue_rows ), 1 );
		foreach ( $items as $item ) {
			$html = trim( (string) ( $item[ $html_key ] ?? '' ) );
			if ( '' === $html && '' === trim( (string) ( $item[ $text_key ] ?? '' ) ) ) {
				continue;
			}
			++$with_field;
			if ( ! Feed_Html_Analyzer::looks_like_html( $html ) ) {
				++$counts['plain_text_only'];
				$sample_issue = '' !== $sample_issue ? $sample_issue : __( 'An item contains text but no HTML structure.', 'presswow-seo' );
				continue;
			}
			++$html_fragments;
			$analysis = Feed_Html_Analyzer::analyze( $html );
			foreach ( $metrics as $metric ) {
				$counts[ $metric ] += $analysis[ $metric ];
			}
			$sample_issue = '' !== $sample_issue ? $sample_issue : $analysis['sample_issue'];
		}

		$details = array(
			/* translators: 1: items with field, 2: item count, 3: field name */
			$this->badge_line( 'green', __( 'Items', 'presswow-seo' ), sprintf( esc_html__( '%1$d of %2$d item(s) include %3$s.', 'presswow-seo' ), $with_field, $count, esc_html( $field_name ) ) ),
			/* translators: %d: HTML fragment count */
			$this->badge_line( 'green', __( 'HTML', 'presswow-seo' ), sprintf( esc_html__( '%d item(s) include HTML fragments.', 'presswow-seo' ), $html_fragments ) ),
		);
		/* translators: %s: field name */
		$rec = $this->recommendation( sprintf( __( 'Publish %s as clean item-level HTML fragments: paragraphs, lists, headings below H1, blockquotes, figures, and tables are useful; avoid full HTML documents, scripts, forms, iframes, and relative media URLs.', 'presswow-seo' ), $field_name ), "RSS description: <description><![CDATA[<p>Short summary with <a href=\"https://example.com/story\">context</a>.</p>]]></description>\nRSS full text:   <content:encoded><![CDATA[<p>Full article text.</p><figure><img src=\"https://example.com/image.jpg\" alt=\"Newsroom exterior\"></figure>]]></content:encoded>\nAtom:            <content type=\"html\">&lt;p&gt;Full article text.&lt;/p&gt;</content>\nJSON Feed:       \"content_html\": \"<p>Full article text.</p>\"", 'https://www.rssboard.org/rss-specification' );

		if ( 0 === $with_field ) {
			$status = $is_desc ? Audit_Result::STATUS_RED : Audit_Result::STATUS_YELLOW;
			/* translators: %s: field name */
			$details[] = $this->badge_line( $status, __( 'Missing', 'presswow-seo' ), sprintf( esc_html__( 'No item %s was found.', 'presswow-seo' ), esc_html( $field_name ) ) . $rec );
			return new Audit_Result( $status, $this->detail_list( $details ) );
		}

		$errors   = 0;
		$warnings = 0;
		foreach ( $issue_rows as $key => list( $color, $label, $template ) ) {
			if ( $counts[ $key ] > 0 ) {
				$details[] = $this->badge_line( $color, $label, sprintf( esc_html( $template ), $counts[ $key ] ) );
				$errors   += 'red' === $color ? $counts[ $key ] : 0;
				$warnings += 'red' !== $color ? $counts[ $key ] : 0;
			}
		}
		if ( $errors > 0 || $warnings > 0 ) {
			if ( '' !== $sample_issue ) {
				$details[] = $this->badge_line( $errors > 0 ? 'red' : 'yellow', __( 'Example issue', 'presswow-seo' ), esc_html( $sample_issue ) );
			}
			$details[] = $rec;
		}
		return new Audit_Result( Audit_Result::from_counts( $errors, $warnings ), $this->detail_list( $details ) );
	}
}
