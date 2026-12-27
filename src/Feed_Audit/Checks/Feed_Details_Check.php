<?php
/**
 * Feed-level metadata and autodiscovery audit checks.
 *
 * @package PressWOW\SEO\Feed_Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Evaluates feed format, encoding, channel metadata, autodiscovery, and update date.
 */
final class Feed_Details_Check extends Abstract_Feed_Check implements Audit_Check_Interface {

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

	private const RULES = array(
		self::RULE_FORMAT,
		self::RULE_ENCODING,
		self::RULE_TITLE,
		self::RULE_HOME_LINK,
		self::RULE_DESCRIPTION,
		self::RULE_LANGUAGE,
		self::RULE_SELF_LINK,
		self::RULE_IMAGE,
		self::RULE_HOMEPAGE_AUTODISCOVERY,
		self::RULE_DATE,
	);

	/**
	 * Constructor.
	 *
	 * @param string $rule_id Feed-details check rule identifier.
	 * @throws \InvalidArgumentException When an unknown rule ID is passed.
	 */
	public function __construct(
		private readonly string $rule_id,
	) {
		if ( ! in_array( $rule_id, self::RULES, true ) ) {
			throw new \InvalidArgumentException( sprintf( 'Unknown feed-details check rule: %s', esc_html( $rule_id ) ) );
		}
	}

