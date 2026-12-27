<?php
/**
 * Audiences management page.
 *
 * Renders the Settings > Audiences page with overview and generator views.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

use PressWOW\SEO\Plugin;
use PressWOW\SEO\Services\Audience_Manager;
use PressWOW\SEO\Services\Audience_Generation_Run_Manager;

/**
 * Audiences management page.
 */
class Audiences_Page {

	/**
	 * Menu slug for the audiences page.
	 */
	private const MENU_SLUG = 'pwseo-audiences';

	/**
	 * Query arg used to switch page views.
	 */
	private const VIEW_QUERY_ARG = 'pwseo_view';

	/**
	 * Query arg used to load a stored generation run.
	 */
	private const RUN_QUERY_ARG = 'pwseo_run';

	/**
	 * Generator view identifier.
	 */
	private const GENERATOR_VIEW = 'generate';

	/**
	 * Nonce action for saving audiences.
	 */
	private const NONCE_ACTION = 'pwseo_save_audience';

	/**
	 * Nonce action for audience generation.
	 */
	private const GENERATOR_NONCE_ACTION = 'pwseo_generate_audience';

	/**
	 * Maximum audiences to generate per run.
	 */
	private const MAX_GENERATION_COUNT = 10;

	/**
	 * Sticky generator form values.
	 *
	 * @var array{count:int, use_ai_target_basis:bool, additional_instructions:string}
	 */
	private array $generator_form_values = array(
		'count'                   => 1,
		'use_ai_target_basis'     => true,
		'additional_instructions' => '',
	);

	/**
	 * Current generation run.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $current_generation_run = null;

	/**
	 * Generator-level error for the current request.
	 *
	 * @var \WP_Error|null
	 */
	private ?\WP_Error $generator_error = null;

