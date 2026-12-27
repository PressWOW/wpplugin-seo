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
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Shows item-level feed signals, including a SEO Audit link per article.
 */
class Item_Details_Check extends Abstract_Feed_Check implements Audit_Check_Interface {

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
		$feed  = $this->parse_feed( $fetcher, $url );
		$items = $feed['items'];

		if ( empty( $items ) ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Feed contains no items to inspect.', 'presswow-seo' ) . '</p>'
			);
		}

		return $this->render_item_result( $items[0], 0 );
	}

	/**
	 * Run diagnostics for one feed item.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @param int         $index   Zero-based item index.
	 * @return Audit_Result
	 */
	public function run_item( Url_Fetcher $fetcher, string $url, int $index ): Audit_Result {
		$feed  = $this->parse_feed( $fetcher, $url );
		$items = $feed['items'];

		if ( ! isset( $items[ $index ] ) ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Feed item no longer exists in this feed response.', 'presswow-seo' ) . '</p>'
			);
		}

		return $this->render_item_result( $items[ $index ], $index );
	}

	/**
	 * Render diagnostics for one item.
	 *
	 * @param array<string, mixed> $item  Feed item.
	 * @param int                 $index Zero-based item index.
	 * @return Audit_Result
	 */
	private function render_item_result( array $item, int $index ): Audit_Result {
		$errors   = 0;
		$warnings = 0;

		$title = trim( (string) ( $item['title'] ?? '' ) );
		$link  = trim( (string) ( $item['link'] ?? '' ) );
		$date  = trim( (string) ( $item['date'] ?? '' ) );
		$id    = trim( (string) ( $item['id'] ?? '' ) );

		$required = array(
			$this->required_signal( 'title', $title, '' !== $title, $errors ),
			$this->required_signal( 'link', $link, $this->is_http_url( $link ), $errors ),
			$this->required_signal( 'date', $date, strtotime( $date ) !== false, $errors ),
			$this->required_signal( 'id', $id, '' !== $id, $errors ),
			$this->content_signal( $item, $errors ),
		);

		$optional = array(
			$this->author_signal( trim( (string) ( $item['author'] ?? '' ) ), $warnings ),
			$this->categories_signal( (array) ( $item['categories'] ?? array() ), $warnings ),
			$this->image_signal( (array) ( $item['images'] ?? array() ), $warnings ),
		);

		$actions = '';
		if ( $this->is_http_url( $link ) ) {
			$audit_url = add_query_arg(
				array(
					'page' => 'pwseo-audit',
					'url'  => $link,
				),
				admin_url( 'tools.php' )
			);
			$actions   = '<p class="pwseo-feed-audit__item-actions">';
			$actions  .= '<a class="button button-primary" target="_blank" rel="noopener noreferrer" href="' . esc_url( $audit_url ) . '">' . esc_html__( 'Run SEO Audit', 'presswow-seo' ) . '</a> ';
			$actions  .= '<a class="button" target="_blank" rel="noopener noreferrer" href="' . esc_url( $link ) . '">' . esc_html__( 'View Article', 'presswow-seo' ) . '</a>';
			$actions  .= '</p>';
		}

		$html = '<div class="pwseo-feed-audit__item">';
		/* translators: %d: one-based feed item number. */
		$html .= '<p><strong>' . esc_html( '' !== $title ? $title : sprintf( __( 'Feed item %d', 'presswow-seo' ), $index + 1 ) ) . '</strong></p>';
		if ( '' !== $link ) {
			$html .= '<p><code>' . esc_html( $link ) . '</code></p>';
		}
		$html .= $actions;
		$html .= '<h4>' . esc_html__( 'Required feed signals', 'presswow-seo' ) . '</h4>' . $this->detail_list( $required );
		$html .= '<h4>' . esc_html__( 'Optional feed signals', 'presswow-seo' ) . '</h4>' . $this->detail_list( $optional );
		$html .= '<h4>' . esc_html__( 'HTML structure', 'presswow-seo' ) . '</h4>' . $this->detail_list( $this->html_signals( $item, $warnings, $errors ) );
		$html .= '</div>';

		return new Audit_Result( $this->status_from_counts( $errors, $warnings ), $html );
	}

	/**
	 * Render required signal.
	 *
	 * @param string $label    Signal label.
	 * @param string $value    Found value.
	 * @param bool   $passes   Whether signal passes.
	 * @param int    $errors   Error counter.
	 * @return string
	 */
	private function required_signal( string $label, string $value, bool $passes, int &$errors ): string {
		if ( $passes && '' !== $value ) {
			return $this->badge( 'green', $label ) . '<code>' . esc_html( $value ) . '</code>';
		}

		++$errors;
		return $this->badge( 'red', $label ) . $this->required_signal_message( $label );
	}

	/**
	 * Render required signal guidance.
	 *
	 * @param string $label Signal label.
	 * @return string
	 */
	private function required_signal_message( string $label ): string {
		if ( 'title' === $label ) {
			return esc_html__( 'Missing item title.', 'presswow-seo' )
			. $this->recommendation(
				__( 'Add a clear title for this feed item. Article feeds should include item titles so readers, search systems, and automations can identify the story.', 'presswow-seo' ),
				'RSS:  <title>Example article headline</title>' . "\n" . 'Atom: <title>Example article headline</title>' . "\n" . 'JSON: "title": "Example article headline"',
				'https://www.rssboard.org/rss-specification'
			);
		}

		if ( 'link' === $label ) {
			return esc_html__( 'Missing or invalid article URL.', 'presswow-seo' )
			. $this->recommendation(
				__( 'Add a public absolute HTTP(S) URL for the article. Feed consumers use this as the destination for the item.', 'presswow-seo' ),
				'RSS:  <link>https://example.com/articles/story</link>' . "\n" . 'Atom: <link href="https://example.com/articles/story" rel="alternate" />' . "\n" . 'JSON: "url": "https://example.com/articles/story"',
				'https://datatracker.ietf.org/doc/html/rfc4287'
			);
		}

		if ( 'date' === $label ) {
			return esc_html__( 'Missing or unparseable item date.', 'presswow-seo' )
			. $this->recommendation(
				__( 'Add a machine-readable publication or update date. RSS uses pubDate; Atom uses published/updated; JSON Feed uses date_published/date_modified.', 'presswow-seo' ),
				'RSS:  <pubDate>Mon, 18 May 2026 09:00:00 +0000</pubDate>' . "\n" . 'Atom: <published>2026-05-18T09:00:00Z</published>' . "\n" . 'JSON: "date_published": "2026-05-18T09:00:00Z"',
				'https://www.rssboard.org/rss-specification'
			);
		}

		return esc_html__( 'Missing item id/GUID.', 'presswow-seo' )
		. $this->recommendation(
			__( 'Add a stable identifier that does not change when the article is updated. RSS uses guid; Atom uses id; JSON Feed requires id.', 'presswow-seo' ),
			'RSS:  <guid isPermaLink="true">https://example.com/articles/story</guid>' . "\n" . 'Atom: <id>https://example.com/articles/story</id>' . "\n" . 'JSON: "id": "https://example.com/articles/story"',
			'https://www.rssboard.org/rss-specification'
		);
	}

	/**
	 * Render content mode signal.
	 *
	 * @param array<string, mixed> $item   Feed item.
	 * @param int                 $errors Error counter.
	 * @return string
	 */
	private function content_signal( array $item, int &$errors ): string {
		$content = trim( (string) ( $item['content'] ?? '' ) );
		$summary = trim( (string) ( $item['summary'] ?? '' ) );

		if ( '' !== $content ) {
			return $this->badge( 'green', 'content' ) . sprintf(
				/* translators: %d: character count */
				esc_html__( 'Full content found (%d characters).', 'presswow-seo' ),
				mb_strlen( $content )
			) . $this->text_details( __( 'Full content found', 'presswow-seo' ), $content );
		}

		if ( '' !== $summary ) {
			return $this->badge( 'green', 'summary' ) . sprintf(
				/* translators: %d: character count */
				esc_html__( 'Description/summary found (%d characters).', 'presswow-seo' ),
				mb_strlen( $summary )
			) . $this->text_details( __( 'Description/summary found', 'presswow-seo' ), $summary );
		}

		++$errors;
		return $this->badge( 'red', 'content' ) . esc_html__( 'No description/summary or full content found.', 'presswow-seo' )
		. $this->recommendation(
			__( 'Add at least a useful item description/summary. Full content is optional, but link-only feed items are much less useful for readers and automation.', 'presswow-seo' ),
			'RSS summary:   <description><![CDATA[Short article summary.]]></description>' . "\n" . 'RSS full text: <content:encoded><![CDATA[<p>Full article text...</p>]]></content:encoded>' . "\n" . 'JSON:          "summary": "Short article summary."',
			'https://www.rssboard.org/rss-specification'
		);
	}

	/**
	 * Render item HTML signals.
	 *
	 * @param array<string, mixed> $item     Feed item.
	 * @param int                 $warnings Warning counter.
	 * @param int                 $errors   Error counter.
	 * @return array<int, string>
	 */
	private function html_signals( array $item, int &$warnings, int &$errors ): array {
		$signals = array();
		foreach ( array(
			'summary_html' => __( 'description', 'presswow-seo' ),
			'content_html' => __( 'full content', 'presswow-seo' ),
		) as $key => $label ) {
			$html = trim( (string) ( $item[ $key ] ?? '' ) );
			if ( '' === $html ) {
				$signals[] = $this->badge( 'green', $label ) . esc_html__( 'Not provided.', 'presswow-seo' ) . $this->html_field_guidance( (string) $label );
				continue;
			}

			$issues = $this->html_issue_labels( $html );
			$found  = $this->html_found_summary( $html );
			if ( empty( $issues ) ) {
				$signals[] = $this->badge( 'green', $label ) . esc_html__( 'Clean fragment.', 'presswow-seo' ) . $found;
				continue;
			}

			if ( $this->has_issue_prefix( $issues, 'unsafe tag' ) || $this->has_issue_prefix( $issues, 'full document tag' ) ) {
				++$errors;
				$signals[] = $this->badge( 'red', $label ) . esc_html( implode( ', ', $issues ) ) . $found . $this->html_field_guidance( (string) $label );
			} else {
				++$warnings;
				$signals[] = $this->badge( 'yellow', $label ) . esc_html( implode( ', ', $issues ) ) . $found . $this->html_field_guidance( (string) $label );
			}
		}

		return $signals;
	}

	/**
	 * Detect simple HTML issues for per-item display.
	 *
	 * @param string $html HTML fragment.
	 * @return array<int, string>
	 */
	private function html_issue_labels( string $html ): array {
		$issues = array();
		if ( preg_match_all( '/<\s*(html|head|body)\b/i', $html, $matches ) ) {
			$issues[] = 'full document tag: ' . $this->tag_list( $matches[1] );
		}
		if ( preg_match_all( '/<\s*(script|style|iframe|form|input|button|object|embed)\b/i', $html, $matches ) ) {
			$issues[] = 'unsafe tag: ' . $this->tag_list( $matches[1] );
		}
		if ( preg_match( '/<a\b[^>]*href=["\'](?!https?:\/\/|mailto:|tel:|#)[^"\']+["\']/i', $html ) ) {
			$issues[] = 'relative link';
		}
		if ( preg_match( '/<img\b[^>]*src=["\'](?!https?:\/\/)[^"\']+["\']/i', $html ) ) {
			$issues[] = 'relative image';
		}
		if ( preg_match( '/<img\b(?![^>]*alt=["\'][^"\']+["\'])[^>]*>/i', $html ) ) {
			$issues[] = 'image missing alt';
		}
		if ( preg_match( '/<h1\b/i', $html ) ) {
			$issues[] = 'h1 inside item';
		}

		return $issues;
	}

	/**
	 * Render item image previews.
	 *
	 * @param array<int, mixed> $images   Image URLs.
	 * @param int               $warnings Warning counter.
	 * @return string
	 */
	private function image_signal( array $images, int &$warnings ): string {
		$entries = $this->normalize_images( $images );
		$urls    = array_map( static fn( array $image ): string => $image['url'], $entries );
		if ( empty( $urls ) ) {
			++$warnings;
			return $this->badge( 'yellow', 'images' ) . esc_html__( 'No item-level image signal found.', 'presswow-seo' )
			. $this->recommendation(
				__( 'Add an image for this feed item. RSS can use an image enclosure, Media RSS, or an absolute image inside the item description. Use an absolute HTTPS image URL, a valid image MIME type, and descriptive alt text when the image is embedded in HTML.', 'presswow-seo' ),
				'RSS enclosure: <enclosure url="https://example.com/path/article-image.jpg" length="123456" type="image/jpeg" />' . "\n" . 'Media RSS:    <media:content url="https://example.com/path/article-image.jpg" medium="image" type="image/jpeg" />' . "\n" . 'Description:  <description><![CDATA[<p>Article summary.</p><img src="https://example.com/path/article-image.jpg" alt="Descriptive image text">]]></description>',
				'https://www.rssboard.org/rss-specification'
			);
		}

		$html = $this->badge( 'green', 'images' ) . sprintf(
			/* translators: %d: image count */
			esc_html( _n( '%d image found.', '%d images found.', count( $urls ), 'presswow-seo' ) ),
			count( $urls )
		);

		foreach ( array_slice( $entries, 0, 3 ) as $index => $image ) {
			$html .= $this->image_preview(
				$image['url'],
				sprintf(
					/* translators: %d: image number */
					__( 'Image %d', 'presswow-seo' ),
					$index + 1
				),
				$image['alt'],
				$image['source']
			);
		}

		return $html;
	}

	/**
	 * Normalize image values for rendering.
	 *
	 * @param array<int, mixed> $images Image values.
	 * @return array<int, array{url: string, source: string, alt: string}>
	 */
	private function normalize_images( array $images ): array {
		$normalized = array();
		$seen       = array();

		foreach ( $images as $image ) {
			if ( is_array( $image ) ) {
				$url    = trim( (string) ( $image['url'] ?? '' ) );
				$source = (string) ( $image['source'] ?? '' );
				$alt    = (string) ( $image['alt'] ?? '' );
			} else {
				$url    = trim( (string) $image );
				$source = '';
				$alt    = '';
			}

			if ( '' === $url || isset( $seen[ $url ] ) ) {
				continue;
			}

			$seen[ $url ] = true;
			$normalized[] = array(
				'url'    => $url,
				'source' => $source,
				'alt'    => $alt,
			);
		}

		return $normalized;
	}

	/**
	 * Render author signal.
	 *
	 * @param string $author   Author value.
	 * @param int    $warnings Warning counter.
	 * @return string
	 */
	private function author_signal( string $author, int &$warnings ): string {
		if ( '' !== $author ) {
			return $this->badge( 'green', 'author' ) . '<code>' . esc_html( $author ) . '</code>';
		}

		++$warnings;
		return $this->badge( 'yellow', 'author' ) . esc_html__( 'No item author signal found.', 'presswow-seo' )
		. $this->recommendation(
			__( 'Add an item-level author. RSS commonly uses dc:creator; Atom uses author/name; JSON Feed 1.1 uses authors.', 'presswow-seo' ),
			'RSS:  <dc:creator><![CDATA[Jane Doe]]></dc:creator>' . "\n" . 'Atom: <author><name>Jane Doe</name></author>' . "\n" . 'JSON: "authors": [{ "name": "Jane Doe" }]',
			'https://www.jsonfeed.org/version/1.1/'
		);
	}

	/**
	 * Render categories signal.
	 *
	 * @param array<int, mixed> $categories Category values.
	 * @param int               $warnings   Warning counter.
	 * @return string
	 */
	private function categories_signal( array $categories, int &$warnings ): string {
		$values = array_values( array_filter( array_map( 'strval', $categories ) ) );
		if ( ! empty( $values ) ) {
			return $this->badge( 'green', 'categories' ) . '<code>' . esc_html( implode( ', ', $values ) ) . '</code>';
		}

		++$warnings;
		return $this->badge( 'yellow', 'categories' ) . esc_html__( 'No item category or tag signal found.', 'presswow-seo' )
		. $this->recommendation(
			__( 'Add item-level category or tag signals so feed readers and automation can group articles by topic.', 'presswow-seo' ),
			'RSS:  <category>Politics</category>' . "\n" . 'Atom: <category term="Politics" />' . "\n" . 'JSON: "tags": ["Politics"]',
			'https://datatracker.ietf.org/doc/html/rfc4287'
		);
	}

	/**
	 * Render a collapsible text block.
	 *
	 * @param string $label Details label.
	 * @param string $text  Text content.
	 * @return string
	 */
	private function text_details( string $label, string $text ): string {
		return '<details class="pwseo-feed-audit__details"><summary>' . esc_html( $label ) . '</summary><pre>' . esc_html( $text ) . '</pre></details>';
	}

	/**
	 * Render HTML field summary and source.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private function html_found_summary( string $html ): string {
		$tags = $this->extract_tags( $html );
		$text = trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );

		$summary = sprintf(
			/* translators: 1: character count, 2: tag list */
			esc_html__( ' Found %1$d characters. Tags: %2$s.', 'presswow-seo' ),
			mb_strlen( $html ),
			'<code>' . esc_html( empty( $tags ) ? __( 'none', 'presswow-seo' ) : implode( ', ', array_slice( $tags, 0, 12 ) ) ) . '</code>'
		);

		return $summary . '<details class="pwseo-feed-audit__details"><summary>' . esc_html__( 'Show extracted text', 'presswow-seo' ) . '</summary><pre>' . esc_html( $text ) . '</pre></details>';
	}

	/**
	 * Render guidance for optional HTML fields.
	 *
	 * @param string $label Field label.
	 * @return string
	 */
	private function html_field_guidance( string $label ): string {
		if ( 'full content' === $label ) {
			return $this->recommendation(
				__( 'This is optional, but if you want the feed to carry the full article body, add a dedicated full-content field instead of relying only on the summary/description.', 'presswow-seo' ),
				'RSS:  <content:encoded><![CDATA[<p>Full article text.</p>]]></content:encoded>' . "\n" . 'Atom: <content type="html">&lt;p&gt;Full article text.&lt;/p&gt;</content>' . "\n" . 'JSON: "content_html": "<p>Full article text.</p>"',
				'https://www.rssboard.org/rss-specification'
			);
		}

		return $this->recommendation(
			__( 'Use clean item-level HTML fragments: paragraphs, lists, headings below H1, blockquotes, figures, and tables are fine; avoid scripts, forms, iframes, document-level tags, and relative media URLs.', 'presswow-seo' ),
			'<description><![CDATA[<p>Short summary with <a href="https://example.com/story">context</a>.</p>]]></description>',
			'https://www.rssboard.org/rss-specification'
		);
	}

	/**
	 * Extract unique tag names from HTML.
	 *
	 * @param string $html HTML.
	 * @return array<int, string>
	 */
	private function extract_tags( string $html ): array {
		if ( ! preg_match_all( '/<\s*([a-z0-9]+)/i', $html, $matches ) ) {
			return array();
		}

		$tags = array_map( static fn( string $tag ): string => '<' . strtolower( $tag ) . '>', $matches[1] );
		return array_values( array_unique( $tags ) );
	}

	/**
	 * Format exact tag names.
	 *
	 * @param array<int, string> $tags Tags.
	 * @return string
	 */
	private function tag_list( array $tags ): string {
		$tags = array_map( static fn( string $tag ): string => '<' . strtolower( $tag ) . '>', $tags );
		return implode( ', ', array_values( array_unique( $tags ) ) );
	}

	/**
	 * Check whether any issue starts with a prefix.
	 *
	 * @param array<int, string> $issues Issues.
	 * @param string            $prefix Prefix.
	 * @return bool
	 */
	private function has_issue_prefix( array $issues, string $prefix ): bool {
		foreach ( $issues as $issue ) {
			if ( str_starts_with( $issue, $prefix ) ) {
				return true;
			}
		}

		return false;
	}
}
