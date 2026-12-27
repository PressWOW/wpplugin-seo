<?php
/**
 * Image audit check.
 *
 * Finds all referenced images (img and picture tags) and checks:
 * - Alt attribute presence
 * - File format (avif = green, webp = yellow, legacy = red)
 * - File size via HEAD request
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Audits all images on the page for alt text, format, and file size.
 */
class Image_Check implements Audit_Check_Interface {

	/**
	 * Size thresholds in bytes.
	 */
	private const SIZE_WARN  = 200 * 1024;
	private const SIZE_ERROR = 500 * 1024;

	public function get_id(): string {
		return 'images';
	}

	public function get_category(): string {
		return 'content-seo';
	}

	public function get_name(): string {
		return __( 'Images', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Checks all images for alt attributes, file format, and file size.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );

		if ( '' === $body ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Could not fetch the page.', 'presswow-seo' ) . '</p>'
			);
		}

		$images = $this->extract_images( $body, $url );

		if ( 0 === count( $images ) ) {
			return new Audit_Result(
				Audit_Result::STATUS_GREEN,
				'<p>' . esc_html__( 'No images found on this page.', 'presswow-seo' ) . '</p>'
			);
		}

		// Enrich images with HEAD data (format from content-type, size from content-length).
		$images = $this->enrich_with_head_data( $images, $fetcher );

		// Build stats.
		$total         = count( $images );
		$missing_alt   = 0;
		$empty_alt     = 0;
		$format_modern = 0;
		$format_good   = 0;
		$format_legacy = 0;
		$oversized     = 0;
		$large         = 0;

		foreach ( $images as $img ) {
			if ( null === $img['alt'] ) {
				++$missing_alt;
			} elseif ( '' === trim( $img['alt'] ) ) {
				++$empty_alt;
			}

			$cat = $this->classify_format( $img['format'] );
			if ( 'modern' === $cat ) {
				++$format_modern;
			} elseif ( 'good' === $cat ) {
				++$format_good;
			} else {
				++$format_legacy;
			}

			if ( $img['size'] > self::SIZE_ERROR ) {
				++$oversized;
			} elseif ( $img['size'] > self::SIZE_WARN ) {
				++$large;
			}
		}

		// Build summary.
		$html = $this->render_summary(
			$total,
			$missing_alt,
			$empty_alt,
			$format_modern,
			$format_good,
			$format_legacy,
			$oversized,
			$large
		);

		// Build image table.
		$html .= $this->render_table( $images );

		// Determine status.
		$status = Audit_Result::STATUS_GREEN;

		if ( $missing_alt > 0 || $oversized > 0 || $format_legacy > ( $total / 2 ) ) {
			$status = Audit_Result::STATUS_RED;
		} elseif ( $empty_alt > 0 || $large > 0 || $format_legacy > 0 ) {
			$status = Audit_Result::STATUS_YELLOW;
		}

