<?php
/**
 * Audiences management page (Settings > Audiences).
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

use PressWOW\SEO\Plugin;
use PressWOW\SEO\Services\Audience_Generation_Run_Manager;
use PressWOW\SEO\Services\Audience_Manager;

/**
 * Renders the Settings > Audiences overview and AI generator views.
 */
class Audiences_Page {

	private const MENU_SLUG              = 'pwseo-audiences';
	private const VIEW_QUERY_ARG         = 'pwseo_view';
	private const RUN_QUERY_ARG          = 'pwseo_run';
	private const GENERATOR_VIEW         = 'generate';
	private const NONCE_ACTION           = 'pwseo_save_audience';
	private const GENERATOR_NONCE_ACTION = 'pwseo_generate_audience';
	private const MAX_GENERATION_COUNT   = 10;

	/** @var array{count: int, use_ai_target_basis: bool, additional_instructions: string} */
	private array $generator_form_values = array(
		'count'                   => 1,
		'use_ai_target_basis'     => true,
		'additional_instructions' => '',
	);

	/** @var array<string, mixed>|null */
	private ?array $current_generation_run = null;

	private ?\WP_Error $generator_error = null;

	public function __construct(
		private Audience_Manager $audience_manager,
	) {}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'admin_init', array( $this, 'handle_save' ) );
		add_action( 'admin_init', array( $this, 'handle_delete' ) );
		add_action( 'admin_init', array( $this, 'handle_generation' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function register_menu_page(): void {
		$hook_suffix = add_options_page( __( 'Audiences', 'presswow-seo' ), __( 'Audiences', 'presswow-seo' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_page' ) );
		if ( is_string( $hook_suffix ) && '' !== $hook_suffix ) {
			add_action( 'load-' . $hook_suffix, array( $this, 'maybe_redirect_unavailable_generator' ) );
		}
	}

	public function maybe_redirect_unavailable_generator(): void {
		if ( current_user_can( 'manage_options' ) && $this->is_generator_view() && ! Admin_UI::is_ai_available() ) {
			wp_safe_redirect( Admin_UI::options_url( self::MENU_SLUG, array( 'pwseo_generation_unavailable' => '1' ) ) );
			exit;
		}
	}

	public function enqueue_assets( mixed $hook ): void {
		if ( 'settings_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}

		Admin_UI::enqueue_settings_assets( 'pwseo-audiences-page', 'assets/js/audiences-page.js' );

		if ( $this->is_generator_view() ) {
			wp_localize_script(
				'pwseo-audiences-page',
				'pwseoAudiencesPage',
				array(
					'stepEndpoint' => esc_url_raw( rest_url( 'pwseo/v1/audience-generation/step' ) ),
					'restNonce'    => wp_create_nonce( 'wp_rest' ),
					'i18n'         => $this->generator_i18n(),
				)
			);
		}
	}

	public function handle_save(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified via Admin_UI::verify_request().
		if ( 'save' !== ( $_POST['pwseo_audience_action'] ?? null ) || ! Admin_UI::verify_request( $_POST, self::NONCE_ACTION ) ) {
			return;
		}

		$raw_id       = is_string( $_POST['pwseo_audience_id'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['pwseo_audience_id'] ) ) : '';
		$raw_audience = is_array( $_POST['pwseo_aud'] ?? null ) ? wp_unslash( $_POST['pwseo_aud'] ) : array();
		if ( '' === $raw_id ) {
			$audience_id = $this->audience_manager->add_audience( $raw_audience );
		} else {
			$audience_id = Admin_UI::verify_prefixed_id( $_POST, 'pwseo_audience_id', 'aud_' );
			if ( null === $audience_id ) {
				return;
			}
			$this->audience_manager->update_audience( $audience_id, $raw_audience );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		wp_safe_redirect( Admin_UI::options_url( self::MENU_SLUG, array( 'pwseo_saved' => '1' ), 'aud-' . $audience_id ) );
		exit;
	}

	public function handle_delete(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified via Admin_UI::verify_request().
		$audience_id = Admin_UI::verify_request( $_GET, 'pwseo_delete_audience' ) ? Admin_UI::verify_prefixed_id( $_GET, 'pwseo_delete_audience', 'aud_' ) : null;
		if ( null === $audience_id || ! $this->audience_manager->delete_audience( $audience_id ) ) {
			return;
		}

		wp_safe_redirect( Admin_UI::options_url( self::MENU_SLUG, array( 'pwseo_deleted' => '1' ) ) );
		exit;
	}

	public function handle_generation(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified below before processing.
		$raw_action = $_POST['pwseo_audience_generator_action'] ?? null;
		if ( ! is_string( $raw_action ) || 'generate' !== sanitize_key( wp_unslash( $raw_action ) ) ) {
			return;
		}

		$nonce = is_string( $_POST['_wpnonce'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::GENERATOR_NONCE_ACTION ) ) {
			$this->generator_error = new \WP_Error( 'pwseo_invalid_nonce', __( 'The audience generation request could not be verified.', 'presswow-seo' ) );
			return;
		}

		$this->set_generator_form_values(
			is_scalar( $_POST['pwseo_generate_count'] ?? null ) ? absint( wp_unslash( (string) $_POST['pwseo_generate_count'] ) ) : 0,
			! empty( $_POST['pwseo_use_ai_target_basis'] ),
			is_string( $_POST['pwseo_additional_instructions'] ?? null ) ? wp_unslash( $_POST['pwseo_additional_instructions'] ) : ''
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! Admin_UI::is_ai_available() ) {
			wp_safe_redirect( Admin_UI::options_url( self::MENU_SLUG, array( 'pwseo_generation_unavailable' => '1' ) ) );
			exit;
		}

		$run_manager = $this->require_run_manager();
		if ( null === $run_manager ) {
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
			$this->generator_error = new \WP_Error( 'pwseo_generation_run_error', __( 'Could not start the audience generation run.', 'presswow-seo' ) );
			return;
		}

		wp_safe_redirect(
			Admin_UI::options_url(
				self::MENU_SLUG,
				array(
					self::VIEW_QUERY_ARG => self::GENERATOR_VIEW,
					self::RUN_QUERY_ARG  => rawurlencode( $token ),
				)
			)
		);
		exit;
	}

	public function render_page(): void {
		if ( $this->is_generator_view() && Admin_UI::is_ai_available() ) {
			$this->render_generator_view();
			return;
		}

		$this->render_overview_page();
	}

	/** @param array<string, mixed> $audience Audience data. */
	public function render_audience_card( string $id, array $audience ): void {
		$is_new       = '' === $id;
		$uid          = $is_new ? 'new' : $id;
		$name         = is_string( $audience['name'] ?? null ) ? $audience['name'] : '';
		$display_name = '' !== $name ? $name : ( $is_new ? __( 'New Audience', 'presswow-seo' ) : __( 'Unnamed Audience', 'presswow-seo' ) );
		$textareas    = array(
			'problems'        => array( __( 'Top 2–3 problems or frustrations this content addresses', 'presswow-seo' ), __( 'Enter 2–3 items, one per line.', 'presswow-seo' ) ),
			'goals'           => array( __( 'Top 2–3 goals or desired outcomes this content supports', 'presswow-seo' ), __( 'Enter 2–3 items, one per line.', 'presswow-seo' ) ),
			'fears'           => array( __( 'Fears', 'presswow-seo' ), '' ),
			'dreams'          => array( __( 'Dreams', 'presswow-seo' ), '' ),
			'social_pressure' => array( __( 'Social Pressure', 'presswow-seo' ), '' ),
			'demographics'    => array( __( 'Demographics', 'presswow-seo' ), '' ),
		);
		?>
		<div class="pwseo-audience" id="aud-<?php echo esc_attr( $id ); ?>" data-pwseo-audience="<?php echo esc_attr( $id ); ?>">
			<button type="button" class="pwseo-audience__header" aria-expanded="<?php echo esc_attr( $is_new ? 'true' : 'false' ); ?>">
				<span class="pwseo-audience__name"><?php echo esc_html( $display_name ); ?></span><span class="pwseo-audience__icon dashicons dashicons-arrow-down-alt2"></span>
			</button>
			<div class="pwseo-audience__panel"<?php echo $is_new ? '' : ' hidden'; ?>>
				<form method="post" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
					<input type="hidden" name="pwseo_audience_action" value="save">
					<input type="hidden" name="pwseo_audience_id" value="<?php echo esc_attr( $id ); ?>">
		<?php wp_nonce_field( self::NONCE_ACTION ); ?>
					<div class="pwseo-audience__content">
						<div class="pwseo-field">
							<label class="pwseo-field__label" for="pwseo-aud-<?php echo esc_attr( $uid ); ?>-name"><?php esc_html_e( 'Name', 'presswow-seo' ); ?></label>
							<input type="text" id="pwseo-aud-<?php echo esc_attr( $uid ); ?>-name" name="pwseo_aud[name]" value="<?php echo esc_attr( $name ); ?>" class="regular-text pwseo-field__input pwseo-audience__name-input">
						</div>
		<?php foreach ( $textareas as $key => $meta ) : ?>
			<?php $field_id = 'pwseo-aud-' . $uid . '-' . $key; ?>
							<div class="pwseo-field">
								<label class="pwseo-field__label" for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $meta[0] ); ?></label>
								<textarea id="<?php echo esc_attr( $field_id ); ?>" name="pwseo_aud[<?php echo esc_attr( $key ); ?>]" class="large-text pwseo-field__input" rows="4"><?php echo esc_textarea( is_string( $audience[ $key ] ?? null ) ? $audience[ $key ] : '' ); ?></textarea>
			<?php if ( '' !== $meta[1] ) : ?>
									<p class="description"><?php echo esc_html( $meta[1] ); ?></p>
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
					</div>
					<div class="pwseo-audience__footer">
		<?php submit_button( __( 'Save Audience', 'presswow-seo' ), 'primary', 'submit', false ); ?>
		<?php if ( ! $is_new ) : ?>
							<span class="pwseo-audience__actions">
								<a href="<?php echo esc_url( wp_nonce_url( Admin_UI::options_url( self::MENU_SLUG, array( 'pwseo_delete_audience' => $id ) ), 'pwseo_delete_audience' ) ); ?>" class="button pwseo-audience__delete" data-confirm="<?php esc_attr_e( 'Are you sure you want to delete this audience?', 'presswow-seo' ); ?>"><?php esc_html_e( 'Delete', 'presswow-seo' ); ?></a>
							</span>
						<?php endif; ?>
					</div>
				</form>
			</div>
		</div>
		<?php
	}

	private function is_generator_view(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selection.
		$raw_view = $_GET[ self::VIEW_QUERY_ARG ] ?? null;

		return is_string( $raw_view ) && self::GENERATOR_VIEW === sanitize_key( wp_unslash( $raw_view ) );
	}

	private function require_run_manager(): ?Audience_Generation_Run_Manager {
		$run_manager = Plugin::instance()->get_service( 'audience_generation_run_manager' );
		if ( $run_manager instanceof Audience_Generation_Run_Manager ) {
			return $run_manager;
		}
		$this->generator_error = new \WP_Error( 'pwseo_generation_unavailable', __( 'Audience generation is not available right now.', 'presswow-seo' ) );

		return null;
	}

	private function set_generator_form_values( int $count, bool $use_basis, string $instructions ): void {
		$this->generator_form_values = array(
			'count'                   => max( 1, min( self::MAX_GENERATION_COUNT, $count ) ),
			'use_ai_target_basis'     => $use_basis,
			'additional_instructions' => sanitize_textarea_field( $instructions ),
		);
	}

	/** @return array<string, string> */
	private function generator_i18n(): array {
		return array(
			'queued'               => __( 'Queued', 'presswow-seo' ),
			'created'              => __( 'Created', 'presswow-seo' ),
			'failed'               => __( 'Failed', 'presswow-seo' ),
			'pendingDetails'       => __( 'Waiting to generate…', 'presswow-seo' ),
			/* translators: 1: current audience number, 2: total audiences. */
			'processingStatus'     => __( 'Generating audience %1$d of %2$d…', 'presswow-seo' ),
			'completeStatus'       => __( 'Audience generation complete.', 'presswow-seo' ),
			'requestFailed'        => __( 'Could not continue audience generation.', 'presswow-seo' ),
			'unexpectedError'      => __( 'An unexpected error occurred while generating audiences.', 'presswow-seo' ),
			/* translators: 1: audience title, 2: audience ID. */
			'savedAudienceDetails' => __( 'Saved "%1$s" as %2$s.', 'presswow-seo' ),
		);
	}

	private function render_overview_page(): void {
		$config = array(
			'title'      => __( 'Audiences', 'presswow-seo' ),
			'plural'     => 'audiences',
			'singular'   => 'audience',
			'add_label'  => __( 'Add Audience', 'presswow-seo' ),
			'empty_text' => __( 'No audiences yet. Add your first audience to get started.', 'presswow-seo' ),
			'notices'    => static function (): void {
				Admin_UI::render_query_notices(
					array(
						'pwseo_saved'                  => array( __( 'Audience saved.', 'presswow-seo' ) ),
						'pwseo_deleted'                => array( __( 'Audience deleted.', 'presswow-seo' ) ),
						'pwseo_generation_unavailable' => array( __( 'Audience generation requires the PressWOW AI plugin to be active.', 'presswow-seo' ), 'warning' ),
					)
				);
			},
		);
		if ( Admin_UI::is_ai_available() ) {
			$config['extra_action'] = array(
				'url'   => Admin_UI::options_url( self::MENU_SLUG, array( self::VIEW_QUERY_ARG => self::GENERATOR_VIEW ) ),
				'label' => __( 'Generate Audience', 'presswow-seo' ),
			);
		}

		Admin_UI::render_entity_list_page( $config, $this->audience_manager->get_audiences(), array( $this, 'render_audience_card' ), array_fill_keys( Audience_Manager::FIELDS, '' ) );
	}

	private function maybe_load_generator_run(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only generation run lookup token.
		$run_token = null === $this->current_generation_run && is_string( $_GET[ self::RUN_QUERY_ARG ] ?? null ) ? sanitize_key( wp_unslash( $_GET[ self::RUN_QUERY_ARG ] ) ) : '';
		if ( '' === $run_token ) {
			return;
		}

		$run_manager = $this->require_run_manager();
		if ( null === $run_manager ) {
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
		$this->set_generator_form_values( absint( $run['requested'] ?? 1 ), ! empty( $run['use_ai_target_basis'] ), (string) ( $run['additional_instructions'] ?? '' ) );
	}

	private function render_generator_view(): void {
		$this->maybe_load_generator_run();
		$form_action = Admin_UI::options_url( self::MENU_SLUG, array( self::VIEW_QUERY_ARG => self::GENERATOR_VIEW ) );
		?>
		<div class="wrap">
			<div class="pwseo-audience-generator">
				<h1><?php esc_html_e( 'Generate Audience', 'presswow-seo' ); ?></h1>
				<p class="pwseo-audience-generator__back"><a href="<?php echo esc_url( Admin_UI::options_url( self::MENU_SLUG ) ); ?>">&larr; <?php esc_html_e( 'Back to Audiences', 'presswow-seo' ); ?></a></p>
		<?php
		if ( null !== $this->generator_error ) {
			Admin_UI::notice( $this->generator_error->get_error_message(), 'error' );
		}
		?>
				<div class="pwseo-audience-generator__layout">
					<section class="pwseo-audience-generator__panel">
						<form method="post" action="<?php echo esc_url( $form_action ); ?>">
							<input type="hidden" name="pwseo_audience_generator_action" value="generate">
		<?php wp_nonce_field( self::GENERATOR_NONCE_ACTION ); ?>
							<table class="form-table" role="presentation">
								<tbody>
									<tr>
										<th scope="row"><label for="pwseo-generate-count"><?php esc_html_e( 'Number of audiences', 'presswow-seo' ); ?></label></th>
										<td>
											<input type="number" id="pwseo-generate-count" name="pwseo_generate_count" class="small-text" min="1" max="<?php echo esc_attr( (string) self::MAX_GENERATION_COUNT ); ?>" step="1" value="<?php echo esc_attr( (string) $this->generator_form_values['count'] ); ?>">
											<p class="description">
		<?php
		/* translators: %d: maximum audiences per request. */
		echo esc_html( sprintf( __( 'Generate up to %d audiences per run to keep the page responsive.', 'presswow-seo' ), self::MAX_GENERATION_COUNT ) );
		?>
											</p>
										</td>
									</tr>
									<tr>
										<th scope="row"><?php esc_html_e( 'Target audience basis', 'presswow-seo' ); ?></th>
										<td>
											<label for="pwseo-use-ai-target-basis"><input type="checkbox" id="pwseo-use-ai-target-basis" name="pwseo_use_ai_target_basis" value="1" <?php checked( $this->generator_form_values['use_ai_target_basis'] ); ?>> <?php esc_html_e( 'Also use the current target audience definition as extra basis', 'presswow-seo' ); ?></label>
											<p class="description"><?php esc_html_e( 'AI site context is always included. Leave this checked to add your current target audience settings as extra guidance.', 'presswow-seo' ); ?></p>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="pwseo-additional-instructions"><?php esc_html_e( 'Additional instructions', 'presswow-seo' ); ?></label></th>
										<td>
											<textarea id="pwseo-additional-instructions" name="pwseo_additional_instructions" class="large-text" rows="8"><?php echo esc_textarea( $this->generator_form_values['additional_instructions'] ); ?></textarea>
											<p class="description"><?php esc_html_e( 'Optional guidance for the audience generation prompt.', 'presswow-seo' ); ?></p>
										</td>
									</tr>
								</tbody>
							</table>
							<div class="pwseo-audience-generator__actions"><?php submit_button( __( 'Start Generation', 'presswow-seo' ), 'primary', 'submit', false ); ?></div>
						</form>
					</section>
		<?php $this->render_generator_result_shell(); ?>
				</div>
			</div>
		</div>
		<?php
	}

	private function render_generator_result_shell(): void {
		if ( null === $this->current_generation_run ) {
			return;
		}

		$run          = $this->current_generation_run;
		$runs         = is_array( $run['runs'] ?? null ) ? $run['runs'] : array();
		$progress     = Audience_Generation_Run_Manager::summarize_progress( $run );
		$i18n         = $this->generator_i18n();
		$indexed_rows = array();
		foreach ( $runs as $row ) {
			if ( is_array( $row ) && absint( $row['index'] ?? 0 ) >= 1 ) {
				$indexed_rows[ absint( $row['index'] ) ] = $row;
			}
		}

		$summary_cards  = array(
			'requested' => __( 'Requested', 'presswow-seo' ),
			'completed' => __( 'Completed', 'presswow-seo' ),
			'created'   => $i18n['created'],
			'failed'    => $i18n['failed'],
		);
		$status_message = $progress['is_complete'] ? $i18n['completeStatus'] : sprintf( $i18n['processingStatus'], min( max( 1, $progress['next_index'] ), max( 1, $progress['requested'] ) ), max( 1, $progress['requested'] ) );
		?>
		<section class="pwseo-audience-generator__results" data-pwseo-audience-generator data-run-token="<?php echo esc_attr( (string) $run['token'] ); ?>" data-is-complete="<?php echo esc_attr( $progress['is_complete'] ? '1' : '0' ); ?>">
			<div class="pwseo-audience-generator__results-header">
				<div><h2><?php esc_html_e( 'Generation progress', 'presswow-seo' ); ?></h2><p class="description"><?php esc_html_e( 'This run starts automatically and updates after each finished audience.', 'presswow-seo' ); ?></p></div>
				<p class="pwseo-audience-generator__run-token"><span><?php esc_html_e( 'Run token', 'presswow-seo' ); ?></span> <code><?php echo esc_html( (string) $run['token'] ); ?></code></p>
			</div>
			<div class="pwseo-audience-generator__summary">
		<?php foreach ( $summary_cards as $key => $label ) : ?>
					<div class="pwseo-audience-generator__summary-card"><span class="pwseo-audience-generator__summary-label"><?php echo esc_html( $label ); ?></span><strong class="pwseo-audience-generator__summary-value" data-pwseo-progress="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( (string) $progress[ $key ] ); ?></strong></div>
				<?php endforeach; ?>
			</div>
			<p class="pwseo-audience-generator__status" data-pwseo-generator-status aria-live="polite"><?php echo esc_html( $status_message ); ?></p>
			<div class="pwseo-audience-generator__error" data-pwseo-generator-error hidden aria-live="assertive"></div>
			<div class="pwseo-audience-generator__result-list" data-pwseo-generator-list>
		<?php
		for ( $index = 1; $index <= $progress['requested']; $index++ ) :
			$row       = $indexed_rows[ $index ] ?? null;
			$row_state = match ( sanitize_key( (string) ( $row['status'] ?? 'pending' ) ) ) {
				'success' => array( 'is-success', $i18n['created'], sprintf( $i18n['savedAudienceDetails'], (string) ( $row['name'] ?? '' ), (string) ( $row['audience_id'] ?? '' ) ) ),
				'failed'  => array( 'is-failed', $i18n['failed'], (string) ( $row['message'] ?? __( 'This generation step failed.', 'presswow-seo' ) ) ),
				default   => array( 'is-pending', $i18n['queued'], $i18n['pendingDetails'] ),
			};
			?>
					<article class="pwseo-audience-generator__result-row <?php echo esc_attr( $row_state[0] ); ?>" data-pwseo-result-row data-index="<?php echo esc_attr( (string) $index ); ?>">
						<div class="pwseo-audience-generator__result-header">
							<span class="pwseo-audience-generator__result-index">
			<?php
			/* translators: %d: result index. */
			echo esc_html( sprintf( __( 'Audience %d', 'presswow-seo' ), $index ) );
			?>
							</span>
							<span class="pwseo-audience-generator__result-status" data-pwseo-row-status><?php echo esc_html( $row_state[1] ); ?></span>
						</div>
						<p class="pwseo-audience-generator__result-details" data-pwseo-row-details><?php echo esc_html( $row_state[2] ); ?></p>
					</article>
				<?php endfor; ?>
			</div>
		</section>
		<?php
	}
}
