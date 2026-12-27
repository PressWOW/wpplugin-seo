<?php
/**
 * Audit admin page.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

/**
 * Admin page under Tools > Audit for SEO auditing.
 */
class Audit_Page {

	/**
	 * Menu slug.
	 */
	private const MENU_SLUG = 'pwseo-audit';

	/**
	 * Constructor.
	 *
	 * @param Url_Discovery $url_discovery URL discovery service.
	 */
	public function __construct(
		private Url_Discovery $url_discovery,
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Register the Audit page under Tools menu.
	 *
	 * @return void
	 */
	public function register_menu_page(): void {
		add_management_page(
			__( 'SEO Audit', 'presswow-seo' ),
			__( 'SEO Audit', 'presswow-seo' ),
			'edit_posts',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue assets on the audit page only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	/**
	 * Enqueue assets on the audit page only.
	 *
	 * @param mixed $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( mixed $hook ): void {
		if ( 'tools_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'pwseo-audit-page',
			PWSEO_URL . 'assets/css/audit-page.css',
			array( 'wp-theme' ),
			PWSEO_VERSION
		);

		wp_enqueue_script(
			'pwseo-audit-page',
			PWSEO_URL . 'assets/js/audit-page.js',
			array( 'jquery' ),
			PWSEO_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_localize_script(
			'pwseo-audit-page',
			'pwseoAudit',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'pwseo_audit' ),
				'homeUrl'  => home_url( '/' ),
				'pageUrl'  => admin_url( 'tools.php?page=' . self::MENU_SLUG ),
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only audit URL prefill.
				'auditUrl' => is_string( $_GET['url'] ?? null ) ? esc_url_raw( wp_unslash( $_GET['url'] ) ) : '',
				'i18n'     => array(
					'running'         => __( 'Running audit…', 'presswow-seo' ),
					'complete'        => __( 'Audit complete', 'presswow-seo' ),
					'error'           => __( 'Error', 'presswow-seo' ),
					'all'             => __( 'All', 'presswow-seo' ),
					'passed'          => __( 'Passed', 'presswow-seo' ),
					'warnings'        => __( 'Warnings', 'presswow-seo' ),
					'failed'          => __( 'Failed', 'presswow-seo' ),
					'fetchError'      => __( 'Could not start audit. Please check the URL and try again.', 'presswow-seo' ),
					'checkError'      => __( 'Check failed to execute.', 'presswow-seo' ),
					'invalidUrl'      => __( 'Please enter a valid URL (must start with http:// or https://).', 'presswow-seo' ),
					'score'           => __( 'Score', 'presswow-seo' ),
					'backToList'      => __( '← Back to URL list', 'presswow-seo' ),
					'startAudit'      => __( 'Run Audit', 'presswow-seo' ),
					'newAudit'        => __( 'New Audit', 'presswow-seo' ),
					'preview'         => __( 'Platform Previews', 'presswow-seo' ),
					'content-seo'     => __( 'Content SEO', 'presswow-seo' ),
					'technical'       => __( 'Technical SEO', 'presswow-seo' ),
					'structured-data' => __( 'Structured Data', 'presswow-seo' ),
					'google-news'     => __( 'Google News Readiness', 'presswow-seo' ),
					'eeat'            => __( 'E-E-A-T', 'presswow-seo' ),
				),
			)
		);
	}

	/**
	 * Render the audit page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		$urls = $this->url_discovery->get_urls();
		?>
		<div class="wrap pwseo-audit">
			<h1><?php esc_html_e( 'SEO Audit', 'presswow-seo' ); ?></h1>

			<!-- Back link (hidden when on URL list) -->
			<a href="#" id="pwseo-audit-back" class="pwseo-audit__back-link" style="display: none;">
		<?php esc_html_e( '← Back to URL list', 'presswow-seo' ); ?>
			</a>

			<!-- URL Input Section -->
			<div class="pwseo-audit__input-section">
				<div class="pwseo-audit__url-field">
					<input
						type="url"
						id="pwseo-audit-url"
						class="pwseo-audit__url-input"
						placeholder="<?php esc_attr_e( 'Enter a URL to audit…', 'presswow-seo' ); ?>"
						value=""
					/>
					<button type="button" id="pwseo-audit-start" class="button button-primary pwseo-audit__start-btn">
		<?php esc_html_e( 'Run Audit', 'presswow-seo' ); ?>
					</button>
				</div>
			</div>

			<!-- URL List -->
			<div id="pwseo-audit-url-list" class="pwseo-audit__url-list">
				<h2><?php esc_html_e( 'Site URLs', 'presswow-seo' ); ?></h2>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th class="pwseo-audit__col-url"><?php esc_html_e( 'URL', 'presswow-seo' ); ?></th>
							<th class="pwseo-audit__col-label"><?php esc_html_e( 'Page', 'presswow-seo' ); ?></th>
							<th class="pwseo-audit__col-type"><?php esc_html_e( 'Type', 'presswow-seo' ); ?></th>
							<th class="pwseo-audit__col-action"><?php esc_html_e( 'Action', 'presswow-seo' ); ?></th>
						</tr>
					</thead>
					<tbody>
		<?php foreach ( $urls as $item ) : ?>
							<tr>
								<td class="pwseo-audit__col-url">
									<code><?php echo esc_html( $item['url'] ); ?></code>
								</td>
								<td class="pwseo-audit__col-label">
			<?php echo esc_html( $item['label'] ); ?>
								</td>
								<td class="pwseo-audit__col-type">
									<span class="pwseo-audit__type-badge pwseo-audit__type-badge--<?php echo esc_attr( $item['type'] ); ?>">
			<?php echo esc_html( ucfirst( $item['type'] ) ); ?>
									</span>
								</td>
								<td class="pwseo-audit__col-action">
									<a
										href="<?php echo esc_url( admin_url( 'tools.php?page=' . self::MENU_SLUG . '&url=' . rawurlencode( $item['url'] ) ) ); ?>"
										class="button pwseo-audit__run-btn"
										data-url="<?php echo esc_attr( $item['url'] ); ?>"
									>
			<?php esc_html_e( 'Audit', 'presswow-seo' ); ?>
									</a>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<!-- Audit Results (hidden initially) -->
			<div id="pwseo-audit-results" class="pwseo-audit__results" style="display: none;">
				<!-- Score + Actions row -->
				<div class="pwseo-audit__summary-row">
					<!-- Score Gauge -->
					<div class="pwseo-audit__gauge-container">
						<svg class="pwseo-audit__gauge" viewBox="0 0 200 200">
							<circle
								class="pwseo-audit__gauge-bg"
								cx="100" cy="100" r="85"
								fill="none" stroke="var(--wpds-color-stroke-surface-neutral)" stroke-width="16"
							/>
							<circle
								id="pwseo-audit-gauge-circle"
								class="pwseo-audit__gauge-circle"
								cx="100" cy="100" r="85"
								fill="none" stroke="var(--wpds-color-stroke-surface-neutral)" stroke-width="16"
								stroke-linecap="round"
								stroke-dasharray="534.07"
								stroke-dashoffset="534.07"
								transform="rotate(-90 100 100)"
							/>
							<text
								id="pwseo-audit-gauge-score"
								class="pwseo-audit__gauge-score"
								x="100" y="95"
								text-anchor="middle" dominant-baseline="central"
							>
								—
							</text>
							<text
								class="pwseo-audit__gauge-label"
								x="100" y="125"
								text-anchor="middle"
							>
		<?php esc_html_e( 'Score', 'presswow-seo' ); ?>
							</text>
						</svg>
						<div id="pwseo-audit-status-text" class="pwseo-audit__status-text"></div>
					</div>

					<!-- Action Links -->
					<div class="pwseo-audit__actions">
						<h3 class="pwseo-audit__actions-title"><?php esc_html_e( 'Actions', 'presswow-seo' ); ?></h3>
						<ul class="pwseo-audit__action-list">
							<li>
								<a id="pwseo-audit-action-open" href="#" target="_blank" rel="noopener noreferrer" class="pwseo-audit__action-link">
									<span class="dashicons dashicons-external"></span>
		<?php esc_html_e( 'Open page', 'presswow-seo' ); ?>
								</a>
							</li>
							<li id="pwseo-audit-action-edit-wrap" style="display: none;">
								<a id="pwseo-audit-action-edit" href="#" class="pwseo-audit__action-link">
									<span class="dashicons dashicons-edit"></span>
		<?php esc_html_e( 'Edit post', 'presswow-seo' ); ?>
								</a>
							</li>
						</ul>
					</div>
				</div>

				<!-- Filters -->
				<div class="pwseo-audit__filters">
					<button type="button" class="button pwseo-audit__filter-btn pwseo-audit__filter-btn--active" data-filter="all">
		<?php esc_html_e( 'All', 'presswow-seo' ); ?>
						<span id="pwseo-count-all" class="pwseo-audit__count">0</span>
					</button>
					<button type="button" class="button pwseo-audit__filter-btn" data-filter="green">
		<?php esc_html_e( 'Passed', 'presswow-seo' ); ?>
						<span id="pwseo-count-green" class="pwseo-audit__count">0</span>
					</button>
					<button type="button" class="button pwseo-audit__filter-btn" data-filter="yellow">
		<?php esc_html_e( 'Warnings', 'presswow-seo' ); ?>
						<span id="pwseo-count-yellow" class="pwseo-audit__count">0</span>
					</button>
					<button type="button" class="button pwseo-audit__filter-btn" data-filter="red">
		<?php esc_html_e( 'Failed', 'presswow-seo' ); ?>
						<span id="pwseo-count-red" class="pwseo-audit__count">0</span>
					</button>
				</div>

				<!-- Category sections will be populated by JS -->
				<div id="pwseo-audit-categories" class="pwseo-audit__categories"></div>
			</div>
		</div>
		<?php
	}
}
