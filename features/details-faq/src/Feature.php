<?php
/**
 * Details FAQ feature.
 *
 * Extends core/details with FAQ-aware attributes, summary decorator headings,
 * and FAQPage schema output via Details_FAQ_Service.
 *
 * @package PressWOW\SEO\Features\DetailsFaq
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\DetailsFaq;

use PressWOW\SEO\Contracts\Admin_Feature_Interface;
use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Services\Details_FAQ_Service;

/**
 * Details FAQ feature implementation.
 */
class Feature implements Feature_Interface, Admin_Feature_Interface {

	/**
	 * Shared service for Details-block FAQ logic.
	 *
	 * @var Details_FAQ_Service
	 */
	private Details_FAQ_Service $service;

	/**
	 * Constructor.
	 *
	 */
	public function __construct() {
		$this->service = new Details_FAQ_Service();
	}

	/**
	 * Return the shared service instance for cross-feature wiring.
	 *
	 * @return Details_FAQ_Service
	 */
	public function get_service(): Details_FAQ_Service {
		return $this->service;
	}

	// -------------------------------------------------------------------------
	// Feature_Interface: identity.
	// -------------------------------------------------------------------------

	/**
	 * Get feature name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Details FAQ', 'presswow-seo' );
	}

	/**
	 * Get feature description.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return '';
	}

	// -------------------------------------------------------------------------
	// Feature_Interface: hooks.
	// -------------------------------------------------------------------------

	/**
	 * Register front-end hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_filter( 'register_block_type_args', array( $this, 'filter_details_block_args' ), 10, 2 );
		add_filter( 'render_block_core/details', array( $this, 'filter_details_block_render' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_styles' ) );
		add_action( 'clean_post_cache', array( $this, 'invalidate_post_cache' ) );
	}

	/**
	 * Clear per-request Details FAQ caches when WordPress invalidates a post.
	 *
	 * @param mixed $post_id Post ID.
	 * @return void
	 */
	public function invalidate_post_cache( mixed $post_id ): void {
		if ( is_numeric( $post_id ) ) {
			$this->service->invalidate( (int) $post_id );
		}
	}

	/**
	 * Register editor-only hooks.
	 *
	 * @return void
	 */
	public function register_admin_hooks(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_extension' ) );
	}

	// -------------------------------------------------------------------------
	// Hook callbacks (implemented in later tasks).
	// -------------------------------------------------------------------------

	/**
	 * Extend core/details block registration with FAQ attributes.
	 *
	 * @param array<string, mixed> $args       Block registration args.
	 * @param string               $block_name Block name.
	 * @return array<string, mixed>
	 */
	public function filter_details_block_args( mixed $args, mixed $block_name ): array {
		$args = is_array( $args ) ? $args : array();
		if ( 'core/details' !== $block_name ) {
			return $args;
		}

		if ( ! isset( $args['attributes'] ) || ! is_array( $args['attributes'] ) ) {
			$args['attributes'] = array();
		}

		$args['attributes']['pwseoIsFaqQuestion'] = array(
			'type'    => 'boolean',
			'default' => false,
		);

		$args['attributes']['pwseoSummaryDecorator'] = array(
			'type'    => 'string',
			'default' => 'none',
		);

		return $args;
	}

	/**
	 * Decorate the summary markup of a Details block with the selected heading tag.
	 *
	 * Decoration depends solely on pwseoSummaryDecorator; the FAQ toggle is
	 * intentionally not checked here so non-FAQ blocks can still use a heading.
	 *
	 * @param string               $block_content Rendered block HTML.
	 * @param array<string, mixed> $block         Block data.
	 * @return string
	 */
	public function filter_details_block_render( mixed $block_content, mixed $block ): string {
		$block_content = is_string( $block_content ) ? $block_content : '';
		$attrs         = is_array( $block ) && is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		return $this->service->decorate_summary_markup( $block_content, $attrs );
	}

	/**
	 * Inject minimal frontend CSS for decorated Details blocks.
	 *
	 * Only enqueues on singular posts/pages that actually contain at least one
	 * core/details block with an active pwseoSummaryDecorator (h2–h4). Targets
	 * only blocks that carry the pwseo-details--decorated class so non-decorated
	 * Details blocks keep their theme defaults untouched.
	 *
	 * @return void
	 */
	public function enqueue_frontend_styles(): void {
		if ( ! is_singular() ) {
			return;
		}

		$post_id = get_queried_object_id();
		if ( ! $post_id || ! $this->service->post_has_decorated_details( $post_id ) ) {
			return;
		}

		$css = '.pwseo-details--decorated summary > h2,
.pwseo-details--decorated summary > h3,
.pwseo-details--decorated summary > h4 {
	display: inline;
	margin: 0;
}';

		$deps = wp_style_is( 'wp-block-library', 'registered' ) ? array( 'wp-block-library' ) : array();
		wp_register_style( 'pwseo-details-faq', false, $deps, PWSEO_VERSION );
		wp_enqueue_style( 'pwseo-details-faq' );
		wp_add_inline_style( 'pwseo-details-faq', $css );
	}

	/**
	 * Enqueue the editor extension script.
	 *
	 * @return void
	 */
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

		wp_add_inline_style(
			'wp-edit-blocks',
			'.pwseo-summary-decorator--h2 summary { font-size: 1.5em; font-weight: 700; }
			.pwseo-summary-decorator--h3 summary { font-size: 1.25em; font-weight: 700; }
			.pwseo-summary-decorator--h4 summary { font-size: 1.125em; font-weight: 700; }'
		);
	}
}
