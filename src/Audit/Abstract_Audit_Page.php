<?php
/**
 * Shared base class for Tools > SEO Audit and Tools > Feed Audit pages.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

/**
 * Provides shared menu registration, asset enqueueing, input bar, and results gauge shell.
 */
abstract class Abstract_Audit_Page {

	/**
	 * @return array{
	 *   slug: string,
	 *   title: string,
	 *   script_handle: string,
	 *   js_object: string,
	 *   nonce_action: string,
	 *   prefix: string,
	 *   count_prefix: string,
	 *   placeholder: string,
	 *   start_label: string,
	 *   open_label: string,
	 *   include_edit: bool,
	 *   default_url?: string,
	 * }
	 */
	abstract protected function page_config(): array;

	/** @return array<string, mixed> Extra localized payload fields merged with common config. */
	abstract protected function localize_extras( string $requested_url ): array;

	/** @return array<string, string> Page-specific i18n strings merged with common strings. */
	abstract protected function page_i18n(): array;

	protected function render_before_input(): void {}

	protected function render_after_input(): void {}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function register_menu_page(): void {
		$cfg = $this->page_config();
		add_management_page( $cfg['title'], $cfg['title'], 'edit_posts', $cfg['slug'], array( $this, 'render_page' ) );
	}

	public function enqueue_assets( mixed $hook ): void {
		$cfg = $this->page_config();
		if ( 'tools_page_' . $cfg['slug'] !== $hook ) {
			return;
		}

		wp_enqueue_style( 'pwseo-audit-page', PWSEO_URL . 'assets/css/audit-page.css', array( 'wp-theme' ), PWSEO_VERSION );
		wp_enqueue_script(
			$cfg['script_handle'],
			PWSEO_URL . 'assets/js/audit-page.js',
			array(),
			PWSEO_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only audit URL prefill.
		$requested_url = is_string( $_GET['url'] ?? null ) ? esc_url_raw( wp_unslash( $_GET['url'] ) ) : '';
		$common_i18n   = array(
			'error'      => __( 'Error', 'presswow-seo' ),
			'all'        => __( 'All', 'presswow-seo' ),
			'passed'     => __( 'Passed', 'presswow-seo' ),
			'warnings'   => __( 'Warnings', 'presswow-seo' ),
			'failed'     => __( 'Failed', 'presswow-seo' ),
			'checkError' => __( 'Check failed to execute.', 'presswow-seo' ),
			'score'      => __( 'Score', 'presswow-seo' ),
			'startAudit' => $cfg['start_label'],
		);

		wp_localize_script(
			$cfg['script_handle'],
			$cfg['js_object'],
			array_merge(
				array(
					'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
					'nonce'    => wp_create_nonce( $cfg['nonce_action'] ),
					'pageUrl'  => admin_url( 'tools.php?page=' . $cfg['slug'] ),
					'auditUrl' => $requested_url,
				),
				$this->localize_extras( $requested_url ),
				array( 'i18n' => array_merge( $common_i18n, $this->page_i18n() ) )
			)
		);
	}

	public function render_page(): void {
		$cfg          = $this->page_config();
		$prefix       = $cfg['prefix'];
		$count_prefix = $cfg['count_prefix'];
		$filters      = array(
			'all'    => __( 'All', 'presswow-seo' ),
			'green'  => __( 'Passed', 'presswow-seo' ),
			'yellow' => __( 'Warnings', 'presswow-seo' ),
			'red'    => __( 'Failed', 'presswow-seo' ),
		);
		?>
		<div class="wrap pwseo-audit">
			<h1><?php echo esc_html( $cfg['title'] ); ?></h1>
		<?php $this->render_before_input(); ?>
			<div class="pwseo-audit__input-section">
				<div class="pwseo-audit__url-field">
					<input
						type="url"
						id="<?php echo esc_attr( $prefix ); ?>-url"
						class="pwseo-audit__url-input"
						placeholder="<?php echo esc_attr( $cfg['placeholder'] ); ?>"
						value="<?php echo esc_attr( $cfg['default_url'] ?? '' ); ?>"
					/>
					<button type="button" id="<?php echo esc_attr( $prefix ); ?>-start" class="button button-primary pwseo-audit__start-btn">
		<?php echo esc_html( $cfg['start_label'] ); ?>
					</button>
				</div>
			</div>
		<?php $this->render_after_input(); ?>

			<div id="<?php echo esc_attr( $prefix ); ?>-results" class="pwseo-audit__results" style="display: none;">
				<div class="pwseo-audit__summary-row">
					<div class="pwseo-audit__gauge-container">
						<svg class="pwseo-audit__gauge" viewBox="0 0 200 200">
							<circle class="pwseo-audit__gauge-bg" cx="100" cy="100" r="85" fill="none" stroke="var(--wpds-color-stroke-surface-neutral)" stroke-width="16" />
							<circle id="<?php echo esc_attr( $prefix ); ?>-gauge-circle" class="pwseo-audit__gauge-circle" cx="100" cy="100" r="85" fill="none" stroke="var(--wpds-color-stroke-surface-neutral)" stroke-width="16" stroke-linecap="round" stroke-dasharray="534.07" stroke-dashoffset="534.07" transform="rotate(-90 100 100)" />
							<text id="<?php echo esc_attr( $prefix ); ?>-gauge-score" class="pwseo-audit__gauge-score" x="100" y="95" text-anchor="middle" dominant-baseline="central">—</text>
							<text class="pwseo-audit__gauge-label" x="100" y="125" text-anchor="middle"><?php esc_html_e( 'Score', 'presswow-seo' ); ?></text>
						</svg>
						<div id="<?php echo esc_attr( $prefix ); ?>-status-text" class="pwseo-audit__status-text"></div>
					</div>
					<div class="pwseo-audit__actions">
						<h3 class="pwseo-audit__actions-title"><?php esc_html_e( 'Actions', 'presswow-seo' ); ?></h3>
						<ul class="pwseo-audit__action-list">
							<li>
								<a id="<?php echo esc_attr( $prefix ); ?>-action-open" href="#" target="_blank" rel="noopener noreferrer" class="pwseo-audit__action-link">
									<span class="dashicons dashicons-external"></span>
		<?php echo esc_html( $cfg['open_label'] ); ?>
								</a>
							</li>
		<?php if ( $cfg['include_edit'] ) : ?>
								<li id="<?php echo esc_attr( $prefix ); ?>-action-edit-wrap" style="display: none;">
									<a id="<?php echo esc_attr( $prefix ); ?>-action-edit" href="#" class="pwseo-audit__action-link">
										<span class="dashicons dashicons-edit"></span>
			<?php esc_html_e( 'Edit post', 'presswow-seo' ); ?>
									</a>
								</li>
							<?php endif; ?>
						</ul>
					</div>
				</div>
				<div class="pwseo-audit__filters">
		<?php foreach ( $filters as $key => $label ) : ?>
						<button type="button" class="button pwseo-audit__filter-btn<?php echo 'all' === $key ? ' pwseo-audit__filter-btn--active' : ''; ?>" data-filter="<?php echo esc_attr( $key ); ?>">
			<?php echo esc_html( $label ); ?>
							<span id="<?php echo esc_attr( $count_prefix . $key ); ?>" class="pwseo-audit__count">0</span>
						</button>
					<?php endforeach; ?>
				</div>
				<div id="<?php echo esc_attr( $prefix ); ?>-categories" class="pwseo-audit__categories"></div>
			</div>
		</div>
		<?php
	}
}
