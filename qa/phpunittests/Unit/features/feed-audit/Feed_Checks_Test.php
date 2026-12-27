<?php
/**
 * Feed audit check unit tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Feed_Audit\Checks\Delivery_Check;
use PressWOW\SEO\Feed_Audit\Checks\Feed_Details_Check;
use PressWOW\SEO\Feed_Audit\Checks\Feed_Items_Check;
use PressWOW\SEO\Feed_Audit\Checks\Item_Details_Check;
use PressWOW\SEO\Feed_Audit\Checks\Item_Html_Check;

final class Feed_Checks_Test extends TestCase {

	private const GOOD_RSS = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom"><channel><title>Example Feed</title><link>https://example.org/</link><description>Latest posts</description><language>en-US</language><atom:link rel="self" href="https://example.org/feed.xml" /><item><title>First</title><link>https://example.org/first</link><guid>first</guid><pubDate>Mon, 18 May 2026 09:00:00 +0000</pubDate><description>Summary</description></item></channel></rss>';

	private const RICH_RSS = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:media="http://search.yahoo.com/mrss/"><channel><title>Example Feed</title><link>https://example.org/</link><description>Latest posts</description><language>en-US</language><lastBuildDate>Mon, 25 May 2026 09:00:00 +0000</lastBuildDate><atom:link rel="self" href="https://example.org/feed.xml" /><image><url>https://example.org/feed-logo.png</url><title>Example Feed</title><link>https://example.org/</link></image><item><title>First</title><link>https://example.org/first</link><guid>first</guid><pubDate>Mon, 25 May 2026 09:00:00 +0000</pubDate><dc:creator>Jane Editor</dc:creator><category>News</category><description><![CDATA[<p>Summary with <a href="https://example.org/first">link</a>.</p><img src="https://example.org/first.jpg" alt="First image">]]></description><content:encoded><![CDATA[<p>Full content body.</p><figure><img src="https://example.org/full.jpg" alt="Full image"></figure>]]></content:encoded><media:content url="https://example.org/media.jpg" type="image/jpeg" /></item></channel></rss>';

	private const BAD_HTML_RSS = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Bad HTML</title><link>https://example.org/</link><description>Latest posts</description><item><title>Broken</title><link>https://example.org/broken</link><guid>broken</guid><pubDate>Mon, 25 May 2026 09:00:00 +0000</pubDate><description><![CDATA[<html><body><h1>Title</h1><script>alert(1)</script><a href="/relative">relative</a><img src="/image.jpg"></body></html>]]></description><content:encoded><![CDATA[<p>Good full content.</p>]]></content:encoded></item></channel></rss>';

	private function fetcher( string $body = self::GOOD_RSS, int $status = 200, array $headers = array(), array $redirect_chain = array() ): Url_Fetcher {
		return new class( $body, $status, $headers, $redirect_chain ) extends Url_Fetcher {
			public function __construct(
				private string $body,
				private int $status,
				private array $headers,
				private array $redirect_chain,
			) {}

			public function fetch( string $url ): array|\WP_Error {
				return array(
					'body'        => $this->body,
					'status_code' => $this->status,
					'headers'     => $this->headers,
				);
			}

			public function get_body( string $url ): string {
				return $this->body;
			}

			public function get_status_code( string $url ): int {
				return $this->status;
			}

			public function get_headers( string $url ): array {
				return $this->headers;
			}

			public function get_redirect_chain( string $url ): array {
				return $this->redirect_chain;
			}
		};
	}

	private function mapped_fetcher( array $bodies, string $default_body = self::GOOD_RSS ): Url_Fetcher {
		return new class( $bodies, $default_body ) extends Url_Fetcher {
			public function __construct(
				private array $bodies,
				private string $default_body,
			) {}

			public function fetch( string $url ): array|\WP_Error {
				return array(
					'body'        => $this->get_body( $url ),
					'status_code' => 200,
					'headers'     => array(),
				);
			}

			public function get_body( string $url ): string {
				return (string) ( $this->bodies[ $url ] ?? $this->default_body );
			}

			public function get_status_code( string $url ): int {
				return 200;
			}

			public function get_headers( string $url ): array {
				return array();
			}

			public function get_redirect_chain( string $url ): array {
				return array();
			}
		};
	}

	public function test_consolidated_checks_preserve_all_22_ids_and_order(): void {
		$checks = array_merge(
			Delivery_Check::all(),
			Feed_Details_Check::all(),
			Feed_Items_Check::all(),
			Item_Html_Check::all()
		);

		$ids = array_map( static fn( object $check ): string => $check->get_id(), $checks );

		$this->assertSame(
			array(
				'feed-https',
				'feed-http-status',
				'feed-redirects',
				'feed-content-type',
				'feed-cache-validators',
				'feed-format',
				'feed-encoding',
				'feed-title',
				'feed-home-link',
				'feed-description',
				'feed-language',
				'feed-self-link',
				'feed-image',
				'feed-homepage-autodiscovery',
				'feed-date',
				'feed-newest-item',
				'feed-item-count',
				'feed-duplicate-identifiers',
				'feed-duplicate-links',
				'feed-content-mode',
				'feed-description-html',
				'feed-full-content-html',
			),
			$ids
		);

		foreach ( $checks as $check ) {
			$this->assertNotSame( '', $check->get_category(), $check->get_id() );
			$this->assertNotSame( '', $check->get_name(), $check->get_id() );
			$this->assertNotSame( '', $check->get_description(), $check->get_id() );
		}
	}

	public function test_delivery_checks_report_green_for_healthy_feed(): void {
		$fetcher = $this->fetcher(
			self::GOOD_RSS,
			200,
			array(
				'content-type'  => 'application/rss+xml; charset=UTF-8',
				'last-modified' => 'Mon, 18 May 2026 09:00:00 GMT',
			)
		);

		foreach ( Delivery_Check::all() as $check ) {
			$result = $check->run( $fetcher, 'https://example.org/feed.xml' );
			$this->assertSame( Audit_Result::STATUS_GREEN, $result->status, $check->get_id() );
			$this->assertSame( 100, $result->get_score(), $check->get_id() );
		}
	}

	public function test_delivery_checks_report_warning_or_error_for_unhealthy_feed(): void {
		$fetcher = $this->fetcher(
			self::GOOD_RSS,
			404,
			array( 'content-type' => 'text/html' ),
			array(
				array( 'url' => 'http://example.org/feed', 'status_code' => 301 ),
				array( 'url' => 'https://example.org/feed.xml', 'status_code' => 200 ),
			)
		);

		$this->assertSame( Audit_Result::STATUS_RED, ( new Delivery_Check( Delivery_Check::RULE_HTTP_STATUS ) )->run( $fetcher, 'http://example.org/feed' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, ( new Delivery_Check( Delivery_Check::RULE_CONTENT_TYPE ) )->run( $fetcher, 'http://example.org/feed' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, ( new Delivery_Check( Delivery_Check::RULE_HTTPS ) )->run( $fetcher, 'http://example.org/feed' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, ( new Delivery_Check( Delivery_Check::RULE_CACHE_VALIDATORS ) )->run( $fetcher, 'http://example.org/feed' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, ( new Delivery_Check( Delivery_Check::RULE_REDIRECTS ) )->run( $fetcher, 'http://example.org/feed' )->status );
	}

	public function test_feed_metadata_checks_report_green_for_complete_feed(): void {
		$fetcher = $this->fetcher();

		foreach (
			array(
				new Feed_Details_Check( Feed_Details_Check::RULE_FORMAT ),
				new Feed_Details_Check( Feed_Details_Check::RULE_TITLE ),
				new Feed_Details_Check( Feed_Details_Check::RULE_DESCRIPTION ),
				new Feed_Details_Check( Feed_Details_Check::RULE_LANGUAGE ),
				new Feed_Details_Check( Feed_Details_Check::RULE_SELF_LINK ),
				new Feed_Items_Check( Feed_Items_Check::RULE_ITEM_COUNT ),
				new Feed_Items_Check( Feed_Items_Check::RULE_CONTENT_MODE ),
				new Feed_Items_Check( Feed_Items_Check::RULE_DUPLICATE_LINKS ),
				new Feed_Items_Check( Feed_Items_Check::RULE_DUPLICATE_IDENTIFIERS ),
			) as $check
		) {
			$this->assertSame( Audit_Result::STATUS_GREEN, $check->run( $fetcher, 'https://example.org/feed.xml' )->status, $check->get_id() );
		}
	}

	public function test_feed_item_checks_flag_missing_and_duplicate_item_data(): void {
		$body    = '<rss version="2.0"><channel><title></title><link>https://example.org/</link><item><title></title><link>not-a-url</link><guid>dup</guid><description></description></item><item><title>Second</title><link>not-a-url</link><guid>dup</guid></item></channel></rss>';
		$fetcher = $this->fetcher( $body );

		$this->assertSame( Audit_Result::STATUS_RED, ( new Feed_Details_Check( Feed_Details_Check::RULE_TITLE ) )->run( $fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_RED, ( new Feed_Details_Check( Feed_Details_Check::RULE_DESCRIPTION ) )->run( $fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, ( new Feed_Details_Check( Feed_Details_Check::RULE_LANGUAGE ) )->run( $fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, ( new Feed_Items_Check( Feed_Items_Check::RULE_CONTENT_MODE ) )->run( $fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, ( new Feed_Items_Check( Feed_Items_Check::RULE_DUPLICATE_LINKS ) )->run( $fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_RED, ( new Feed_Items_Check( Feed_Items_Check::RULE_DUPLICATE_IDENTIFIERS ) )->run( $fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_RED, ( new Feed_Items_Check( Feed_Items_Check::RULE_ITEM_COUNT ) )->run( $this->fetcher( '<rss version="2.0"><channel><title>Empty</title></channel></rss>' ), 'https://example.org/feed.xml' )->status );
	}

	public function test_feed_detail_checks_cover_home_image_date_self_link_format_and_encoding(): void {
		$rich_fetcher = $this->fetcher( self::RICH_RSS );

		$this->assertSame( Audit_Result::STATUS_GREEN, ( new Feed_Details_Check( Feed_Details_Check::RULE_HOME_LINK ) )->run( $rich_fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_GREEN, ( new Feed_Details_Check( Feed_Details_Check::RULE_IMAGE ) )->run( $rich_fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_GREEN, ( new Feed_Details_Check( Feed_Details_Check::RULE_DATE ) )->run( $rich_fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_GREEN, ( new Feed_Details_Check( Feed_Details_Check::RULE_ENCODING ) )->run( $rich_fetcher, 'https://example.org/feed.xml' )->status );

		$missing_fetcher = $this->fetcher( '<rss version="2.0"><channel><title>Missing</title><description>No link.</description></channel></rss>' );

		$this->assertSame( Audit_Result::STATUS_RED, ( new Feed_Details_Check( Feed_Details_Check::RULE_HOME_LINK ) )->run( $missing_fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, ( new Feed_Details_Check( Feed_Details_Check::RULE_IMAGE ) )->run( $missing_fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, ( new Feed_Details_Check( Feed_Details_Check::RULE_DATE ) )->run( $missing_fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, ( new Feed_Details_Check( Feed_Details_Check::RULE_SELF_LINK ) )->run( $missing_fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_RED, ( new Feed_Details_Check( Feed_Details_Check::RULE_FORMAT ) )->run( $this->fetcher( 'not a feed' ), 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, ( new Feed_Details_Check( Feed_Details_Check::RULE_ENCODING ) )->run( $this->fetcher( '<?xml version="1.0" encoding="ISO-8859-1"?><rss version="2.0"><channel><title>Latin</title></channel></rss>' ), 'https://example.org/feed.xml' )->status );
	}

	public function test_newest_item_check_reports_fresh_stale_and_missing_dates(): void {
		$fresh = sprintf(
			'<rss version="2.0"><channel><title>Fresh</title><item><title>Now</title><link>https://example.org/now</link><guid>now</guid><pubDate>%s</pubDate></item></channel></rss>',
			gmdate( 'D, d M Y H:i:s +0000', time() - DAY_IN_SECONDS )
		);
		$stale = sprintf(
			'<rss version="2.0"><channel><title>Stale</title><item><title>Old</title><link>https://example.org/old</link><guid>old</guid><pubDate>%s</pubDate></item></channel></rss>',
			gmdate( 'D, d M Y H:i:s +0000', time() - ( 30 * DAY_IN_SECONDS ) )
		);

		$check = new Feed_Items_Check( Feed_Items_Check::RULE_NEWEST_ITEM );

		$this->assertSame( Audit_Result::STATUS_GREEN, $check->run( $this->fetcher( $fresh ), 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, $check->run( $this->fetcher( $stale ), 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_RED, $check->run( $this->fetcher( '<rss version="2.0"><channel><item><title>No Date</title></item></channel></rss>' ), 'https://example.org/feed.xml' )->status );
	}

	public function test_homepage_autodiscovery_detects_exact_wrong_and_missing_feed_links(): void {
		$feed_url = 'https://example.org/feed.xml';
		$check    = new Feed_Details_Check( Feed_Details_Check::RULE_HOMEPAGE_AUTODISCOVERY );

		$exact = $this->mapped_fetcher(
			array(
				$feed_url              => self::GOOD_RSS,
				'https://example.org/' => '<html><head><link rel="alternate" type="application/rss+xml" href="https://example.org/feed.xml" /></head></html>',
			)
		);
		$this->assertSame( Audit_Result::STATUS_GREEN, $check->run( $exact, $feed_url )->status );

		$wrong = $this->mapped_fetcher(
			array(
				$feed_url              => self::GOOD_RSS,
				'https://example.org/' => '<html><head><link rel="alternate" type="application/rss+xml" href="/other-feed.xml" /></head></html>',
			)
		);
		$this->assertSame( Audit_Result::STATUS_YELLOW, $check->run( $wrong, $feed_url )->status );

		$missing = $this->mapped_fetcher(
			array(
				$feed_url              => self::GOOD_RSS,
				'https://example.org/' => '<html><head><title>No feed</title></head></html>',
			)
		);
		$this->assertSame( Audit_Result::STATUS_RED, $check->run( $missing, $feed_url )->status );
	}

	public function test_html_structure_checks_cover_clean_missing_and_unsafe_fragments(): void {
		$rich_fetcher      = $this->fetcher( self::RICH_RSS );
		$description_check = new Item_Html_Check( Item_Html_Check::RULE_DESCRIPTION_HTML );
		$content_check     = new Item_Html_Check( Item_Html_Check::RULE_FULL_CONTENT_HTML );

		$this->assertSame( Audit_Result::STATUS_GREEN, $description_check->run( $rich_fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_GREEN, $content_check->run( $rich_fetcher, 'https://example.org/feed.xml' )->status );

		$bad_fetcher = $this->fetcher( self::BAD_HTML_RSS );

		$this->assertSame( Audit_Result::STATUS_RED, $description_check->run( $bad_fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, $content_check->run( $bad_fetcher, 'https://example.org/feed.xml' )->status );

		$missing_fetcher = $this->fetcher( '<rss version="2.0"><channel><item><title>Empty</title><link>https://example.org/empty</link></item></channel></rss>' );

		$this->assertSame( Audit_Result::STATUS_RED, $description_check->run( $missing_fetcher, 'https://example.org/feed.xml' )->status );
		$this->assertSame( Audit_Result::STATUS_YELLOW, $content_check->run( $missing_fetcher, 'https://example.org/feed.xml' )->status );
	}

	public function test_item_details_check_renders_per_item_diagnostics(): void {
		$check        = new Item_Details_Check();
		$rich_fetcher = $this->fetcher( self::RICH_RSS );
		$result       = $check->run_item( $rich_fetcher, 'https://example.org/feed.xml', 0 );

		$this->assertSame( Audit_Result::STATUS_GREEN, $result->status );
		$this->assertStringContainsString( 'Run SEO Audit', $result->html );
		$this->assertStringContainsString( 'Jane Editor', $result->html );
		$this->assertStringContainsString( 'Image 1', $result->html );

		$bad_result = $check->run( $this->fetcher( '<rss version="2.0"><channel><item><title></title></item></channel></rss>' ), 'https://example.org/feed.xml' );

		$this->assertSame( Audit_Result::STATUS_RED, $bad_result->status );
		$this->assertStringContainsString( 'Missing item title', $bad_result->html );
		$this->assertStringContainsString( 'Missing or invalid article URL', $bad_result->html );
		$this->assertStringContainsString( 'Missing or unparseable item date', $bad_result->html );
		$this->assertStringContainsString( 'Missing item id/GUID', $bad_result->html );
		$this->assertStringContainsString( 'No description/summary or full content found', $bad_result->html );

		$warn_result = $check->run( $this->fetcher( self::GOOD_RSS ), 'https://example.org/feed.xml' );

		$this->assertSame( Audit_Result::STATUS_YELLOW, $warn_result->status );
		$this->assertStringContainsString( 'No item author signal found', $warn_result->html );
		$this->assertStringContainsString( 'No item category or tag signal found', $warn_result->html );
		$this->assertStringContainsString( 'No item-level image signal found', $warn_result->html );

		$missing_result = $check->run_item( $rich_fetcher, 'https://example.org/feed.xml', 3 );

		$this->assertSame( Audit_Result::STATUS_RED, $missing_result->status );
		$this->assertStringContainsString( 'Feed item no longer exists', $missing_result->html );
	}
}
