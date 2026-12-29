<?php
/**
 * Title Rewrite feature.
 *
 * Overwrites the HTML <title> tag using output buffering.
 *
 * @package PressWOW\SEO\Features\TitleRewrite
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\TitleRewrite;

use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Features\Abstract_Title_Feature;
use PressWOW\SEO\Services\Title_Resolver;

/**
 * Title Rewrite feature implementation.
 */
class Feature extends Abstract_Title_Feature implements Feature_Interface {

	private bool $ob_started = false;

	public function get_name(): string {
		return __( 'Page Titles', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Control how your page titles appear in browser tabs and search results.', 'presswow-seo' );
	}

	public function register_hooks(): void {
		if ( is_admin() ) {
			return;
		}

		add_action( 'wp_head', array( $this, 'start_title_buffer' ), 0 );
		add_action( 'wp_head', array( $this, 'end_title_buffer' ), 9999 );
	}

	public function start_title_buffer(): void {
		ob_start();
		$this->ob_started = true;
	}

	public function end_title_buffer(): void {
		if ( ! $this->ob_started || 0 === ob_get_level() ) {
			return;
		}

		$this->ob_started = false;
		$output           = ob_get_clean();
		if ( false === $output ) {
			return;
		}

		$existing_title = '';
		if ( false !== stripos( $output, '<title' ) ) {
			$stripped = preg_replace_callback(
				'/\s*(<title\b[^>]*>.*?<\/title>)\s*/is',
				static function ( array $matches ) use ( &$existing_title ): string {
					$existing_title = $matches[1];
					return '';
				},
				$output,
				1
			);
			if ( null !== $stripped ) {
				$output = ltrim( $stripped );
			}
		}

		$new_title = null !== $this->title_resolver ? $this->title_resolver->resolve() : '';
		$title_tag = '' !== $new_title ? '<title>' . esc_html( $new_title ) . '</title>' : $existing_title;

		if ( '' !== $title_tag ) {
			$output = $title_tag . "\n" . $output;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Title is escaped above; remaining head markup is captured from wp_head.
		echo $output;
	}

	protected function get_title_settings_config(): array {
		return array(
			'option_prefix'         => 'pwseo_title',
			'id_prefix'             => 'pwseo',
			'default_pattern'       => Title_Resolver::DEFAULTS['pwseo_title_default_pattern'],
			'default_pattern_label' => __( 'Default Title Pattern', 'presswow-seo' ),
			'post_type_desc'        => __( 'Leave empty to use the default pattern.', 'presswow-seo' ),
			'homepage_heading'      => __( 'Homepage Title', 'presswow-seo' ),
			'homepage_label'        => __( 'Homepage Title Pattern', 'presswow-seo' ),
			/* translators: %s: Language name */
			'homepage_lang_label'   => __( 'Homepage Title Pattern (%s)', 'presswow-seo' ),
			'homepage_desc'         => __( 'Overrides the title pattern on the homepage. Supports the same placeholders as above. Leave empty to use the default pattern.', 'presswow-seo' ),
		);
	}

	protected function get_setting( string $key, string $default_value = '' ): string {
		return parent::get_setting( $key, Title_Resolver::DEFAULTS[ $key ] ?? $default_value );
	}
}
