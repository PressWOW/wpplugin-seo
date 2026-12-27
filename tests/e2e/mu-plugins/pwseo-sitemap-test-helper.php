<?php
/**
 * Test-only content type for isolated sitemap availability scenarios.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'init',
	static function (): void {
		if ( '1' !== get_option( 'pwseo_sitemap_e2e_post_type_enabled', '' ) ) {
			return;
		}

		register_post_type(
			'pwseo_news_e2e',
			array(
				'label'              => 'SEO News E2E',
				'public'             => true,
				'publicly_queryable' => true,
				'show_ui'            => false,
				'show_in_rest'       => false,
				'rewrite'            => false,
				'supports'           => array( 'title', 'editor' ),
			)
		);
	}
);