		return new Audit_Result( $status, $html );
	}

	/**
	 * Extract image URLs and alt attributes from HTML.
	 *
	 * Handles <img> tags and <source> inside <picture>.
	 *
	 * @param string $html     Page HTML.
	 * @param string $base_url Base URL for resolving relative paths.
	 * @return array<int, array{src: string, alt: ?string, format: string, size: int, content_type: string}>
	 */
	private function extract_images( string $html, string $base_url ): array {
		$images = array();
		$seen   = array();

		// Extract <img> tags.
		if ( preg_match_all( '/<img\s[^>]*>/is', $html, $matches ) ) {
			foreach ( $matches[0] as $tag ) {
				$src = $this->get_attr( $tag, 'src' );

				if ( '' === $src ) {
					$src = $this->get_attr( $tag, 'data-src' );
				}

				if ( '' === $src ) {
					continue;
				}

				// Skip data URIs and SVG placeholders.
				if ( str_starts_with( $src, 'data:' ) ) {
					continue;
				}

				$src = $this->resolve_url( $src, $base_url );
				$key = strtolower( $src );

				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;

				$alt_raw = $this->get_attr_raw( $tag, 'alt' );

				$images[] = array(
					'src'          => $src,
					'alt'          => $alt_raw,
					'format'       => $this->detect_format_from_url( $src ),
					'size'         => 0,
					'content_type' => '',
				);
			}
		}

		// Extract <source> inside <picture>.
		if ( preg_match_all( '/<picture[^>]*>(.*?)<\/picture>/is', $html, $pic_matches ) ) {
			foreach ( $pic_matches[1] as $picture_html ) {
				if ( preg_match_all( '/<source\s[^>]*>/is', $picture_html, $source_matches ) ) {
					foreach ( $source_matches[0] as $source_tag ) {
						$srcset = $this->get_attr( $source_tag, 'srcset' );

						if ( '' === $srcset ) {
							continue;
						}

						// Take the first URL from srcset.
						$first_src = preg_split( '/[\s,]+/', $srcset )[0] ?? '';
						if ( '' === $first_src || str_starts_with( $first_src, 'data:' ) ) {
							continue;
						}

						$first_src = $this->resolve_url( $first_src, $base_url );
						$key       = strtolower( $first_src );

						if ( isset( $seen[ $key ] ) ) {
							continue;
						}
						$seen[ $key ] = true;

						$type = $this->get_attr( $source_tag, 'type' );

						$images[] = array(
							'src'          => $first_src,
							'alt'          => null,
							'format'       => '' !== $type ? $this->format_from_mime( $type ) : $this->detect_format_from_url( $first_src ),
							'size'         => 0,
							'content_type' => $type,
						);
					}
				}
			}
		}

		return $images;
	}

	/**
	 * Enrich images with Content-Length and Content-Type from HEAD requests.
	 *
	 * @param array<int, array{src: string, alt: ?string, format: string, size: int, content_type: string}> $images Images.
	 * @param Url_Fetcher $fetcher Fetcher.
	 * @return array<int, array{src: string, alt: ?string, format: string, size: int, content_type: string}>
	 */
	private function enrich_with_head_data( array $images, Url_Fetcher $fetcher ): array {
		foreach ( $images as &$img ) {
			$head = $fetcher->head_headers( $img['src'] );

			if ( 0 === $head['status'] ) {
				continue;
			}

			$headers = $head['headers'];

			if ( isset( $headers['content-length'] ) ) {
				$img['size'] = (int) $headers['content-length'];
			}

			if ( isset( $headers['content-type'] ) ) {
				$ct                  = strtolower( trim( explode( ';', $headers['content-type'] )[0] ) );
				$img['content_type'] = $ct;

				// Prefer server content-type over URL-based detection.
				$server_format = $this->format_from_mime( $ct );
				if ( '' !== $server_format ) {
					$img['format'] = $server_format;
				}
			}
		}
		unset( $img );

		return $images;
	}

	/**
	 * Classify a format string into modern/good/legacy.
	 *
	 * @param string $format Lowercase format name.
	 * @return string 'modern', 'good', or 'legacy'.
	 */
	private function classify_format( string $format ): string {
		return match ( $format ) {
			'avif'        => 'modern',
			'webp'        => 'good',
			'svg', 'ico'  => 'good',
			default       => 'legacy',
		};
	}

	/**
	 * Detect image format from URL extension.
	 *
	 * @param string $url Image URL.
	 * @return string Lowercase format or 'unknown'.
	 */
	private function detect_format_from_url( string $url ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH ) ?? '';
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

		return match ( $ext ) {
			'avif'         => 'avif',
			'webp'         => 'webp',
			'jpg', 'jpeg'  => 'jpeg',
			'png'          => 'png',
			'gif'          => 'gif',
			'bmp'          => 'bmp',
			'tiff', 'tif'  => 'tiff',
			'svg'          => 'svg',
			'ico'          => 'ico',
			default        => 'unknown',
		};
	}

	/**
	 * Map MIME type to format name.
	 *
	 * @param string $mime MIME type.
	 * @return string Format name or empty string.
	 */
	private function format_from_mime( string $mime ): string {
		return match ( $mime ) {
			'image/avif'    => 'avif',
			'image/webp'    => 'webp',
			'image/jpeg'    => 'jpeg',
			'image/png'     => 'png',
			'image/gif'     => 'gif',
			'image/bmp'     => 'bmp',
			'image/tiff'    => 'tiff',
			'image/svg+xml' => 'svg',
			'image/x-icon'  => 'ico',
			default         => '',
		};
	}

	/**
	 * Get an HTML attribute value from a tag string.
	 *
	 * @param string $tag  Full HTML tag.
	 * @param string $attr Attribute name.
	 * @return string Attribute value or empty string.
	 */
	private function get_attr( string $tag, string $attr ): string {
		if ( preg_match( '/' . preg_quote( $attr, '/' ) . '=["\']([^"\']*?)["\']/is', $tag, $m ) ) {
			return html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' );
		}
		return '';
	}

	/**
	 * Get an HTML attribute value, distinguishing missing from empty.
	 *
	 * Returns null if the attribute is not present at all,
	 * empty string if present but empty (alt="").
	 *
	 * @param string $tag  Full HTML tag.
	 * @param string $attr Attribute name.
	 * @return ?string
	 */
	private function get_attr_raw( string $tag, string $attr ): ?string {
		if ( preg_match( '/' . preg_quote( $attr, '/' ) . '=["\']([^"\']*?)["\']/is', $tag, $m ) ) {
			return html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' );
		}
		// Check for attribute without value (e.g. <img alt>).
		if ( preg_match( '/\s' . preg_quote( $attr, '/' ) . '(?:\s|\/?>)/is', $tag ) ) {
			return '';
		}
		return null;
	}

	/**
	 * Resolve a potentially relative URL against a base URL.
	 *
	 * @param string $src      Image src (may be relative).
	 * @param string $base_url Page URL.
	 * @return string Absolute URL.
	 */
	private function resolve_url( string $src, string $base_url ): string {
		if ( preg_match( '#^https?://#i', $src ) ) {
			return $src;
		}

		if ( str_starts_with( $src, '//' ) ) {
			$parsed_scheme = wp_parse_url( $base_url, PHP_URL_SCHEME );
			$scheme        = is_string( $parsed_scheme ) ? $parsed_scheme : 'https';
			return $scheme . ':' . $src;
		}

		$parsed = wp_parse_url( $base_url );
		$scheme = $parsed['scheme'] ?? 'https';
		$host   = $parsed['host'] ?? '';
		$base   = $scheme . '://' . $host;

		if ( str_starts_with( $src, '/' ) ) {
			return $base . $src;
		}

		$dir = rtrim( dirname( $parsed['path'] ?? '/' ), '/' );
		return $base . $dir . '/' . $src;
	}

	/**
	 * Format file size for display.
	 *
	 * @param int $bytes File size in bytes.
	 * @return string Human-readable size.
	 */
	private function format_size( int $bytes ): string {
		if ( 0 === $bytes ) {
			return '—';
		}

		if ( $bytes >= 1024 * 1024 ) {
			return number_format( $bytes / ( 1024 * 1024 ), 1 ) . "\xc2\xa0MB";
		}

		return number_format( $bytes / 1024, 1 ) . "\xc2\xa0KB";
	}

	/**
	 * Rate a single image (0–100).
	 *
	 * @param array{src: string, alt: ?string, format: string, size: int, content_type: string} $img Image data.
	 * @return array{score: int, level: string}
	 */
	private function rate_image( array $img ): array {
		$score = 100;

		// Alt: missing = -40, empty = -20.
		if ( null === $img['alt'] ) {
			$score -= 40;
		} elseif ( '' === trim( $img['alt'] ) ) {
			$score -= 20;
		}

		// Format: legacy = -30, webp = -10, avif/svg = 0.
		$cat = $this->classify_format( $img['format'] );
		if ( 'legacy' === $cat ) {
			$score -= 30;
		} elseif ( 'good' === $cat ) {
			$score -= 10;
		}

		// Size: >500 KB = -30, >200 KB = -15.
		if ( $img['size'] > self::SIZE_ERROR ) {
			$score -= 30;
		} elseif ( $img['size'] > self::SIZE_WARN ) {
			$score -= 15;
		}

		$score = max( 0, $score );
		$level = $score >= 80 ? 'green' : ( $score >= 50 ? 'yellow' : 'red' );

		return array(
			'score' => $score,
			'level' => $level,
		);
	}

	/**
	 * Render the summary section.
	 *
	 * @return string HTML.
	 */
	private function render_summary(
		int $total,
		int $missing_alt,
		int $empty_alt,
		int $format_modern,
		int $format_good,
		int $format_legacy,
		int $oversized,
		int $large
	): string {
		$html = '<div class="pwseo-img-summary">';

		$html .= '<div class="pwseo-img-summary__stat">';
		$html .= '<strong>' . esc_html( (string) $total ) . '</strong> ';
		$html .= esc_html__( 'images found', 'presswow-seo' );
		$html .= '</div>';

		// Alt attribute summary.
		$alt_ok = $total - $missing_alt - $empty_alt;
		$html  .= '<div class="pwseo-img-summary__group">';
		$html  .= '<span class="pwseo-img-summary__label">' . esc_html__( 'Alt attributes:', 'presswow-seo' ) . '</span> ';
		if ( $missing_alt > 0 ) {
			$html .= '<span class="pwseo-img-badge pwseo-img-badge--red">';
			/* translators: %d: number of images missing alt */
			$html .= esc_html( sprintf( __( '%d missing', 'presswow-seo' ), $missing_alt ) );
			$html .= '</span> ';
		}
		if ( $empty_alt > 0 ) {
			$html .= '<span class="pwseo-img-badge pwseo-img-badge--yellow">';
			/* translators: %d: number of images with empty alt */
			$html .= esc_html( sprintf( __( '%d empty', 'presswow-seo' ), $empty_alt ) );
			$html .= '</span> ';
		}
		if ( $alt_ok > 0 ) {
			$html .= '<span class="pwseo-img-badge pwseo-img-badge--green">';
			/* translators: %d: number of images with good alt text */
			$html .= esc_html( sprintf( __( '%d ok', 'presswow-seo' ), $alt_ok ) );
			$html .= '</span>';
		}
		$html .= '</div>';

		// Format summary.
		$html .= '<div class="pwseo-img-summary__group">';
		$html .= '<span class="pwseo-img-summary__label">' . esc_html__( 'Formats:', 'presswow-seo' ) . '</span> ';
		if ( $format_modern > 0 ) {
			$html .= '<span class="pwseo-img-badge pwseo-img-badge--green">';
			/* translators: %d: number of AVIF images */
			$html .= esc_html( sprintf( __( '%d AVIF', 'presswow-seo' ), $format_modern ) );
			$html .= '</span> ';
		}
		if ( $format_good > 0 ) {
			$html .= '<span class="pwseo-img-badge pwseo-img-badge--yellow">';
			/* translators: %d: number of WebP images */
			$html .= esc_html( sprintf( __( '%d WebP', 'presswow-seo' ), $format_good ) );
			$html .= '</span> ';
		}
		if ( $format_legacy > 0 ) {
			$html .= '<span class="pwseo-img-badge pwseo-img-badge--red">';
			/* translators: %d: number of legacy format images */
			$html .= esc_html( sprintf( __( '%d legacy', 'presswow-seo' ), $format_legacy ) );
			$html .= '</span>';
		}
		$html .= '</div>';

		// Size summary.
		if ( $oversized > 0 || $large > 0 ) {
			$html .= '<div class="pwseo-img-summary__group">';
			$html .= '<span class="pwseo-img-summary__label">' . esc_html__( 'File size:', 'presswow-seo' ) . '</span> ';
			if ( $oversized > 0 ) {
				$html .= '<span class="pwseo-img-badge pwseo-img-badge--red">';
				/* translators: %d: number of oversized images */
				$html .= esc_html( sprintf( __( '%d over 500 KB', 'presswow-seo' ), $oversized ) );
				$html .= '</span> ';
			}
			if ( $large > 0 ) {
				$html .= '<span class="pwseo-img-badge pwseo-img-badge--yellow">';
				/* translators: %d: number of large images */
				$html .= esc_html( sprintf( __( '%d over 200 KB', 'presswow-seo' ), $large ) );
				$html .= '</span>';
			}
			$html .= '</div>';
		}

		$html .= '</div>';
		return $html;
	}

	/**
	 * Try to find a WordPress attachment ID for an image URL.
	 *
	 * Checks the original URL and strips common size suffixes (-300x200, etc.)
	 * to match the full-size attachment URL in the media library.
	 *
	 * @param string $image_url Image URL.
	 * @return int Attachment ID or 0 if not found.
	 */
	private function get_attachment_id( string $image_url ): int {
		$id = attachment_url_to_postid( $image_url );

		if ( $id > 0 ) {
			return $id;
		}

		// Try stripping the size suffix (e.g. image-300x200.jpg → image.jpg).
		$stripped = preg_replace( '/-\d+x\d+(\.[a-z]+)$/i', '$1', $image_url );
		if ( is_string( $stripped ) && $stripped !== $image_url ) {
			$id = attachment_url_to_postid( $stripped );
		}

		return $id;
	}

	/**
	 * Render the image detail table with preview, details, and per-image rating.
	 *
	 * @param array<int, array{src: string, alt: ?string, format: string, size: int, content_type: string}> $images Images.
	 * @return string HTML table.
	 */
	private function render_table( array $images ): string {
		$html  = '<table class="pwseo-img-table">';
		$html .= '<thead><tr>';
		$html .= '<th class="pwseo-img-table__th-preview">' . esc_html__( 'Preview', 'presswow-seo' ) . '</th>';
		$html .= '<th>' . esc_html__( 'Details', 'presswow-seo' ) . '</th>';
		$html .= '<th class="pwseo-img-table__th-rating">' . esc_html__( 'Rating', 'presswow-seo' ) . '</th>';
		$html .= '</tr></thead>';
		$html .= '<tbody>';

		foreach ( $images as $img ) {
			$rating   = $this->rate_image( $img );
			$filename = basename( wp_parse_url( $img['src'], PHP_URL_PATH ) ?? $img['src'] );

			$html .= '<tr class="pwseo-img-table__row">';

			// Preview column: constrained thumbnail.
			$html .= '<td class="pwseo-img-table__preview-cell">';
			$html .= '<a href="' . esc_url( $img['src'] ) . '" target="_blank" rel="noopener">';
			$html .= '<img class="pwseo-img-table__preview" src="' . esc_url( $img['src'] ) . '" alt="" loading="lazy" />';
			$html .= '</a>';
			$html .= '</td>';

			// Details column: filename, alt, format, size.
			$html .= '<td class="pwseo-img-table__details-cell">';
			$html .= '<div class="pwseo-img-table__filename" title="' . esc_attr( $img['src'] ) . '">' . esc_html( $filename );

			// Edit attachment link (only for images in the local media library).
			$attachment_id = $this->get_attachment_id( $img['src'] );
			if ( $attachment_id > 0 ) {
				$edit_url = admin_url( 'post.php?post=' . $attachment_id . '&action=edit' );
				$html    .= ' <a href="' . esc_url( $edit_url ) . '" target="_blank" rel="noopener" class="pwseo-img-table__edit-link" title="' . esc_attr__( 'Edit attachment', 'presswow-seo' ) . '">✎</a>';
			}

			$html .= '</div>';
			$html .= '<div class="pwseo-img-table__meta-row">';

			// Alt badge.
			if ( null === $img['alt'] ) {
				$html .= '<span class="pwseo-img-badge pwseo-img-badge--red">alt: ' . esc_html__( 'missing', 'presswow-seo' ) . '</span>';
			} elseif ( '' === trim( $img['alt'] ) ) {
				$html .= '<span class="pwseo-img-badge pwseo-img-badge--yellow">alt: ' . esc_html__( 'empty', 'presswow-seo' ) . '</span>';
			} else {
				$display_alt = mb_strlen( $img['alt'] ) > 50
				? mb_substr( $img['alt'], 0, 47 ) . "\xe2\x80\xa6"
				: $img['alt'];
				$html       .= '<span class="pwseo-img-badge pwseo-img-badge--green" title="' . esc_attr( $img['alt'] ) . '">alt: ' . esc_html( $display_alt ) . '</span>';
			}

			// Format badge.
			$fmt_cat   = $this->classify_format( $img['format'] );
			$fmt_badge = match ( $fmt_cat ) {
				'modern' => 'green',
				'good'   => 'yellow',
				default  => 'red',
			};
			$html .= ' <span class="pwseo-img-badge pwseo-img-badge--' . $fmt_badge . '">' . esc_html( strtoupper( $img['format'] ) ) . '</span>';

			// Size badge.
			$size_badge = '';
			if ( $img['size'] > self::SIZE_ERROR ) {
				$size_badge = 'red';
			} elseif ( $img['size'] > self::SIZE_WARN ) {
				$size_badge = 'yellow';
			}
			$size_class = '' !== $size_badge ? ' pwseo-img-badge--' . $size_badge : '';
			$html      .= ' <span class="pwseo-img-badge' . $size_class . '">' . esc_html( $this->format_size( $img['size'] ) ) . '</span>';

			$html .= '</div>';
			$html .= '</td>';

			// Rating column: circular score indicator.
			$html .= '<td class="pwseo-img-table__rating-cell">';
			$html .= '<div class="pwseo-img-rating pwseo-img-rating--' . esc_attr( $rating['level'] ) . '">';
			$html .= '<span class="pwseo-img-rating__score">' . esc_html( (string) $rating['score'] ) . '</span>';
			$html .= '</div>';
			$html .= '</td>';

			$html .= '</tr>';
		}

		$html .= '</tbody></table>';

		// Note about title attribute.
		$html .= '<p class="pwseo-img-note"><em>';
		$html .= esc_html__( 'Note: The title attribute on images is not important for SEO. It only shows a browser tooltip on hover. Focus on descriptive alt attributes for accessibility and search engine indexing.', 'presswow-seo' );
		$html .= '</em></p>';

		return $html;
	}
}
