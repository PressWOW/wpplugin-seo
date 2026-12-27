<?php
/**
 * Custom sitemap renderer with image namespace support.
 *
 * Extends the core WordPress sitemap renderer to output image:image elements
 * using the Google image sitemap extension namespace. When no images are present
 * in the URL list, rendering is delegated to the parent class.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

/**
 * Sitemap renderer that adds xmlns:image support for image sitemaps.
 */
class Sitemap_Renderer extends \WP_Sitemaps_Renderer {

	/**
	 * Image sitemap extension namespace URI.
	 *
	 * @var string
	 */
	private const IMAGE_XMLNS = 'http://www.google.com/schemas/sitemap-image/1.1';

	/**
	 * Get XML for a sitemap, with optional image namespace support.
	 *
	 * If any entry in the URL list contains an 'images' key, the XML is built
	 * manually as a string to include the xmlns:image namespace declaration,
	 * since SimpleXML does not handle custom namespaces well.
	 *
	 * @param array<int, array<string, mixed>> $url_list Array of URL entries for the sitemap.
	 * @return string|false Well-formed XML string, or false on error.
	 */
	public function get_sitemap_xml( $url_list ) {
		// Check whether any entry carries images.
		$has_images = false;

		foreach ( $url_list as $entry ) {
			if ( ! empty( $entry['images'] ) ) {
				$has_images = true;
				break;
			}
		}

		// No images — delegate to the parent (SimpleXML) renderer.
		if ( ! $has_images ) {
			return parent::get_sitemap_xml( $url_list );
		}

		// Build XML string manually with image namespace.
		$xml = '<?xml version="1.0" encoding="UTF-8" ?>' . "\n";

		$xml .= '<urlset';
		$xml .= ' xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';
		$xml .= ' xmlns:image="' . self::IMAGE_XMLNS . '"';
		$xml .= '>' . "\n";

		foreach ( $url_list as $entry ) {
			$xml .= "\t" . '<url>' . "\n";

			if ( ! empty( $entry['loc'] ) ) {
				$xml .= "\t\t" . '<loc>' . esc_url( $entry['loc'] ) . '</loc>' . "\n";
			}

			if ( ! empty( $entry['lastmod'] ) ) {
				$xml .= "\t\t" . '<lastmod>' . esc_xml( $entry['lastmod'] ) . '</lastmod>' . "\n";
			}

			if ( ! empty( $entry['changefreq'] ) ) {
				$xml .= "\t\t" . '<changefreq>' . esc_xml( $entry['changefreq'] ) . '</changefreq>' . "\n";
			}

			if ( ! empty( $entry['priority'] ) ) {
				$xml .= "\t\t" . '<priority>' . esc_xml( $entry['priority'] ) . '</priority>' . "\n";
			}

			if ( ! empty( $entry['images'] ) && is_array( $entry['images'] ) ) {
				foreach ( $entry['images'] as $image_url ) {
					$xml .= "\t\t" . '<image:image>' . "\n";
					$xml .= "\t\t\t" . '<image:loc>' . esc_url( $image_url ) . '</image:loc>' . "\n";
					$xml .= "\t\t" . '</image:image>' . "\n";
				}
			}

			$xml .= "\t" . '</url>' . "\n";
		}

		$xml .= '</urlset>' . "\n";

		return $xml;
	}
}
