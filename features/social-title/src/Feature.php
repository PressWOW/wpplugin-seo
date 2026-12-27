<?php
/**
 * Social Title feature.
 *
 * Provides settings UI for social media title templates (og:title, oEmbed).
 * Mirrors the Title Rewrite feature settings but with a separate set of
 * option keys prefixed with pwseo_social_title_.
 *
 * @package PressWOW\SEO\Features\SocialTitle
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\SocialTitle;

use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Services\Title_Resolver;

/**
 * Social Title feature implementation.
 */
class Feature implements Feature_Interface, Settings_Feature_Interface {

	/**
	 * Constructor.
	 *
	 * @param Language_Provider_Interface $language_provider Language provider.
	 */
	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {}

	/**
	 * Get feature name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Social Titles', 'presswow-seo' );
	}

	/**
	 * Get a beginner-friendly description for the settings page.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Control how your titles appear when shared on social media.', 'presswow-seo' );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * This feature is settings-only; actual output is handled by the seo-meta feature.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		// No frontend hooks — social title output is handled by seo-meta.
	}

	/**
	 * Render the settings form content.
	 *
	 * @return void
	 */
	public function render_settings(): void {
		$separator        = $this->get_setting( 'pwseo_social_title_separator' );
		$separator_custom = $this->get_setting( 'pwseo_social_title_separator_custom' );
		$default_pattern  = $this->get_setting( 'pwseo_social_title_default_pattern' );
		$languages        = $this->language_provider->get_active_languages();
		$is_multilingual  = $this->language_provider->is_multilingual();

		?>
		<div class="pwseo-section-heading">
		<?php esc_html_e( 'General', 'presswow-seo' ); ?>
		</div>

		<!-- Separator picker -->
		<div class="pwseo-field">
			<span class="pwseo-field__label"><?php esc_html_e( 'Title Separator', 'presswow-seo' ); ?></span>
			<div class="pwseo-separator-options">
		<?php foreach ( Title_Resolver::SEPARATOR_PRESETS as $key => $char ) : ?>
					<span class="pwseo-separator-option">
						<input
							type="radio"
							name="pwseo_social_title_separator"
							id="pwseo-social-sep-<?php echo esc_attr( $key ); ?>"
							value="<?php echo esc_attr( $key ); ?>"
			<?php checked( $separator, $key ); ?>
						>
						<label for="pwseo-social-sep-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $char ); ?></label>
					</span>
				<?php endforeach; ?>
				<span class="pwseo-separator-custom">
					<input
						type="radio"
						name="pwseo_social_title_separator"
						id="pwseo-social-sep-custom"
						value="custom"
		<?php checked( $separator, 'custom' ); ?>
					>
					<label for="pwseo-social-sep-custom"><?php esc_html_e( 'Custom:', 'presswow-seo' ); ?></label>
					<input
						type="text"
						name="pwseo_social_title_separator_custom"
						value="<?php echo esc_attr( $separator_custom ); ?>"
						maxlength="10"
					>
				</span>
			</div>
		</div>

		<!-- Default pattern -->
		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-social-default-pattern">
		<?php esc_html_e( 'Default Social Title Pattern', 'presswow-seo' ); ?>
			</label>
			<input
				type="text"
				id="pwseo-social-default-pattern"
				name="pwseo_social_title_default_pattern"
				class="pwseo-field__input regular-text"
				value="<?php echo esc_attr( $default_pattern ); ?>"
				placeholder="{post_title}"
			>
			<div class="pwseo-placeholders">
		<?php
		$placeholders = array(
			'{post_title}',
			'{site_name}',
			'{separator}',
			'{tagline}',
			'{post_type_label}',
			'{archive_title}',
			'{blog_home}',
		);
		foreach ( $placeholders as $placeholder ) :
			?>
					<code class="pwseo-placeholder-tag"><?php echo esc_html( $placeholder ); ?></code>
				<?php endforeach; ?>
			</div>
		</div>

		<!-- Post type overrides -->
		<div class="pwseo-field">
			<span class="pwseo-field__label"><?php esc_html_e( 'Post Type Overrides', 'presswow-seo' ); ?></span>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Leave empty to use the default social title pattern.', 'presswow-seo' ); ?>
			</p>
			<table class="pwseo-post-type-overrides">
		<?php
		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		foreach ( $post_types as $post_type ) :
			if ( 'attachment' === $post_type->name ) {
				continue;
			}
			$pt_pattern = $this->get_setting( "pwseo_social_title_pattern_{$post_type->name}" );
			?>
					<tr>
						<td><?php echo esc_html( $post_type->labels->singular_name ); ?></td>
						<td>
							<input
								type="text"
								name="pwseo_social_title_pattern_<?php echo esc_attr( $post_type->name ); ?>"
								value="<?php echo esc_attr( $pt_pattern ); ?>"
								placeholder="<?php echo esc_attr( $default_pattern ); ?>"
								class="regular-text"
							>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
		</div>

		<?php if ( 'posts' === get_option( 'show_on_front' ) ) : ?>
		<hr class="pwseo-divider">

		<!-- Homepage social title (per language) — only when blog is set as homepage -->
		<div class="pwseo-section-heading">
			<?php esc_html_e( 'Homepage Social Title', 'presswow-seo' ); ?>
		</div>

			<?php if ( $is_multilingual ) : ?>
			<div class="pwseo-lang-tabs">
				<?php foreach ( $languages as $index => $lang ) : ?>
					<button
						type="button"
						class="pwseo-lang-tab <?php echo 0 === $index ? 'pwseo-lang-tab--active' : ''; ?>"
						data-lang="<?php echo esc_attr( $lang ); ?>"
					>
					<?php
					$flag = $this->language_provider->get_language_flag( $lang );
					if ( $flag ) :
						?>
							<img
								src="<?php echo esc_url( $flag ); ?>"
								alt=""
								class="pwseo-lang-tab__flag"
								width="16"
								height="11"
							>
						<?php endif; ?>
					<?php echo esc_html( strtoupper( $lang ) ); ?>
					</button>
				<?php endforeach; ?>
			</div>
			<div class="pwseo-lang-panels">
				<?php foreach ( $languages as $index => $lang ) : ?>
					<div
						class="pwseo-lang-panel <?php echo 0 === $index ? 'pwseo-lang-panel--active' : ''; ?>"
						data-lang="<?php echo esc_attr( $lang ); ?>"
					>
						<div class="pwseo-field">
							<label class="pwseo-field__label" for="pwseo-social-homepage-<?php echo esc_attr( $lang ); ?>">
					<?php
					printf(
									/* translators: %s: Language name */
						esc_html__( 'Homepage Social Title (%s)', 'presswow-seo' ),
						esc_html( $this->language_provider->get_language_name( $lang ) )
					);
					?>
							</label>
							<input
								type="text"
								id="pwseo-social-homepage-<?php echo esc_attr( $lang ); ?>"
								name="pwseo_social_title_homepage_<?php echo esc_attr( $lang ); ?>"
								class="pwseo-field__input regular-text"
								value="<?php echo esc_attr( $this->get_setting( "pwseo_social_title_homepage_{$lang}" ) ); ?>"
							>
							<p class="pwseo-field__description">
					<?php esc_html_e( 'Overrides the social title completely on the homepage. Leave empty to use the default pattern.', 'presswow-seo' ); ?>
							</p>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		<?php else : ?>
			<?php
			$lang = $languages[0] ?? 'en';
			?>
			<div class="pwseo-field">
				<label class="pwseo-field__label" for="pwseo-social-homepage-<?php echo esc_attr( $lang ); ?>">
			<?php esc_html_e( 'Homepage Social Title', 'presswow-seo' ); ?>
				</label>
				<input
					type="text"
					id="pwseo-social-homepage-<?php echo esc_attr( $lang ); ?>"
					name="pwseo_social_title_homepage_<?php echo esc_attr( $lang ); ?>"
					class="pwseo-field__input regular-text"
					value="<?php echo esc_attr( $this->get_setting( "pwseo_social_title_homepage_{$lang}" ) ); ?>"
				>
				<p class="pwseo-field__description">
			<?php esc_html_e( 'Overrides the social title completely on the homepage. Leave empty to use the default pattern.', 'presswow-seo' ); ?>
				</p>
			</div>
		<?php endif; ?>
		<?php endif; ?>
		<?php
	}

