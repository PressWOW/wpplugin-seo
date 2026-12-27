<?php
/**
 * Test theme index template.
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
<body <?php body_class(); ?> data-pwseo-e2e-template="index">
	<?php wp_body_open(); ?>
	<main>
		<?php if ( have_posts() ) : ?>
			<?php while ( have_posts() ) : ?>
				<?php the_post(); ?>
				<article>
					<h1><?php the_title(); ?></h1>
					<?php the_content(); ?>
				</article>
			<?php endwhile; ?>
		<?php endif; ?>
	</main>
	<?php wp_footer(); ?>
</body>
</html>
