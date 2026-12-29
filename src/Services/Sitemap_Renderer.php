<?php
/**
 * Custom sitemap renderer with image namespace support.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

/**
 * Sitemap renderer that adds xmlns:image support for image sitemaps.
 */
class Sitemap_Renderer extends \WP_Sitemaps_Renderer {

	private const IMAGE_XMLNS = 'http://www.google.com/schemas/sitemap-image/1.1';

	/**
	 * Get XML for a sitemap, with optional image namespace support.
	 *
	 * @param array<int, array<string, mixed>> $url_list Array of URL entries for the sitemap.
	 * @return string|false Well-formed XML string, or false on error.
	 */
	public function get_sitemap_xml( $url_list ) {
		$has_images = false;
		foreach ( $url_list as $entry ) {
			if ( ! empty( $entry['images'] ) ) {
				$has_images = true;
				break;
			}
		}

		if ( ! $has_images ) {
			return parent::get_sitemap_xml( $url_list );
		}

		$xml = '<?xml version="1.0" encoding="UTF-8" ?>' . "\n";
		if ( '' !== $this->stylesheet ) {
			$xml .= $this->stylesheet . "\n";
		}

		$xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="' . self::IMAGE_XMLNS . '">' . "\n";

		foreach ( $url_list as $entry ) {
			$xml .= "\t<url>\n";

			if ( ! empty( $entry['loc'] ) ) {
				$xml .= "\t\t<loc>" . esc_url( $entry['loc'] ) . "</loc>\n";
			}

			foreach ( array( 'lastmod', 'changefreq', 'priority' ) as $tag ) {
				if ( ! empty( $entry[ $tag ] ) ) {
					$xml .= "\t\t<{$tag}>" . esc_xml( (string) $entry[ $tag ] ) . "</{$tag}>\n";
				}
			}

			if ( ! empty( $entry['images'] ) && is_array( $entry['images'] ) ) {
				foreach ( $entry['images'] as $image_url ) {
					$xml .= "\t\t<image:image>\n\t\t\t<image:loc>" . esc_url( $image_url ) . "</image:loc>\n\t\t</image:image>\n";
				}
			}

			$xml .= "\t</url>\n";
		}

		return $xml . "</urlset>\n";
	}
}