	/**
	 * Constructor.
	 *
	 * @param Audience_Manager $audience_manager Shared audience manager.
	 */
	public function __construct(
		private Audience_Manager $audience_manager,
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'admin_init', array( $this, 'handle_save' ) );
		add_action( 'admin_init', array( $this, 'handle_delete' ) );
		add_action( 'admin_init', array( $this, 'handle_generation' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Register the audiences page under the Settings menu.
	 *
	 * @return void
	 */
	public function register_menu_page(): void {
		$hook_suffix = add_options_page(
			__( 'Audiences', 'presswow-seo' ),
			__( 'Audiences', 'presswow-seo' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);

		if ( is_string( $hook_suffix ) && '' !== $hook_suffix ) {
			add_action( 'load-' . $hook_suffix, array( $this, 'maybe_redirect_unavailable_generator' ) );
		}
	}

	/**
	 * Redirect away from the generator view before output begins when PressWOW AI is unavailable.
	 *
	 * @return void
	 */
	public function maybe_redirect_unavailable_generator(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( $this->is_generator_view() && ! $this->is_audience_generation_available() ) {
			wp_safe_redirect(
				$this->get_audiences_page_url(
					array(
						'pwseo_generation_unavailable' => '1',
					)
				)
			);
			exit;
		}
	}

	/**
	 * Enqueue admin assets on our audiences page only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	/**
	 * Enqueue admin assets on our audiences page only.
	 *
	 * @param mixed $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( mixed $hook ): void {
		if ( 'settings_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'pwseo-audiences-page',
			PWSEO_URL . 'assets/css/audiences-page.css',
			array( 'wp-theme' ),
			PWSEO_VERSION
		);

		wp_enqueue_script(
			'pwseo-audiences-page',
			PWSEO_URL . 'assets/js/audiences-page.js',
			array(),
			PWSEO_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_localize_script(
			'pwseo-audiences-page',
			'pwseoAudiencesPage',
			array(
				'stepEndpoint' => esc_url_raw( rest_url( 'pwseo/v1/audience-generation/step' ) ),
				'restNonce'    => wp_create_nonce( 'wp_rest' ),
				'i18n'         => array(
					'queued'               => __( 'Queued', 'presswow-seo' ),
					'created'              => __( 'Created', 'presswow-seo' ),
					'failed'               => __( 'Failed', 'presswow-seo' ),
					'pendingDetails'       => __( 'Waiting to generate…', 'presswow-seo' ),
					/* translators: 1: current audience number, 2: total audiences. */
					'processingStatus'     => __( 'Generating audience %1$d of %2$d…', 'presswow-seo' ),
					'completeStatus'       => __( 'Audience generation complete.', 'presswow-seo' ),
					'requestFailed'        => __( 'Could not continue audience generation.', 'presswow-seo' ),
					'unexpectedError'      => __( 'An unexpected error occurred while generating audiences.', 'presswow-seo' ),
					/* translators: 1: audience title, 2: audience post status. */
					'savedAudienceDetails' => __( 'Saved "%1$s" as %2$s.', 'presswow-seo' ),
				),
			)
		);
	}

	/**
	 * Determine whether the current request is for the generator view.
	 *
	 * @return bool
	 */
	private function is_generator_view(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selection.
		$raw_view = $_GET[ self::VIEW_QUERY_ARG ] ?? null;

		return is_string( $raw_view ) && self::GENERATOR_VIEW === sanitize_key( wp_unslash( $raw_view ) );
	}

	/**
	 * Build the audiences page URL.
	 *
	 * @param array<string, string> $args Additional query args.
	 * @return string
	 */
	private function get_audiences_page_url( array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::MENU_SLUG,
				),
				$args
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * Handle audience save.
	 *
	 * @return void
	 */
	public function handle_save(): void {
		if ( 'save' !== ( $_POST['pwseo_audience_action'] ?? null ) ) {
			return;
		}

		$raw_nonce = $_POST['_wpnonce'] ?? null;
		$nonce     = is_string( $raw_nonce ) ? sanitize_text_field( wp_unslash( $raw_nonce ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$raw_audience_id = $_POST['pwseo_audience_id'] ?? null;
		$audience_id     = is_string( $raw_audience_id ) ? sanitize_text_field( wp_unslash( $raw_audience_id ) ) : '';
		$raw_audience    = is_array( $_POST['pwseo_aud'] ?? null ) ? wp_unslash( $_POST['pwseo_aud'] ) : array();

		if ( '' === $audience_id ) {
			$audience_id = $this->audience_manager->add_audience( $raw_audience );
		} elseif ( ! preg_match( '/^aud_[a-f0-9.]+$/', $audience_id ) ) {
			return;
		} else {
			$this->audience_manager->update_audience( $audience_id, $raw_audience );
		}

		wp_safe_redirect(
			$this->get_audiences_page_url(
				array(
					'pwseo_saved' => '1',
				)
			) . '#aud-' . $audience_id
		);
		exit;
	}

	/**
	 * Handle audience deletion.
	 *
	 * @return void
	 */
	public function handle_delete(): void {
		$raw_delete_id = $_GET['pwseo_delete_audience'] ?? null;
		if ( ! is_string( $raw_delete_id ) ) {
			return;
		}

		$raw_nonce = $_GET['_wpnonce'] ?? null;
		$nonce     = is_string( $raw_nonce ) ? sanitize_text_field( wp_unslash( $raw_nonce ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'pwseo_delete_audience' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$audience_id = sanitize_text_field( wp_unslash( $raw_delete_id ) );

		if ( ! preg_match( '/^aud_[a-f0-9.]+$/', $audience_id ) ) {
			return;
		}

		if ( ! $this->audience_manager->delete_audience( $audience_id ) ) {
			return;
		}

		wp_safe_redirect(
			$this->get_audiences_page_url(
				array(
					'pwseo_deleted' => '1',
				)
			)
		);
		exit;
	}

	/**
	 * Handle audience generation submissions.
	 *
	 * @return void
	 */
	public function handle_generation(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified before submitted values are processed below.
		$raw_action = $_POST['pwseo_audience_generator_action'] ?? null;
		$action     = is_string( $raw_action ) ? sanitize_key( wp_unslash( $raw_action ) ) : '';

		if ( 'generate' !== $action ) {
			return;
		}

		$raw_nonce = $_POST['_wpnonce'] ?? null;
		$nonce     = is_string( $raw_nonce ) ? sanitize_text_field( wp_unslash( $raw_nonce ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::GENERATOR_NONCE_ACTION ) ) {
			$this->generator_error = new \WP_Error(
				'pwseo_invalid_nonce',
				__( 'The audience generation request could not be verified.', 'presswow-seo' )
			);
			return;
		}

		$this->generator_form_values = $this->get_generation_request_args();

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! $this->is_audience_generation_available() ) {
			wp_safe_redirect(
				$this->get_audiences_page_url(
					array(
						'pwseo_generation_unavailable' => '1',
					)
				)
			);
			exit;
		}

		$run_manager = $this->get_run_manager();

		if ( null === $run_manager ) {
			$this->generator_error = new \WP_Error(
				'pwseo_generation_unavailable',
				__( 'Audience generation is not available right now.', 'presswow-seo' )
			);
			return;
		}

		$run   = $run_manager->create_run(
			array(
				'requested'               => $this->generator_form_values['count'],
				'user_id'                 => get_current_user_id(),
				'use_ai_target_basis'     => $this->generator_form_values['use_ai_target_basis'],
				'additional_instructions' => $this->generator_form_values['additional_instructions'],
			)
		);
		$token = sanitize_key( (string) ( $run['token'] ?? '' ) );

		if ( '' === $token ) {
			$this->generator_error = new \WP_Error(
				'pwseo_generation_run_error',
				__( 'Could not start the audience generation run.', 'presswow-seo' )
			);
			return;
		}

		wp_safe_redirect(
			admin_url(
				'options-general.php?page=' . self::MENU_SLUG .
				'&' . self::VIEW_QUERY_ARG . '=' . self::GENERATOR_VIEW .
				'&' . self::RUN_QUERY_ARG . '=' . rawurlencode( $token )
			)
		);
		exit;
	}

	/**
	 * Render the audiences page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( $this->is_generator_view() && $this->is_audience_generation_available() ) {
			$this->render_generator_view();
			return;
		}

		$this->render_overview_page();
	}

	/**
	 * Render the audience overview view.
	 *
	 * @return void
	 */
	private function render_overview_page(): void {
		$audiences = $this->audience_manager->get_audiences();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only admin notice flags.
		$saved                  = ! empty( $_GET['pwseo_saved'] );
		$deleted                = ! empty( $_GET['pwseo_deleted'] );
		$generation_unavailable = ! empty( $_GET['pwseo_generation_unavailable'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$can_generate_audiences = $this->is_audience_generation_available();

		?>
<div class="wrap">
<div class="pwseo-audiences-header">
<h1><?php esc_html_e( 'Audiences', 'presswow-seo' ); ?></h1>
<a href="#pwseo-new-audience" class="page-title-action pwseo-audiences-add" id="pwseo-add-audience">
		<?php esc_html_e( 'Add Audience', 'presswow-seo' ); ?>
</a>
		<?php if ( $can_generate_audiences ) : ?>
<a href="<?php echo esc_url( $this->get_audiences_page_url( array( self::VIEW_QUERY_ARG => self::GENERATOR_VIEW ) ) ); ?>" class="page-title-action">
			<?php esc_html_e( 'Generate Audience', 'presswow-seo' ); ?>
</a>
<?php endif; ?>
</div>

		<?php if ( $saved ) : ?>
<div class="notice notice-success is-dismissible">
<p><?php esc_html_e( 'Audience saved.', 'presswow-seo' ); ?></p>
</div>
<?php endif; ?>

		<?php if ( $deleted ) : ?>
<div class="notice notice-success is-dismissible">
<p><?php esc_html_e( 'Audience deleted.', 'presswow-seo' ); ?></p>
</div>
<?php endif; ?>

		<?php if ( $generation_unavailable ) : ?>
<div class="notice notice-warning is-dismissible">
<p><?php esc_html_e( 'Audience generation requires the PressWOW AI plugin to be active.', 'presswow-seo' ); ?></p>
</div>
<?php endif; ?>

		<?php if ( empty( $audiences ) ) : ?>
<div class="pwseo-audiences-empty">
<p><?php esc_html_e( 'No audiences yet. Add your first audience to get started.', 'presswow-seo' ); ?></p>
</div>
<?php else : ?>
<div class="pwseo-audiences-list">
	<?php foreach ( $audiences as $id => $audience ) : ?>
		<?php $this->render_audience_card( $id, $audience ); ?>
<?php endforeach; ?>
</div>
<?php endif; ?>

<template id="pwseo-audience-template">
		<?php $this->render_audience_card( '', $this->get_empty_audience() ); ?>
</template>
</div>
		<?php
	}

	/**
	 * Render the generator view.
	 *
	 * @return void
	 */
	private function render_generator_view(): void {
		$this->maybe_load_generator_run();
		$form_action = $this->get_audiences_page_url(
			array(
				self::VIEW_QUERY_ARG => self::GENERATOR_VIEW,
			)
		);

		?>
		<div class="wrap">
			<div class="pwseo-audience-generator">
				<h1><?php esc_html_e( 'Generate Audience', 'presswow-seo' ); ?></h1>

				<p class="pwseo-audience-generator__back">
					<a href="<?php echo esc_url( $this->get_audiences_page_url() ); ?>">
					&larr; <?php esc_html_e( 'Back to Audiences', 'presswow-seo' ); ?>
					</a>
				</p>

		<?php $this->render_generator_notices(); ?>

				<div class="pwseo-audience-generator__layout">
					<section class="pwseo-audience-generator__panel">
						<form method="post" action="<?php echo esc_url( $form_action ); ?>">
							<input type="hidden" name="pwseo_audience_generator_action" value="generate">
		<?php wp_nonce_field( self::GENERATOR_NONCE_ACTION ); ?>

							<table class="form-table" role="presentation">
								<tbody>
									<tr>
										<th scope="row">
											<label for="pwseo-generate-count"><?php esc_html_e( 'Number of audiences', 'presswow-seo' ); ?></label>
										</th>
										<td>
											<input
												type="number"
												id="pwseo-generate-count"
												name="pwseo_generate_count"
												class="small-text"
												min="1"
												max="<?php echo esc_attr( (string) self::MAX_GENERATION_COUNT ); ?>"
												step="1"
												value="<?php echo esc_attr( (string) $this->generator_form_values['count'] ); ?>"
											>
											<p class="description">
		<?php
		echo esc_html(
			sprintf(
														/* translators: %d: maximum audiences per request. */
				__( 'Generate up to %d audiences per run to keep the page responsive.', 'presswow-seo' ),
				self::MAX_GENERATION_COUNT
			)
		);
		?>
											</p>
										</td>
									</tr>
									<tr>
										<th scope="row"><?php esc_html_e( 'Target audience basis', 'presswow-seo' ); ?></th>
										<td>
											<label for="pwseo-use-ai-target-basis">
												<input
													type="checkbox"
													id="pwseo-use-ai-target-basis"
													name="pwseo_use_ai_target_basis"
													value="1"
		<?php checked( $this->generator_form_values['use_ai_target_basis'] ); ?>
												>
		<?php esc_html_e( 'Also use the current target audience definition as extra basis', 'presswow-seo' ); ?>
											</label>
											<p class="description">
		<?php esc_html_e( 'AI site context is always included. Leave this checked to add your current target audience settings as extra guidance.', 'presswow-seo' ); ?>
											</p>
										</td>
									</tr>
									<tr>
										<th scope="row">
											<label for="pwseo-additional-instructions"><?php esc_html_e( 'Additional instructions', 'presswow-seo' ); ?></label>
										</th>
										<td>
											<textarea
												id="pwseo-additional-instructions"
												name="pwseo_additional_instructions"
												class="large-text"
												rows="8"
											><?php echo esc_textarea( $this->generator_form_values['additional_instructions'] ); ?></textarea>
											<p class="description">
		<?php esc_html_e( 'Optional guidance for the audience generation prompt.', 'presswow-seo' ); ?>
											</p>
										</td>
									</tr>
								</tbody>
							</table>

							<div class="pwseo-audience-generator__actions">
		<?php submit_button( __( 'Start Generation', 'presswow-seo' ), 'primary', 'submit', false ); ?>
							</div>
						</form>
					</section>

		<?php $this->render_generator_result_shell(); ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Parse and normalize the submitted generation arguments.
	 *
	 * @return array{count:int, use_ai_target_basis:bool, additional_instructions:string}
	 */
	private function get_generation_request_args(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Caller verifies the generator nonce before invoking this parser.
		$raw_count               = $_POST['pwseo_generate_count'] ?? null;
		$count                   = max( 1, min( 10, is_scalar( $raw_count ) ? absint( wp_unslash( (string) $raw_count ) ) : 0 ) );
		$use_ai_target_basis     = ! empty( $_POST['pwseo_use_ai_target_basis'] );
		$raw_instructions        = $_POST['pwseo_additional_instructions'] ?? null;
		$additional_instructions = is_string( $raw_instructions ) ? sanitize_textarea_field( wp_unslash( $raw_instructions ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return array(
			'count'                   => $count,
			'use_ai_target_basis'     => $use_ai_target_basis,
			'additional_instructions' => $additional_instructions,
		);
	}

	/**
	 * Resolve the generation run manager from the plugin container.
	 *
	 * @return Audience_Generation_Run_Manager|null
	 */
	private function get_run_manager(): ?Audience_Generation_Run_Manager {
		$run_manager = Plugin::instance()->get_service( 'audience_generation_run_manager' );

		return $run_manager instanceof Audience_Generation_Run_Manager ? $run_manager : null;
	}

	/**
	 * Determine whether audience generation can be used in the current environment.
	 *
	 * @return bool
	 */
	private function is_audience_generation_available(): bool {
		return defined( 'PWAI_VERSION' ) && function_exists( 'pwai_generate' );
	}

	/**
	 * Load the current generation run for the generator view.
	 *
	 * @return void
	 */
	private function maybe_load_generator_run(): void {
		if ( null !== $this->current_generation_run ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only generation run lookup token.
		$raw_run_token = $_GET[ self::RUN_QUERY_ARG ] ?? null;
		$run_token     = is_string( $raw_run_token ) ? sanitize_key( wp_unslash( $raw_run_token ) ) : '';

		if ( '' === $run_token ) {
			return;
		}

		$run_manager = $this->get_run_manager();

		if ( null === $run_manager ) {
			$this->generator_error = new \WP_Error(
				'pwseo_generation_unavailable',
				__( 'Audience generation is not available right now.', 'presswow-seo' )
			);
			return;
		}

		$run = $run_manager->get_run( $run_token );

		if ( is_wp_error( $run ) ) {
			$this->generator_error = $run;
			return;
		}

		$ownership_error = $run_manager->assert_run_owner( $run );

		if ( is_wp_error( $ownership_error ) ) {
			$this->generator_error = $ownership_error;
			return;
		}

		$this->current_generation_run = $run;
		$this->generator_form_values  = array(
			'count'                   => max( 1, min( self::MAX_GENERATION_COUNT, absint( $run['requested'] ?? 1 ) ) ),
			'use_ai_target_basis'     => ! empty( $run['use_ai_target_basis'] ),
			'additional_instructions' => sanitize_textarea_field( (string) ( $run['additional_instructions'] ?? '' ) ),
		);
	}

	/**
	 * Render generator notices.
	 *
	 * @return void
	 */
	private function render_generator_notices(): void {
		if ( null === $this->generator_error ) {
			return;
		}

		?>
		<div class="notice notice-error is-dismissible">
			<p><?php echo esc_html( $this->generator_error->get_error_message() ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render the generator result shell.
	 *
	 * @return void
	 */
	private function render_generator_result_shell(): void {
		if ( null === $this->current_generation_run ) {
			return;
		}

		$progress = $this->get_generation_progress( $this->current_generation_run );
		$runs     = $this->get_generation_rows_by_index( $this->current_generation_run );

		?>
		<section
			class="pwseo-audience-generator__results"
			data-pwseo-audience-generator
			data-run-token="<?php echo esc_attr( (string) $this->current_generation_run['token'] ); ?>"
			data-is-complete="<?php echo esc_attr( ! empty( $progress['is_complete'] ) ? '1' : '0' ); ?>"
		>
			<div class="pwseo-audience-generator__results-header">
				<div>
					<h2><?php esc_html_e( 'Generation progress', 'presswow-seo' ); ?></h2>
					<p class="description">
		<?php esc_html_e( 'This run starts automatically and updates after each finished audience.', 'presswow-seo' ); ?>
					</p>
				</div>
				<p class="pwseo-audience-generator__run-token">
					<span><?php esc_html_e( 'Run token', 'presswow-seo' ); ?></span>
					<code><?php echo esc_html( (string) $this->current_generation_run['token'] ); ?></code>
				</p>
			</div>

			<div class="pwseo-audience-generator__summary">
		<?php $this->render_generator_summary_card( __( 'Requested', 'presswow-seo' ), 'requested', $progress['requested'] ); ?>
		<?php $this->render_generator_summary_card( __( 'Completed', 'presswow-seo' ), 'completed', $progress['completed'] ); ?>
		<?php $this->render_generator_summary_card( __( 'Created', 'presswow-seo' ), 'created', $progress['created'] ); ?>
		<?php $this->render_generator_summary_card( __( 'Failed', 'presswow-seo' ), 'failed', $progress['failed'] ); ?>
			</div>

			<p class="pwseo-audience-generator__status" data-pwseo-generator-status aria-live="polite">
		<?php echo esc_html( $this->get_generator_status_message( $progress ) ); ?>
			</p>

			<div class="pwseo-audience-generator__error" data-pwseo-generator-error hidden aria-live="assertive"></div>

			<div class="pwseo-audience-generator__result-list" data-pwseo-generator-list>
		<?php for ( $index = 1; $index <= $progress['requested']; $index++ ) : ?>
			<?php $this->render_generator_result_row( $index, $runs[ $index ] ?? null ); ?>
				<?php endfor; ?>
			</div>
		</section>
		<?php
	}

	/**
	 * Build a progress summary for the current run.
	 *
	 * @param array<string, mixed> $run Run payload.
	 * @return array{requested:int, completed:int, created:int, failed:int, next_index:int, is_complete:bool}
	 */
	private function get_generation_progress( array $run ): array {
		$runs      = $run['runs'] ?? array();
		$completed = is_array( $runs ) ? count( $runs ) : 0;

		return array(
			'requested'   => absint( $run['requested'] ?? 0 ),
			'completed'   => $completed,
			'created'     => absint( $run['created'] ?? 0 ),
			'failed'      => absint( $run['failed'] ?? 0 ),
			'next_index'  => absint( $run['next_index'] ?? ( $completed + 1 ) ),
			'is_complete' => ! empty( $run['is_complete'] ),
		);
	}

	/**
	 * Re-index stored generation rows by audience index.
	 *
	 * @param array<string, mixed> $run Run payload.
	 * @return array<int, array<string, mixed>>
	 */
	private function get_generation_rows_by_index( array $run ): array {
		$indexed_rows = array();
		$runs         = $run['runs'] ?? array();

		if ( ! is_array( $runs ) ) {
			return $indexed_rows;
		}

		foreach ( $runs as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$index = absint( $row['index'] ?? 0 );

			if ( $index < 1 ) {
				continue;
			}

			$indexed_rows[ $index ] = $row;
		}

		return $indexed_rows;
	}

	/**
	 * Render one generator summary card.
	 *
	 * @param string $label Summary label.
	 * @param string $key   Summary key.
	 * @param int    $value Summary value.
	 * @return void
	 */
	private function render_generator_summary_card( string $label, string $key, int $value ): void {
		?>
		<div class="pwseo-audience-generator__summary-card">
			<span class="pwseo-audience-generator__summary-label"><?php echo esc_html( $label ); ?></span>
			<strong class="pwseo-audience-generator__summary-value" data-pwseo-progress="<?php echo esc_attr( $key ); ?>">
		<?php echo esc_html( (string) $value ); ?>
			</strong>
		</div>
		<?php
	}

	/**
	 * Render one generator result row.
	 *
	 * @param int                        $index Result index.
	 * @param array<string, mixed>|null  $row   Stored row data.
	 * @return void
	 */
	private function render_generator_result_row( int $index, ?array $row ): void {
		$status_key   = sanitize_key( (string) ( $row['status'] ?? 'pending' ) );
		$status_class = match ( $status_key ) {
			'success' => 'is-success',
			'failed' => 'is-failed',
			default => 'is-pending',
		};
		$status_label = match ( $status_key ) {
			'success' => __( 'Created', 'presswow-seo' ),
			'failed' => __( 'Failed', 'presswow-seo' ),
			default => __( 'Queued', 'presswow-seo' ),
		};
		$details = match ( $status_key ) {
			'success' => sprintf(
				/* translators: 1: audience name, 2: audience ID. */
				__( 'Saved "%1$s" as %2$s.', 'presswow-seo' ),
				(string) ( $row['name'] ?? '' ),
				(string) ( $row['audience_id'] ?? '' )
			),
			'failed' => (string) ( $row['message'] ?? __( 'This generation step failed.', 'presswow-seo' ) ),
			default => __( 'Waiting to generate…', 'presswow-seo' ),
		};

		?>
		<article class="pwseo-audience-generator__result-row <?php echo esc_attr( $status_class ); ?>" data-pwseo-result-row data-index="<?php echo esc_attr( (string) $index ); ?>">
			<div class="pwseo-audience-generator__result-header">
				<span class="pwseo-audience-generator__result-index">
		<?php
		echo esc_html(
			sprintf(
							/* translators: %d: result index. */
				__( 'Audience %d', 'presswow-seo' ),
				$index
			)
		);
		?>
				</span>
				<span class="pwseo-audience-generator__result-status" data-pwseo-row-status><?php echo esc_html( $status_label ); ?></span>
			</div>
			<p class="pwseo-audience-generator__result-details" data-pwseo-row-details><?php echo esc_html( $details ); ?></p>
		</article>
		<?php
	}

	/**
	 * Build the current generator status message.
	 *
	 * @param array{requested:int, completed:int, created:int, failed:int, next_index:int, is_complete:bool} $progress Progress payload.
	 * @return string
	 */
	private function get_generator_status_message( array $progress ): string {
		if ( ! empty( $progress['is_complete'] ) ) {
			return __( 'Audience generation complete.', 'presswow-seo' );
		}

		return sprintf(
			/* translators: 1: next audience number, 2: requested audience count. */
			__( 'Generating audience %1$d of %2$d…', 'presswow-seo' ),
			min( max( 1, $progress['next_index'] ), max( 1, $progress['requested'] ) ),
			max( 1, $progress['requested'] )
		);
	}

	/**
	 * Get an empty audience with default values.
	 *
	 * @return array<string, mixed>
	 */
	private function get_empty_audience(): array {
		return array(
			'name'            => '',
			'problems'        => '',
			'goals'           => '',
			'fears'           => '',
			'dreams'          => '',
			'social_pressure' => '',
			'demographics'    => '',
		);
	}

	/**
	 * Render a single audience card.
	 *
	 * @param string               $id       Audience ID (empty for new).
	 * @param array<string, mixed> $audience Audience data.
	 * @return void
	 */
	public function render_audience_card( string $id, array $audience ): void {
		$is_new       = '' === $id;
		$name         = $audience['name'] ?? '';
		$display_name = '' !== $name ? $name : ( $is_new ? __( 'New Audience', 'presswow-seo' ) : __( 'Unnamed Audience', 'presswow-seo' ) );

		?>
<div class="pwseo-audience" id="aud-<?php echo esc_attr( $id ); ?>" data-pwseo-audience="<?php echo esc_attr( $id ); ?>">
<button type="button" class="pwseo-audience__header" aria-expanded="<?php echo esc_attr( $is_new ? 'true' : 'false' ); ?>">
<span class="pwseo-audience__name"><?php echo esc_html( $display_name ); ?></span>
<span class="pwseo-audience__icon dashicons dashicons-arrow-down-alt2"></span>
</button>

	<div class="pwseo-audience__panel"
		<?php
		if ( ! $is_new ) :
			?>
	hidden<?php endif; ?>>
<form method="post" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
<input type="hidden" name="pwseo_audience_action" value="save">
<input type="hidden" name="pwseo_audience_id" value="<?php echo esc_attr( $id ); ?>">
		<?php wp_nonce_field( self::NONCE_ACTION ); ?>

<div class="pwseo-audience__content">
<div class="pwseo-field">
<label class="pwseo-field__label" for="pwseo-aud-name-<?php echo esc_attr( $id ); ?>">
		<?php esc_html_e( 'Name', 'presswow-seo' ); ?>
</label>
<input
type="text"
id="pwseo-aud-name-<?php echo esc_attr( $id ); ?>"
name="pwseo_aud[name]"
value="<?php echo esc_attr( $audience['name'] ?? '' ); ?>"
class="regular-text pwseo-field__input pwseo-audience__name-input"
>
</div>

		<?php
		$this->render_textarea_field(
			'problems',
			__( 'Top 2–3 problems or frustrations this content addresses', 'presswow-seo' ),
			$audience,
			4,
			__( 'Enter 2–3 items, one per line.', 'presswow-seo' ),
			$id
		);

		$this->render_textarea_field(
			'goals',
			__( 'Top 2–3 goals or desired outcomes this content supports', 'presswow-seo' ),
			$audience,
			4,
			__( 'Enter 2–3 items, one per line.', 'presswow-seo' ),
			$id
		);

		$this->render_textarea_field( 'fears', __( 'Fears', 'presswow-seo' ), $audience, 4, '', $id );
		$this->render_textarea_field( 'dreams', __( 'Dreams', 'presswow-seo' ), $audience, 4, '', $id );
		$this->render_textarea_field( 'social_pressure', __( 'Social Pressure', 'presswow-seo' ), $audience, 4, '', $id );
		$this->render_textarea_field( 'demographics', __( 'Demographics', 'presswow-seo' ), $audience, 4, '', $id );
		?>
</div>

<div class="pwseo-audience__footer">
		<?php
		submit_button(
			__( 'Save Audience', 'presswow-seo' ),
			'primary',
			'submit',
			false
		);
		?>

		<?php if ( ! $is_new ) : ?>
<span class="pwseo-audience__actions">
<a
href="<?php echo esc_url( wp_nonce_url( $this->get_audiences_page_url( array( 'pwseo_delete_audience' => $id ) ), 'pwseo_delete_audience' ) ); ?>"
class="button pwseo-audience__delete"
data-confirm="<?php esc_attr_e( 'Are you sure you want to delete this audience?', 'presswow-seo' ); ?>"
>
			<?php esc_html_e( 'Delete', 'presswow-seo' ); ?>
</a>
</span>
<?php endif; ?>
</div>
</form>
</div>
</div>
		<?php
	}

	/**
	 * Render a textarea field.
	 *
	 * @param string               $key      Field key.
	 * @param string               $label    Field label.
	 * @param array<string, mixed> $audience Audience data.
	 * @param int                  $rows     Number of textarea rows.
	 * @param string               $help     Optional help text shown below the textarea.
	 * @param string               $id       Audience ID for unique element IDs.
	 * @return void
	 */
	private function render_textarea_field(
		string $key,
		string $label,
		array $audience,
		int $rows = 4,
		string $help = '',
		string $id = ''
	): void {
		$value    = $audience[ $key ] ?? '';
		$field_id = '' !== $id ? 'pwseo-aud-' . $id . '-' . $key : 'pwseo-aud-' . $key;
		?>
<div class="pwseo-field">
<label class="pwseo-field__label" for="<?php echo esc_attr( $field_id ); ?>">
		<?php echo esc_html( $label ); ?>
</label>
<textarea
id="<?php echo esc_attr( $field_id ); ?>"
name="pwseo_aud[<?php echo esc_attr( $key ); ?>]"
class="large-text pwseo-field__input"
rows="<?php echo esc_attr( (string) $rows ); ?>"
><?php echo esc_textarea( $value ); ?></textarea>
		<?php if ( '' !== $help ) : ?>
<p class="description"><?php echo esc_html( $help ); ?></p>
<?php endif; ?>
</div>
		<?php
	}
}
