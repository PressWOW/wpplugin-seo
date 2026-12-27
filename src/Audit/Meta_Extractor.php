<?php
/**
 * Meta tag extractor utility.
 *
 * Parses an HTML document once and provides convenient getters
 * for Open Graph, Twitter Card, JSON-LD, and standard meta tags.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

/**
 * Extracts meta tags and structured data from an HTML document.
 */
class Meta_Extractor {

	/**
	 * Parsed Open Graph tags.
	 *
	 * @var array<string, string>
	 */
	private array $og = array();

	/**
	 * Parsed Twitter Card tags.
	 *
	 * @var array<string, string>
	 */
	private array $twitter = array();

	/**
	 * Parsed JSON-LD data.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $json_ld = array();

	/**
	 * Title tag content.
	 *
	 * @var string
	 */
	private string $title = '';

	/**
	 * Meta description content.
	 *
	 * @var string
	 */
	private string $description = '';

	/**
	 * Favicon URL.
	 *
	 * @var string
	 */
	private string $favicon = '';

	/**
	 * HTML lang attribute.
	 *
	 * @var string
	 */
	private string $lang = '';

	/**
	 * Constructor — parses the HTML document immediately.
	 *
	 * @param string $html HTML body.
	 * @param string $url  The audited URL.
	 */
	public function __construct(
		private string $html,
		private string $url,
	) {
		$this->parse();
	}

