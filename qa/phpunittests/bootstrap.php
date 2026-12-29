<?php
/**
 * PHPUnit bootstrap for pure PHP unit tests.
 */

declare( strict_types=1 );

$autoload = dirname( __DIR__, 2 ) . '/vendor/autoload.php';
if ( ! is_readable( $autoload ) ) {
	throw new RuntimeException( 'Composer autoload file not found. Run composer install before PHPUnit.' );
}
require_once $autoload;

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '' ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
	}
}

if ( ! class_exists( 'WP_Http' ) ) {
	class WP_Http {
		public static function make_absolute_url( string $maybe_relative_path, string $url ): string {
			if ( '' === $maybe_relative_path ) {
				return $url;
			}
			if ( preg_match( '#^https?://#i', $maybe_relative_path ) ) {
				return $maybe_relative_path;
			}
			$parsed = parse_url( $url ) ?: array();
			$scheme = $parsed['scheme'] ?? 'https';
			$origin = $scheme . '://' . ( $parsed['host'] ?? '' ) . ( isset( $parsed['port'] ) ? ':' . $parsed['port'] : '' );
			if ( str_starts_with( $maybe_relative_path, '//' ) ) {
				return $scheme . ':' . $maybe_relative_path;
			}
			if ( str_starts_with( $maybe_relative_path, '/' ) ) {
				return $origin . $maybe_relative_path;
			}
			return $origin . rtrim( dirname( $parsed['path'] ?? '/' ), '/' ) . '/' . $maybe_relative_path;
		}
	}
}

if ( ! class_exists( 'WP_Sitemaps_Renderer' ) ) {
	class WP_Sitemaps_Renderer {
		protected string $stylesheet = '';

		/** @param array<int, array<string, mixed>> $url_list */
		public function get_sitemap_xml( $url_list ) {
			$xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
			foreach ( $url_list as $entry ) {
				$xml .= "\t<url>\n";
				if ( ! empty( $entry['loc'] ) ) {
					$xml .= "\t\t<loc>" . esc_url( $entry['loc'] ) . "</loc>\n";
				}
				if ( ! empty( $entry['lastmod'] ) ) {
					$xml .= "\t\t<lastmod>" . esc_xml( $entry['lastmod'] ) . "</lastmod>\n";
				}
				$xml .= "\t</url>\n";
			}
			return $xml . "</urlset>\n";
		}
	}
}

