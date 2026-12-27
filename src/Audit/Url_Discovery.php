<?php
/**
 * URL discovery service.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Discovers auditable root URLs from the WordPress installation.
 */
class Url_Discovery {

	public function __construct(
		private ?Language_Provider_Interface $language_provider = null,
	) {}

	/**
	 * Get all discoverable root URLs grouped by type.
	 *
	 * @return array<array{url: string, label: string, type: string}>
	 */
	public function get_urls(): array {
		$urls = array();

		$urls = array_merge( $urls, $this->get_homepage_urls() );
		$urls = array_merge( $urls, $this->get_page_urls() );
		$urls = array_merge( $urls, $this->get_post_type_archive_urls() );
		$urls = array_merge( $urls, $this->get_standard_urls() );

		return $urls;
	}

	/**
	 * Get homepage URLs including active language variants.
	 *
	 * @return array<array{url: string, label: string, type: string}>
	 */
	private function get_homepage_urls(): array {
		$urls = array();

		if ( null !== $this->language_provider
			&& $this->language_provider->is_multilingual()
		) {
			// Add root / URL.
			$urls[] = array(
				'url'   => home_url( '/' ),
				'label' => __( 'Homepage (root)', 'presswow-seo' ),
				'type'  => 'homepage',
			);

			$languages = $this->language_provider->get_active_languages();

			foreach ( $languages as $lang ) {
				$home = $this->language_provider->get_language_home_url( $lang );
				if ( '' === $home ) {
					continue;
				}
				$urls[] = array(
					'url'   => $home,
					/* translators: %s: language code */
					'label' => sprintf( __( 'Homepage (%s)', 'presswow-seo' ), strtoupper( $lang ) ),
					'type'  => 'homepage',
				);
			}
		} else {
			$urls[] = array(
				'url'   => home_url( '/' ),
				'label' => __( 'Homepage', 'presswow-seo' ),
				'type'  => 'homepage',
			);
		}

		return $urls;
	}

	/**
	 * Get published top-level page URLs.
	 *
	 * @return array<array{url: string, label: string, type: string}>
	 */
	private function get_page_urls(): array {
		$urls          = array();
		$query_args    = array(
			'parent'      => 0,
			'post_status' => 'publish',
			'sort_column' => 'menu_order,post_title',
			'number'      => 50,
		);
		$pages         = get_pages( $query_args );
		$page_contexts = array_map(
			static fn( \WP_Post $page ): array => array(
				'page'     => $page,
				'language' => '',
			),
			$pages
		);

		$language_provider = $this->language_provider;
		if ( null !== $language_provider
			&& $language_provider->is_multilingual()
		) {
			$page_contexts = array();
			foreach ( $language_provider->get_active_languages() as $language ) {
				$language_pages = $language_provider->with_language(
					$language,
					fn(): array => get_pages( $language_provider->add_language_query_arg( $query_args, $language ) )
				);
				foreach ( $language_pages as $page ) {
					$page_contexts[] = array(
						'page'     => $page,
						'language' => $language,
					);
				}
			}
		}

		if ( ! $page_contexts ) {
			return $urls;
		}

		// Exclude the page set as front page (already covered by homepage).
		$front_page_id = (int) get_option( 'page_on_front' );

		foreach ( $page_contexts as $page_context ) {
			$page     = $page_context['page'];
			$language = $page_context['language'];
			if ( $front_page_id === $page->ID ) {
				continue;
			}

			$url = $this->get_page_url_in_language( $page, $language );

			if ( '' === $url ) {
				continue;
			}

			$urls[ $url ] = array(
				'url'   => $url,
				'label' => $page->post_title,
				'type'  => 'page',
			);
		}

		return array_values( $urls );
	}

	private function get_page_url( \WP_Post $page ): string {
		if ( null !== $this->language_provider ) {
			return $this->language_provider->get_exact_post_url( $page->ID );
		}

		$url = get_permalink( $page );
		return $url;
	}

	private function get_page_url_in_language( \WP_Post $page, string $language ): string {
		if ( '' !== $language && null !== $this->language_provider ) {
			return $this->language_provider->with_language( $language, fn(): string => $this->get_page_url( $page ) );
		}

		return $this->get_page_url( $page );
	}

	/**
	 * Get public custom post type archive URLs.
	 *
	 * @return array<array{url: string, label: string, type: string}>
	 */
	private function get_post_type_archive_urls(): array {
		$urls       = array();
		$post_types = get_post_types(
			array(
				'public'      => true,
				'has_archive' => true,
				'_builtin'    => false,
			),
			'objects'
		);

		foreach ( $post_types as $post_type ) {
			$archive_url = get_post_type_archive_link( $post_type->name );

			if ( ! $archive_url ) {
				continue;
			}

			$urls[] = array(
				'url'   => $archive_url,
				'label' => sprintf(
					/* translators: %s: post type label */
					__( '%s Archive', 'presswow-seo' ),
					$post_type->label
				),
				'type'  => 'archive',
			);
		}

		return $urls;
	}

	/**
	 * Get standard WordPress URLs worth auditing.
	 *
	 * @return array<array{url: string, label: string, type: string}>
	 */
	private function get_standard_urls(): array {
		$urls = array();

		// Blog page if using static front page.
		$page_for_posts = (int) get_option( 'page_for_posts' );

		if ( $page_for_posts ) {
			$blog_url = get_permalink( $page_for_posts );

			if ( $blog_url ) {
				$urls[] = array(
					'url'   => $blog_url,
					'label' => __( 'Blog Page', 'presswow-seo' ),
					'type'  => 'standard',
				);
			}
		}

		return $urls;
	}
}
