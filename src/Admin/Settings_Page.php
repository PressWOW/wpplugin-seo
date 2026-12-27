<?php
/**
 * SEO settings page.
 *
 * Renders the Settings > SEO page with a JS-powered accordion
 * containing each feature's settings.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\Feature_Loader;

/**
 * Settings page for SEO features.
 */
class Settings_Page {

	/**
	 * Menu slug for the settings page.
	 */
	private const MENU_SLUG = 'pwseo-settings';

	/**
	 * Nonce action prefix.
	 */
	private const NONCE_PREFIX = 'pwseo_save_';

	/**
	 * Constructor.
	 *
	 * @param Feature_Loader $feature_loader Feature loader instance.
	 */
	public function __construct(
		private Feature_Loader $feature_loader,
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'admin_init', array( $this, 'handle_save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Register the settings page under the Settings menu.
	 *
	 * @return void
	 */
	public function register_menu_page(): void {
		add_options_page(
			__( 'SEO', 'presswow-seo' ),
			__( 'SEO', 'presswow-seo' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Handle settings form submission.
	 *
	 * @return void
	 */
	public function handle_save(): void {
		$raw_slug = $_POST['pwseo_feature_slug'] ?? null;
		if ( ! is_string( $raw_slug ) ) {
			return;
		}

		$slug      = sanitize_text_field( wp_unslash( $raw_slug ) );
		$raw_nonce = $_POST['_wpnonce'] ?? null;
		$nonce     = is_string( $raw_nonce ) ? sanitize_text_field( wp_unslash( $raw_nonce ) ) : '';

		if ( ! wp_verify_nonce( $nonce, self::NONCE_PREFIX . $slug ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$feature = $this->feature_loader->get_feature( $slug );

		if ( ! ( $feature instanceof Settings_Feature_Interface ) ) {
			return;
		}

		$feature->save_settings( wp_unslash( $_POST ) );

		$settings_errors = get_settings_errors( 'pwseo_file_verification' );
		$has_errors      = ! empty( $settings_errors );

		if ( $has_errors ) {
			set_transient( 'settings_errors', $settings_errors, 30 );
		} else {
			delete_transient( 'settings_errors' );
		}

		$redirect_args = array(
			'page'             => self::MENU_SLUG,
			'settings-updated' => '1',
		);

		if ( $has_errors ) {
			$redirect_args['pwseo_error'] = $slug;
		} else {
			$redirect_args['pwseo_saved'] = $slug;
		}

		wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'options-general.php' ) ) . '#' . $slug );
		exit;
	}

	/**
	 * Enqueue admin assets on our settings page only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	/**
	 * Enqueue settings page CSS & JS.
	 *
	 * @param mixed $hook Admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( mixed $hook ): void {
		if ( 'settings_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'pwseo-settings-page',
			PWSEO_URL . 'assets/css/settings-page.css',
			array( 'wp-theme' ),
			PWSEO_VERSION
		);

		wp_enqueue_script(
			'pwseo-settings-page',
			PWSEO_URL . 'assets/js/settings-page.js',
			array(),
			PWSEO_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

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

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		\PressWOW\SEO\Options\Settings_Repository::shared()->prime(
			array(
				'pwseo_audiences',
				'pwseo_locations',
				'pwseo_llms_txt_content',
				'pwseo_indexnow_api_key',
				'pwseo_google_verification_filename',
				'pwseo_google_verification_content',
				'pwseo_bing_verification_content',
			)
		);
		$features = $this->feature_loader->get_features();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only save notice flag.
		$raw_saved  = $_GET['pwseo_saved'] ?? null;
		$saved_slug = is_string( $raw_saved ) ? sanitize_text_field( wp_unslash( $raw_saved ) ) : '';

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'SEO Settings', 'presswow-seo' ); ?></h1>

		<?php if ( $saved_slug ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Settings saved.', 'presswow-seo' ); ?></p>
				</div>
			<?php endif; ?>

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

	/**
	 * Render a single feature's accordion section.
	 *
	 * @param string                     $slug    Feature slug.
	 * @param Settings_Feature_Interface $feature Feature instance.
	 * @return void
	 */
	private function render_feature_section( string $slug, Settings_Feature_Interface $feature ): void {
		?>
		<div class="pwseo-accordion__section" id="<?php echo esc_attr( $slug ); ?>" data-pwseo-section="<?php echo esc_attr( $slug ); ?>">
			<button type="button" class="pwseo-accordion__header" aria-expanded="false" aria-controls="pwseo-panel-<?php echo esc_attr( $slug ); ?>">
				<span class="pwseo-accordion__header-text">
					<span class="pwseo-accordion__title"><?php echo esc_html( $feature->get_name() ); ?></span>
		<?php
		$description = $feature->get_description();
		if ( '' !== $description ) :
			?>
						<span class="pwseo-accordion__description"><?php echo esc_html( $description ); ?></span>
					<?php endif; ?>
				</span>
				<span class="pwseo-accordion__icon dashicons dashicons-arrow-down-alt2"></span>
			</button>
			<div class="pwseo-accordion__panel" id="pwseo-panel-<?php echo esc_attr( $slug ); ?>" role="region" hidden>
				<form method="post" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
					<input type="hidden" name="pwseo_feature_slug" value="<?php echo esc_attr( $slug ); ?>">
		<?php wp_nonce_field( self::NONCE_PREFIX . $slug ); ?>
					<div class="pwseo-accordion__content">
		<?php $feature->render_settings(); ?>
					</div>
					<div class="pwseo-accordion__footer">
		<?php
		submit_button(
			__( 'Save Settings', 'presswow-seo' ),
			'primary',
			'submit',
			false
		);
		?>
					</div>
				</form>
			</div>
		</div>
		<?php
	}
}
