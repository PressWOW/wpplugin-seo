<?php
/**
 * Test theme 404 template.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<?php wp_head(); ?>
</head>
<body <?php body_class(); ?> data-pwseo-e2e-template="404">
	<?php wp_body_open(); ?>
	<main>
		<h1>PressWOW SEO feed test 404</h1>
	</main>
	<?php wp_footer(); ?>
</body>
</html>
