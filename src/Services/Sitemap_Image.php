<?php
/**
 * Image extraction service for sitemap image extensions.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

/**
 * Extracts and normalizes image URLs from a post for XML sitemap output.
 */
class Sitemap_Image {

	private const MAX_IMAGES = 1000;

	/**
	 * Get all unique normalized image URLs for a post (capped at MAX_IMAGES).
	 *
	 * @param \WP_Post $post The post to extract images from.
	 * @return array<int, string>
	 */
	public function get_images( \WP_Post $post ): array {
		$images = array();

		$thumbnail_id = get_post_thumbnail_id( $post );
		if ( $thumbnail_id ) {
			$url = wp_get_attachment_image_url( (int) $thumbnail_id, 'full' );
			if ( $url ) {
				$images[] = $url;
			}
		}

		if ( '' !== $post->post_content ) {
			$images = array_merge(
				$images,
				$this->extract_content_images( $post->post_content ),
				$this->extract_gallery_images( $post->post_content )
			);
		}

		$images = array_unique( array_filter( array_map( array( $this, 'normalize_url' ), $images ) ) );

		return array_slice( $images, 0, self::MAX_IMAGES );
	}

	/**
	 * Extract image URLs from <img> tags using WordPress's HTML tag processor.
	 *
	 * @param string $content Raw post content.
	 * @return array<int, string>
	 */
	private function extract_content_images( string $content ): array {
		if ( false === stripos( $content, '<img' ) ) {
			return array();
		}

		$processor = new \WP_HTML_Tag_Processor( $content );
		$images    = array();

		while ( $processor->next_tag( 'IMG' ) ) {
			$src = $processor->get_attribute( 'src' );
			if ( is_string( $src ) && '' !== $src ) {
				$images[] = $src;
			}
		}

		return $images;
	}

	/**
	 * Extract full-size image URLs from [gallery ids="..."] shortcodes.
	 *
	 * @param string $content Raw post content.
	 * @return array<int, string>
	 */
	private function extract_gallery_images( string $content ): array {
		if ( false === stripos( $content, '[gallery' ) || ! preg_match_all( '/\[gallery\s[^\]]*ids=["\']([^"\']+)["\']/i', $content, $matches ) ) {
			return array();
		}

		$images = array();
		foreach ( $matches[1] as $ids_string ) {
			foreach ( array_map( 'absint', explode( ',', $ids_string ) ) as $id ) {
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

	private function normalize_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url || str_starts_with( $url, 'data:' ) ) {
			return '';
		}

		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( str_starts_with( $url, '/' ) ) {
			$url = home_url( $url );
		}

		return esc_url_raw( $url );
	}
}
