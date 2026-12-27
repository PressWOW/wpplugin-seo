<?php
/**
 * Feed Audit admin page.
 *
 * @package PressWOW\SEO\Feed_Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit;

/**
 * Admin page under Tools > Feed Audit.
 */
class Feed_Audit_Page {

	/**
	 * Menu slug.
	 */
	private const MENU_SLUG = 'pwseo-feed-audit';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Register Feed Audit page.
	 *
	 * @return void
	 */
	public function register_menu_page(): void {
		add_management_page(
			__( 'Feed Audit', 'presswow-seo' ),
			__( 'Feed Audit', 'presswow-seo' ),
			'edit_posts',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue page assets.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	/**
	 * Enqueue page assets.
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
			'pwseo-feed-audit-page',
			PWSEO_URL . 'assets/js/feed-audit-page.js',
			array( 'jquery' ),
			PWSEO_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		$default_feed_url = get_feed_link();

		wp_localize_script(
			'pwseo-feed-audit-page',
			'pwseoFeedAudit',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'pwseo_feed_audit' ),
				'pageUrl'        => admin_url( 'tools.php?page=' . self::MENU_SLUG ),
				'seoAuditUrl'    => admin_url( 'tools.php?page=pwseo-audit' ),
				'defaultFeedUrl' => $default_feed_url,
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only audit URL prefill.
				'auditUrl'       => is_string( $_GET['url'] ?? null ) ? esc_url_raw( wp_unslash( $_GET['url'] ) ) : $default_feed_url,
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only audit URL prefill.
				'hasAuditUrl'    => is_string( $_GET['url'] ?? null ) && '' !== esc_url_raw( wp_unslash( $_GET['url'] ) ),
				'i18n'           => array(
					'running'         => __( 'Running feed audit…', 'presswow-seo' ),
					'complete'        => __( 'Feed audit complete', 'presswow-seo' ),
					'error'           => __( 'Error', 'presswow-seo' ),
					'all'             => __( 'All', 'presswow-seo' ),
					'passed'          => __( 'Passed', 'presswow-seo' ),
					'warnings'        => __( 'Warnings', 'presswow-seo' ),
					'failed'          => __( 'Failed', 'presswow-seo' ),
					'fetchError'      => __( 'Could not start feed audit. Please check the URL and try again.', 'presswow-seo' ),
					'checkError'      => __( 'Check failed to execute.', 'presswow-seo' ),
					'invalidUrl'      => __( 'Please enter a valid feed URL (must start with http:// or https://).', 'presswow-seo' ),
					'score'           => __( 'Score', 'presswow-seo' ),
					'startAudit'      => __( 'Run Feed Audit', 'presswow-seo' ),
					'delivery'        => __( 'Delivery', 'presswow-seo' ),
					'feed-details'    => __( 'Feed Information', 'presswow-seo' ),
					'feed-items'      => __( 'Feed Item Checks', 'presswow-seo' ),
					'linked-articles' => __( 'Linked Articles', 'presswow-seo' ),
				),
			)
		);
	}

	/**
	 * Render Feed Audit page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		$default_feed_url = get_feed_link();
		?>
		<div class="wrap pwseo-audit">
			<h1><?php esc_html_e( 'Feed Audit', 'presswow-seo' ); ?></h1>

			<div class="pwseo-audit__input-section">
				<div class="pwseo-audit__url-field">
					<input
						type="url"
						id="pwseo-feed-audit-url"
						class="pwseo-audit__url-input"
						placeholder="<?php esc_attr_e( 'Enter a feed URL to audit…', 'presswow-seo' ); ?>"
						value="<?php echo esc_attr( $default_feed_url ); ?>"
					/>
					<button type="button" id="pwseo-feed-audit-start" class="button button-primary pwseo-audit__start-btn">
		<?php esc_html_e( 'Run Feed Audit', 'presswow-seo' ); ?>
					</button>
				</div>
			</div>

			<div id="pwseo-feed-audit-results" class="pwseo-audit__results" style="display: none;">
				<div class="pwseo-audit__summary-row">
					<div class="pwseo-audit__gauge-container">
						<svg class="pwseo-audit__gauge" viewBox="0 0 200 200">
							<circle class="pwseo-audit__gauge-bg" cx="100" cy="100" r="85" fill="none" stroke="var(--wpds-color-stroke-surface-neutral)" stroke-width="16" />
							<circle
								id="pwseo-feed-audit-gauge-circle"
								class="pwseo-audit__gauge-circle"
								cx="100" cy="100" r="85"
								fill="none" stroke="var(--wpds-color-stroke-surface-neutral)" stroke-width="16"
								stroke-linecap="round"
								stroke-dasharray="534.07"
								stroke-dashoffset="534.07"
								transform="rotate(-90 100 100)"
							/>
							<text id="pwseo-feed-audit-gauge-score" class="pwseo-audit__gauge-score" x="100" y="95" text-anchor="middle" dominant-baseline="central">—</text>
							<text class="pwseo-audit__gauge-label" x="100" y="125" text-anchor="middle"><?php esc_html_e( 'Score', 'presswow-seo' ); ?></text>
						</svg>
						<div id="pwseo-feed-audit-status-text" class="pwseo-audit__status-text"></div>
					</div>

					<div class="pwseo-audit__actions">
						<h3 class="pwseo-audit__actions-title"><?php esc_html_e( 'Actions', 'presswow-seo' ); ?></h3>
						<ul class="pwseo-audit__action-list">
							<li>
								<a id="pwseo-feed-audit-action-open" href="#" target="_blank" rel="noopener noreferrer" class="pwseo-audit__action-link">
									<span class="dashicons dashicons-external"></span>
		<?php esc_html_e( 'Open feed', 'presswow-seo' ); ?>
								</a>
							</li>
						</ul>
					</div>
				</div>

				<div class="pwseo-audit__filters">
					<button type="button" class="button pwseo-audit__filter-btn pwseo-audit__filter-btn--active" data-filter="all">
		<?php esc_html_e( 'All', 'presswow-seo' ); ?>
						<span id="pwseo-feed-count-all" class="pwseo-audit__count">0</span>
					</button>
					<button type="button" class="button pwseo-audit__filter-btn" data-filter="green">
		<?php esc_html_e( 'Passed', 'presswow-seo' ); ?>
						<span id="pwseo-feed-count-green" class="pwseo-audit__count">0</span>
					</button>
					<button type="button" class="button pwseo-audit__filter-btn" data-filter="yellow">
		<?php esc_html_e( 'Warnings', 'presswow-seo' ); ?>
						<span id="pwseo-feed-count-yellow" class="pwseo-audit__count">0</span>
					</button>
					<button type="button" class="button pwseo-audit__filter-btn" data-filter="red">
		<?php esc_html_e( 'Failed', 'presswow-seo' ); ?>
						<span id="pwseo-feed-count-red" class="pwseo-audit__count">0</span>
					</button>
				</div>

				<div id="pwseo-feed-audit-categories" class="pwseo-audit__categories"></div>
			</div>
		</div>
		<?php
	}
}
