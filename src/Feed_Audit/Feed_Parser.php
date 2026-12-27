<?php
/**
 * Feed parser for Feed Audit.
 *
 * @package PressWOW\SEO\Feed_Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit;

/**
 * Normalizes RSS, Atom, and JSON Feed documents for audit checks.
 *
 * @phpstan-type ParsedFeed array{format: string, metadata: array<string, mixed>, items: array<int, array<string, mixed>>, errors: array<int, string>, warnings: array<int, string>}
 */
class Feed_Parser {

	/**
	 * Atom namespace.
	 */
	private const NS_ATOM = 'http://www.w3.org/2005/Atom';

	/**
	 * Media RSS namespace.
	 */
	private const NS_MEDIA = 'http://search.yahoo.com/mrss/';

	/**
	 * Dublin Core namespace.
	 */
	private const NS_DC = 'http://purl.org/dc/elements/1.1/';

	/**
	 * Content module namespace.
	 */
	private const NS_CONTENT = 'http://purl.org/rss/1.0/modules/content/';

	/**
	 * Parse and normalize a feed body.
	 *
	 * @param string $body Feed response body.
	 * @param string $url  Feed URL.
	 * @return ParsedFeed
	 */
	public function parse( string $body, string $url ): array {
		$result = array(
			'format'   => 'unknown',
			'metadata' => array(
				'feed_url'    => $url,
				'title'       => '',
				'link'        => '',
				'description' => '',
				'language'    => '',
				'updated'     => '',
				'self_link'   => '',
				'image'       => '',
				'encoding'    => $this->detect_encoding( $body ),
			),
			'items'    => array(),
			'errors'   => array(),
			'warnings' => array(),
		);

		if ( '' === trim( $body ) ) {
			$result['errors'][] = __( 'Feed response body is empty.', 'presswow-seo' );
			return $result;
		}

		$trimmed = ltrim( $body );
		if ( str_starts_with( $trimmed, '{' ) ) {
			return $this->parse_json_feed( $body, $result );
		}

		return $this->parse_xml_feed( $body, $result );
	}

	/**
	 * Parse XML-based RSS or Atom feed.
	 *
	 * @param string $body   Feed body.
	 * @param ParsedFeed $result Existing normalized result.
	 * @return ParsedFeed
	 */
	private function parse_xml_feed( string $body, array $result ): array {
		$previous = libxml_use_internal_errors( true );
		libxml_clear_errors();

		$xml = simplexml_load_string( $body );
		if ( false === $xml ) {
			foreach ( libxml_get_errors() as $error ) {
				$result['errors'][] = trim( $error->message );
			}
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
			return $result;
		}

		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$root_name = strtolower( $xml->getName() );

		if ( 'rss' === $root_name && isset( $xml->channel ) ) {
			return $this->parse_rss( $xml, $result );
		}

		if ( 'feed' === $root_name ) {
			return $this->parse_atom( $xml, $result );
		}

		$result['errors'][] = __( 'Unsupported XML feed format. Expected RSS 2.0 or Atom.', 'presswow-seo' );
		return $result;
	}

	/**
	 * Parse RSS 2.0.
	 *
	 * @param \SimpleXMLElement $xml    XML root.
	 * @param ParsedFeed        $result Existing result.
	 * @return ParsedFeed
	 */
	private function parse_rss( \SimpleXMLElement $xml, array $result ): array {
		$channel            = $xml->channel;
		$result['format']   = 'rss';
		$result['metadata'] = array_merge(
			$result['metadata'],
			array(
				'title'       => $this->text( $channel->title ),
				'link'        => $this->text( $channel->link ),
				'description' => $this->text( $channel->description ),
				'language'    => $this->text( $channel->language ),
				'updated'     => '' !== $this->text( $channel->lastBuildDate ) ? $this->text( $channel->lastBuildDate ) : $this->text( $channel->pubDate ),
				'image'       => isset( $channel->image->url ) ? $this->text( $channel->image->url ) : '',
				'self_link'   => $this->get_atom_self_link( $channel ),
			)
		);

		foreach ( $channel->item as $item ) {
			$dc       = $item->children( self::NS_DC );
			$content  = $item->children( self::NS_CONTENT );
			$raw_html = (string) $item->description . ' ' . (string) $content->encoded;

			$result['items'][] = array(
				'title'        => $this->text( $item->title ),
				'link'         => $this->text( $item->link ),
				'id'           => $this->text( $item->guid ),
				'date'         => $this->text( $item->pubDate ),
				'author'       => '' !== $this->text( $dc->creator ) ? $this->text( $dc->creator ) : $this->text( $item->author ),
				'summary'      => $this->text( $item->description ),
				'content'      => $this->text( $content->encoded ),
				'summary_html' => (string) $item->description,
				'content_html' => (string) $content->encoded,
				'categories'   => $this->rss_categories( $item ),
				'images'       => $this->item_images( $item, $raw_html ),
			);
		}

		return $result;
	}

