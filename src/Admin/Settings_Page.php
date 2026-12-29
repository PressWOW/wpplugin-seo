<?php
/**
 * SEO settings page (Settings > SEO).
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\Feature_Loader;
use PressWOW\SEO\Options\Settings_Repository;

/**
 * Accordion-based settings page for SEO features.
 */
class Settings_Page {

	private const MENU_SLUG    = 'pwseo-settings';
	private const NONCE_PREFIX = 'pwseo_save_';

	public function __construct(
		private Feature_Loader $feature_loader,
	) {}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'admin_init', array( $this, 'handle_save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function register_menu_page(): void {
		add_options_page( __( 'SEO', 'presswow-seo' ), __( 'SEO', 'presswow-seo' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_page' ) );
	}

	public function handle_save(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified via Admin_UI::verify_request().
		if ( ! is_string( $_POST['pwseo_feature_slug'] ?? null ) ) {
			return;
		}

		$slug = sanitize_text_field( wp_unslash( $_POST['pwseo_feature_slug'] ) );
		if ( ! Admin_UI::verify_request( $_POST, self::NONCE_PREFIX . $slug ) ) {
			return;
		}

		$feature = $this->feature_loader->get_feature( $slug );
		if ( ! $feature instanceof Settings_Feature_Interface ) {
			return;
		}

		$feature->save_settings( wp_unslash( $_POST ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$settings_errors = get_settings_errors( 'pwseo_file_verification' );
		$has_errors      = ! empty( $settings_errors );
		if ( $has_errors ) {
			set_transient( 'settings_errors', $settings_errors, 30 );
		} else {
			delete_transient( 'settings_errors' );
		}

		$flag = $has_errors ? 'pwseo_error' : 'pwseo_saved';
		wp_safe_redirect(
			Admin_UI::options_url(
				self::MENU_SLUG,
				array(
					'settings-updated' => '1',
					$flag              => $slug,
				),
				$slug
			)
		);
		exit;
	}

	public function enqueue_assets( mixed $hook ): void {
		if ( 'settings_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}

		Admin_UI::enqueue_settings_assets( 'pwseo-settings-page', 'assets/js/settings-page.js', true );
		wp_enqueue_script(
			'pwseo-file-verification',
			PWSEO_URL . 'assets/js/file-verification.js',
			array( 'pwseo-settings-page' ),
			PWSEO_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	public function render_page(): void {
		Settings_Repository::shared()->prime( array( 'pwseo_audiences', 'pwseo_locations', 'pwseo_llms_txt_content', 'pwseo_indexnow_api_key', 'pwseo_google_verification_filename', 'pwseo_google_verification_content', 'pwseo_bing_verification_content' ) );
		$features = $this->feature_loader->get_features();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'SEO Settings', 'presswow-seo' ); ?></h1>
		<?php
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag.
		if ( is_string( $_GET['pwseo_saved'] ?? null ) && '' !== sanitize_text_field( wp_unslash( $_GET['pwseo_saved'] ) ) ) {
			Admin_UI::notice( __( 'Settings saved.', 'presswow-seo' ) );
		}
		?>
		<?php if ( empty( $features ) ) : ?>
				<p><?php esc_html_e( 'No SEO features found.', 'presswow-seo' ); ?></p>
			<?php else : ?>
				<div class="pwseo-accordion">
				<?php foreach ( $features as $slug => $feature ) : ?>
					<?php if ( $feature instanceof Settings_Feature_Interface ) : ?>
						<?php $this->render_feature_section( $slug, $feature ); ?>
						<?php endif; ?>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_feature_section( string $slug, Settings_Feature_Interface $feature ): void {
		$description = $feature->get_description();
		?>
		<div class="pwseo-accordion__section" id="<?php echo esc_attr( $slug ); ?>" data-pwseo-section="<?php echo esc_attr( $slug ); ?>">
			<button type="button" class="pwseo-accordion__header" aria-expanded="false" aria-controls="pwseo-panel-<?php echo esc_attr( $slug ); ?>">
				<span class="pwseo-accordion__header-text">
					<span class="pwseo-accordion__title"><?php echo esc_html( $feature->get_name() ); ?></span>
		<?php if ( '' !== $description ) : ?>
						<span class="pwseo-accordion__description"><?php echo esc_html( $description ); ?></span>
					<?php endif; ?>
				</span>
				<span class="pwseo-accordion__icon dashicons dashicons-arrow-down-alt2"></span>
			</button>
			<div class="pwseo-accordion__panel" id="pwseo-panel-<?php echo esc_attr( $slug ); ?>" role="region" hidden>
				<form method="post" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
					<input type="hidden" name="pwseo_feature_slug" value="<?php echo esc_attr( $slug ); ?>">
		<?php wp_nonce_field( self::NONCE_PREFIX . $slug ); ?>
					<div class="pwseo-accordion__content"><?php $feature->render_settings(); ?></div>
					<div class="pwseo-accordion__footer"><?php submit_button( __( 'Save Settings', 'presswow-seo' ), 'primary', 'submit', false ); ?></div>
				</form>
			</div>
		</div>
		<?php
	}
}