if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
	class WP_HTML_Tag_Processor {
		/** @var array<int, array{name: string, closer: bool, start: int, end: int}> */
		private array $tags = array();
		private int $index  = -1;

		public function __construct( private string $html ) {
			$this->scan_tags();
		}

		public function next_tag( string|array|null $query = null ): bool {
			$target        = is_string( $query ) ? strtoupper( $query ) : ( is_array( $query ) && isset( $query['tag_name'] ) ? strtoupper( (string) $query['tag_name'] ) : null );
			$visit_closers = is_array( $query ) && 'visit' === ( $query['tag_closers'] ?? '' );

			while ( ++$this->index < count( $this->tags ) ) {
				$tag = $this->tags[ $this->index ];
				if ( ( $tag['closer'] && ! $visit_closers ) || ( null !== $target && $tag['name'] !== $target ) ) {
					continue;
				}
				return true;
			}
			return false;
		}

		public function get_tag(): ?string { return $this->tags[ $this->index ]['name'] ?? null; }
		public function is_tag_closer(): bool { return $this->tags[ $this->index ]['closer'] ?? false; }
		public function get_updated_html(): string { return $this->html; }

		public function get_attribute( string $name ): string|bool|null {
			if ( ! isset( $this->tags[ $this->index ] ) || $this->tags[ $this->index ]['closer'] ) {
				return null;
			}
			$tag     = $this->tags[ $this->index ];
			$snippet = substr( $this->html, $tag['start'], $tag['end'] - $tag['start'] + 1 );
			$inner   = trim( substr( $snippet, strlen( $tag['name'] ) + 1, str_ends_with( $snippet, '/>' ) ? -2 : -1 ) );
			$wanted  = strtolower( $name );

			if ( preg_match_all( '/([A-Za-z_:][A-Za-z0-9_.:-]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/', $inner, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $m ) {
					if ( strtolower( $m[1] ) !== $wanted ) {
						continue;
					}
					if ( ! isset( $m[2] ) && ! isset( $m[3] ) && ! isset( $m[4] ) ) {
						return true;
					}
					$raw = '' !== ( $m[2] ?? '' ) ? $m[2] : ( '' !== ( $m[3] ?? '' ) ? $m[3] : ( $m[4] ?? '' ) );
					return html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
			}
			return null;
		}

		public function add_class( string $class_name ): bool {
			if ( ! isset( $this->tags[ $this->index ] ) || $this->tags[ $this->index ]['closer'] ) {
				return false;
			}
			$tag     = $this->tags[ $this->index ];
			$snippet = substr( $this->html, $tag['start'], $tag['end'] - $tag['start'] + 1 );
			if ( preg_match( '/\bclass=(["\'])(.*?)\1/is', $snippet, $match, PREG_OFFSET_CAPTURE ) ) {
				$classes = preg_split( '/\s+/', trim( $match[2][0] ) ) ?: array();
				if ( ! in_array( $class_name, $classes, true ) ) {
					$classes[] = $class_name;
				}
				$updated = substr_replace( $snippet, 'class=' . $match[1][0] . trim( implode( ' ', $classes ) ) . $match[1][0], $match[0][1], strlen( $match[0][0] ) );
			} else {
				$insert  = strlen( $snippet ) - ( str_ends_with( $snippet, '/>' ) ? 2 : 1 );
				$updated = substr_replace( $snippet, ' class="' . esc_attr( $class_name ) . '"', $insert, 0 );
			}
			$delta                             = strlen( $updated ) - strlen( $snippet );
			$this->html                        = substr_replace( $this->html, $updated, $tag['start'], strlen( $snippet ) );
			$this->tags[ $this->index ]['end'] += $delta;
			for ( $i = $this->index + 1, $n = count( $this->tags ); $i < $n; $i++ ) {
				$this->tags[ $i ]['start'] += $delta;
				$this->tags[ $i ]['end']   += $delta;
			}
			return true;
		}

		private function scan_tags(): void {
			$len = strlen( $this->html );
			$pos = 0;
			while ( $pos < $len ) {
				$open = strpos( $this->html, '<', $pos );
				if ( false === $open || $open + 1 >= $len ) {
					break;
				}
				if ( '!' === $this->html[ $open + 1 ] ) {
					$comment = str_starts_with( substr( $this->html, $open, 4 ), '<!--' );
					$end     = strpos( $this->html, $comment ? '-->' : '>', $open + ( $comment ? 4 : 2 ) );
					$pos     = false === $end ? $len : $end + ( $comment ? 3 : 1 );
					continue;
				}
				$closer = '/' === $this->html[ $open + 1 ];
				$scan   = $open + ( $closer ? 2 : 1 );
				if ( ! preg_match( '/\G([A-Za-z][A-Za-z0-9:-]*)/', $this->html, $name_match, 0, $scan ) ) {
					$pos = $open + 1;
					continue;
				}
				$scan += strlen( $name_match[1] );
				$end   = false;
				while ( $scan < $len ) {
					$ch = $this->html[ $scan ];
					if ( '>' === $ch ) {
						$end = $scan;
						break;
					}
					if ( '"' === $ch || "'" === $ch ) {
						++$scan;
						while ( $scan < $len && $this->html[ $scan ] !== $ch ) {
							++$scan;
						}
					}
					++$scan;
				}
				if ( false === $end ) {
					break;
				}
				$name         = strtoupper( $name_match[1] );
				$this->tags[] = array( 'name' => $name, 'closer' => $closer, 'start' => $open, 'end' => $end );
				$pos          = $end + 1;
				if ( ! $closer && ( 'SCRIPT' === $name || 'STYLE' === $name ) ) {
					$close_raw = stripos( $this->html, '</' . $name, $pos );
					if ( false !== $close_raw ) {
						$pos = $close_raw;
					}
				}
			}
		}
	}
}

