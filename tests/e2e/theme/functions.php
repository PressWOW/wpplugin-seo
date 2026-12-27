<?php
/**
 * Test theme setup.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

add_action(
	'after_setup_theme',
	static function (): void {
		add_theme_support( 'automatic-feed-links' );
	}
);
