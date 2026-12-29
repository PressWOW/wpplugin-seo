<?php
/**
 * Feed parser for Feed Audit.
 *
 * @package PressWOW\SEO\Feed_Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit;

use PressWOW\SEO\Audit\Checks\Abstract_Audit_Check;

/**
 * Normalizes RSS, Atom, and JSON Feed documents for audit checks.
 *
 * @phpstan-type ImageEntry array{url: string, source: string, alt: string}
 * @phpstan-type ParsedFeed array{format: string, metadata: array<string, mixed>, items: array<int, array<string, mixed>>, errors: array<int, string>, warnings: array<int, string>}
 */
class Feed_Parser {

	private const NS_ATOM    = 'http://www.w3.org/2005/Atom';
	private const NS_MEDIA   = 'http://search.yahoo.com/mrss/';
	private const NS_DC      = 'http://purl.org/dc/elements/1.1/';
	private const NS_CONTENT = 'http://purl.org/rss/1.0/modules/content/';

	/** @return ParsedFeed */
	public function parse( string $body, string $url ): array {
		$result = array(
			'format'   => 'unknown',
			'metadata' => array(
				'feed_url' => $url,
				'encoding' => 1 === preg_match( '/<\?xml[^>]+encoding=["\']([^"\']+)["\']/i', $body, $m ) ? strtoupper( $m[1] ) : '',
			) + array_fill_keys( array( 'title', 'link', 'description', 'language', 'updated', 'self_link', 'image' ), '' ),
			'items'    => array(),
			'errors'   => array(),
			'warnings' => array(),
		);
		if ( '' === trim( $body ) ) {
			$result['errors'][] = __( 'Feed response body is empty.', 'presswow-seo' );
			return $result;
		}
		return str_starts_with( ltrim( $body ), '{' ) ? $this->parse_json_feed( $body, $result ) : $this->parse_xml_feed( $body, $result );
	}

	/**
	 * @param ParsedFeed $result Existing normalized result.
	 * @return ParsedFeed
	 */
	private function parse_xml_feed( string $body, array $result ): array {
		$parsed = Abstract_Audit_Check::parse_xml( $body );
		$xml    = $parsed['xml'];
		if ( false === $xml ) {
			$result['errors'] = array_map( static fn( \LibXMLError $e ): string => trim( $e->message ), $parsed['errors'] );
			return $result;
		}

		$root_name = strtolower( $xml->getName() );
		if ( 'rss' === $root_name && isset( $xml->channel ) ) {
			$ch                 = $xml->channel;
			$atom_ch            = $ch->children( self::NS_ATOM );
			$result['format']   = 'rss';
			$result['metadata'] = array(
				'title'       => $this->text( $ch->title ),
				'link'        => $this->text( $ch->link ),
				'description' => $this->text( $ch->description ),
				'language'    => $this->text( $ch->language ),
				'updated'     => $this->first_text( $ch->lastBuildDate, $ch->pubDate ),
				'image'       => isset( $ch->image->url ) ? $this->text( $ch->image->url ) : '',
				'self_link'   => $atom_ch instanceof \SimpleXMLElement ? $this->get_atom_link( $atom_ch, 'self' ) : '',
			) + $result['metadata'];
			foreach ( $ch->item as $item ) {
				$dc                = $item->children( self::NS_DC );
				$content           = $item->children( self::NS_CONTENT );
				$result['items'][] = $this->xml_item( $item, $this->text( $item->link ), $item->guid, $this->text( $item->pubDate ), $this->first_text( $dc->creator, $item->author ), $item->description, $content->encoded, $this->xml_categories( $item->category ) );
			}
			return $result;
		}
		if ( 'feed' === $root_name ) {
			$xml_attrs          = $xml->attributes( 'xml', true );
			$result['format']   = 'atom';
			$result['metadata'] = array(
				'title'       => $this->text( $xml->title ),
				'link'        => $this->get_atom_link( $xml, 'alternate' ),
				'description' => $this->text( $xml->subtitle ),
				'language'    => (string) ( $xml_attrs->lang ?? '' ),
				'updated'     => $this->text( $xml->updated ),
				'image'       => $this->first_text( $xml->logo, $xml->icon ),
				'self_link'   => $this->get_atom_link( $xml, 'self' ),
			) + $result['metadata'];
			foreach ( $xml->entry as $entry ) {
				$author            = isset( $entry->author->name ) ? $this->text( $entry->author->name ) : '';
				$result['items'][] = $this->xml_item( $entry, $this->get_atom_link( $entry, 'alternate' ), $entry->id, $this->first_text( $entry->published, $entry->updated ), $author, $entry->summary, $entry->content, $this->xml_categories( $entry->category, true ) );
			}
			return $result;
		}
		$result['errors'][] = __( 'Unsupported XML feed format. Expected RSS 2.0 or Atom.', 'presswow-seo' );
		return $result;
	}

