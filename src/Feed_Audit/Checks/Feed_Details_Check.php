<?php
/**
 * Feed-level metadata and autodiscovery audit checks.
 *
 * @package PressWOW\SEO\Feed_Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Checks\Multi_Rule_Check_Trait;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Evaluates feed format, encoding, channel metadata, autodiscovery, and update date.
 */
final class Feed_Details_Check extends Abstract_Feed_Check {

	use Multi_Rule_Check_Trait;

	public const RULE_FORMAT                 = 'feed-format';
	public const RULE_ENCODING               = 'feed-encoding';
	public const RULE_TITLE                  = 'feed-title';
	public const RULE_HOME_LINK              = 'feed-home-link';
	public const RULE_DESCRIPTION            = 'feed-description';
	public const RULE_LANGUAGE               = 'feed-language';
	public const RULE_SELF_LINK              = 'feed-self-link';
	public const RULE_IMAGE                  = 'feed-image';
	public const RULE_HOMEPAGE_AUTODISCOVERY = 'feed-homepage-autodiscovery';
	public const RULE_DATE                   = 'feed-date';

	private const RSS_SPEC_URL  = 'https://www.rssboard.org/rss-specification';
	private const FORMAT_LABELS = array(
		'rss'  => 'RSS',
		'atom' => 'Atom',
		'json' => 'JSON Feed',
	);

	protected static function rule_definitions(): array {
		return array(
			self::RULE_FORMAT                 => array( __( 'Feed Format', 'presswow-seo' ), __( 'Checks whether the feed is parseable RSS, Atom, or JSON Feed.', 'presswow-seo' ) ),
			self::RULE_ENCODING               => array( __( 'Encoding', 'presswow-seo' ), __( 'Checks whether the feed declares UTF-8 or avoids a conflicting encoding.', 'presswow-seo' ) ),
			self::RULE_TITLE                  => array( __( 'Feed Title', 'presswow-seo' ), __( 'Checks for a human-readable feed title.', 'presswow-seo' ) ),
			self::RULE_HOME_LINK              => array( __( 'Feed Home Link', 'presswow-seo' ), __( 'Checks for the HTML page URL represented by the feed.', 'presswow-seo' ) ),
			self::RULE_DESCRIPTION            => array( __( 'Feed Description', 'presswow-seo' ), __( 'Checks for a feed description or subtitle.', 'presswow-seo' ) ),
			self::RULE_LANGUAGE               => array( __( 'Feed Language', 'presswow-seo' ), __( 'Checks for a feed language declaration.', 'presswow-seo' ) ),
			self::RULE_SELF_LINK              => array( __( 'Feed Self Link', 'presswow-seo' ), __( 'Checks for a canonical self-reference to the feed URL.', 'presswow-seo' ) ),
			self::RULE_IMAGE                  => array( __( 'Feed Image', 'presswow-seo' ), __( 'Checks for a channel/feed image.', 'presswow-seo' ) ),
			self::RULE_HOMEPAGE_AUTODISCOVERY => array( __( 'Homepage Feed Autodiscovery', 'presswow-seo' ), __( 'Checks whether the homepage advertises this feed with rel="alternate".', 'presswow-seo' ) ),
			self::RULE_DATE                   => array( __( 'Feed Date', 'presswow-seo' ), __( 'Checks for a parseable feed-level update date.', 'presswow-seo' ) ),
		);
	}

	public function get_category(): string {
		return 'feed-details';
	}

	protected function run_rule( string $rule_id, Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed = $this->parse_feed( $fetcher, $url );
		return match ( $rule_id ) {
			self::RULE_FORMAT                 => $this->run_format( $feed ),
			self::RULE_HOMEPAGE_AUTODISCOVERY => $this->run_homepage_autodiscovery( $feed, $fetcher, $url ),
			default                           => $this->check_metadata_field( $feed, $rule_id ),
		};
	}