	/**
	 * Parse all relevant data from the HTML.
	 *
	 * @return void
	 */
	private function parse(): void {
		// Title tag.
		if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $this->html, $m ) ) {
			$this->title = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) );
		}

		// Meta description.
		if ( preg_match( '/<meta\s+name=["\']description["\']\s+content=["\'](.*?)["\']/is', $this->html, $m )
			|| preg_match( '/<meta\s+content=["\'](.*?)["\']\s+name=["\']description["\']/is', $this->html, $m )
		) {
			$this->description = trim( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
		}

		// Open Graph tags — two-step: match meta tags, then extract attributes.
		// Handles any attribute order (e.g. name="image" property="og:image" content="...").
		preg_match_all( '/<meta\s[^>]*>/is', $this->html, $meta_tags );
		foreach ( $meta_tags[0] as $tag ) {
			if ( preg_match( '/(?:property|name)\s*=\s*["\']?(og:[^"\'>\s]+)["\']?/i', $tag, $prop )
				&& preg_match( '/content\s*=\s*["\']([^"\']*)["\']?/i', $tag, $val )
			) {
				$this->og[ $prop[1] ] = html_entity_decode( $val[1], ENT_QUOTES, 'UTF-8' );
			}
		}

		// Twitter Card tags — same two-step approach.
		foreach ( $meta_tags[0] as $tag ) {
			if ( preg_match( '/(?:property|name)\s*=\s*["\']?(twitter:[^"\'>\s]+)["\']?/i', $tag, $prop )
				&& preg_match( '/content\s*=\s*["\']([^"\']*)["\']?/i', $tag, $val )
			) {
				$this->twitter[ $prop[1] ] = html_entity_decode( $val[1], ENT_QUOTES, 'UTF-8' );
			}
		}

		// JSON-LD.
		preg_match_all( '/<script\s+type=["\']application\/ld\+json["\']\s*>(.*?)<\/script>/is', $this->html, $matches );
		$blocks = array();
		foreach ( $matches[1] as $json_string ) {
			$data = json_decode( $json_string, true );
			if ( is_array( $data ) ) {
				$blocks[] = $data;
			}
		}

		$this->json_ld = Schema_Graph_Resolver::flatten_blocks( $blocks );

		// Favicon.
		if ( preg_match( '/<link\s+[^>]*rel=["\'](?:icon|shortcut icon)["\']\s+[^>]*href=["\'](.*?)["\']/is', $this->html, $m )
			|| preg_match( '/<link\s+[^>]*href=["\'](.*?)["\']\s+[^>]*rel=["\'](?:icon|shortcut icon)["\']/is', $this->html, $m )
		) {
			$this->favicon = $this->resolve_url( $m[1] );
		}

		// Lang attribute.
		if ( preg_match( '/<html[^>]*\slang=["\'](.*?)["\']/is', $this->html, $m ) ) {
			$this->lang = trim( $m[1] );
		}
	}

	public function get_title(): string {
		return $this->title;
	}

	public function get_description(): string {
		return $this->description;
	}

	public function get_url(): string {
		return $this->url;
	}

	/**
	 * Get an Open Graph property value.
	 *
	 * @param string $property Full property name (e.g. 'og:title').
	 * @return string
	 */
	public function get_og( string $property ): string {
		return $this->og[ $property ] ?? '';
	}

	/**
	 * Get a Twitter Card property value.
	 *
	 * @param string $property Full property name (e.g. 'twitter:title').
	 * @return string
	 */
	public function get_twitter( string $property ): string {
		return $this->twitter[ $property ] ?? '';
	}

	/**
	 * Get the best available title (OG → Twitter → title tag).
	 *
	 * @return string
	 */
	public function get_best_title(): string {
		$og_title      = $this->get_og( 'og:title' );
		$twitter_title = $this->get_twitter( 'twitter:title' );

		return '' !== $og_title ? $og_title : ( '' !== $twitter_title ? $twitter_title : $this->title );
	}

	/**
	 * Get the best available description (OG → Twitter → meta description).
	 *
	 * @return string
	 */
	public function get_best_description(): string {
		$og_description      = $this->get_og( 'og:description' );
		$twitter_description = $this->get_twitter( 'twitter:description' );

		return '' !== $og_description ? $og_description : ( '' !== $twitter_description ? $twitter_description : $this->description );
	}

	/**
	 * Get the best available image URL (OG → Twitter).
	 *
	 * @return string
	 */
	public function get_best_image(): string {
		$og_image = $this->get_og( 'og:image' );

		return '' !== $og_image ? $og_image : $this->get_twitter( 'twitter:image' );
	}

	/**
	 * Get site name from JSON-LD WebSite → OG → title separator → domain.
	 *
	 * Google determines the site name from structured data, OG tags, or
	 * infers it from the title tag separator pattern (e.g. "Page - Site Name").
	 *
	 * @return string
	 */
	public function get_site_name(): string {
		$site_name = $this->get_og( 'og:site_name' );

		if ( '' !== $site_name ) {
			return $site_name;
		}

		// Check JSON-LD WebSite or Organization schema.
		$website = $this->get_json_ld_by_type( 'WebSite' );
		if ( null !== $website && ! empty( $website['name'] ) ) {
			return (string) $website['name'];
		}

		$org = $this->get_json_ld_by_type( 'Organization' );
		if ( null !== $org && ! empty( $org['name'] ) ) {
			return (string) $org['name'];
		}

		// Try to extract site name from title separator patterns
		// (e.g. "Page Title - Site Name", "Page Title | Site Name").
		if ( '' !== $this->title ) {
			$separators = array( ' – ', ' — ', ' - ', ' | ', ' · ', ' :: ' );
			foreach ( $separators as $sep ) {
				$pos = strrpos( $this->title, $sep );
				if ( false !== $pos ) {
					$candidate = trim( substr( $this->title, $pos + strlen( $sep ) ) );
					if ( '' !== $candidate && mb_strlen( $candidate ) <= 40 ) {
						return $candidate;
					}
				}
			}
		}

		// Fallback: bare domain without www prefix.
		$parsed = wp_parse_url( $this->url );
		$host   = $parsed['host'] ?? '';

		$stripped = preg_replace( '/^www\./i', '', $host );

		return is_string( $stripped ) ? $stripped : $host;
	}

	/**
	 * Get the display domain from the URL.
	 *
	 * @return string
	 */
	public function get_domain(): string {
		$parsed = wp_parse_url( $this->url );
		return $parsed['host'] ?? '';
	}

	/**
	 * Get the display URL breadcrumb like Google shows it.
	 *
	 * Google format: "https://www.example.com › path › page"
	 * For root or single-segment paths: "https://www.example.com › ..."
	 *
	 * @return string
	 */
	public function get_breadcrumb(): string {
		$parsed = wp_parse_url( $this->url );
		$scheme = $parsed['scheme'] ?? 'https';
		$host   = $parsed['host'] ?? '';
		$path   = $parsed['path'] ?? '/';
		$base   = $scheme . '://' . $host;

		if ( '/' === $path || '' === $path ) {
			return $base;
		}

		$parts = array_filter( explode( '/', trim( $path, '/' ) ) );

		if ( count( $parts ) <= 1 ) {
			return $base . ' › ...';
		}

		return $base . ' › ' . implode( ' › ', $parts );
	}

	public function get_favicon(): string {
		return $this->favicon;
	}

	public function get_lang(): string {
		return $this->lang;
	}

	/**
	 * Get all JSON-LD items.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_json_ld(): array {
		return $this->json_ld;
	}

	/**
	 * Find a JSON-LD item by @type.
	 *
	 * @param string $type Schema type (e.g. 'Organization').
	 * @return array<string, mixed>|null
	 */
	public function get_json_ld_by_type( string $type ): ?array {
		foreach ( $this->json_ld as $item ) {
			$item_type = $item['@type'] ?? '';

			if ( is_array( $item_type ) ) {
				if ( in_array( $type, $item_type, true ) ) {
					return $item;
				}
			} elseif ( $item_type === $type ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Resolve a potentially relative URL against the audited URL.
	 *
	 * @param string $href URL or path.
	 * @return string Absolute URL.
	 */
	private function resolve_url( string $href ): string {
		if ( str_starts_with( $href, 'http' ) || str_starts_with( $href, '//' ) ) {
			return $href;
		}

		$parsed = wp_parse_url( $this->url );
		$base   = ( $parsed['scheme'] ?? 'https' ) . '://' . ( $parsed['host'] ?? '' );

		return $base . '/' . ltrim( $href, '/' );
	}
}