	/**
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
		$result['metadata'] = array(
			'title'       => (string) ( $data['title'] ?? '' ),
			'link'        => (string) ( $data['home_page_url'] ?? '' ),
			'description' => (string) ( $data['description'] ?? '' ),
			'language'    => (string) ( $data['language'] ?? '' ),
			'updated'     => '',
			'image'       => (string) ( $data['icon'] ?? $data['favicon'] ?? '' ),
			'self_link'   => (string) ( $data['feed_url'] ?? '' ),
			'version'     => (string) ( $data['version'] ?? '' ),
		) + $result['metadata'];
		foreach ( is_array( $data['items'] ?? null ) ? $data['items'] : array() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$authors           = $item['authors'] ?? ( isset( $item['author'] ) ? array( $item['author'] ) : array() );
			$summary           = (string) ( $item['summary'] ?? '' );
			$content_html      = (string) ( $item['content_html'] ?? '' );
			$result['items'][] = $this->make_item( (string) ( $item['title'] ?? '' ), (string) ( $item['url'] ?? $item['external_url'] ?? '' ), (string) ( $item['id'] ?? '' ), (string) ( $item['date_published'] ?? $item['date_modified'] ?? '' ), is_array( $authors ) && is_array( $authors[0] ?? null ) ? (string) ( $authors[0]['name'] ?? '' ) : '', $summary, '' !== $content_html ? $content_html : (string) ( $item['content_text'] ?? '' ), $summary, $content_html, is_array( $item['tags'] ?? null ) ? array_map( 'strval', $item['tags'] ) : array(), $this->json_item_images( $item ) );
		}
		return $result;
	}

	/**
	 * @param array<int, string> $categories Item categories.
	 * @return array<string, mixed>
	 */
	private function xml_item( \SimpleXMLElement $node, string $link, mixed $id, string $date, string $author, mixed $summary, mixed $content, array $categories ): array {
		$summary_html = (string) $summary;
		$content_html = (string) $content;
		return $this->make_item( $this->text( $node->title ), $link, $this->text( $id ), $date, $author, $this->text( $summary_html ), $this->text( $content_html ), $summary_html, $content_html, $categories, $this->item_images( $node, $summary_html . ' ' . $content_html ) );
	}

	/**
	 * @param array<int, string>     $categories Item categories.
	 * @param array<int, ImageEntry> $images     Item images.
	 * @return array<string, mixed>
	 */
	private function make_item( string $title, string $link, string $id, string $date, string $author, string $summary, string $content, string $summary_html, string $content_html, array $categories, array $images ): array {
		return array(
			'title'        => $title,
			'link'         => $link,
			'id'           => $id,
			'date'         => $date,
			'author'       => $author,
			'summary'      => $summary,
			'content'      => $content,
			'summary_html' => $summary_html,
			'content_html' => $content_html,
			'categories'   => $categories,
			'images'       => $images,
		);
	}

	/** @return array<int, string> */
	private function xml_categories( \SimpleXMLElement $nodes, bool $use_term = false ): array {
		$categories = array();
		foreach ( $nodes as $cat ) {
			$val = $use_term ? (string) ( $cat->attributes()['term'] ?? '' ) : $this->text( $cat );
			if ( '' !== $val ) {
				$categories[] = $val;
			}
		}
		return $categories;
	}

	private function text( mixed $node ): string {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $node ), ENT_QUOTES, 'UTF-8' ) );
	}

	private function first_text( mixed $primary, mixed $fallback ): string {
		$value = $this->text( $primary );
		return '' !== $value ? $value : $this->text( $fallback );
	}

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

	/** @return array<int, ImageEntry> */
	private function item_images( \SimpleXMLElement $item, string $html ): array {
		$images = array();
		$media  = $item->children( self::NS_MEDIA );
		foreach ( array( array( $media->content, 'media', false ), array( $media->thumbnail, 'media-thumbnail', null ), array( $item->enclosure, 'enclosure', true ) ) as list( $nodes, $source, $req ) ) {
			foreach ( $nodes as $node ) {
				$attrs = $node->attributes();
				$type  = (string) ( $attrs['type'] ?? '' );
				if ( ( true === $req && ! str_starts_with( $type, 'image/' ) ) || ( false === $req && '' !== $type && ! str_starts_with( $type, 'image/' ) ) ) {
					continue;
				}
				$this->add_image( $images, (string) ( $attrs['url'] ?? '' ), $source );
			}
		}
		if ( '' !== trim( $html ) ) {
			$p = new \WP_HTML_Tag_Processor( $html );
			while ( $p->next_tag( 'IMG' ) ) {
				$this->add_image( $images, is_string( $p->get_attribute( 'src' ) ) ? (string) $p->get_attribute( 'src' ) : '', 'html', is_string( $p->get_attribute( 'alt' ) ) ? (string) $p->get_attribute( 'alt' ) : '' );
			}
		}
		return array_values( $images );
	}

	/**
	 * @param array<string, mixed> $item JSON Feed item.
	 * @return array<int, ImageEntry>
	 */
	private function json_item_images( array $item ): array {
		$images = array();
		foreach ( array( 'image', 'banner_image' ) as $k ) {
			if ( is_string( $item[ $k ] ?? null ) ) {
				$this->add_image( $images, $item[ $k ], $k );
			}
		}
		foreach ( is_array( $item['attachments'] ?? null ) ? $item['attachments'] : array() as $att ) {
			if ( is_array( $att ) && str_starts_with( (string) ( $att['mime_type'] ?? '' ), 'image/' ) ) {
				$this->add_image( $images, (string) ( $att['url'] ?? '' ), 'attachment' );
			}
		}
		return array_values( $images );
	}

	/** @param array<string, ImageEntry> $images Keyed by trimmed URL. */
	private function add_image( array &$images, string $url, string $source, string $alt = '' ): void {
		$url = trim( $url );
		if ( '' !== $url && ! isset( $images[ $url ] ) ) {
			$images[ $url ] = array(
				'url'    => $url,
				'source' => $source,
				'alt'    => $alt,
			);
		}
	}
}