	/**
	 * Parse Atom.
	 *
	 * @param \SimpleXMLElement $xml    XML root.
	 * @param ParsedFeed        $result Existing result.
	 * @return ParsedFeed
	 */
	private function parse_atom( \SimpleXMLElement $xml, array $result ): array {
		$result['format']   = 'atom';
		$result['metadata'] = array_merge(
			$result['metadata'],
			array(
				'title'       => $this->text( $xml->title ),
				'link'        => $this->get_atom_link( $xml, 'alternate' ),
				'description' => $this->text( $xml->subtitle ),
				'language'    => (string) ( $xml->attributes( 'xml', true )->lang ?? '' ),
				'updated'     => $this->text( $xml->updated ),
				'image'       => '' !== $this->text( $xml->logo ) ? $this->text( $xml->logo ) : $this->text( $xml->icon ),
				'self_link'   => $this->get_atom_link( $xml, 'self' ),
			)
		);

		foreach ( $xml->entry as $entry ) {
			$author = '';
			if ( isset( $entry->author->name ) ) {
				$author = $this->text( $entry->author->name );
			}
			$raw_html = (string) $entry->summary . ' ' . (string) $entry->content;

			$result['items'][] = array(
				'title'        => $this->text( $entry->title ),
				'link'         => $this->get_atom_link( $entry, 'alternate' ),
				'id'           => $this->text( $entry->id ),
				'date'         => '' !== $this->text( $entry->published ) ? $this->text( $entry->published ) : $this->text( $entry->updated ),
				'author'       => $author,
				'summary'      => $this->text( $entry->summary ),
				'content'      => $this->text( $entry->content ),
				'summary_html' => (string) $entry->summary,
				'content_html' => (string) $entry->content,
				'categories'   => $this->atom_categories( $entry ),
				'images'       => $this->item_images( $entry, $raw_html ),
			);
		}

		return $result;
	}

	/**
	 * Parse JSON Feed.
	 *
	 * @param string $body   Feed body.
	 * @param ParsedFeed $result Existing result.
	 * @return ParsedFeed
	 */
	private function parse_json_feed( string $body, array $result ): array {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			$result['errors'][] = __( 'Invalid JSON feed document.', 'presswow-seo' );
			return $result;
		}

		$result['format']   = 'json';
		$result['metadata'] = array_merge(
			$result['metadata'],
			array(
				'title'       => (string) ( $data['title'] ?? '' ),
				'link'        => (string) ( $data['home_page_url'] ?? '' ),
				'description' => (string) ( $data['description'] ?? '' ),
				'language'    => (string) ( $data['language'] ?? '' ),
				'updated'     => '',
				'image'       => (string) ( $data['icon'] ?? ( $data['favicon'] ?? '' ) ),
				'self_link'   => (string) ( $data['feed_url'] ?? '' ),
				'version'     => (string) ( $data['version'] ?? '' ),
			)
		);

		$items = is_array( $data['items'] ?? null ) ? $data['items'] : array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$authors = $item['authors'] ?? ( isset( $item['author'] ) ? array( $item['author'] ) : array() );
			$author  = '';
			if ( is_array( $authors ) && isset( $authors[0] ) && is_array( $authors[0] ) ) {
				$author = (string) ( $authors[0]['name'] ?? '' );
			}

