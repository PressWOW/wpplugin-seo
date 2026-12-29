<?php
/**
 * Per-item feed diagnostics.
 *
 * @package PressWOW\SEO\Feed_Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Feed_Audit\Feed_Html_Analyzer;

/**
 * Shows item-level feed signals, including a SEO Audit link per article.
 */
class Item_Details_Check extends Abstract_Feed_Check {

	private const RSS_SPEC_URL = 'https://www.rssboard.org/rss-specification';

	public function get_id(): string {
		return 'feed-item-details';
	}
	public function get_category(): string {
		return 'linked-articles';
	}
	public function get_name(): string {
		return __( 'Linked Article', 'presswow-seo' );
	}
	public function get_description(): string {
		return __( 'Checks one feed item and links to the regular SEO Audit for its article URL.', 'presswow-seo' );
	}
	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		return $this->inspect_item( $fetcher, $url, 0, __( 'Feed contains no items to inspect.', 'presswow-seo' ) );
	}
	public function run_item( Url_Fetcher $fetcher, string $url, int $index ): Audit_Result {
		return $this->inspect_item( $fetcher, $url, $index, __( 'Feed item no longer exists in this feed response.', 'presswow-seo' ) );
	}

	private function inspect_item( Url_Fetcher $fetcher, string $url, int $index, string $missing_message ): Audit_Result {
		$items = $this->parse_feed( $fetcher, $url )['items'] ?? array();
		return is_array( $items ) && is_array( $items[ $index ] ?? null )
		? $this->render_item_result( $items[ $index ], $index )
		: $this->fetch_failed( $missing_message );
	}

	/** @param array<string, mixed> $item Feed item. */
	private function render_item_result( array $item, int $index ): Audit_Result {
		$errors     = 0;
		$warnings   = 0;
		$title      = trim( (string) ( $item['title'] ?? '' ) );
		$link       = trim( (string) ( $item['link'] ?? '' ) );
		$date       = trim( (string) ( $item['date'] ?? '' ) );
		$is_http    = $this->is_http_url( $link );
		$valid_date = false !== strtotime( $date );
		$categories = array_filter( array_map( 'strval', (array) ( $item['categories'] ?? array() ) ) );

		$required = array(
			$this->signal( 'title', $title, 'red', $errors ),
			$this->signal( 'link', $link, 'red', $errors, $is_http ),
			$this->signal( 'date', $date, 'red', $errors, $valid_date ),
			$this->signal( 'id', trim( (string) ( $item['id'] ?? '' ) ), 'red', $errors ),
			$this->content_signal( $item, $errors ),
		);
		$optional = array(
			$this->signal( 'author', trim( (string) ( $item['author'] ?? '' ) ), 'yellow', $warnings ),
			$this->signal( 'categories', implode( ', ', $categories ), 'yellow', $warnings ),
			$this->image_signal( (array) ( $item['images'] ?? array() ), $warnings ),
		);
		$actions  = $is_http
		? '<p class="pwseo-feed-audit__item-actions"><a class="button button-primary" target="_blank" rel="noopener noreferrer" href="' . esc_url( add_query_arg( 'url', $link, admin_url( 'tools.php?page=pwseo-audit' ) ) ) . '">' . esc_html__( 'Run SEO Audit', 'presswow-seo' ) . '</a> <a class="button" target="_blank" rel="noopener noreferrer" href="' . esc_url( $link ) . '">' . esc_html__( 'View Article', 'presswow-seo' ) . '</a></p>'
		: '';
		/* translators: %d: one-based feed item number. */
		$heading = '' !== $title ? $title : sprintf( __( 'Feed item %d', 'presswow-seo' ), $index + 1 );
		$html    = '<div class="pwseo-feed-audit__item"><p><strong>' . esc_html( $heading ) . '</strong></p>' . ( '' !== $link ? '<p>' . $this->code( $link ) . '</p>' : '' ) . $actions
		. '<h4>' . esc_html__( 'Required feed signals', 'presswow-seo' ) . '</h4>' . $this->detail_list( $required )
		. '<h4>' . esc_html__( 'Optional feed signals', 'presswow-seo' ) . '</h4>' . $this->detail_list( $optional )
		. '<h4>' . esc_html__( 'HTML structure', 'presswow-seo' ) . '</h4>' . $this->detail_list( $this->html_signals( $item, $warnings, $errors ) ) . '</div>';

		return new Audit_Result( Audit_Result::from_counts( $errors, $warnings ), $html );
	}

	private function signal( string $label, string $value, string $severity, int &$counter, bool $passes = true ): string {
		if ( $passes && '' !== $value ) {
			return $this->badge_line( 'green', $label, $this->code( $value ) );
		}
		++$counter;
		$specs = array(
			'title'      => array( __( 'Missing item title.', 'presswow-seo' ), __( 'Add a clear title for this feed item. Article feeds should include item titles so readers, search systems, and automations can identify the story.', 'presswow-seo' ), "RSS:  <title>Example article headline</title>\nAtom: <title>Example article headline</title>\nJSON: \"title\": \"Example article headline\"", self::RSS_SPEC_URL ),
			'link'       => array( __( 'Missing or invalid article URL.', 'presswow-seo' ), __( 'Add a public absolute HTTP(S) URL for the article. Feed consumers use this as the destination for the item.', 'presswow-seo' ), "RSS:  <link>https://example.com/articles/story</link>\nAtom: <link href=\"https://example.com/articles/story\" rel=\"alternate\" />\nJSON: \"url\": \"https://example.com/articles/story\"", 'https://datatracker.ietf.org/doc/html/rfc4287' ),
			'date'       => array( __( 'Missing or unparseable item date.', 'presswow-seo' ), __( 'Add a machine-readable publication or update date. RSS uses pubDate; Atom uses published/updated; JSON Feed uses date_published/date_modified.', 'presswow-seo' ), "RSS:  <pubDate>Mon, 18 May 2026 09:00:00 +0000</pubDate>\nAtom: <published>2026-05-18T09:00:00Z</published>\nJSON: \"date_published\": \"2026-05-18T09:00:00Z\"", self::RSS_SPEC_URL ),
			'author'     => array( __( 'No item author signal found.', 'presswow-seo' ), __( 'Add an item-level author. RSS commonly uses dc:creator; Atom uses author/name; JSON Feed 1.1 uses authors.', 'presswow-seo' ), "RSS:  <dc:creator><![CDATA[Jane Doe]]></dc:creator>\nAtom: <author><name>Jane Doe</name></author>\nJSON: \"authors\": [{ \"name\": \"Jane Doe\" }]", 'https://www.jsonfeed.org/version/1.1/' ),
			'categories' => array( __( 'No item category or tag signal found.', 'presswow-seo' ), __( 'Add item-level category or tag signals so feed readers and automation can group articles by topic.', 'presswow-seo' ), "RSS:  <category>Politics</category>\nAtom: <category term=\"Politics\" />\nJSON: \"tags\": [\"Politics\"]", 'https://datatracker.ietf.org/doc/html/rfc4287' ),
			'id'         => array( __( 'Missing item id/GUID.', 'presswow-seo' ), __( 'Add a stable identifier that does not change when the article is updated. RSS uses guid; Atom uses id; JSON Feed requires id.', 'presswow-seo' ), "RSS:  <guid isPermaLink=\"true\">https://example.com/articles/story</guid>\nAtom: <id>https://example.com/articles/story</id>\nJSON: \"id\": \"https://example.com/articles/story\"", self::RSS_SPEC_URL ),
		);
		list( $msg, $rec_text, $rec_example, $rec_source ) = $specs[ $label ] ?? $specs['id'];
		return $this->badge_line( $severity, $label, esc_html( $msg ) . $this->recommendation( $rec_text, $rec_example, $rec_source ) );
	}

	/** @param array<string, mixed> $item Feed item. */
	private function content_signal( array $item, int &$errors ): string {
		/* translators: %d: character count */
		foreach ( array( array( 'content', __( 'Full content found (%d characters).', 'presswow-seo' ), __( 'Full content found', 'presswow-seo' ) ), array( 'summary', __( 'Description/summary found (%d characters).', 'presswow-seo' ), __( 'Description/summary found', 'presswow-seo' ) ) ) as list( $key, $tpl, $lbl ) ) {
			$val = trim( (string) ( $item[ $key ] ?? '' ) );
			if ( '' !== $val ) {
				return $this->badge_line( 'green', $key, sprintf( esc_html( $tpl ), mb_strlen( $val ) ) . '<details class="pwseo-feed-audit__details"><summary>' . esc_html( $lbl ) . '</summary><pre>' . esc_html( $val ) . '</pre></details>' );
			}
		}
		++$errors;
		return $this->badge_line( 'red', 'content', esc_html__( 'No description/summary or full content found.', 'presswow-seo' ) . $this->recommendation( __( 'Add at least a useful item description/summary. Full content is optional, but link-only feed items are much less useful for readers and automation.', 'presswow-seo' ), "RSS summary:   <description><![CDATA[Short article summary.]]></description>\nRSS full text: <content:encoded><![CDATA[<p>Full article text...</p>]]></content:encoded>\nJSON:          \"summary\": \"Short article summary.\"", self::RSS_SPEC_URL ) );
	}

	/**
	 * @param array<string, mixed> $item Feed item.
	 * @return array<int, string>
	 */
	private function html_signals( array $item, int &$warnings, int &$errors ): array {
		$specs   = array(
			'summary_html' => array( __( 'description', 'presswow-seo' ), __( 'Use clean item-level HTML fragments: paragraphs, lists, headings below H1, blockquotes, figures, and tables are fine; avoid scripts, forms, iframes, document-level tags, and relative media URLs.', 'presswow-seo' ), '<description><![CDATA[<p>Short summary with <a href="https://example.com/story">context</a>.</p>]]></description>' ),
			'content_html' => array( __( 'full content', 'presswow-seo' ), __( 'This is optional, but if you want the feed to carry the full article body, add a dedicated full-content field instead of relying only on the summary/description.', 'presswow-seo' ), "RSS:  <content:encoded><![CDATA[<p>Full article text.</p>]]></content:encoded>\nAtom: <content type=\"html\">&lt;p&gt;Full article text.&lt;/p&gt;</content>\nJSON: \"content_html\": \"<p>Full article text.</p>\"" ),
		);
		$signals = array();
		foreach ( $specs as $key => list( $label, $rec_text, $rec_example ) ) {
			$html     = trim( (string) ( $item[ $key ] ?? '' ) );
			$guidance = $this->recommendation( $rec_text, $rec_example, self::RSS_SPEC_URL );
			if ( '' === $html ) {
				$signals[] = $this->badge_line( 'green', $label, esc_html__( 'Not provided.', 'presswow-seo' ) . $guidance );
				continue;
			}
			$analysis = Feed_Html_Analyzer::analyze( $html );
			$tags     = array() === $analysis['tags'] ? __( 'none', 'presswow-seo' ) : implode( ', ', array_slice( $analysis['tags'], 0, 12 ) );
			/* translators: 1: character count, 2: tag list */
			$found = sprintf( esc_html__( ' Found %1$d characters. Tags: %2$s.', 'presswow-seo' ), mb_strlen( $html ), $this->code( $tags ) )
			. '<details class="pwseo-feed-audit__details"><summary>' . esc_html__( 'Show extracted text', 'presswow-seo' ) . '</summary><pre>' . esc_html( trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) ) . '</pre></details>';
			if ( array() === $analysis['issue_labels'] ) {
				$signals[] = $this->badge_line( 'green', $label, esc_html__( 'Clean fragment.', 'presswow-seo' ) . $found );
				continue;
			}
			$errors   += $analysis['has_error'] ? 1 : 0;
			$warnings += $analysis['has_error'] ? 0 : 1;
			$signals[] = $this->badge_line( $analysis['has_error'] ? 'red' : 'yellow', $label, esc_html( implode( ', ', $analysis['issue_labels'] ) ) . $found . $guidance );
		}
		return $signals;
	}

	/** @param array<int, mixed> $images Image URLs or entries. */
	private function image_signal( array $images, int &$warnings ): string {
		$entries = array();
		foreach ( $images as $img ) {
			$u = trim( (string) ( is_array( $img ) ? ( $img['url'] ?? '' ) : $img ) );
			if ( '' !== $u && ! isset( $entries[ $u ] ) ) {
				$entries[ $u ] = array( $u, is_array( $img ) ? (string) ( $img['alt'] ?? '' ) : '', is_array( $img ) ? (string) ( $img['source'] ?? '' ) : '' );
			}
		}
		if ( array() === $entries ) {
			++$warnings;
			return $this->badge_line( 'yellow', 'images', esc_html__( 'No item-level image signal found.', 'presswow-seo' ) . $this->recommendation( __( 'Add an image for this feed item. RSS can use an image enclosure, Media RSS, or an absolute image inside the item description. Use an absolute HTTPS image URL, a valid image MIME type, and descriptive alt text when the image is embedded in HTML.', 'presswow-seo' ), "RSS enclosure: <enclosure url=\"https://example.com/path/article-image.jpg\" length=\"123456\" type=\"image/jpeg\" />\nMedia RSS:    <media:content url=\"https://example.com/path/article-image.jpg\" medium=\"image\" type=\"image/jpeg\" />\nDescription:  <description><![CDATA[<p>Article summary.</p><img src=\"https://example.com/path/article-image.jpg\" alt=\"Descriptive image text\">]]></description>", self::RSS_SPEC_URL ) );
		}
		$list  = array_values( $entries );
		$count = count( $list );
		/* translators: %d: image count */
		$html = $this->badge_line( 'green', 'images', sprintf( esc_html( _n( '%d image found.', '%d images found.', $count, 'presswow-seo' ) ), $count ) );
		foreach ( array_slice( $list, 0, 3 ) as $i => list( $img_url, $alt, $src ) ) {
			/* translators: %d: image number */
			$html .= $this->image_preview( $img_url, sprintf( __( 'Image %d', 'presswow-seo' ), $i + 1 ), $alt, $src );
		}
		return $html;
	}
}
