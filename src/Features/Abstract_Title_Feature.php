<?php
/**
 * Shared settings base class for HTML title and social title features.
 *
 * @package PressWOW\SEO\Features
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features;

use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Options\Settings_Repository;
use PressWOW\SEO\Services\Title_Resolver;

/**
 * Provides shared separator, pattern, post-type override, and homepage settings UI/persistence.
 */
abstract class Abstract_Title_Feature implements Settings_Feature_Interface {

	/** @var array<int, string> */
	protected const PLACEHOLDERS = array(
		'{post_title}',
		'{site_name}',
		'{separator}',
		'{tagline}',
		'{post_type_label}',
		'{archive_title}',
		'{blog_home}',
	);

	protected ?Title_Resolver $title_resolver = null;

	public function __construct(
		protected Language_Provider_Interface $language_provider,
	) {}

	public function set_title_resolver( Title_Resolver $resolver ): void {
		$this->title_resolver = $resolver;
	}

	/**
	 * Feature-specific settings configuration.
	 *
	 * @return array{
	 *   option_prefix: string,
	 *   id_prefix: string,
	 *   default_pattern: string,
	 *   default_pattern_label: string,
	 *   post_type_desc: string,
	 *   homepage_heading: string,
	 *   homepage_label: string,
	 *   homepage_lang_label: string,
	 *   homepage_desc: string,
	 * }
	 */
	abstract protected function get_title_settings_config(): array;

	public function render_settings(): void {
		$cfg              = $this->get_title_settings_config();
		$prefix           = $cfg['option_prefix'];
		$id_prefix        = $cfg['id_prefix'];
		$separator        = $this->get_setting( "{$prefix}_separator", 'pipe' );
		$separator_custom = $this->get_setting( "{$prefix}_separator_custom" );
		$default_pattern  = $this->get_setting( "{$prefix}_default_pattern", $cfg['default_pattern'] );
		$languages        = $this->language_provider->get_active_languages();
		$is_multilingual  = $this->language_provider->is_multilingual();
		?>
		<div class="pwseo-section-heading"><?php esc_html_e( 'General', 'presswow-seo' ); ?></div>

		<div class="pwseo-field">
			<span class="pwseo-field__label"><?php esc_html_e( 'Title Separator', 'presswow-seo' ); ?></span>
		<?php
		Settings_UI::render_separator_picker(
			"{$prefix}_separator",
			"{$prefix}_separator_custom",
			"{$id_prefix}-sep",
			$separator,
			$separator_custom,
			Title_Resolver::SEPARATOR_PRESETS
		);
		?>
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label" for="<?php echo esc_attr( "{$id_prefix}-default-pattern" ); ?>">
		<?php echo esc_html( $cfg['default_pattern_label'] ); ?>
			</label>
			<input
				type="text"
				id="<?php echo esc_attr( "{$id_prefix}-default-pattern" ); ?>"
				name="<?php echo esc_attr( "{$prefix}_default_pattern" ); ?>"
				class="pwseo-field__input regular-text"
				value="<?php echo esc_attr( $default_pattern ); ?>"
				placeholder="<?php echo esc_attr( $cfg['default_pattern'] ); ?>"
			>
		<?php $this->render_placeholders(); ?>
		</div>

		<div class="pwseo-field">
			<span class="pwseo-field__label"><?php esc_html_e( 'Post Type Overrides', 'presswow-seo' ); ?></span>
			<p class="pwseo-field__description"><?php echo esc_html( $cfg['post_type_desc'] ); ?></p>
			<table class="pwseo-post-type-overrides">
		<?php foreach ( Settings_UI::public_content_post_types( 'objects' ) as $post_type ) : ?>
			<?php if ( $post_type instanceof \WP_Post_Type ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $post_type->labels->singular_name ); ?></td>
							<td>
								<input
									type="text"
									name="<?php echo esc_attr( "{$prefix}_pattern_{$post_type->name}" ); ?>"
									value="<?php echo esc_attr( $this->get_setting( "{$prefix}_pattern_{$post_type->name}" ) ); ?>"
									placeholder="<?php echo esc_attr( $default_pattern ); ?>"
									class="regular-text"
								>
							</td>
						</tr>
					<?php endif; ?>
				<?php endforeach; ?>
			</table>
		</div>

		<hr class="pwseo-divider">
		<div class="pwseo-section-heading"><?php echo esc_html( $cfg['homepage_heading'] ); ?></div>
		<?php
		$render_homepage_field = function ( string $lang, bool $show_lang_name ) use ( $cfg, $prefix, $id_prefix, $default_pattern ): void {
			$field_id = "{$id_prefix}-homepage-{$lang}";
			$label    = $show_lang_name
			? sprintf( $cfg['homepage_lang_label'], $this->language_provider->get_language_name( $lang ) )
			: $cfg['homepage_label'];
			?>
			<div class="pwseo-field">
				<label class="pwseo-field__label" for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $label ); ?></label>
				<input
					type="text"
					id="<?php echo esc_attr( $field_id ); ?>"
					name="<?php echo esc_attr( "{$prefix}_homepage_{$lang}" ); ?>"
					class="pwseo-field__input regular-text"
					value="<?php echo esc_attr( $this->get_setting( "{$prefix}_homepage_{$lang}" ) ); ?>"
					placeholder="<?php echo esc_attr( $default_pattern ); ?>"
				>
				<p class="pwseo-field__description"><?php echo esc_html( $cfg['homepage_desc'] ); ?></p>
			<?php $this->render_placeholders(); ?>
			</div>
			<?php
		};

		if ( $is_multilingual ) {
			Settings_UI::render_lang_tabs(
				$this->language_provider,
				static function ( string $lang ) use ( $render_homepage_field ): void {
					$render_homepage_field( $lang, true );
				}
			);
		} else {
			$render_homepage_field( $languages[0] ?? 'en', false );
		}
	}

	/** @param array<string, mixed> $post_data POST data. */
	public function save_settings( array $post_data ): void {
		$cfg            = $this->get_title_settings_config();
		$prefix         = $cfg['option_prefix'];
		$settings       = Settings_Repository::shared();
		$separator_keys = array_merge( array_keys( Title_Resolver::SEPARATOR_PRESETS ), array( 'custom' ) );
		$separator      = is_string( $post_data[ "{$prefix}_separator" ] ?? null ) ? sanitize_text_field( $post_data[ "{$prefix}_separator" ] ) : '';

		if ( in_array( $separator, $separator_keys, true ) ) {
			$settings->update( "{$prefix}_separator", $separator );
		}

		$save_text = static function ( string $key ) use ( $post_data, $settings ): void {
			$val = is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : '';
			$settings->update( $key, $val );
		};

		$save_text( "{$prefix}_separator_custom" );
		$save_text( "{$prefix}_default_pattern" );

		foreach ( array_keys( Settings_UI::public_content_post_types( 'names' ) ) as $pt ) {
			$save_text( "{$prefix}_pattern_{$pt}" );
		}

		foreach ( $this->language_provider->get_active_languages() as $lang ) {
			$save_text( "{$prefix}_homepage_{$lang}" );
		}
	}

	protected function render_placeholders(): void {
		?>
		<div class="pwseo-placeholders">
		<?php foreach ( self::PLACEHOLDERS as $placeholder ) : ?>
				<code class="pwseo-placeholder-tag"><?php echo esc_html( $placeholder ); ?></code>
			<?php endforeach; ?>
		</div>
		<?php
	}

	protected function get_setting( string $key, string $default_value = '' ): string {
		return Settings_Repository::shared()->string( $key, $default_value );
	}
}