			$tags = is_array( $item['tags'] ?? null ) ? array_map( 'strval', $item['tags'] ) : array();

			$result['items'][] = array(
				'title'        => (string) ( $item['title'] ?? '' ),
				'link'         => (string) ( $item['url'] ?? ( $item['external_url'] ?? '' ) ),
				'id'           => (string) ( $item['id'] ?? '' ),
				'date'         => (string) ( $item['date_published'] ?? ( $item['date_modified'] ?? '' ) ),
				'author'       => $author,
				'summary'      => (string) ( $item['summary'] ?? '' ),
				'content'      => (string) ( $item['content_html'] ?? ( $item['content_text'] ?? '' ) ),
				'summary_html' => (string) ( $item['summary'] ?? '' ),
				'content_html' => (string) ( $item['content_html'] ?? '' ),
				'categories'   => $tags,
				'images'       => $this->json_item_images( $item ),
			);
		}

		return $result;
	}

	/**
	 * Extract string content from a SimpleXML node.
	 *
	 * @param mixed $node SimpleXML node.
	 * @return string
	 */
	private function text( mixed $node ): string {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $node ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Detect XML encoding declaration.
	 *
	 * @param string $body Feed body.
	 * @return string
	 */
	private function detect_encoding( string $body ): string {
		if ( preg_match( '/<\?xml[^>]+encoding=["\']([^"\']+)["\']/i', $body, $matches ) ) {
			return strtoupper( $matches[1] );
		}

		return '';
	}

	/**
	 * Get Atom self link from an RSS channel.
	 *
	 * @param \SimpleXMLElement $node XML node.
	 * @return string
	 */
	private function get_atom_self_link( \SimpleXMLElement $node ): string {
		$atom = $node->children( self::NS_ATOM );
		foreach ( $atom->link as $link ) {
			$attrs = $link->attributes();
			if ( 'self' === (string) ( $attrs['rel'] ?? '' ) ) {
				return (string) ( $attrs['href'] ?? '' );
			}
		}

		return '';
	}

	/**
	 * Get an Atom link by rel.
	 *
	 * @param \SimpleXMLElement $node XML node.
	 * @param string            $rel  Link rel.
	 * @return string
	 */
	private function get_atom_link( \SimpleXMLElement $node, string $rel ): string {
		foreach ( $node->link as $link ) {
			$attrs    = $link->attributes();
			$link_rel = (string) ( $attrs['rel'] ?? 'alternate' );
			if ( $rel === $link_rel ) {
				return (string) ( $attrs['href'] ?? '' );
			}
		}

		return '';
	}

	/**
	 * RSS item categories.
	 *
	 * @param \SimpleXMLElement $item RSS item.
	 * @return array<int, string>
	 */
	private function rss_categories( \SimpleXMLElement $item ): array {
		$categories = array();
		foreach ( $item->category as $category ) {
			$value = $this->text( $category );
			if ( '' !== $value ) {
				$categories[] = $value;
			}
		}

		return $categories;
	}

	/**
	 * Atom entry categories.
	 *
	 * @param \SimpleXMLElement $entry Atom entry.
	 * @return array<int, string>
	 */
	private function atom_categories( \SimpleXMLElement $entry ): array {
		$categories = array();
		foreach ( $entry->category as $category ) {
			$attrs = $category->attributes();
			$value = (string) ( $attrs['term'] ?? '' );
			if ( '' !== $value ) {
				$categories[] = $value;
			}
		}

		return $categories;
	}

	/**
	 * Extract likely item image URLs.
	 *
	 * @param \SimpleXMLElement $item Item or entry.
	 * @param string            $html Item HTML.
	 * @return array<int, string|array{url: string, source: string, alt: string}>
	 */
	private function item_images( \SimpleXMLElement $item, string $html ): array {
		$images = array();
		$media  = $item->children( self::NS_MEDIA );

		foreach ( $media->content as $content ) {
			$attrs = $content->attributes();
			$url   = (string) ( $attrs['url'] ?? '' );
			$type  = (string) ( $attrs['type'] ?? '' );
			if ( '' !== $url && ( '' === $type || str_starts_with( $type, 'image/' ) ) ) {
				$images[] = array(
					'url'    => $url,
					'source' => 'media',
					'alt'    => '',
				);
			}
		}

		foreach ( $media->thumbnail as $thumbnail ) {
			$attrs = $thumbnail->attributes();
			$url   = (string) ( $attrs['url'] ?? '' );
			if ( '' !== $url ) {
				$images[] = array(
					'url'    => $url,
					'source' => 'media-thumbnail',
					'alt'    => '',
				);
			}
		}

		foreach ( $item->enclosure as $enclosure ) {
			$attrs = $enclosure->attributes();
			$url   = (string) ( $attrs['url'] ?? '' );
			$type  = (string) ( $attrs['type'] ?? '' );
			if ( '' !== $url && str_starts_with( $type, 'image/' ) ) {
				$images[] = array(
					'url'    => $url,
					'source' => 'enclosure',
					'alt'    => '',
				);
			}
		}

		if ( preg_match_all( '/<img\b[^>]*>/i', $html, $matches ) ) {
			foreach ( $matches[0] as $tag ) {
				$url = $this->html_attr( $tag, 'src' );
				if ( '' === $url ) {
					continue;
				}

				$images[] = array(
					'url'    => $url,
					'source' => 'html',
					'alt'    => $this->html_attr( $tag, 'alt' ),
				);
			}
		}

		return $this->unique_images( $images );
	}

	/**
	 * Extract JSON Feed item image URLs.
	 *
	 * @param array<string, mixed> $item JSON Feed item.
	 * @return array<int, array{url: string, source: string, alt: string}>
	 */
	private function json_item_images( array $item ): array {
		$images = array();

		foreach ( array( 'image', 'banner_image' ) as $key ) {
			if ( ! empty( $item[ $key ] ) && is_string( $item[ $key ] ) ) {
				$images[] = array(
					'url'    => $item[ $key ],
					'source' => $key,
					'alt'    => '',
				);
			}
		}

		if ( ! empty( $item['attachments'] ) && is_array( $item['attachments'] ) ) {
			foreach ( $item['attachments'] as $attachment ) {
				if ( ! is_array( $attachment ) ) {
					continue;
				}
				$type = (string) ( $attachment['mime_type'] ?? '' );
				$url  = (string) ( $attachment['url'] ?? '' );
				if ( '' !== $url && str_starts_with( $type, 'image/' ) ) {
					$images[] = array(
						'url'    => $url,
						'source' => 'attachment',
						'alt'    => '',
					);
				}
			}
		}

		return $this->unique_images( $images );
	}

	/**
	 * Extract an HTML attribute value.
	 *
	 * @param string $tag  HTML tag.
	 * @param string $attr Attribute name.
	 * @return string
	 */
	private function html_attr( string $tag, string $attr ): string {
		if ( preg_match( '/' . preg_quote( $attr, '/' ) . '=["\']([^"\']*)["\']/i', $tag, $matches ) ) {
			return html_entity_decode( $matches[1], ENT_QUOTES, 'UTF-8' );
		}

		return '';
	}

	/**
	 * Remove duplicate image entries by URL.
	 *
	 * @param array<int, array{url: string, source: string, alt: string}> $images Image entries.
	 * @return array<int, array{url: string, source: string, alt: string}>
	 */
	private function unique_images( array $images ): array {
		$unique = array();
		$seen   = array();

		foreach ( $images as $image ) {
			$url = trim( $image['url'] );
			if ( '' === $url || isset( $seen[ $url ] ) ) {
				continue;
			}

			$seen[ $url ] = true;
			$unique[]     = array(
				'url'    => $url,
				'source' => $image['source'],
				'alt'    => $image['alt'],
			);
		}

		return $unique;
	}
}
