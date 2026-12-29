<?php
/**
 * Meta tag extractor utility.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

/**
 * Extracts meta tags and structured data from an HTML document in one pass.
 */
class Meta_Extractor {

	/**
	 * @var array<string, string>
	 */
	private array $og = array();

	/**
	 * @var array<string, string>
	 */
	private array $twitter = array();

	/**
	 * @var array<int, array<string, mixed>>
	 */
	private array $json_ld = array();

	private string $title       = '';
	private string $description = '';
	private string $favicon     = '';
	private string $lang        = '';

	public function __construct(
		private string $html,
		private string $url,
	) {
		$this->parse();
	}

	private function parse(): void {
		if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $this->html, $m ) ) {
			$this->title = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) );
		}

		$processor = new \WP_HTML_Tag_Processor( $this->html );
		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();

			if ( 'HTML' === $tag && '' === $this->lang ) {
				$lang = $processor->get_attribute( 'lang' );
				if ( is_string( $lang ) ) {
					$this->lang = trim( $lang );
				}
			} elseif ( 'LINK' === $tag && '' === $this->favicon ) {
				$rel  = strtolower( trim( (string) $processor->get_attribute( 'rel' ) ) );
				$href = $processor->get_attribute( 'href' );
				if ( ( 'icon' === $rel || 'shortcut icon' === $rel ) && is_string( $href ) && '' !== $href ) {
					$this->favicon = \WP_Http::make_absolute_url( $href, $this->url );
				}
			} elseif ( 'META' === $tag ) {
				$content = $processor->get_attribute( 'content' );
				if ( ! is_string( $content ) ) {
					continue;
				}
				$name = $processor->get_attribute( 'name' );
				$prop = $processor->get_attribute( 'property' );
				if ( '' === $this->description && is_string( $name ) && 'description' === strtolower( trim( $name ) ) ) {
					$this->description = trim( $content );
				}
				foreach ( array( $prop, $name ) as $attr ) {
					if ( ! is_string( $attr ) ) {
						continue;
					}
					$lower = strtolower( trim( $attr ) );
					if ( str_starts_with( $lower, 'og:' ) ) {
						$this->og[ $lower ] = $content;
					} elseif ( str_starts_with( $lower, 'twitter:' ) ) {
						$this->twitter[ $lower ] = $content;
					}
				}
			}
		}

		preg_match_all( '/<script\b[^>]*\btype=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $this->html, $matches );
		$blocks = array();
		foreach ( $matches[1] as $json_string ) {
			$data = json_decode( $json_string, true );
			if ( is_array( $data ) ) {
				$blocks[] = $data;
			}
		}
		$this->json_ld = Schema_Graph_Resolver::flatten_blocks( $blocks );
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

	public function get_og( string $property ): string {
		return $this->og[ strtolower( $property ) ] ?? '';
	}

	public function get_twitter( string $property ): string {
		return $this->twitter[ strtolower( $property ) ] ?? '';
	}

	/**
	 * @return array<string, string>
	 */
	public function get_all_twitter(): array {
		return $this->twitter;
	}

	public function get_best_title(): string {
		return '' !== $this->get_og( 'og:title' )
		? $this->get_og( 'og:title' )
		: ( '' !== $this->get_twitter( 'twitter:title' ) ? $this->get_twitter( 'twitter:title' ) : $this->title );
	}

	public function get_best_description(): string {
		return '' !== $this->get_og( 'og:description' )
		? $this->get_og( 'og:description' )
		: ( '' !== $this->get_twitter( 'twitter:description' ) ? $this->get_twitter( 'twitter:description' ) : $this->description );
	}

	public function get_best_image(): string {
		return '' !== $this->get_og( 'og:image' ) ? $this->get_og( 'og:image' ) : $this->get_twitter( 'twitter:image' );
	}

	public function get_site_name(): string {
		if ( '' !== $this->get_og( 'og:site_name' ) ) {
			return $this->get_og( 'og:site_name' );
		}

		foreach ( array( 'WebSite', 'Organization' ) as $schema_type ) {
			$node = $this->get_json_ld_by_type( $schema_type );
			if ( null !== $node && ! empty( $node['name'] ) ) {
				return (string) $node['name'];
			}
		}

		if ( '' !== $this->title ) {
			foreach ( array( ' – ', ' — ', ' - ', ' | ', ' · ', ' :: ' ) as $sep ) {
				$pos = strrpos( $this->title, $sep );
				if ( false !== $pos ) {
					$candidate = trim( substr( $this->title, $pos + strlen( $sep ) ) );
					if ( '' !== $candidate && mb_strlen( $candidate ) <= 40 ) {
						return $candidate;
					}
				}
			}
		}

		$host = $this->get_domain();
		return preg_replace( '/^www\./i', '', $host ) ?? $host;
	}

	public function get_domain(): string {
		return (string) ( wp_parse_url( $this->url, PHP_URL_HOST ) ?? '' );
	}

	public function get_breadcrumb(): string {
		$parsed = wp_parse_url( $this->url );
		$base   = ( $parsed['scheme'] ?? 'https' ) . '://' . ( $parsed['host'] ?? '' );
		$path   = $parsed['path'] ?? '/';
		if ( '/' === $path || '' === $path ) {
			return $base;
		}
		$parts = array_filter( explode( '/', trim( $path, '/' ) ) );
		return count( $parts ) <= 1 ? $base . ' › ...' : $base . ' › ' . implode( ' › ', $parts );
	}

	public function get_favicon(): string {
		return $this->favicon;
	}

	public function get_lang(): string {
		return $this->lang;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function get_json_ld(): array {
		return $this->json_ld;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function get_json_ld_by_type( string $type ): ?array {
		foreach ( $this->json_ld as $item ) {
			$item_type = $item['@type'] ?? '';
			if ( $item_type === $type || ( is_array( $item_type ) && in_array( $type, $item_type, true ) ) ) {
				return $item;
			}
		}
		return null;
	}
}
