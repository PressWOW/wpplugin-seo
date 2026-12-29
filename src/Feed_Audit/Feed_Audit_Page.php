<?php
/**
 * Feed Audit admin page (Tools > Feed Audit).
 *
 * @package PressWOW\SEO\Feed_Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Feed_Audit;

use PressWOW\SEO\Audit\Abstract_Audit_Page;

/**
 * Admin page under Tools > Feed Audit.
 */
class Feed_Audit_Page extends Abstract_Audit_Page {

	protected function page_config(): array {
		return array(
			'slug'          => 'pwseo-feed-audit',
			'title'         => __( 'Feed Audit', 'presswow-seo' ),
			'script_handle' => 'pwseo-feed-audit-page',
			'js_object'     => 'pwseoFeedAudit',
			'nonce_action'  => 'pwseo_feed_audit',
			'prefix'        => 'pwseo-feed-audit',
			'count_prefix'  => 'pwseo-feed-count-',
			'placeholder'   => __( 'Enter a feed URL to audit…', 'presswow-seo' ),
			'start_label'   => __( 'Run Feed Audit', 'presswow-seo' ),
			'open_label'    => __( 'Open feed', 'presswow-seo' ),
			'include_edit'  => false,
			'default_url'   => get_feed_link(),
		);
	}

	protected function localize_extras( string $requested_url ): array {
		$default_feed_url = get_feed_link();

		return array(
			'isFeed'         => true,
			'seoAuditUrl'    => admin_url( 'tools.php?page=pwseo-audit' ),
			'defaultFeedUrl' => $default_feed_url,
			'auditUrl'       => '' !== $requested_url ? $requested_url : $default_feed_url,
			'hasAuditUrl'    => '' !== $requested_url,
		);
	}

	protected function page_i18n(): array {
		return array(
			'running'         => __( 'Running feed audit…', 'presswow-seo' ),
			'complete'        => __( 'Feed audit complete', 'presswow-seo' ),
			'fetchError'      => __( 'Could not start feed audit. Please check the URL and try again.', 'presswow-seo' ),
			'invalidUrl'      => __( 'Please enter a valid feed URL (must start with http:// or https://).', 'presswow-seo' ),
			'delivery'        => __( 'Delivery', 'presswow-seo' ),
			'feed-details'    => __( 'Feed Information', 'presswow-seo' ),
			'feed-items'      => __( 'Feed Item Checks', 'presswow-seo' ),
			'linked-articles' => __( 'Linked Articles', 'presswow-seo' ),
		);
	}
}
