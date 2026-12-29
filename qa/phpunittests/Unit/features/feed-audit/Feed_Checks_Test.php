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

	private const FEED_URL = 'https://example.org/feed.xml';

	private const GOOD_RSS = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom"><channel><title>Example Feed</title><link>https://example.org/</link><description>Latest posts</description><language>en-US</language><atom:link rel="self" href="https://example.org/feed.xml" /><item><title>First</title><link>https://example.org/first</link><guid>first</guid><pubDate>Mon, 18 May 2026 09:00:00 +0000</pubDate><description>Summary</description></item></channel></rss>';

	private const RICH_RSS = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:media="http://search.yahoo.com/mrss/"><channel><title>Example Feed</title><link>https://example.org/</link><description>Latest posts</description><language>en-US</language><lastBuildDate>Mon, 25 May 2026 09:00:00 +0000</lastBuildDate><atom:link rel="self" href="https://example.org/feed.xml" /><image><url>https://example.org/feed-logo.png</url><title>Example Feed</title><link>https://example.org/</link></image><item><title>First</title><link>https://example.org/first</link><guid>first</guid><pubDate>Mon, 25 May 2026 09:00:00 +0000</pubDate><dc:creator>Jane Editor</dc:creator><category>News</category><description><![CDATA[<p>Summary with <a href="https://example.org/first">link</a>.</p><img src="https://example.org/first.jpg" alt="First image">]]></description><content:encoded><![CDATA[<p>Full content body.</p><figure><img src="https://example.org/full.jpg" alt="Full image"></figure>]]></content:encoded><media:content url="https://example.org/media.jpg" type="image/jpeg" /></item></channel></rss>';

	private const BAD_HTML_RSS = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Bad HTML</title><link>https://example.org/</link><description>Latest posts</description><item><title>Broken</title><link>https://example.org/broken</link><guid>broken</guid><pubDate>Mon, 25 May 2026 09:00:00 +0000</pubDate><description><![CDATA[<html><body><h1>Title</h1><script>alert(1)</script><a href="/relative">relative</a><img src="/image.jpg"></body></html>]]></description><content:encoded><![CDATA[<p>Good full content.</p>]]></content:encoded></item></channel></rss>';

	/**
	 * @param string|array<string, string> $body           Single body or URL-keyed body map.
	 * @param array<string, string>        $headers        Response headers.
	 * @param array<int, array<string, mixed>> $redirect_chain Redirect chain.
	 */
	private function fetcher( string|array $body = self::GOOD_RSS, int $status = 200, array $headers = array(), array $redirect_chain = array() ): Url_Fetcher {
		$bodies  = is_array( $body ) ? $body : array();
		$default = is_string( $body ) ? $body : self::GOOD_RSS;

		return new class( $bodies, $default, $status, $headers, $redirect_chain ) extends Url_Fetcher {
			/**
			 * @param array<string, string>            $bodies
			 * @param array<string, string>            $headers
			 * @param array<int, array<string, mixed>> $redirect_chain
			 */
			public function __construct(
				private array $bodies,
				private string $default,
				private int $status,
				private array $headers,
				private array $redirect_chain,
			) {}

			public function fetch( string $url ): array|\WP_Error {
				return array( 'body' => $this->get_body( $url ), 'status_code' => $this->status, 'headers' => $this->headers );
			}

			public function get_body( string $url ): string { return (string) ( $this->bodies[ $url ] ?? $this->default ); }
			public function get_status_code( string $url ): int { return $this->status; }
			public function get_headers( string $url ): array { return $this->headers; }
			public function get_redirect_chain( string $url ): array { return $this->redirect_chain; }
		};
	}

	public function test_consolidated_checks_preserve_all_22_ids_and_metadata(): void {
		$checks = array_merge(
			Delivery_Check::all(),
			Feed_Details_Check::all(),
			Feed_Items_Check::all(),
			Item_Html_Check::all()
		);

		$this->assertSame(
			array(
				'feed-https', 'feed-http-status', 'feed-redirects', 'feed-content-type', 'feed-cache-validators',
				'feed-format', 'feed-encoding', 'feed-title', 'feed-home-link', 'feed-description',
				'feed-language', 'feed-self-link', 'feed-image', 'feed-homepage-autodiscovery', 'feed-date',
				'feed-newest-item', 'feed-item-count', 'feed-duplicate-identifiers', 'feed-duplicate-links',
				'feed-content-mode', 'feed-description-html', 'feed-full-content-html',
			),
			array_map( static fn ( object $check ): string => $check->get_id(), $checks )
		);

		foreach ( $checks as $check ) {
			$this->assertNotSame( '', $check->get_category(), $check->get_id() );
			$this->assertNotSame( '', $check->get_name(), $check->get_id() );
			$this->assertNotSame( '', $check->get_description(), $check->get_id() );
		}
	}

	public function test_delivery_checks_distinguish_healthy_and_unhealthy_feeds(): void {
		$healthy = $this->fetcher(
			self::GOOD_RSS,
			200,
			array( 'content-type' => 'application/rss+xml; charset=UTF-8', 'last-modified' => 'Mon, 18 May 2026 09:00:00 GMT' )
		);
		foreach ( Delivery_Check::all() as $check ) {
			$result = $check->run( $healthy, self::FEED_URL );
			$this->assertSame( Audit_Result::STATUS_GREEN, $result->status, $check->get_id() );
			$this->assertSame( 100, $result->get_score(), $check->get_id() );
		}

		$unhealthy = $this->fetcher(
			self::GOOD_RSS,
			404,
			array( 'content-type' => 'text/html' ),
			array(
				array( 'url' => 'http://example.org/feed', 'status_code' => 301 ),
				array( 'url' => self::FEED_URL, 'status_code' => 200 ),
			)
		);
		$expected  = array(
			Delivery_Check::RULE_HTTP_STATUS      => Audit_Result::STATUS_RED,
			Delivery_Check::RULE_CONTENT_TYPE     => Audit_Result::STATUS_YELLOW,
			Delivery_Check::RULE_HTTPS            => Audit_Result::STATUS_YELLOW,
			Delivery_Check::RULE_CACHE_VALIDATORS => Audit_Result::STATUS_YELLOW,
			Delivery_Check::RULE_REDIRECTS        => Audit_Result::STATUS_YELLOW,
		);
		foreach ( $expected as $rule => $status ) {
			$this->assertSame( $status, ( new Delivery_Check( $rule ) )->run( $unhealthy, 'http://example.org/feed' )->status, $rule );
		}
	}

	/**
	 * @dataProvider rule_status_provider
	 */
	public function test_feed_rule_statuses( object $check, string|array $body, string $expected ): void {
		$this->assertSame( $expected, $check->run( $this->fetcher( $body ), self::FEED_URL )->status, $check->get_id() );
	}

	/** @return array<string, array{object, string|array<string, string>, string}> */
	public function rule_status_provider(): array {
		$broken_items = '<rss version="2.0"><channel><title></title><link>https://example.org/</link><item><title></title><link>not-a-url</link><guid>dup</guid><description></description></item><item><title>Second</title><link>not-a-url</link><guid>dup</guid></item></channel></rss>';
		$missing_meta = '<rss version="2.0"><channel><title>Missing</title><description>No link.</description></channel></rss>';
		$empty_item   = '<rss version="2.0"><channel><item><title>Empty</title><link>https://example.org/empty</link></item></channel></rss>';
		$fresh        = sprintf( '<rss version="2.0"><channel><title>Fresh</title><item><title>Now</title><link>https://example.org/now</link><guid>now</guid><pubDate>%s</pubDate></item></channel></rss>', gmdate( 'D, d M Y H:i:s +0000', time() - DAY_IN_SECONDS ) );
		$stale        = sprintf( '<rss version="2.0"><channel><title>Stale</title><item><title>Old</title><link>https://example.org/old</link><guid>old</guid><pubDate>%s</pubDate></item></channel></rss>', gmdate( 'D, d M Y H:i:s +0000', time() - ( 30 * DAY_IN_SECONDS ) ) );

		return array(
			'format green'            => array( new Feed_Details_Check( Feed_Details_Check::RULE_FORMAT ), self::GOOD_RSS, Audit_Result::STATUS_GREEN ),
			'format red'              => array( new Feed_Details_Check( Feed_Details_Check::RULE_FORMAT ), 'not a feed', Audit_Result::STATUS_RED ),
			'encoding green'          => array( new Feed_Details_Check( Feed_Details_Check::RULE_ENCODING ), self::RICH_RSS, Audit_Result::STATUS_GREEN ),
			'encoding yellow'         => array( new Feed_Details_Check( Feed_Details_Check::RULE_ENCODING ), '<?xml version="1.0" encoding="ISO-8859-1"?><rss version="2.0"><channel><title>Latin</title></channel></rss>', Audit_Result::STATUS_YELLOW ),
			'title green'             => array( new Feed_Details_Check( Feed_Details_Check::RULE_TITLE ), self::GOOD_RSS, Audit_Result::STATUS_GREEN ),
			'title red'               => array( new Feed_Details_Check( Feed_Details_Check::RULE_TITLE ), $broken_items, Audit_Result::STATUS_RED ),
			'home link green'         => array( new Feed_Details_Check( Feed_Details_Check::RULE_HOME_LINK ), self::RICH_RSS, Audit_Result::STATUS_GREEN ),
			'home link red'           => array( new Feed_Details_Check( Feed_Details_Check::RULE_HOME_LINK ), $missing_meta, Audit_Result::STATUS_RED ),
			'description green'       => array( new Feed_Details_Check( Feed_Details_Check::RULE_DESCRIPTION ), self::GOOD_RSS, Audit_Result::STATUS_GREEN ),
			'description red'         => array( new Feed_Details_Check( Feed_Details_Check::RULE_DESCRIPTION ), $broken_items, Audit_Result::STATUS_RED ),
			'language green'          => array( new Feed_Details_Check( Feed_Details_Check::RULE_LANGUAGE ), self::GOOD_RSS, Audit_Result::STATUS_GREEN ),
			'language yellow'         => array( new Feed_Details_Check( Feed_Details_Check::RULE_LANGUAGE ), $broken_items, Audit_Result::STATUS_YELLOW ),
			'self link green'         => array( new Feed_Details_Check( Feed_Details_Check::RULE_SELF_LINK ), self::GOOD_RSS, Audit_Result::STATUS_GREEN ),
			'self link yellow'        => array( new Feed_Details_Check( Feed_Details_Check::RULE_SELF_LINK ), $missing_meta, Audit_Result::STATUS_YELLOW ),
			'image green'             => array( new Feed_Details_Check( Feed_Details_Check::RULE_IMAGE ), self::RICH_RSS, Audit_Result::STATUS_GREEN ),
			'image yellow'            => array( new Feed_Details_Check( Feed_Details_Check::RULE_IMAGE ), $missing_meta, Audit_Result::STATUS_YELLOW ),
			'date green'              => array( new Feed_Details_Check( Feed_Details_Check::RULE_DATE ), self::RICH_RSS, Audit_Result::STATUS_GREEN ),
			'date yellow'             => array( new Feed_Details_Check( Feed_Details_Check::RULE_DATE ), $missing_meta, Audit_Result::STATUS_YELLOW ),
			'autodiscovery exact'     => array( new Feed_Details_Check( Feed_Details_Check::RULE_HOMEPAGE_AUTODISCOVERY ), array( self::FEED_URL => self::GOOD_RSS, 'https://example.org/' => '<html><head><link rel="alternate" type="application/rss+xml" href="https://example.org/feed.xml" /></head></html>' ), Audit_Result::STATUS_GREEN ),
			'autodiscovery wrong'     => array( new Feed_Details_Check( Feed_Details_Check::RULE_HOMEPAGE_AUTODISCOVERY ), array( self::FEED_URL => self::GOOD_RSS, 'https://example.org/' => '<html><head><link rel="alternate" type="application/rss+xml" href="/other-feed.xml" /></head></html>' ), Audit_Result::STATUS_YELLOW ),
			'autodiscovery missing'   => array( new Feed_Details_Check( Feed_Details_Check::RULE_HOMEPAGE_AUTODISCOVERY ), array( self::FEED_URL => self::GOOD_RSS, 'https://example.org/' => '<html><head><title>No feed</title></head></html>' ), Audit_Result::STATUS_RED ),
			'newest item fresh'       => array( new Feed_Items_Check( Feed_Items_Check::RULE_NEWEST_ITEM ), $fresh, Audit_Result::STATUS_GREEN ),
			'newest item stale'       => array( new Feed_Items_Check( Feed_Items_Check::RULE_NEWEST_ITEM ), $stale, Audit_Result::STATUS_YELLOW ),
			'newest item missing'     => array( new Feed_Items_Check( Feed_Items_Check::RULE_NEWEST_ITEM ), '<rss version="2.0"><channel><item><title>No Date</title></item></channel></rss>', Audit_Result::STATUS_RED ),
			'item count green'        => array( new Feed_Items_Check( Feed_Items_Check::RULE_ITEM_COUNT ), self::GOOD_RSS, Audit_Result::STATUS_GREEN ),
			'item count red'          => array( new Feed_Items_Check( Feed_Items_Check::RULE_ITEM_COUNT ), '<rss version="2.0"><channel><title>Empty</title></channel></rss>', Audit_Result::STATUS_RED ),
			'dup identifiers green'   => array( new Feed_Items_Check( Feed_Items_Check::RULE_DUPLICATE_IDENTIFIERS ), self::GOOD_RSS, Audit_Result::STATUS_GREEN ),
			'dup identifiers red'     => array( new Feed_Items_Check( Feed_Items_Check::RULE_DUPLICATE_IDENTIFIERS ), $broken_items, Audit_Result::STATUS_RED ),
			'dup links green'         => array( new Feed_Items_Check( Feed_Items_Check::RULE_DUPLICATE_LINKS ), self::GOOD_RSS, Audit_Result::STATUS_GREEN ),
			'dup links yellow'        => array( new Feed_Items_Check( Feed_Items_Check::RULE_DUPLICATE_LINKS ), $broken_items, Audit_Result::STATUS_YELLOW ),
			'content mode green'      => array( new Feed_Items_Check( Feed_Items_Check::RULE_CONTENT_MODE ), self::GOOD_RSS, Audit_Result::STATUS_GREEN ),
			'content mode yellow'     => array( new Feed_Items_Check( Feed_Items_Check::RULE_CONTENT_MODE ), $broken_items, Audit_Result::STATUS_YELLOW ),
			'description html green'  => array( new Item_Html_Check( Item_Html_Check::RULE_DESCRIPTION_HTML ), self::RICH_RSS, Audit_Result::STATUS_GREEN ),
			'description html unsafe' => array( new Item_Html_Check( Item_Html_Check::RULE_DESCRIPTION_HTML ), self::BAD_HTML_RSS, Audit_Result::STATUS_RED ),
			'description html empty'  => array( new Item_Html_Check( Item_Html_Check::RULE_DESCRIPTION_HTML ), $empty_item, Audit_Result::STATUS_RED ),
			'full content green'      => array( new Item_Html_Check( Item_Html_Check::RULE_FULL_CONTENT_HTML ), self::RICH_RSS, Audit_Result::STATUS_GREEN ),
			'full content bad desc'   => array( new Item_Html_Check( Item_Html_Check::RULE_FULL_CONTENT_HTML ), self::BAD_HTML_RSS, Audit_Result::STATUS_YELLOW ),
			'full content missing'    => array( new Item_Html_Check( Item_Html_Check::RULE_FULL_CONTENT_HTML ), $empty_item, Audit_Result::STATUS_YELLOW ),
		);
	}

	public function test_item_details_check_classifies_complete_warning_broken_and_missing_items(): void {
		$rich_check   = new Item_Details_Check();
		$rich_fetcher = $this->fetcher( self::RICH_RSS );

		$rich = $rich_check->run_item( $rich_fetcher, self::FEED_URL, 0 );
		$this->assertSame( Audit_Result::STATUS_GREEN, $rich->status );
		$this->assertStringContainsString( 'Jane Editor', $rich->html );
		$this->assertStringContainsString( 'https://example.org/first', $rich->html );

		$bad = ( new Item_Details_Check() )->run( $this->fetcher( '<rss version="2.0"><channel><item><title></title></item></channel></rss>' ), self::FEED_URL );
		$this->assertSame( Audit_Result::STATUS_RED, $bad->status );
		$this->assertNotSame( '', $bad->html );

		$warn = ( new Item_Details_Check() )->run( $this->fetcher( self::GOOD_RSS ), self::FEED_URL );
		$this->assertSame( Audit_Result::STATUS_YELLOW, $warn->status );
		$this->assertNotSame( '', $warn->html );

		$missing = $rich_check->run_item( $rich_fetcher, self::FEED_URL, 3 );
		$this->assertSame( Audit_Result::STATUS_RED, $missing->status );
		$this->assertNotSame( '', $missing->html );
	}
}
