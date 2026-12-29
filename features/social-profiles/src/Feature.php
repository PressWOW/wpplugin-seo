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
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Options\Settings_Repository;

/**
 * Social Profiles feature implementation.
 */
class Feature implements Feature_Interface, Settings_Feature_Interface {

	/** @var array<string, string> Platform key => display label. */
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

	public const OPTION_KEY = 'pwseo_social_profiles';

	public function get_name(): string {
		return __( 'Social Profiles', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Add your social media links so Google can show them in search results.', 'presswow-seo' );
	}

	public function register_hooks(): void {
		// Data-only feature; no frontend hooks.
	}

	public function render_settings(): void {
		$profiles  = Settings_Repository::shared()->array( self::OPTION_KEY );
		$available = array_diff_key( self::PLATFORMS, $profiles );
		?>
		<div class="pwseo-social-profiles" data-platforms="<?php echo esc_attr( (string) wp_json_encode( self::PLATFORMS ) ); ?>">
			<div class="pwseo-social-profiles__list">
		<?php foreach ( $profiles as $key => $url ) : ?>
			<?php if ( isset( self::PLATFORMS[ $key ] ) && is_string( $url ) ) : ?>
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
								<span aria-hidden="true">&times;</span>
							</button>
						</div>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>

			<div class="pwseo-social-profiles__add"<?php echo array() === $available ? ' style="display:none"' : ''; ?>>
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
		</div>
		<?php
	}

	public function save_settings( array $post_data ): void {
		$raw      = $post_data['pwseo_social'] ?? array();
		$profiles = array();

		if ( is_array( $raw ) ) {
			foreach ( $raw as $key => $url ) {
				if ( ! is_string( $key ) || ! is_string( $url ) ) {
					continue;
				}
				$key = sanitize_key( $key );
				$url = esc_url_raw( trim( $url ), array( 'http', 'https' ) );

				if ( isset( self::PLATFORMS[ $key ] ) && '' !== $url ) {
					$profiles[ $key ] = $url;
				}
			}
		}

		Settings_Repository::shared()->update( self::OPTION_KEY, $profiles );
	}

	/**
	 * Get all stored social profile URLs.
	 *
	 * @return array<string, string> Platform key => URL.
	 */
	public static function get_profiles(): array {
		return array_filter( Settings_Repository::shared()->array( self::OPTION_KEY ), 'is_string' );
	}
}
