<?php
/**
 * Social Title feature.
 *
 * Provides settings UI for social media title templates (og:title, oEmbed).
 *
 * @package PressWOW\SEO\Features\SocialTitle
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\SocialTitle;

use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Features\Abstract_Title_Feature;
use PressWOW\SEO\Services\Title_Resolver;

/**
 * Social Title feature implementation.
 */
class Feature extends Abstract_Title_Feature implements Feature_Interface {

	public function get_name(): string {
		return __( 'Social Titles', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Control how your titles appear when shared on social media.', 'presswow-seo' );
	}

	public function register_hooks(): void {
		// Settings-only; social title output is handled by seo-meta.
	}

	protected function get_title_settings_config(): array {
		return array(
			'option_prefix'         => 'pwseo_social_title',
			'id_prefix'             => 'pwseo-social',
			'default_pattern'       => Title_Resolver::SOCIAL_DEFAULTS['pwseo_social_title_default_pattern'],
			'default_pattern_label' => __( 'Default Social Title Pattern', 'presswow-seo' ),
			'post_type_desc'        => __( 'Leave empty to use the default social title pattern.', 'presswow-seo' ),
			'homepage_heading'      => __( 'Homepage Social Title', 'presswow-seo' ),
			'homepage_label'        => __( 'Homepage Social Title', 'presswow-seo' ),
			/* translators: %s: Language name */
			'homepage_lang_label'   => __( 'Homepage Social Title (%s)', 'presswow-seo' ),
			'homepage_desc'         => __( 'Overrides the social title pattern on the homepage. Supports the same placeholders as above. Leave empty to use the default pattern.', 'presswow-seo' ),
		);
	}

	protected function get_setting( string $key, string $default_value = '' ): string {
		return parent::get_setting( $key, Title_Resolver::SOCIAL_DEFAULTS[ $key ] ?? $default_value );
	}
}
