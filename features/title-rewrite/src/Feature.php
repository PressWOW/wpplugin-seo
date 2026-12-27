<?php
/**
 * Title Rewrite feature.
 *
 * Overwrites the HTML <title> tag using output buffering.
 * Supports per-post-type patterns, homepage titles per language,
 * and configurable separators.
 *
 * @package PressWOW\SEO\Features\TitleRewrite
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\TitleRewrite;

use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Services\Title_Resolver;

/**
 * Title Rewrite feature implementation.
 */
class Feature implements Feature_Interface, Settings_Feature_Interface {

	/**
	 * Whether output buffering was started.
	 *
	 * @var bool
	 */
	private bool $ob_started = false;

	/**
	 * Title resolver service.
	 *
	 * @var Title_Resolver|null
	 */
	private ?Title_Resolver $title_resolver = null;

	/**
	 * Constructor.
	 *
	 * @param Language_Provider_Interface $language_provider Language provider.
	 */
	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {}

	/**
	 * Set the title resolver service.
	 *
	 * @param Title_Resolver $title_resolver Title resolver.
	 * @return void
	 */
	public function set_title_resolver( Title_Resolver $title_resolver ): void {
		$this->title_resolver = $title_resolver;
	}

	/**
	 * Get feature name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Page Titles', 'presswow-seo' );
	}

	/**
	 * Get a beginner-friendly description for the settings page.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Control how your page titles appear in browser tabs and search results.', 'presswow-seo' );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		if ( is_admin() ) {
			return;
		}

		add_action( 'wp_head', array( $this, 'start_title_buffer' ), 0 );
		add_action( 'wp_head', array( $this, 'end_title_buffer' ), 9999 );
	}

	/**
	 * Start output buffering to capture the <title> tag.
	 *
	 * @return void
	 */
	public function start_title_buffer(): void {
		ob_start();
		$this->ob_started = true;
	}

	/**
	 * End output buffering and rewrite the <title> tag.
	 *
	 * @return void
	 */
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
		$matches        = array();
		$matched        = preg_match( '/<title\b[^>]*>.*?<\/title>/is', $output, $matches );

		if ( false !== $matched && isset( $matches[0] ) ) {
			$existing_title = $matches[0];
		}

		$stripped_output = preg_replace( '/\s*<title\b[^>]*>.*?<\/title>\s*/is', '', $output, 1 );

		if ( null !== $stripped_output ) {
			$output = ltrim( $stripped_output );
		}

		$new_title = null !== $this->title_resolver ? $this->title_resolver->resolve() : '';

		if ( '' !== $new_title ) {
			$existing_title = '<title>' . esc_html( $new_title ) . '</title>';
		}

		if ( '' !== $existing_title ) {
			$output = $existing_title . "\n" . $output;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Already escaped above.
		echo $output;
	}

