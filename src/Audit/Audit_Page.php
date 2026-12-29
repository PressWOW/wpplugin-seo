<?php
/**
 * Audit admin page (Tools > SEO Audit).
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

/**
 * Admin page under Tools > SEO Audit.
 */
class Audit_Page extends Abstract_Audit_Page {

	private const MENU_SLUG = 'pwseo-audit';

	public function __construct(
		private Url_Discovery $url_discovery,
	) {}

	protected function page_config(): array {
		return array(
			'slug'          => self::MENU_SLUG,
			'title'         => __( 'SEO Audit', 'presswow-seo' ),
			'script_handle' => 'pwseo-audit-page',
			'js_object'     => 'pwseoAudit',
			'nonce_action'  => 'pwseo_audit',
			'prefix'        => 'pwseo-audit',
			'count_prefix'  => 'pwseo-count-',
			'placeholder'   => __( 'Enter a URL to audit…', 'presswow-seo' ),
			'start_label'   => __( 'Run Audit', 'presswow-seo' ),
			'open_label'    => __( 'Open page', 'presswow-seo' ),
			'include_edit'  => true,
		);
	}

	protected function localize_extras( string $requested_url ): array {
		unset( $requested_url );

		return array( 'homeUrl' => home_url( '/' ) );
	}

	protected function page_i18n(): array {
		return array(
			'running'         => __( 'Running audit…', 'presswow-seo' ),
			'complete'        => __( 'Audit complete', 'presswow-seo' ),
			'fetchError'      => __( 'Could not start audit. Please check the URL and try again.', 'presswow-seo' ),
			'invalidUrl'      => __( 'Please enter a valid URL (must start with http:// or https://).', 'presswow-seo' ),
			'backToList'      => __( '← Back to URL list', 'presswow-seo' ),
			'newAudit'        => __( 'New Audit', 'presswow-seo' ),
			'preview'         => __( 'Platform Previews', 'presswow-seo' ),
			'content-seo'     => __( 'Content SEO', 'presswow-seo' ),
			'technical'       => __( 'Technical SEO', 'presswow-seo' ),
			'structured-data' => __( 'Structured Data', 'presswow-seo' ),
			'google-news'     => __( 'Google News Readiness', 'presswow-seo' ),
			'eeat'            => __( 'E-E-A-T', 'presswow-seo' ),
		);
	}

	protected function render_before_input(): void {
		echo '<a href="#" id="pwseo-audit-back" class="pwseo-audit__back-link" style="display: none;">' . esc_html__( '← Back to URL list', 'presswow-seo' ) . '</a>';
	}

	protected function render_after_input(): void {
		$base = admin_url( 'tools.php?page=' . self::MENU_SLUG . '&url=' );
		?>
		<div id="pwseo-audit-url-list" class="pwseo-audit__url-list">
			<h2><?php esc_html_e( 'Site URLs', 'presswow-seo' ); ?></h2>
			<table class="wp-list-table widefat fixed striped">
				<thead><tr><th class="pwseo-audit__col-url"><?php esc_html_e( 'URL', 'presswow-seo' ); ?></th><th class="pwseo-audit__col-label"><?php esc_html_e( 'Page', 'presswow-seo' ); ?></th><th class="pwseo-audit__col-type"><?php esc_html_e( 'Type', 'presswow-seo' ); ?></th><th class="pwseo-audit__col-action"><?php esc_html_e( 'Action', 'presswow-seo' ); ?></th></tr></thead>
				<tbody>
		<?php foreach ( $this->url_discovery->get_urls() as $item ) : ?>
						<tr>
							<td class="pwseo-audit__col-url"><code><?php echo esc_html( $item['url'] ); ?></code></td>
							<td class="pwseo-audit__col-label"><?php echo esc_html( $item['label'] ); ?></td>
							<td class="pwseo-audit__col-type"><span class="pwseo-audit__type-badge pwseo-audit__type-badge--<?php echo esc_attr( $item['type'] ); ?>"><?php echo esc_html( ucfirst( $item['type'] ) ); ?></span></td>
							<td class="pwseo-audit__col-action"><a href="<?php echo esc_url( $base . rawurlencode( $item['url'] ) ); ?>" class="button pwseo-audit__run-btn" data-url="<?php echo esc_attr( $item['url'] ); ?>"><?php esc_html_e( 'Audit', 'presswow-seo' ); ?></a></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
