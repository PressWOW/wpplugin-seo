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
	 * @return array<int, array{url: string, label: string, type: string}>
	 */
	public function get_urls(): array {
		return array_merge(
			$this->get_homepage_urls(),
			$this->get_page_urls(),
			$this->get_post_type_archive_urls(),
			$this->get_standard_urls()
		);
	}

	/**
	 * @return array<int, array{url: string, label: string, type: string}>
	 */
	private function get_homepage_urls(): array {
		if ( null === $this->language_provider || ! $this->language_provider->is_multilingual() ) {
			return array(
				array(
					'url'   => home_url( '/' ),
					'label' => __( 'Homepage', 'presswow-seo' ),
					'type'  => 'homepage',
				),
			);
		}

		$urls = array(
			array(
				'url'   => home_url( '/' ),
				'label' => __( 'Homepage (root)', 'presswow-seo' ),
				'type'  => 'homepage',
			),
		);

		foreach ( $this->language_provider->get_active_languages() as $lang ) {
			$home = $this->language_provider->get_language_home_url( $lang );
			if ( '' !== $home ) {
				$urls[] = array(
					'url'   => $home,
					/* translators: %s: language code */
					'label' => sprintf( __( 'Homepage (%s)', 'presswow-seo' ), strtoupper( $lang ) ),
					'type'  => 'homepage',
				);
			}
		}

		return $urls;
	}

	/**
	 * @return array<int, array{url: string, label: string, type: string}>
	 */
	private function get_page_urls(): array {
		$query_args    = array(
			'parent'      => 0,
			'post_status' => 'publish',
			'sort_column' => 'menu_order,post_title',
			'number'      => 50,
		);
		$provider      = $this->language_provider;
		$page_contexts = array();

		if ( null !== $provider && $provider->is_multilingual() ) {
			foreach ( $provider->get_active_languages() as $language ) {
				$pages = $provider->with_language(
					$language,
					static function () use ( $provider, $query_args, $language ): array {
						$result = get_pages( $provider->add_language_query_arg( $query_args, $language ) );

						return is_array( $result ) ? $result : array();
					}
				);
				foreach ( $pages as $page ) {
					$page_contexts[] = array(
						'page'     => $page,
						'language' => $language,
					);
				}
			}
		} else {
			$pages = get_pages( $query_args );
			foreach ( is_array( $pages ) ? $pages : array() as $page ) {
				$page_contexts[] = array(
					'page'     => $page,
					'language' => '',
				);
			}
		}

		$front_page_id = (int) get_option( 'page_on_front' );
		$urls          = array();

		foreach ( $page_contexts as $context ) {
			$page = $context['page'];
			if ( $front_page_id === $page->ID ) {
				continue;
			}
			$resolve = static fn(): string => null !== $provider ? $provider->get_exact_post_url( $page->ID ) : (string) get_permalink( $page );
			$url     = ( '' !== $context['language'] && null !== $provider )
			? $provider->with_language( $context['language'], $resolve )
			: $resolve();

			if ( '' !== $url ) {
				$urls[ $url ] = array(
					'url'   => $url,
					'label' => $page->post_title,
					'type'  => 'page',
				);
			}
		}

		return array_values( $urls );
	}

	/**
	 * @return array<int, array{url: string, label: string, type: string}>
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
			if ( $archive_url ) {
				$urls[] = array(
					'url'   => $archive_url,
					/* translators: %s: post type label */
					'label' => sprintf( __( '%s Archive', 'presswow-seo' ), $post_type->label ),
					'type'  => 'archive',
				);
			}
		}

		return $urls;
	}

	/**
	 * @return array<int, array{url: string, label: string, type: string}>
	 */
	private function get_standard_urls(): array {
		$page_for_posts = (int) get_option( 'page_for_posts' );
		$blog_url       = $page_for_posts ? get_permalink( $page_for_posts ) : false;

		return $blog_url
		? array(
			array(
				'url'   => $blog_url,
				'label' => __( 'Blog Page', 'presswow-seo' ),
				'type'  => 'standard',
			),
		)
		: array();
	}
}