	/**
	 * Render the settings form content.
	 *
	 * @return void
	 */
	public function render_settings(): void {
		$separator        = $this->get_setting( 'pwseo_title_separator' );
		$separator_custom = $this->get_setting( 'pwseo_title_separator_custom' );
		$default_pattern  = $this->get_setting( 'pwseo_title_default_pattern' );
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
							name="pwseo_title_separator"
							id="pwseo-sep-<?php echo esc_attr( $key ); ?>"
							value="<?php echo esc_attr( $key ); ?>"
			<?php checked( $separator, $key ); ?>
						>
						<label for="pwseo-sep-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $char ); ?></label>
					</span>
				<?php endforeach; ?>
				<span class="pwseo-separator-custom">
					<input
						type="radio"
						name="pwseo_title_separator"
						id="pwseo-sep-custom"
						value="custom"
		<?php checked( $separator, 'custom' ); ?>
					>
					<label for="pwseo-sep-custom"><?php esc_html_e( 'Custom:', 'presswow-seo' ); ?></label>
					<input
						type="text"
						name="pwseo_title_separator_custom"
						value="<?php echo esc_attr( $separator_custom ); ?>"
						maxlength="10"
					>
				</span>
			</div>
		</div>

		<!-- Default pattern -->
		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-default-pattern">
		<?php esc_html_e( 'Default Title Pattern', 'presswow-seo' ); ?>
			</label>
			<input
				type="text"
				id="pwseo-default-pattern"
				name="pwseo_title_default_pattern"
				class="pwseo-field__input regular-text"
				value="<?php echo esc_attr( $default_pattern ); ?>"
				placeholder="{post_title} {separator} {site_name}"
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
		<?php esc_html_e( 'Leave empty to use the default pattern.', 'presswow-seo' ); ?>
			</p>
			<table class="pwseo-post-type-overrides">
		<?php
		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		foreach ( $post_types as $post_type ) :
			if ( 'attachment' === $post_type->name ) {
				continue;
			}
			$pt_pattern = $this->get_setting( "pwseo_title_pattern_{$post_type->name}" );
			?>
					<tr>
						<td><?php echo esc_html( $post_type->labels->singular_name ); ?></td>
						<td>
							<input
								type="text"
								name="pwseo_title_pattern_<?php echo esc_attr( $post_type->name ); ?>"
								value="<?php echo esc_attr( $pt_pattern ); ?>"
								placeholder="<?php echo esc_attr( $default_pattern ); ?>"
								class="regular-text"
							>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
		</div>

		<hr class="pwseo-divider">

		<!-- Homepage title pattern (per language) -->
		<div class="pwseo-section-heading">
		<?php esc_html_e( 'Homepage Title', 'presswow-seo' ); ?>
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
							<label class="pwseo-field__label" for="pwseo-homepage-<?php echo esc_attr( $lang ); ?>">
				<?php
				printf(
									/* translators: %s: Language name */
					esc_html__( 'Homepage Title Pattern (%s)', 'presswow-seo' ),
					esc_html( $this->language_provider->get_language_name( $lang ) )
				);
				?>
							</label>
							<input
								type="text"
								id="pwseo-homepage-<?php echo esc_attr( $lang ); ?>"
								name="pwseo_title_homepage_<?php echo esc_attr( $lang ); ?>"
								class="pwseo-field__input regular-text"
								value="<?php echo esc_attr( $this->get_setting( "pwseo_title_homepage_{$lang}" ) ); ?>"
								placeholder="<?php echo esc_attr( $default_pattern ); ?>"
							>
							<p class="pwseo-field__description">
				<?php esc_html_e( 'Overrides the title pattern on the homepage. Supports the same placeholders as above. Leave empty to use the default pattern.', 'presswow-seo' ); ?>
							</p>
							<div class="pwseo-placeholders">
				<?php foreach ( $placeholders as $placeholder ) : ?>
									<code class="pwseo-placeholder-tag"><?php echo esc_html( $placeholder ); ?></code>
								<?php endforeach; ?>
							</div>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		<?php else : ?>
			<?php
			$lang = $languages[0] ?? 'en';
			?>
			<div class="pwseo-field">
				<label class="pwseo-field__label" for="pwseo-homepage-<?php echo esc_attr( $lang ); ?>">
			<?php esc_html_e( 'Homepage Title Pattern', 'presswow-seo' ); ?>
				</label>
				<input
					type="text"
					id="pwseo-homepage-<?php echo esc_attr( $lang ); ?>"
					name="pwseo_title_homepage_<?php echo esc_attr( $lang ); ?>"
					class="pwseo-field__input regular-text"
					value="<?php echo esc_attr( $this->get_setting( "pwseo_title_homepage_{$lang}" ) ); ?>"
					placeholder="<?php echo esc_attr( $default_pattern ); ?>"
				>
				<p class="pwseo-field__description">
			<?php esc_html_e( 'Overrides the title pattern on the homepage. Supports the same placeholders as above. Leave empty to use the default pattern.', 'presswow-seo' ); ?>
				</p>
				<div class="pwseo-placeholders">
			<?php foreach ( $placeholders as $placeholder ) : ?>
						<code class="pwseo-placeholder-tag"><?php echo esc_html( $placeholder ); ?></code>
					<?php endforeach; ?>
				</div>
			</div>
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
		$separator        = is_string( $post_data['pwseo_title_separator'] ?? null ) ? sanitize_text_field( $post_data['pwseo_title_separator'] ) : '';
		if ( in_array( $separator, $separator_keys, true ) ) {
			\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_title_separator', $separator );
		}

		// Custom separator.
		$custom = is_string( $post_data['pwseo_title_separator_custom'] ?? null ) ? sanitize_text_field( $post_data['pwseo_title_separator_custom'] ) : '';
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_title_separator_custom', $custom );

		// Default pattern.
		$pattern = is_string( $post_data['pwseo_title_default_pattern'] ?? null ) ? sanitize_text_field( $post_data['pwseo_title_default_pattern'] ) : '';
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_title_default_pattern', $pattern );

		// Post type patterns.
		$post_types = get_post_types( array( 'public' => true ), 'names' );
		foreach ( $post_types as $pt ) {
			if ( 'attachment' === $pt ) {
				continue;
			}
			$key = "pwseo_title_pattern_{$pt}";
			$val = is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : '';
			\PressWOW\SEO\Options\Settings_Repository::shared()->update( $key, $val );
		}

		// Homepage title pattern per language.
		$languages = $this->language_provider->get_active_languages();
		foreach ( $languages as $lang ) {
			$key = "pwseo_title_homepage_{$lang}";
			$val = is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : '';
			\PressWOW\SEO\Options\Settings_Repository::shared()->update( $key, $val );
		}
	}

	/**
	 * Get a setting value with fallback to defaults.
	 *
	 * @param string $key Option key.
	 * @return string
	 */
	private function get_setting( string $key ): string {
		$default = Title_Resolver::DEFAULTS[ $key ] ?? '';

		return \PressWOW\SEO\Options\Settings_Repository::shared()->string( $key, $default );
	}
}
