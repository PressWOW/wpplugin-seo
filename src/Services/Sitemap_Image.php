<?php
/**
 * Image extraction service for sitemap image extensions.
 *
 * Extracts image URLs from a WordPress post by scanning the featured image,
 * inline <img> tags in post content, and [gallery] shortcodes.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

/**
 * Extracts and normalizes image URLs from a post for XML sitemap output.
 */
class Sitemap_Image {

	/**
	 * Maximum number of images per URL (Google's limit).
	 *
	 * @var int
	 */
	private const MAX_IMAGES = 1000;

	/**
	 * Get all unique image URLs for a given post.
	 *
	 * Collects images from the featured image, content <img> tags, and
	 * [gallery] shortcodes. Results are deduplicated, sanitized, and
	 * capped at MAX_IMAGES.
	 *
	 * @param \WP_Post $post The post to extract images from.
	 * @return array<int, string> Flat array of absolute image URL strings.
	 */
	public function get_images( \WP_Post $post ): array {
		$images = array();

		// 1. Featured image.
		$thumbnail_id = get_post_thumbnail_id( $post );

		if ( $thumbnail_id ) {
			$url = wp_get_attachment_image_url( (int) $thumbnail_id, 'full' );

			if ( $url ) {
				$images[] = $url;
			}
		}

		// 2. Content <img> tags.
		$content_images = $this->extract_content_images( $post->post_content );
		$images         = array_merge( $images, $content_images );

		// 3. Gallery shortcode attachments.
		$gallery_images = $this->extract_gallery_images( $post->post_content );
		$images         = array_merge( $images, $gallery_images );

		// Normalize all URLs.
		$images = array_map( array( $this, 'normalize_url' ), $images );

		// Remove empty strings (failed normalizations).
		$images = array_filter( $images );

		// Deduplicate.
		$images = array_unique( $images );

		// Cap at Google's limit.
		$images = array_slice( $images, 0, self::MAX_IMAGES );

		return $images;
	}

	/**
	 * Extract image URLs from <img> tags in post content.
	 *
	 * @param string $content The raw post content.
	 * @return array<int, string> Image URLs found in src attributes.
	 */
	private function extract_content_images( string $content ): array {
		if ( '' === $content ) {
			return array();
		}

		$images = array();

		if ( preg_match_all( '/<img\s[^>]*src=["\']([^"\']+)["\']/i', $content, $matches ) ) {
			$images = $matches[1];
		}

		return $images;
	}

	/**
	 * Extract image URLs from [gallery] shortcode attachment IDs.
	 *
	 * Parses `[gallery ids="1,2,3"]` patterns and resolves each attachment
	 * ID to its full-size image URL.
	 *
	 * @param string $content The raw post content.
	 * @return array<int, string> Image URLs resolved from gallery attachment IDs.
	 */
	private function extract_gallery_images( string $content ): array {
		if ( '' === $content ) {
			return array();
		}

		$images = array();

		if ( ! preg_match_all( '/\[gallery\s[^\]]*ids=["\']([^"\']+)["\']/i', $content, $matches ) ) {
			return array();
		}

		foreach ( $matches[1] as $ids_string ) {
			$ids = array_map( 'absint', explode( ',', $ids_string ) );

			foreach ( $ids as $id ) {
				if ( 0 === $id ) {
					continue;
				}

				$url = wp_get_attachment_image_url( $id, 'full' );

				if ( $url ) {
					$images[] = $url;
				}
			}
		}

		return $images;
	}

	/**
	 * Normalize and sanitize an image URL.
	 *
	 * Handles protocol-relative URLs, relative paths, and filters out
	 * data: URIs. All URLs are sanitized with esc_url_raw().
	 *
	 * @param string $url The raw image URL.
	 * @return string The normalized absolute URL, or empty string on failure.
	 */
	private function normalize_url( string $url ): string {
		$url = trim( $url );

		if ( '' === $url ) {
			return '';
		}

		// Skip data: URIs.
		if ( str_starts_with( $url, 'data:' ) ) {
			return '';
		}

		// Protocol-relative → https.
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		}

		// Relative path → absolute using site URL.
		if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
			$url = home_url( $url );
		}

		return esc_url_raw( $url );
	}
}