	/** @param array<string, mixed> $feed Parsed feed. */
	private function run_format( array $feed ): Audit_Result {
		$feed_errors   = is_array( $feed['errors'] ?? null ) ? $feed['errors'] : array();
		$feed_warnings = is_array( $feed['warnings'] ?? null ) ? $feed['warnings'] : array();
		$format        = (string) ( $feed['format'] ?? 'unknown' );
		$is_unknown    = 'unknown' === $format;
		$details       = array(
			$is_unknown
				? $this->badge_line( 'red', __( 'Format', 'presswow-seo' ), esc_html__( 'Feed format could not be detected.', 'presswow-seo' ) . $this->recommendation( __( 'Publish a valid RSS 2.0, Atom, or JSON Feed document. RSS must have an rss root with a channel; Atom must have a feed root; JSON Feed must be a JSON object with version, title, and items.', 'presswow-seo' ), "<rss version=\"2.0\">\n  <channel>\n    <title>Example</title>\n    <link>https://example.com/</link>\n    <description>Latest articles</description>\n  </channel>\n</rss>", self::RSS_SPEC_URL ) )
				/* translators: %s: feed format */
				: $this->badge_line( 'green', __( 'Format', 'presswow-seo' ), sprintf( esc_html__( 'Detected %s.', 'presswow-seo' ), esc_html( self::FORMAT_LABELS[ $format ] ?? $format ) ) ),
		);
		foreach ( $feed_errors as $message ) {
			$details[] = $this->badge_line( 'red', __( 'Parse', 'presswow-seo' ), esc_html( (string) $message ) . $this->recommendation( __( 'Fix XML/JSON syntax first. Escape raw ampersands as &amp;, keep XML tags balanced, wrap HTML content in CDATA or encode it, and validate the feed after changes.', 'presswow-seo' ) ) );
		}
		foreach ( $feed_warnings as $message ) {
			$details[] = $this->badge_line( 'yellow', __( 'Warning', 'presswow-seo' ), esc_html( (string) $message ) . $this->recommendation( __( 'Review the feed structure against the selected format and remove non-standard data unless it is placed in a declared namespace or supported extension object.', 'presswow-seo' ) ) );
		}
		return new Audit_Result( Audit_Result::from_counts( count( $feed_errors ) + ( $is_unknown ? 1 : 0 ), count( $feed_warnings ) ), $this->detail_list( $details ) );
	}