if ( ! class_exists( 'WP_HTML_Processor' ) ) {
	class WP_HTML_Processor extends WP_HTML_Tag_Processor {
		public static function create_fragment( string $html ): ?self { return new self( $html ); }
	}
}

if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; } }
if ( ! function_exists( '__' ) ) { function __( string $text, string $domain = 'default' ): string { return $text; } }
if ( ! function_exists( '_n' ) ) { function _n( string $single, string $plural, int $number, string $domain = 'default' ): string { return 1 === $number ? $single : $plural; } }
if ( ! function_exists( 'esc_html__' ) ) { function esc_html__( string $text, string $domain = 'default' ): string { return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); } }
if ( ! function_exists( 'esc_attr__' ) ) { function esc_attr__( string $text, string $domain = 'default' ): string { return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); } }
if ( ! function_exists( 'esc_html' ) ) { function esc_html( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); } }
if ( ! function_exists( 'esc_attr' ) ) { function esc_attr( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); } }
if ( ! function_exists( 'esc_xml' ) ) { function esc_xml( mixed $text ): string { return htmlspecialchars( (string) $text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); } }
if ( ! function_exists( 'esc_url' ) ) { function esc_url( mixed $url ): string { return str_replace( array( '<', '>', '"', "'" ), '', (string) filter_var( (string) $url, FILTER_SANITIZE_URL ) ); } }
if ( ! function_exists( 'esc_url_raw' ) ) { function esc_url_raw( mixed $url ): string { return filter_var( (string) $url, FILTER_SANITIZE_URL ); } }
if ( ! function_exists( 'untrailingslashit' ) ) { function untrailingslashit( string $value ): string { return rtrim( $value, '/\\' ); } }
if ( ! function_exists( 'trailingslashit' ) ) { function trailingslashit( string $value ): string { return untrailingslashit( $value ) . '/'; } }
if ( ! function_exists( 'admin_url' ) ) { function admin_url( string $path = '' ): string { return 'https://example.org/wp-admin/' . ltrim( $path, '/' ); } }
if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( array|string $key_or_args, mixed $value_or_url = '', string $url = '' ): string {
		$args   = is_array( $key_or_args ) ? $key_or_args : array( $key_or_args => $value_or_url );
		$target = is_array( $key_or_args ) ? (string) $value_or_url : $url;
		return $target . ( str_contains( $target, '?' ) ? '&' : '?' ) . http_build_query( $args );
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) { function wp_strip_all_tags( mixed $text ): string { return strip_tags( (string) $text ); } }
if ( ! function_exists( 'wp_kses_post' ) ) { function wp_kses_post( mixed $data ): string { return (string) $data; } }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $value, $flags, $depth ); } }
if ( ! function_exists( 'wp_parse_url' ) ) { function wp_parse_url( string $url, int $component = -1 ): mixed { return -1 === $component ? parse_url( $url ) : parse_url( $url, $component ); } }
if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( mixed $key ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ) ?? ''; } }
if ( ! function_exists( 'sanitize_text_field' ) ) { function sanitize_text_field( mixed $value ): string { return trim( preg_replace( '/[\r\n\t ]+/', ' ', wp_strip_all_tags( $value ) ) ?? '' ); } }
if ( ! function_exists( 'sanitize_textarea_field' ) ) { function sanitize_textarea_field( mixed $value ): string { return trim( preg_replace( "/[ \t]+/", ' ', wp_strip_all_tags( $value ) ) ?? '' ); } }
if ( ! function_exists( 'attachment_url_to_postid' ) ) { function attachment_url_to_postid( string $url ): int { return 0; } }
if ( ! function_exists( 'wp_get_upload_dir' ) ) { function wp_get_upload_dir(): array { return array( 'baseurl' => 'https://example.org/wp-content/uploads' ); } }
if ( ! defined( 'DAY_IN_SECONDS' ) ) { define( 'DAY_IN_SECONDS', 86400 ); }
