<?php
/**
 * Image audit check.
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Audits all images (<img> and <picture><source>) for alt text, format, and file size.
 *
 * @phpstan-type ImageEntry array{src: string, alt: ?string, is_source: bool, format: string, size: int}
 */
class Image_Check extends Abstract_Audit_Check {

	private const SIZE_WARN      = 200 * 1024;
	private const SIZE_ERROR     = 500 * 1024;
	private const KNOWN_FORMATS  = array( 'avif', 'webp', 'jpeg', 'png', 'gif', 'bmp', 'tiff', 'svg', 'ico' );
	private const FORMAT_ALIASES = array(
		'jpg'     => 'jpeg',
		'tif'     => 'tiff',
		'svg+xml' => 'svg',
		'x-icon'  => 'ico',
	);
	private const FORMAT_TIERS   = array(
		'avif' => array( 'avif', 0, 'green' ),
		'svg'  => array( 'svg', 0, 'green' ),
		'webp' => array( 'webp', 10, 'yellow' ),
		'ico'  => array( 'webp', 10, 'yellow' ),
	);
	private const LEGACY_TIER    = array( 'legacy', 30, 'red' );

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
			return $this->fetch_failed();
		}
		$images = $this->extract_images( $body, $url );
		if ( array() === $images ) {
			return new Audit_Result( Audit_Result::STATUS_GREEN, '<p>' . esc_html__( 'No images found on this page.', 'presswow-seo' ) . '</p>' );
		}

		$stats          = array_fill_keys( array( 'total', 'img_total', 'missing_alt', 'empty_alt', 'avif', 'svg', 'webp', 'legacy', 'oversized', 'large' ), 0 );
		$stats['total'] = count( $images );
		foreach ( $images as &$img ) {
			$head = $fetcher->head_headers( $img['src'] );
			if ( 0 !== $head['status'] ) {
				$img['size'] = isset( $head['headers']['content-length'] ) ? (int) $head['headers']['content-length'] : 0;
				if ( isset( $head['headers']['content-type'] ) ) {
					$ct            = strtolower( trim( explode( ';', $head['headers']['content-type'] )[0] ) );
					$img['format'] = $this->detect_format( $ct, true ) ?? $img['format'];
				}
			}
			if ( ! $img['is_source'] ) {
				++$stats['img_total'];
				if ( null === $img['alt'] ) {
					++$stats['missing_alt'];
				} elseif ( '' === trim( $img['alt'] ) ) {
					++$stats['empty_alt'];
				}
			}
			++$stats[ ( self::FORMAT_TIERS[ $img['format'] ] ?? self::LEGACY_TIER )[0] ];
			if ( $img['size'] > self::SIZE_ERROR ) {
				++$stats['oversized'];
			} elseif ( $img['size'] > self::SIZE_WARN ) {
				++$stats['large'];
			}
		}
		unset( $img );

		$status = ( $stats['missing_alt'] > 0 || $stats['oversized'] > 0 || $stats['legacy'] > ( $stats['total'] / 2 ) )
		? Audit_Result::STATUS_RED
		: ( ( $stats['empty_alt'] > 0 || $stats['large'] > 0 || $stats['legacy'] > 0 ) ? Audit_Result::STATUS_YELLOW : Audit_Result::STATUS_GREEN );

		return new Audit_Result( $status, $this->render_summary( $stats ) . $this->render_table( $images ) );
	}

	private function detect_format( string $token, bool $is_mime ): ?string {
		if ( $is_mime && ! str_starts_with( $token, 'image/' ) ) {
			return null;
		}
		$fmt = self::FORMAT_ALIASES[ $is_mime ? substr( $token, 6 ) : $token ] ?? ( $is_mime ? substr( $token, 6 ) : $token );
		return in_array( $fmt, self::KNOWN_FORMATS, true ) ? $fmt : null;
	}

	/** @return array<int, ImageEntry> */
	private function extract_images( string $html, string $base_url ): array {
		$images        = array();
		$seen          = array();
		$picture_depth = 0;
		$processor     = new \WP_HTML_Tag_Processor( $html );

		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $processor->get_tag();
			if ( 'PICTURE' === $tag ) {
				$picture_depth = $processor->is_tag_closer() ? max( 0, $picture_depth - 1 ) : $picture_depth + 1;
				continue;
			}
			$is_source = ! $processor->is_tag_closer() && 'SOURCE' === $tag && $picture_depth > 0;
			if ( $processor->is_tag_closer() || ( 'IMG' !== $tag && ! $is_source ) ) {
				continue;
			}

			$raw = $is_source ? $processor->get_attribute( 'srcset' ) : $processor->get_attribute( 'src' );
			if ( ! $is_source && ( ! is_string( $raw ) || '' === trim( $raw ) ) ) {
				$raw = $processor->get_attribute( 'data-src' );
			}
			$src = is_string( $raw ) ? ( $is_source ? ( preg_split( '/[\s,]+/', trim( $raw ) )[0] ?? '' ) : trim( $raw ) ) : '';
			if ( '' === $src || str_starts_with( $src, 'data:' ) ) {
				continue;
			}
			$resolved = \WP_Http::make_absolute_url( $src, $base_url );
			$key      = strtolower( $resolved );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$raw_alt  = $is_source ? null : $processor->get_attribute( 'alt' );
			$raw_type = $is_source ? $processor->get_attribute( 'type' ) : null;
			$ext      = strtolower( pathinfo( (string) ( wp_parse_url( $resolved, PHP_URL_PATH ) ?? '' ), PATHINFO_EXTENSION ) );
			$images[] = array(
				'src'       => $resolved,
				'alt'       => is_string( $raw_alt ) ? $raw_alt : ( true === $raw_alt ? '' : null ),
				'is_source' => $is_source,
				'format'    => $this->detect_format( is_string( $raw_type ) ? strtolower( trim( $raw_type ) ) : '', true ) ?? $this->detect_format( $ext, false ) ?? 'unknown',
				'size'      => 0,
			);
		}
		return $images;
	}

	/** @param array<string, int> $stats Aggregated image statistics. */
	private function render_summary( array $stats ): string {
		$alt_ok = $stats['img_total'] - $stats['missing_alt'] - $stats['empty_alt'];
		$groups = array(
			/* translators: %d: count of images */
			array( __( 'Alt attributes:', 'presswow-seo' ), array( array( $stats['missing_alt'], 'red', __( '%d missing', 'presswow-seo' ) ), array( $stats['empty_alt'], 'yellow', __( '%d empty', 'presswow-seo' ) ), array( $alt_ok, 'green', __( '%d ok', 'presswow-seo' ) ) ) ),
			/* translators: %d: count of images */
			array( __( 'Formats:', 'presswow-seo' ), array( array( $stats['avif'], 'green', __( '%d AVIF', 'presswow-seo' ) ), array( $stats['svg'], 'green', __( '%d SVG', 'presswow-seo' ) ), array( $stats['webp'], 'yellow', __( '%d WebP', 'presswow-seo' ) ), array( $stats['legacy'], 'red', __( '%d legacy', 'presswow-seo' ) ) ) ),
		);
		if ( $stats['oversized'] > 0 || $stats['large'] > 0 ) {
			/* translators: %d: count of images */
			$groups[] = array( __( 'File size:', 'presswow-seo' ), array( array( $stats['oversized'], 'red', __( '%d over 500 KB', 'presswow-seo' ) ), array( $stats['large'], 'yellow', __( '%d over 200 KB', 'presswow-seo' ) ) ) );
		}
		$html = '<div class="pwseo-img-summary"><div class="pwseo-img-summary__stat"><strong>' . esc_html( (string) $stats['total'] ) . '</strong> ' . esc_html__( 'images found', 'presswow-seo' ) . '</div>';
		foreach ( $groups as list( $label, $badges ) ) {
			$html .= '<div class="pwseo-img-summary__group"><span class="pwseo-img-summary__label">' . esc_html( $label ) . '</span> ';
			foreach ( $badges as list( $count, $color, $template ) ) {
				$html .= $count > 0 ? '<span class="pwseo-img-badge pwseo-img-badge--' . $color . '">' . esc_html( sprintf( $template, $count ) ) . '</span> ' : '';
			}
			$html .= '</div>';
		}
		return $html . '</div>';
	}

	/**
	 * Batch-resolve local upload URLs to attachment IDs in a single SQL query.
	 *
	 * @param array<int, ImageEntry> $images Images.
	 * @return array<string, int>
	 */
	private function resolve_attachment_ids( array $images ): array {
		global $wpdb;
		$uploads_url = wp_get_upload_dir()['baseurl'] ?? '';
		if ( ! ( $wpdb instanceof \wpdb ) || ! is_string( $uploads_url ) || '' === $uploads_url ) {
			return array();
		}
		$prefix     = trailingslashit( $uploads_url );
		$prefix_len = strlen( $prefix );
		$candidates = array();
		$all_paths  = array();
		foreach ( $images as $img ) {
			if ( ! str_starts_with( $img['src'], $prefix ) ) {
				continue;
			}
			$rel = substr( $img['src'], $prefix_len );
			$rel = substr( $rel, 0, strcspn( $rel, '?#' ) );
			if ( '' === $rel ) {
				continue;
			}
			$stripped                  = preg_replace( '/-\d+x\d+(\.[a-z]+)$/i', '$1', $rel );
			$paths                     = is_string( $stripped ) && $stripped !== $rel ? array( $rel, $stripped ) : array( $rel );
			$candidates[ $img['src'] ] = $paths;
			foreach ( $paths as $path ) {
				$all_paths[ $path ] = true;
			}
		}
		if ( array() === $all_paths ) {
			return array();
		}
		$path_list    = array_keys( $all_paths );
		$placeholders = implode( ', ', array_fill( 0, count( $path_list ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN ({$placeholders})", $path_list ) );
		// phpcs:enable
		$by_path = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$by_path[ (string) $row->meta_value ] ??= (int) $row->post_id;
		}
		return array_map( static fn( array $p ): int => $by_path[ $p[0] ] ?? ( isset( $p[1] ) ? ( $by_path[ $p[1] ] ?? 0 ) : 0 ), $candidates );
	}

	/** @param array<int, ImageEntry> $images Images. */
	private function render_table( array $images ): string {
		$attachment_ids = $this->resolve_attachment_ids( $images );
		$html           = '<table class="pwseo-img-table"><thead><tr><th class="pwseo-img-table__th-preview">' . esc_html__( 'Preview', 'presswow-seo' ) . '</th><th>' . esc_html__( 'Details', 'presswow-seo' ) . '</th><th class="pwseo-img-table__th-rating">' . esc_html__( 'Rating', 'presswow-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $images as $img ) {
			list( , $fmt_penalty, $fmt_badge ) = self::FORMAT_TIERS[ $img['format'] ] ?? self::LEGACY_TIER;
			$score                             = max( 0, 100 - $fmt_penalty - ( $img['size'] > self::SIZE_ERROR ? 30 : ( $img['size'] > self::SIZE_WARN ? 15 : 0 ) ) - ( $img['is_source'] ? 0 : ( null === $img['alt'] ? 40 : ( '' === trim( $img['alt'] ) ? 20 : 0 ) ) ) );
			$level                             = $score >= 80 ? 'green' : ( $score >= 50 ? 'yellow' : 'red' );
			$filename                          = basename( (string) ( wp_parse_url( $img['src'], PHP_URL_PATH ) ?? $img['src'] ) );
			$aid                               = $attachment_ids[ $img['src'] ] ?? 0;
			$edit_link                         = $aid > 0 ? ' <a href="' . esc_url( admin_url( 'post.php?post=' . $aid . '&action=edit' ) ) . '" target="_blank" rel="noopener" class="pwseo-img-table__edit-link" title="' . esc_attr__( 'Edit attachment', 'presswow-seo' ) . '">✎</a>' : '';

			list( $alt_cls, $alt_txt, $alt_title ) = match ( true ) {
				$img['is_source']          => array( '', '&lt;source&gt;', '' ),
				null === $img['alt']       => array( ' pwseo-img-badge--red', 'alt: ' . esc_html__( 'missing', 'presswow-seo' ), '' ),
				'' === trim( $img['alt'] ) => array( ' pwseo-img-badge--yellow', 'alt: ' . esc_html__( 'empty', 'presswow-seo' ), '' ),
				default                    => array( ' pwseo-img-badge--green', 'alt: ' . esc_html( $this->truncate( $img['alt'], 50 ) ), ' title="' . esc_attr( $img['alt'] ) . '"' ),
			};
			$size_cls = $img['size'] > self::SIZE_ERROR ? ' pwseo-img-badge--red' : ( $img['size'] > self::SIZE_WARN ? ' pwseo-img-badge--yellow' : '' );

			$html .= '<tr class="pwseo-img-table__row"><td class="pwseo-img-table__preview-cell"><a href="' . esc_url( $img['src'] ) . '" target="_blank" rel="noopener"><img class="pwseo-img-table__preview" src="' . esc_url( $img['src'] ) . '" alt="" loading="lazy" /></a></td>'
			. '<td class="pwseo-img-table__details-cell"><div class="pwseo-img-table__filename" title="' . esc_attr( $img['src'] ) . '">' . esc_html( $filename ) . $edit_link . '</div><div class="pwseo-img-table__meta-row"><span class="pwseo-img-badge' . $alt_cls . '"' . $alt_title . '>' . $alt_txt . '</span> <span class="pwseo-img-badge pwseo-img-badge--' . $fmt_badge . '">' . esc_html( strtoupper( $img['format'] ) ) . '</span> <span class="pwseo-img-badge' . $size_cls . '">' . esc_html( $this->format_size( $img['size'] ) ) . '</span></div></td>'
			. '<td class="pwseo-img-table__rating-cell"><div class="pwseo-img-rating pwseo-img-rating--' . $level . '"><span class="pwseo-img-rating__score">' . esc_html( (string) $score ) . '</span></div></td></tr>';
		}

		return $html . '</tbody></table><p class="pwseo-img-note"><em>' . esc_html__( 'Note: The title attribute on images is not important for SEO. It only shows a browser tooltip on hover. Focus on descriptive alt attributes for accessibility and search engine indexing.', 'presswow-seo' ) . '</em></p>';
	}
}