	/**
	 * Save settings from POST data.
	 *
	 * @param array<string, mixed> $post_data POST data.
	 * @return void
	 */
	public function save_settings( array $post_data ): void {
		// Separator.
		$separator_keys   = array_keys( Title_Resolver::SEPARATOR_PRESETS );
		$separator_keys[] = 'custom';
		$separator        = is_string( $post_data['pwseo_social_title_separator'] ?? null ) ? sanitize_text_field( $post_data['pwseo_social_title_separator'] ) : '';
		if ( in_array( $separator, $separator_keys, true ) ) {
			\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_social_title_separator', $separator );
		}

		// Custom separator.
		$custom = is_string( $post_data['pwseo_social_title_separator_custom'] ?? null ) ? sanitize_text_field( $post_data['pwseo_social_title_separator_custom'] ) : '';
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_social_title_separator_custom', $custom );

		// Default pattern.
		$pattern = is_string( $post_data['pwseo_social_title_default_pattern'] ?? null ) ? sanitize_text_field( $post_data['pwseo_social_title_default_pattern'] ) : '';
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_social_title_default_pattern', $pattern );

		// Post type patterns.
		$post_types = get_post_types( array( 'public' => true ), 'names' );
		foreach ( $post_types as $pt ) {
			if ( 'attachment' === $pt ) {
				continue;
			}
			$key = "pwseo_social_title_pattern_{$pt}";
			$val = is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : '';
			\PressWOW\SEO\Options\Settings_Repository::shared()->update( $key, $val );
		}

		// Homepage titles per language (only when blog is set as homepage).
		if ( 'posts' === get_option( 'show_on_front' ) ) {
			$languages = $this->language_provider->get_active_languages();
			foreach ( $languages as $lang ) {
				$key = "pwseo_social_title_homepage_{$lang}";
				$val = is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : '';
				\PressWOW\SEO\Options\Settings_Repository::shared()->update( $key, $val );
			}
		}
	}

	/**
	 * Get a setting value with fallback to defaults.
	 *
	 * @param string $key Option key.
	 * @return string
	 */
	private function get_setting( string $key ): string {
		$default = Title_Resolver::SOCIAL_DEFAULTS[ $key ] ?? '';

		return \PressWOW\SEO\Options\Settings_Repository::shared()->string( $key, $default );
	}
}
