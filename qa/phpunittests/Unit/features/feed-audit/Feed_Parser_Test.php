<?php
/**
 * Feed parser unit tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Feed_Audit\Feed_Parser;

final class Feed_Parser_Test extends TestCase {

	public function test_parse_rss_normalizes_metadata_items_and_images(): void {
		$parser = new Feed_Parser();
		$body   = '<?xml version="1.0" encoding="UTF-8"?>'
			. '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:media="http://search.yahoo.com/mrss/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
			. '<channel><title>Example Feed</title><link>https://example.org/</link><description>Latest posts</description><language>en-US</language>'
			. '<atom:link rel="self" href="https://example.org/feed.xml" />'
			. '<item><title>First &amp; Best</title><link>https://example.org/first</link><guid>first-1</guid><pubDate>Mon, 18 May 2026 09:00:00 +0000</pubDate><dc:creator>Ada</dc:creator><category>News</category>'
			. '<description><![CDATA[Summary <img src="https://example.org/inline.jpg" alt="Inline">]]></description>'
			. '<content:encoded><![CDATA[<p>Full text</p>]]></content:encoded>'
			. '<media:content url="https://example.org/media.jpg" type="image/jpeg" />'
			. '<enclosure url="https://example.org/enclosure.jpg" type="image/jpeg" />'
			. '</item></channel></rss>';

		$feed = $parser->parse( $body, 'https://example.org/feed.xml' );

		$this->assertSame( 'rss', $feed['format'] );
		$this->assertSame( 'Example Feed', $feed['metadata']['title'] );
		$this->assertSame( 'UTF-8', $feed['metadata']['encoding'] );
		$this->assertSame( 'https://example.org/feed.xml', $feed['metadata']['self_link'] );
		$this->assertSame( 'First & Best', $feed['items'][0]['title'] );
		$this->assertSame( array( 'News' ), $feed['items'][0]['categories'] );
		$this->assertSame( 'Ada', $feed['items'][0]['author'] );
		$this->assertSame(
			array( 'https://example.org/media.jpg', 'https://example.org/enclosure.jpg', 'https://example.org/inline.jpg' ),
			array_column( $feed['items'][0]['images'], 'url' )
		);
	}

	public function test_parse_atom_normalizes_entries(): void {
		$parser = new Feed_Parser();
		$body   = '<feed xmlns="http://www.w3.org/2005/Atom" xml:lang="en"><title>Atom Feed</title><link href="https://example.org/" rel="alternate"/><link href="https://example.org/atom.xml" rel="self"/><updated>2026-05-18T09:00:00Z</updated><subtitle>Updates</subtitle><entry><title>Atom Entry</title><link href="https://example.org/atom-entry"/><id>atom-1</id><published>2026-05-18T09:00:00Z</published><author><name>Grace</name></author><category term="Engineering"/><summary>Short</summary><content type="html">&lt;p&gt;Long&lt;/p&gt;</content></entry></feed>';

		$feed = $parser->parse( $body, 'https://example.org/atom.xml' );

		$this->assertSame( 'atom', $feed['format'] );
		$this->assertSame( 'Atom Feed', $feed['metadata']['title'] );
		$this->assertSame( 'https://example.org/atom.xml', $feed['metadata']['self_link'] );
		$this->assertSame( 'Atom Entry', $feed['items'][0]['title'] );
		$this->assertSame( 'Grace', $feed['items'][0]['author'] );
		$this->assertSame( array( 'Engineering' ), $feed['items'][0]['categories'] );
	}

	public function test_parse_json_feed_normalizes_items_and_attachments(): void {
		$parser = new Feed_Parser();
		$body   = wp_json_encode(
			array(
				'version'       => 'https://jsonfeed.org/version/1.1',
				'title'         => 'JSON Feed',
				'home_page_url' => 'https://example.org/',
				'feed_url'      => 'https://example.org/feed.json',
				'language'      => 'en',
				'items'         => array(
					array(
						'id'             => 'json-1',
						'title'          => 'JSON Entry',
						'url'            => 'https://example.org/json-entry',
						'date_published' => '2026-05-18T09:00:00Z',
						'authors'        => array( array( 'name' => 'Lin' ) ),
						'tags'           => array( 'AI', 'SEO' ),
						'image'          => 'https://example.org/image.jpg',
						'attachments'    => array(
							array(
								'url'       => 'https://example.org/attached.png',
								'mime_type' => 'image/png',
							),
						),
					),
				),
			)
		);

		$feed = $parser->parse( (string) $body, 'https://example.org/feed.json' );

		$this->assertSame( 'json', $feed['format'] );
		$this->assertSame( 'JSON Feed', $feed['metadata']['title'] );
		$this->assertSame( 'JSON Entry', $feed['items'][0]['title'] );
		$this->assertSame( 'Lin', $feed['items'][0]['author'] );
		$this->assertSame( array( 'AI', 'SEO' ), $feed['items'][0]['categories'] );
		$this->assertSame(
			array( 'https://example.org/image.jpg', 'https://example.org/attached.png' ),
			array_column( $feed['items'][0]['images'], 'url' )
		);
	}

	public function test_parse_empty_and_invalid_documents_report_errors(): void {
		$parser = new Feed_Parser();

		$empty = $parser->parse( '  ', 'https://example.org/feed.xml' );
		$this->assertSame( 'unknown', $empty['format'] );
		$this->assertNotEmpty( $empty['errors'] );

		$invalid_json = $parser->parse( '{not-json', 'https://example.org/feed.json' );
		$this->assertSame( 'unknown', $invalid_json['format'] );
		$this->assertContains( 'Invalid JSON feed document.', $invalid_json['errors'] );
	}
}