	/** @param array<string, mixed> $feed Parsed feed. */
	private function check_metadata_field( array $feed, string $rule_id ): Audit_Result {
		$rss_status = 'rss' === (string) ( $feed['format'] ?? '' ) ? Audit_Result::STATUS_RED : Audit_Result::STATUS_YELLOW;
		$specs      = array(
			self::RULE_ENCODING    => array( 'encoding', __( 'Encoding', 'presswow-seo' ), Audit_Result::STATUS_YELLOW, '', __( 'Use UTF-8 for feeds. Google News technical guidance recommends UTF-8, and it avoids character corruption in feed readers.', 'presswow-seo' ), '<?xml version="1.0" encoding="UTF-8"?>', 'https://support.google.com/news/publisher-center/answer/9606708?hl=en' ),
			self::RULE_TITLE       => array( 'title', 'title', Audit_Result::STATUS_RED, __( 'Missing feed title.', 'presswow-seo' ), __( 'Add a title that clearly names the publication or section.', 'presswow-seo' ), "RSS:  <title>Example News</title>\nAtom: <title>Example News</title>\nJSON: \"title\": \"Example News\"", self::RSS_SPEC_URL ),
			self::RULE_HOME_LINK   => array( 'link', 'link', $rss_status, __( 'Missing feed home link.', 'presswow-seo' ), __( 'Add the HTML home page URL for the site or section this feed represents.', 'presswow-seo' ), "RSS:  <link>https://example.com/</link>\nAtom: <link href=\"https://example.com/\" rel=\"alternate\" />\nJSON: \"home_page_url\": \"https://example.com/\"", self::RSS_SPEC_URL ),
			self::RULE_DESCRIPTION => array( 'description', 'description', $rss_status, __( 'Missing feed description.', 'presswow-seo' ), __( 'Add a short plain-text description of what the feed contains.', 'presswow-seo' ), "RSS:  <description>Latest reporting from Example News.</description>\nAtom: <subtitle>Latest reporting from Example News.</subtitle>\nJSON: \"description\": \"Latest reporting from Example News.\"", self::RSS_SPEC_URL ),
			self::RULE_LANGUAGE    => array( 'language', 'language', Audit_Result::STATUS_YELLOW, __( 'No feed language found.', 'presswow-seo' ), __( 'Declare one primary language for the feed. RSS uses channel language; Atom uses xml:lang; JSON Feed 1.1 uses language.', 'presswow-seo' ), "RSS:  <language>en-US</language>\nAtom: <feed xml:lang=\"en-US\" xmlns=\"http://www.w3.org/2005/Atom\">\nJSON: \"language\": \"en-US\"", 'https://www.jsonfeed.org/version/1.1/' ),
			self::RULE_SELF_LINK   => array( 'self_link', 'self', Audit_Result::STATUS_YELLOW, __( 'No feed self-reference found.', 'presswow-seo' ), __( 'Add a canonical self-reference so readers can identify the feed URL they are consuming.', 'presswow-seo' ), "RSS:  <atom:link href=\"https://example.com/feed/\" rel=\"self\" type=\"application/rss+xml\" />\nAtom: <link href=\"https://example.com/feed.atom\" rel=\"self\" />\nJSON: \"feed_url\": \"https://example.com/feed.json\"", 'https://datatracker.ietf.org/doc/html/rfc4287' ),
			self::RULE_IMAGE       => array( 'image', 'image', Audit_Result::STATUS_YELLOW, __( 'No channel/feed image found.', 'presswow-seo' ), __( 'For RSS, add a channel image with url, title, and link. The RSS spec allows GIF, JPEG, or PNG; width defaults to 88 and should be no wider than 144 pixels, height defaults to 31 and should be no taller than 400 pixels. JSON Feed can use icon or favicon.', 'presswow-seo' ), "<image>\n  <url>https://example.com/feed-logo.png</url>\n  <title>Example News</title>\n  <link>https://example.com/</link>\n  <width>144</width>\n  <height>144</height>\n</image>", self::RSS_SPEC_URL ),
			self::RULE_DATE        => array( 'updated', 'date', Audit_Result::STATUS_YELLOW, __( 'No parseable feed-level update date found.', 'presswow-seo' ), __( 'Add a feed-level update date. RSS uses RFC 822-style dates in lastBuildDate or pubDate; Atom uses RFC 3339 in updated. JSON Feed has no required feed-level date, so make sure item dates are present.', 'presswow-seo' ), "RSS:  <lastBuildDate>Mon, 18 May 2026 09:00:00 +0000</lastBuildDate>\nAtom: <updated>2026-05-18T09:00:00Z</updated>", self::RSS_SPEC_URL ),
		);

		list( $key, $badge, $fail_status, $fail_text, $rec_text, $rec_example, $rec_source ) = $specs[ $rule_id ];
		$metadata = is_array( $feed['metadata'] ?? null ) ? $feed['metadata'] : array();
		$value    = (string) ( $metadata[ $key ] ?? '' );

		if ( self::RULE_ENCODING === $rule_id ) {
			if ( '' === $value || 'UTF-8' === strtoupper( $value ) ) {
				return $this->single_result( Audit_Result::STATUS_GREEN, $badge, esc_html__( 'Feed encoding is UTF-8 or not explicitly declared.', 'presswow-seo' ) );
			}
			/* translators: %s: feed encoding. */
			$fail_html = sprintf( esc_html__( 'Feed declares %s.', 'presswow-seo' ), $this->code( $value ) );
		} elseif ( self::RULE_IMAGE === $rule_id && '' !== $value ) {
			return $this->single_result( Audit_Result::STATUS_GREEN, $badge, esc_html__( 'Feed image found.', 'presswow-seo' ) . $this->image_preview( $value, __( 'Feed image', 'presswow-seo' ) ) );
		} elseif ( self::RULE_DATE === $rule_id ) {
			$updated = strtotime( $value );
			if ( false !== $updated ) {
				/* translators: %s: feed-level update date. */
				return $this->single_result( Audit_Result::STATUS_GREEN, $badge, sprintf( esc_html__( 'Found: %s', 'presswow-seo' ), $this->code( gmdate( 'Y-m-d H:i:s T', $updated ) ) ) );
			}
			$fail_html = esc_html( $fail_text );
		} elseif ( '' !== $value ) {
			/* translators: %s: feed metadata value. */
			return $this->single_result( Audit_Result::STATUS_GREEN, $badge, sprintf( esc_html__( 'Found: %s', 'presswow-seo' ), $this->code( $value ) ) );
		} else {
			$fail_html = esc_html( $fail_text );
		}

		return $this->single_result( $fail_status, $badge, $fail_html . $this->recommendation( $rec_text, $rec_example, $rec_source ) );
	}

