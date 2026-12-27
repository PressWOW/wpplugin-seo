<?php
/**
 * Breadcrumb block render template.
 *
 * This file is the render entry point declared in block.json. It is a thin
 * bridge that delegates to the Feature instance for actual HTML generation.
 *
 * Variables available from WordPress:
 *
 * @var array<string, mixed> $attributes Block attributes.
 * @var string               $content    Inner block content (unused).
 * @var \WP_Block            $block      Block instance (provides context).
 *
 * @package PressWOW\SEO
 */

declare( strict_types=1 );

$loader  = \PressWOW\SEO\Plugin::instance()->get_service( 'feature_loader' );
$feature = $loader instanceof \PressWOW\SEO\Features\Feature_Loader
? $loader->get_feature( 'breadcrumbs' )
: null;

if ( ! $feature instanceof \PressWOW\SEO\Features\Breadcrumbs\Feature ) {
	return;
}

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_breadcrumb_block returns pre-escaped HTML.
echo $feature->render_breadcrumb_block( $attributes, $content, $block );