	/**
	 * Return all feed-details check instances in registration order.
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
		return 'feed-details';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return match ( $this->rule_id ) {
			self::RULE_FORMAT                 => __( 'Feed Format', 'presswow-seo' ),
			self::RULE_ENCODING               => __( 'Encoding', 'presswow-seo' ),
			self::RULE_TITLE                  => __( 'Feed Title', 'presswow-seo' ),
			self::RULE_HOME_LINK              => __( 'Feed Home Link', 'presswow-seo' ),
			self::RULE_DESCRIPTION            => __( 'Feed Description', 'presswow-seo' ),
			self::RULE_LANGUAGE               => __( 'Feed Language', 'presswow-seo' ),
			self::RULE_SELF_LINK              => __( 'Feed Self Link', 'presswow-seo' ),
			self::RULE_IMAGE                  => __( 'Feed Image', 'presswow-seo' ),
			self::RULE_HOMEPAGE_AUTODISCOVERY => __( 'Homepage Feed Autodiscovery', 'presswow-seo' ),
			self::RULE_DATE                   => __( 'Feed Date', 'presswow-seo' ),
			default                           => '',
		};
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description(): string {
		return match ( $this->rule_id ) {
			self::RULE_FORMAT                 => __( 'Checks whether the feed is parseable RSS, Atom, or JSON Feed.', 'presswow-seo' ),
			self::RULE_ENCODING               => __( 'Checks whether the feed declares UTF-8 or avoids a conflicting encoding.', 'presswow-seo' ),
			self::RULE_TITLE                  => __( 'Checks for a human-readable feed title.', 'presswow-seo' ),
			self::RULE_HOME_LINK              => __( 'Checks for the HTML page URL represented by the feed.', 'presswow-seo' ),
			self::RULE_DESCRIPTION            => __( 'Checks for a feed description or subtitle.', 'presswow-seo' ),
			self::RULE_LANGUAGE               => __( 'Checks for a feed language declaration.', 'presswow-seo' ),
			self::RULE_SELF_LINK              => __( 'Checks for a canonical self-reference to the feed URL.', 'presswow-seo' ),
			self::RULE_IMAGE                  => __( 'Checks for a channel/feed image.', 'presswow-seo' ),
			self::RULE_HOMEPAGE_AUTODISCOVERY => __( 'Checks whether the homepage advertises this feed with rel="alternate".', 'presswow-seo' ),
			self::RULE_DATE                   => __( 'Checks for a parseable feed-level update date.', 'presswow-seo' ),
			default                           => '',
		};
	}

	/**
	 * {@inheritDoc}
	 */
	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		return match ( $this->rule_id ) {
			self::RULE_FORMAT                 => $this->run_format( $fetcher, $url ),
			self::RULE_ENCODING               => $this->run_encoding( $fetcher, $url ),
			self::RULE_TITLE                  => $this->run_title( $fetcher, $url ),
			self::RULE_HOME_LINK              => $this->run_home_link( $fetcher, $url ),
			self::RULE_DESCRIPTION            => $this->run_description( $fetcher, $url ),
			self::RULE_LANGUAGE               => $this->run_language( $fetcher, $url ),
			self::RULE_SELF_LINK              => $this->run_self_link( $fetcher, $url ),
			self::RULE_IMAGE                  => $this->run_image( $fetcher, $url ),
			self::RULE_HOMEPAGE_AUTODISCOVERY => $this->run_homepage_autodiscovery( $fetcher, $url ),
			self::RULE_DATE                   => $this->run_date( $fetcher, $url ),
			default                           => throw new \InvalidArgumentException( sprintf( 'Unknown feed-details check rule: %s', esc_html( $this->rule_id ) ) ),
		};
	}

	/**
	 * Check feed syntax and detected format.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_format( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed     = $this->parse_feed( $fetcher, $url );
		$details  = array();
		$errors   = count( $feed['errors'] );
		$warnings = count( $feed['warnings'] );

		if ( 'unknown' === $feed['format'] ) {
			++$errors;
			$details[] = $this->badge( 'red', __( 'Format', 'presswow-seo' ) ) . esc_html__( 'Feed format could not be detected.', 'presswow-seo' )
			. $this->recommendation(
				__( 'Publish a valid RSS 2.0, Atom, or JSON Feed document. RSS must have an rss root with a channel; Atom must have a feed root; JSON Feed must be a JSON object with version, title, and items.', 'presswow-seo' ),
				'<rss version="2.0">' . "\n" . '  <channel>' . "\n" . '    <title>Example</title>' . "\n" . '    <link>https://example.com/</link>' . "\n" . '    <description>Latest articles</description>' . "\n" . '  </channel>' . "\n" . '</rss>',
				'https://www.rssboard.org/rss-specification'
			);
		} else {
			$label = match ( $feed['format'] ) {
				'rss'   => 'RSS',
				'atom'  => 'Atom',
				'json'  => 'JSON Feed',
				default => (string) $feed['format'],
			};

			$details[] = $this->badge( 'green', __( 'Format', 'presswow-seo' ) ) . sprintf(
				/* translators: %s: feed format */
				esc_html__( 'Detected %s.', 'presswow-seo' ),
				esc_html( $label )
			);
		}

		foreach ( $feed['errors'] as $message ) {
			$details[] = $this->badge( 'red', __( 'Parse', 'presswow-seo' ) ) . esc_html( (string) $message )
			. $this->recommendation(
				__( 'Fix XML/JSON syntax first. Escape raw ampersands as &amp;amp;, keep XML tags balanced, wrap HTML content in CDATA or encode it, and validate the feed after changes.', 'presswow-seo' )
			);
		}

		foreach ( $feed['warnings'] as $message ) {
			$details[] = $this->badge( 'yellow', __( 'Warning', 'presswow-seo' ) ) . esc_html( (string) $message )
			. $this->recommendation(
				__( 'Review the feed structure against the selected format and remove non-standard data unless it is placed in a declared namespace or supported extension object.', 'presswow-seo' )
			);
		}

		return new Audit_Result( $this->status_from_counts( $errors, $warnings ), $this->detail_list( $details ) );
	}

	/**
	 * Check whether the feed declares UTF-8 or avoids a conflicting encoding.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_encoding( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed     = $this->parse_feed( $fetcher, $url );
		$encoding = (string) ( $feed['metadata']['encoding'] ?? '' );
		if ( '' === $encoding || 'UTF-8' === strtoupper( $encoding ) ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', __( 'Encoding', 'presswow-seo' ) ) . esc_html__( 'Feed encoding is UTF-8 or not explicitly declared.', 'presswow-seo' ) ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_YELLOW,
			$this->detail_list(
				array(
					/* translators: %s: feed encoding. */
					$this->badge( 'yellow', __( 'Encoding', 'presswow-seo' ) ) . sprintf( esc_html__( 'Feed declares %s.', 'presswow-seo' ), '<code>' . esc_html( $encoding ) . '</code>' )
						. $this->recommendation(
							__( 'Use UTF-8 for feeds. Google News technical guidance recommends UTF-8, and it avoids character corruption in feed readers.', 'presswow-seo' ),
							'<?xml version="1.0" encoding="UTF-8"?>',
							'https://support.google.com/news/publisher-center/answer/9606708?hl=en'
						),
				)
			)
		);
	}

	/**
	 * Check for a human-readable feed title.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_title( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed  = $this->parse_feed( $fetcher, $url );
		$title = (string) ( $feed['metadata']['title'] ?? '' );
		if ( '' !== $title ) {
			/* translators: %s: feed title. */
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'title' ) . sprintf( esc_html__( 'Found: %s', 'presswow-seo' ), '<code>' . esc_html( $title ) . '</code>' ) ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_RED,
			$this->detail_list(
				array(
					$this->badge( 'red', 'title' ) . esc_html__( 'Missing feed title.', 'presswow-seo' ) . $this->recommendation(
						__( 'Add a title that clearly names the publication or section.', 'presswow-seo' ),
						'RSS:  <title>Example News</title>' . "\n" . 'Atom: <title>Example News</title>' . "\n" . 'JSON: "title": "Example News"',
						'https://www.rssboard.org/rss-specification'
					),
				)
			)
		);
	}

	/**
	 * Check for the HTML home link represented by the feed.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_home_link( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed = $this->parse_feed( $fetcher, $url );
		$link = (string) ( $feed['metadata']['link'] ?? '' );
		if ( '' !== $link ) {
			/* translators: %s: feed home URL. */
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'link' ) . sprintf( esc_html__( 'Found: %s', 'presswow-seo' ), '<code>' . esc_html( $link ) . '</code>' ) ) ) );
		}

		$status = 'rss' === (string) $feed['format'] ? Audit_Result::STATUS_RED : Audit_Result::STATUS_YELLOW;

		return new Audit_Result(
			$status,
			$this->detail_list(
				array(
					$this->badge( Audit_Result::STATUS_RED === $status ? 'red' : 'yellow', 'link' ) . esc_html__( 'Missing feed home link.', 'presswow-seo' ) . $this->recommendation(
						__( 'Add the HTML home page URL for the site or section this feed represents.', 'presswow-seo' ),
						'RSS:  <link>https://example.com/</link>' . "\n" . 'Atom: <link href="https://example.com/" rel="alternate" />' . "\n" . 'JSON: "home_page_url": "https://example.com/"',
						'https://www.rssboard.org/rss-specification'
					),
				)
			)
		);
	}

	/**
	 * Check for a feed description or subtitle.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_description( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed        = $this->parse_feed( $fetcher, $url );
		$description = (string) ( $feed['metadata']['description'] ?? '' );
		if ( '' !== $description ) {
			/* translators: %s: feed description. */
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'description' ) . sprintf( esc_html__( 'Found: %s', 'presswow-seo' ), '<code>' . esc_html( $description ) . '</code>' ) ) ) );
		}

		$status = 'rss' === (string) $feed['format'] ? Audit_Result::STATUS_RED : Audit_Result::STATUS_YELLOW;

		return new Audit_Result(
			$status,
			$this->detail_list(
				array(
					$this->badge( Audit_Result::STATUS_RED === $status ? 'red' : 'yellow', 'description' ) . esc_html__( 'Missing feed description.', 'presswow-seo' ) . $this->recommendation(
						__( 'Add a short plain-text description of what the feed contains.', 'presswow-seo' ),
						'RSS:  <description>Latest reporting from Example News.</description>' . "\n" . 'Atom: <subtitle>Latest reporting from Example News.</subtitle>' . "\n" . 'JSON: "description": "Latest reporting from Example News."',
						'https://www.rssboard.org/rss-specification'
					),
				)
			)
		);
	}

	/**
	 * Check for a feed language declaration.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_language( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed = $this->parse_feed( $fetcher, $url );
		$lang = (string) ( $feed['metadata']['language'] ?? '' );
		if ( '' !== $lang ) {
			/* translators: %s: feed language code. */
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'language' ) . sprintf( esc_html__( 'Found: %s', 'presswow-seo' ), '<code>' . esc_html( $lang ) . '</code>' ) ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_YELLOW,
			$this->detail_list(
				array(
					$this->badge( 'yellow', 'language' ) . esc_html__( 'No feed language found.', 'presswow-seo' ) . $this->recommendation(
						__( 'Declare one primary language for the feed. RSS uses channel language; Atom uses xml:lang; JSON Feed 1.1 uses language.', 'presswow-seo' ),
						'RSS:  <language>en-US</language>' . "\n" . 'Atom: <feed xml:lang="en-US" xmlns="http://www.w3.org/2005/Atom">' . "\n" . 'JSON: "language": "en-US"',
						'https://www.jsonfeed.org/version/1.1/'
					),
				)
			)
		);
	}

	/**
	 * Check for a canonical self-reference to the feed URL.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_self_link( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed = $this->parse_feed( $fetcher, $url );
		$self = (string) ( $feed['metadata']['self_link'] ?? '' );
		if ( '' !== $self ) {
			/* translators: %s: feed self-reference URL. */
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'self' ) . sprintf( esc_html__( 'Found: %s', 'presswow-seo' ), '<code>' . esc_html( $self ) . '</code>' ) ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_YELLOW,
			$this->detail_list(
				array(
					$this->badge( 'yellow', 'self' ) . esc_html__( 'No feed self-reference found.', 'presswow-seo' ) . $this->recommendation(
						__( 'Add a canonical self-reference so readers can identify the feed URL they are consuming.', 'presswow-seo' ),
						'RSS:  <atom:link href="https://example.com/feed/" rel="self" type="application/rss+xml" />' . "\n" . 'Atom: <link href="https://example.com/feed.atom" rel="self" />' . "\n" . 'JSON: "feed_url": "https://example.com/feed.json"',
						'https://datatracker.ietf.org/doc/html/rfc4287'
					),
				)
			)
		);
	}

	/**
	 * Check for a channel/feed image.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_image( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed  = $this->parse_feed( $fetcher, $url );
		$image = (string) ( $feed['metadata']['image'] ?? '' );
		if ( '' !== $image ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'image' ) . esc_html__( 'Feed image found.', 'presswow-seo' ) . $this->image_preview( $image, __( 'Feed image', 'presswow-seo' ) ) ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_YELLOW,
			$this->detail_list(
				array(
					$this->badge( 'yellow', 'image' ) . esc_html__( 'No channel/feed image found.', 'presswow-seo' ) . $this->recommendation(
						__( 'For RSS, add a channel image with url, title, and link. The RSS spec allows GIF, JPEG, or PNG; width defaults to 88 and should be no wider than 144 pixels, height defaults to 31 and should be no taller than 400 pixels. JSON Feed can use icon or favicon.', 'presswow-seo' ),
						'<image>' . "\n" . '  <url>https://example.com/feed-logo.png</url>' . "\n" . '  <title>Example News</title>' . "\n" . '  <link>https://example.com/</link>' . "\n" . '  <width>144</width>' . "\n" . '  <height>144</height>' . "\n" . '</image>',
						'https://www.rssboard.org/rss-specification'
					),
				)
			)
		);
	}

	/**
	 * Check whether the homepage advertises this feed with rel="alternate".
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_homepage_autodiscovery( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed = $this->parse_feed( $fetcher, $url );
		$home = (string) ( $feed['metadata']['link'] ?? '' );
		if ( '' === $home ) {
			$parts = wp_parse_url( $url );
			$home  = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . '/';
		}

		$html = $fetcher->get_body( $home );
		if ( '' === $html ) {
			return new Audit_Result(
				Audit_Result::STATUS_YELLOW,
				$this->detail_list(
					array(
						$this->badge( 'yellow', 'homepage' ) . esc_html__( 'Could not fetch the feed home page to inspect autodiscovery links.', 'presswow-seo' ) . $this->recommendation(
							__( 'Make sure the feed home link points to a public HTML page, then add feed autodiscovery in that page head.', 'presswow-seo' ),
							'<link rel="alternate" type="application/rss+xml" title="Example Feed" href="https://example.com/feed/" />'
						),
					)
				)
			);
		}

		preg_match_all( '/<link\s+[^>]*>/i', $html, $matches );
		$found_feed_link = false;
		$found_exact     = false;
		$normalized_url  = untrailingslashit( $url );

		foreach ( $matches[0] as $tag ) {
			if ( ! preg_match( '/rel=["\'][^"\']*alternate[^"\']*["\']/i', $tag ) || ! preg_match( '/type=["\']([^"\']+)["\']/i', $tag, $type_match ) || ! preg_match( '/href=["\']([^"\']+)["\']/i', $tag, $href_match ) ) {
				continue;
			}

			$type = strtolower( $type_match[1] );
			if ( ! str_contains( $type, 'rss+xml' ) && ! str_contains( $type, 'atom+xml' ) && ! str_contains( $type, 'feed+json' ) && ! str_contains( $type, 'json' ) ) {
				continue;
			}

			$found_feed_link = true;
			$href            = html_entity_decode( $href_match[1], ENT_QUOTES, 'UTF-8' );
			if ( ! $this->is_http_url( $href ) ) {
				$href = rtrim( $home, '/' ) . '/' . ltrim( $href, '/' );
			}
			if ( untrailingslashit( $href ) === $normalized_url ) {
				$found_exact = true;
				break;
			}
		}

		if ( $found_exact ) {
			/* translators: %s: feed URL found in homepage autodiscovery. */
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'autodiscovery' ) . sprintf( esc_html__( 'Found on homepage: %s', 'presswow-seo' ), '<code>' . esc_html( $url ) . '</code>' ) ) ) );
		}

		if ( $found_feed_link ) {
			return new Audit_Result(
				Audit_Result::STATUS_YELLOW,
				$this->detail_list(
					array(
						$this->badge( 'yellow', 'autodiscovery' ) . esc_html__( 'Homepage advertises a feed, but not this exact feed URL.', 'presswow-seo' ) . $this->recommendation(
							__( 'Add or update the homepage feed autodiscovery link so its href points to the audited feed URL.', 'presswow-seo' ),
							'<link rel="alternate" type="application/rss+xml" title="Example Feed" href="' . esc_url( $url ) . '" />',
							'https://blog.whatwg.org/feed-autodiscovery'
						),
					)
				)
			);
		}

		return new Audit_Result(
			Audit_Result::STATUS_RED,
			$this->detail_list(
				array(
					$this->badge( 'red', 'autodiscovery' ) . esc_html__( 'Homepage does not advertise a feed autodiscovery link.', 'presswow-seo' ) . $this->recommendation(
						__( 'Add a link element in the homepage head. Feed readers and discovery tools look for rel="alternate" plus a feed media type.', 'presswow-seo' ),
						'<link rel="alternate" type="application/rss+xml" title="Example Feed" href="' . esc_url( $url ) . '" />',
						'https://blog.whatwg.org/feed-autodiscovery'
					),
				)
			)
		);
	}

	/**
	 * Check for a parseable feed-level update date.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher.
	 * @param string      $url     Feed URL.
	 * @return Audit_Result
	 */
	private function run_date( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$feed    = $this->parse_feed( $fetcher, $url );
		$updated = strtotime( (string) ( $feed['metadata']['updated'] ?? '' ) );
		if ( false !== $updated ) {
			/* translators: %s: feed-level update date. */
			return new Audit_Result( Audit_Result::STATUS_GREEN, $this->detail_list( array( $this->badge( 'green', 'date' ) . sprintf( esc_html__( 'Found: %s', 'presswow-seo' ), '<code>' . esc_html( gmdate( 'Y-m-d H:i:s T', $updated ) ) . '</code>' ) ) ) );
		}

		return new Audit_Result(
			Audit_Result::STATUS_YELLOW,
			$this->detail_list(
				array(
					$this->badge( 'yellow', 'date' ) . esc_html__( 'No parseable feed-level update date found.', 'presswow-seo' ) . $this->recommendation(
						__( 'Add a feed-level update date. RSS uses RFC 822-style dates in lastBuildDate or pubDate; Atom uses RFC 3339 in updated. JSON Feed has no required feed-level date, so make sure item dates are present.', 'presswow-seo' ),
						'RSS:  <lastBuildDate>Mon, 18 May 2026 09:00:00 +0000</lastBuildDate>' . "\n" . 'Atom: <updated>2026-05-18T09:00:00Z</updated>',
						'https://www.rssboard.org/rss-specification'
					),
				)
			)
		);
	}
}
