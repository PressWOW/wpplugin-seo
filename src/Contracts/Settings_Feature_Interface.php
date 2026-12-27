<?php
/**
 * Settings feature interface.
 *
 * @package PressWOW\SEO\Contracts
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Contracts;

/**
 * Contract for SEO features that render settings sections.
 */
interface Settings_Feature_Interface {

	/**
	 * Get the human-readable feature name for the admin UI.
	 *
	 * @return string Feature name.
	 */
	public function get_name(): string;

	/**
	 * Get a beginner-friendly description for the settings page.
	 *
	 * Displayed below the accordion header. Return empty string
	 * if no description should be shown.
	 *
	 * @return string Feature description.
	 */
	public function get_description(): string;

	/**
	 * Render the settings form content for this feature.
	 *
	 * Called inside the accordion panel on the Settings > SEO page.
	 * Should output form fields (no <form> tag — handled by Settings_Page).
	 *
	 * @return void
	 */
	public function render_settings(): void;

	/**
	 * Save settings from POST data.
	 *
	 * Called when the feature's section form is submitted.
	 *
	 * @param array<string, mixed> $post_data Sanitized POST data.
	 * @return void
	 */
	public function save_settings( array $post_data ): void;
}