	/** @param array<string, mixed> $feed Parsed feed. */
	private function run_homepage_autodiscovery( array $feed, Url_Fetcher $fetcher, string $url ): Audit_Result {
		$metadata = is_array( $feed['metadata'] ?? null ) ? $feed['metadata'] : array();
		$home     = (string) ( $metadata['link'] ?? '' );
		$home     = '' !== $home ? $home : $this->url_origin( $url ) . '/';
		$html     = $fetcher->get_body( $home );
		if ( '' === $html ) {
			return $this->single_result( Audit_Result::STATUS_YELLOW, 'homepage', esc_html__( 'Could not fetch the feed home page to inspect autodiscovery links.', 'presswow-seo' ) . $this->recommendation( __( 'Make sure the feed home link points to a public HTML page, then add feed autodiscovery in that page head.', 'presswow-seo' ), '<link rel="alternate" type="application/rss+xml" title="Example Feed" href="https://example.com/feed/" />' ) );
		}

		$processor      = new \WP_HTML_Tag_Processor( $html );
		$found_any      = false;
		$normalized_url = untrailingslashit( $url );
		while ( $processor->next_tag( 'LINK' ) ) {
			$rel  = $processor->get_attribute( 'rel' );
			$type = $processor->get_attribute( 'type' );
			$href = $processor->get_attribute( 'href' );
			if ( ! is_string( $rel ) || ! is_string( $type ) || ! is_string( $href ) || '' === $href || ! str_contains( strtolower( $rel ), 'alternate' ) || 1 !== preg_match( '/rss\+xml|atom\+xml|feed\+json|json/i', $type ) ) {
				continue;
			}
			$found_any = true;
			if ( untrailingslashit( \WP_Http::make_absolute_url( $href, $home ) ) === $normalized_url ) {
				/* translators: %s: feed URL found in homepage autodiscovery. */
				return $this->single_result( Audit_Result::STATUS_GREEN, 'autodiscovery', sprintf( esc_html__( 'Found on homepage: %s', 'presswow-seo' ), $this->code( $url ) ) );
			}
		}

		return $this->single_result(
			$found_any ? Audit_Result::STATUS_YELLOW : Audit_Result::STATUS_RED,
			'autodiscovery',
			esc_html( $found_any ? __( 'Homepage advertises a feed, but not this exact feed URL.', 'presswow-seo' ) : __( 'Homepage does not advertise a feed autodiscovery link.', 'presswow-seo' ) ) . $this->recommendation(
				$found_any ? __( 'Add or update the homepage feed autodiscovery link so its href points to the audited feed URL.', 'presswow-seo' ) : __( 'Add a link element in the homepage head. Feed readers and discovery tools look for rel="alternate" plus a feed media type.', 'presswow-seo' ),
				'<link rel="alternate" type="application/rss+xml" title="Example Feed" href="' . esc_url_raw( $url ) . '" />',
				'https://blog.whatwg.org/feed-autodiscovery'
			)
		);
	}
}
