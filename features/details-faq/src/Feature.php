<?php
/**
 * Details FAQ feature.
 *
 * @package PressWOW\SEO\Features\DetailsFaq
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\DetailsFaq;

use PressWOW\SEO\Contracts\Admin_Feature_Interface;
use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Services\Details_FAQ_Service;

/**
 * Extends core/details with FAQ attributes, summary decorator headings, and FAQPage schema.
 */
class Feature implements Feature_Interface, Admin_Feature_Interface {

	private Details_FAQ_Service $service;

	public function __construct() {
		$this->service = new Details_FAQ_Service();
	}

	public function get_service(): Details_FAQ_Service {
		return $this->service;
	}

	public function get_name(): string {
		return __( 'Details FAQ', 'presswow-seo' );
	}

	public function get_description(): string {
		return '';
	}

	public function register_hooks(): void {
		add_filter( 'register_block_type_args', array( $this, 'filter_details_block_args' ), 10, 2 );
		add_filter( 'render_block_core/details', array( $this, 'filter_details_block_render' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_styles' ) );
		add_action( 'clean_post_cache', array( $this, 'invalidate_post_cache' ) );
	}

	public function invalidate_post_cache( mixed $post_id ): void {
		if ( is_numeric( $post_id ) ) {
			$this->service->invalidate( (int) $post_id );
		}
	}

	public function register_admin_hooks(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_extension' ) );
		add_action( 'enqueue_block_assets', array( $this, 'enqueue_editor_canvas_styles' ) );
	}

	/** @return array<string, mixed> */
	public function filter_details_block_args( mixed $args, mixed $block_name ): array {
		if ( 'core/details' !== $block_name ) {
			return is_array( $args ) ? $args : array();
		}

		$args                                = is_array( $args ) ? $args : array();
		$attributes                          = is_array( $args['attributes'] ?? null ) ? $args['attributes'] : array();
		$attributes['pwseoIsFaqQuestion']    = array(
			'type'    => 'boolean',
			'default' => false,
		);
		$attributes['pwseoSummaryDecorator'] = array(
			'type'    => 'string',
			'default' => 'none',
		);
		$args['attributes']                  = $attributes;

		return $args;
	}

	public function filter_details_block_render( mixed $block_content, mixed $block ): string {
		return $this->service->decorate_summary_markup(
			is_string( $block_content ) ? $block_content : '',
			is_array( $block ) && is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array()
		);
	}

	public function enqueue_frontend_styles(): void {
		$post_id = is_singular() ? get_queried_object_id() : 0;
		if ( ! $post_id || ! $this->service->post_has_decorated_details( $post_id ) ) {
			return;
		}

		$this->enqueue_inline_style(
			'pwseo-details-faq',
			':where(.pwseo-details--decorated) summary > :where(h2, h3, h4) { display: inline; margin: 0; }',
			wp_style_is( 'wp-block-library', 'registered' ) ? array( 'wp-block-library' ) : array()
		);
	}

	public function enqueue_editor_extension(): void {
		$asset_file = PWSEO_PATH . 'build/details-block/index.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;
		wp_enqueue_script(
			'pwseo-details-block',
			PWSEO_URL . 'build/details-block/index.js',
			$asset['dependencies'],
			$asset['version'],
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	public function enqueue_editor_canvas_styles(): void {
		if ( ! is_admin() ) {
			return;
		}

		$this->enqueue_inline_style(
			'pwseo-details-faq-editor',
			":where(.pwseo-summary-decorator--h2) summary { font-size: 1.5em; font-weight: 700; }\n:where(.pwseo-summary-decorator--h3) summary { font-size: 1.25em; font-weight: 700; }\n:where(.pwseo-summary-decorator--h4) summary { font-size: 1.125em; font-weight: 700; }"
		);
	}

	/** @param array<int, string> $deps Style dependencies. */
	private function enqueue_inline_style( string $handle, string $css, array $deps = array() ): void {
		wp_register_style( $handle, false, $deps, PWSEO_VERSION );
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, $css );
	}
}
