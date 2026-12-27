<?php
/**
 * Social Profiles feature.
 *
 * Stores social media platform URLs for use by other features
 * (e.g., Schema's sameAs property). No frontend output.
 *
 * @package PressWOW\SEO\Features\SocialProfiles
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\SocialProfiles;

use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;

/**
 * Social Profiles feature implementation.
 */
class Feature implements Feature_Interface, Settings_Feature_Interface {

	/**
	 * Available social platforms.
	 *
	 * @var array<string, string> Platform key => display label.
	 */
	private const PLATFORMS = array(
		'facebook'  => 'Facebook',
		'instagram' => 'Instagram',
		'x'         => 'X (Twitter)',
		'linkedin'  => 'LinkedIn',
		'youtube'   => 'YouTube',
		'tiktok'    => 'TikTok',
		'pinterest' => 'Pinterest',
		'github'    => 'GitHub',
		'mastodon'  => 'Mastodon',
		'substack'  => 'Substack',
	);

	/**
	 * Option key for stored profiles.
	 */
	public const OPTION_KEY = 'pwseo_social_profiles';

	/**
	 * Get feature name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Social Profiles', 'presswow-seo' );
	}

	/**
	 * Get a beginner-friendly description for the settings page.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Add your social media links so Google can show them in search results.', 'presswow-seo' );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * No frontend hooks — this is a data-only feature.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		// No frontend output.
	}

	/**
	 * Render the settings form content.
	 *
	 * @return void
	 */
	public function render_settings(): void {
		$profiles = \PressWOW\SEO\Options\Settings_Repository::shared()->array( self::OPTION_KEY );
		// Determine which platforms are still available to add.
		$available = array();
		foreach ( self::PLATFORMS as $key => $label ) {
			if ( ! isset( $profiles[ $key ] ) ) {
				$available[ $key ] = $label;
			}
		}

		?>
		<div class="pwseo-social-profiles" data-platforms="<?php echo esc_attr( wp_json_encode( self::PLATFORMS ) ); ?>">
			<div class="pwseo-social-profiles__list">
		<?php foreach ( $profiles as $key => $url ) : ?>
			<?php if ( isset( self::PLATFORMS[ $key ] ) ) : ?>
						<div class="pwseo-social-profiles__item" data-platform="<?php echo esc_attr( $key ); ?>">
							<span class="pwseo-social-profiles__label"><?php echo esc_html( self::PLATFORMS[ $key ] ); ?></span>
							<input
								type="url"
								name="pwseo_social[<?php echo esc_attr( $key ); ?>]"
								value="<?php echo esc_attr( $url ); ?>"
								class="regular-text pwseo-social-profiles__url"
								placeholder="https://"
							>
							<button type="button" class="button pwseo-social-profiles__remove" aria-label="<?php esc_attr_e( 'Remove', 'presswow-seo' ); ?>">
								<span class="dashicons dashicons-no-alt"></span>
							</button>
						</div>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>

		<?php if ( ! empty( $available ) ) : ?>
				<div class="pwseo-social-profiles__add">
					<select class="pwseo-social-profiles__select">
						<option value=""><?php esc_html_e( 'Select platform...', 'presswow-seo' ); ?></option>
			<?php foreach ( $available as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="button" class="button pwseo-social-profiles__add-btn">
			<?php esc_html_e( 'Add Profile', 'presswow-seo' ); ?>
					</button>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Save settings from POST data.
	 *
	 * @param array<string, mixed> $post_data POST data.
	 * @return void
	 */
	public function save_settings( array $post_data ): void {
		$raw      = $post_data['pwseo_social'] ?? array();
		$profiles = array();

		if ( is_array( $raw ) ) {
			foreach ( $raw as $key => $url ) {
				$key = sanitize_key( $key );
				$url = esc_url_raw( trim( $url ), array( 'http', 'https' ) );

				if ( isset( self::PLATFORMS[ $key ] ) && '' !== $url ) {
					$profiles[ $key ] = $url;
				}
			}
		}

		\PressWOW\SEO\Options\Settings_Repository::shared()->update( self::OPTION_KEY, $profiles );
	}

	/**
	 * Get all stored social profile URLs.
	 *
	 * Static helper for cross-feature access.
	 *
	 * @return array<string, string> Platform key => URL.
	 */
	public static function get_profiles(): array {
		$profiles = \PressWOW\SEO\Options\Settings_Repository::shared()->array( self::OPTION_KEY );

		return array_filter( $profiles, 'is_string' );
	}
}
