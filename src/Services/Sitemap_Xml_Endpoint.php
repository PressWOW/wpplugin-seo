<?php
/**
 * Shared base for standalone XML sitemap endpoints.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

/**
 * Handles rewrite registration, public-route delivery, robots.txt output, and XML envelopes.
 */
abstract class Sitemap_Xml_Endpoint {

	protected Public_Route $public_route;

	public function __construct(
		protected Indexability_Policy $indexability_policy,
		private string $query_var,
		private string $rewrite_regex,
		private string $robots_path,
	) {
		$this->public_route = new Public_Route( $query_var, array( '1' ) );
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_rewrite_rules' ) );
		$this->public_route->register_renderer( array( $this, 'render' ) );
		add_filter( 'robots_txt', array( $this, 'add_to_robots_txt' ), 10, 2 );
	}

	public function register_rewrite_rules(): void {
		add_rewrite_tag( '%' . $this->query_var . '%', '([0-9]+)' );
		add_rewrite_rule(
			$this->rewrite_regex,
			'index.php?' . $this->query_var . '=1',
			'top'
		);
	}

	public function add_to_robots_txt( mixed $output, mixed $is_public ): string {
		$output = is_string( $output ) ? $output : '';
		if ( ! filter_var( $is_public, FILTER_VALIDATE_BOOLEAN ) || ! $this->has_entries() ) {
			return $output;
		}

		return $output . "\nSitemap: " . esc_url( home_url( $this->robots_path ) ) . "\n";
	}

	abstract public function render(): void;

	abstract protected function has_entries(): bool;

	protected function is_requested(): bool {
		return 1 === (int) get_query_var( $this->query_var, 0 );
	}

	protected function set_404(): void {
		global $wp_query;

		$wp_query->set_404();
		status_header( 404 );
	}

	/**
	 * Send XML headers, open/close <urlset>, invoke entry renderer, and terminate.
	 *
	 * @param string         $xmlns_prefix   Namespace prefix (e.g. 'news', 'video').
	 * @param string         $xmlns_uri      Namespace URI.
	 * @param callable(): void $render_entries Callback echoing <url> elements.
	 */
	protected function output_xml( string $xmlns_prefix, string $xmlns_uri, callable $render_entries ): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, follow' );

		echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
		echo '        xmlns:' . esc_attr( $xmlns_prefix ) . '="' . esc_url( $xmlns_uri ) . '">' . "\n";

		$render_entries();

		echo '</urlset>' . "\n";

		exit;
	}
}
