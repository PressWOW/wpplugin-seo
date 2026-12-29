<?php
/**
 * Audit runner — registers checks and handles AJAX.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

use PressWOW\SEO\Contracts\Audit_Check_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Orchestrates SEO audit check execution via AJAX.
 */
class Audit_Runner extends Abstract_Audit_Runner {

	protected const AJAX_PREFIX      = 'pwseo_audit';
	protected const TRANSIENT_PREFIX = 'pwseo_audit_';

	/**
	 * @param Language_Provider_Interface|null          $language_provider Optional language provider.
	 * @param Url_Fetcher|null                          $fetcher           Optional fetcher override.
	 * @param array<string, Audit_Check_Interface>|null $checks            Optional check registry override.
	 */
	public function __construct(
		private ?Language_Provider_Interface $language_provider = null,
		?Url_Fetcher $fetcher = null,
		?array $checks = null,
	) {
		parent::__construct( $fetcher, $checks );
	}

	protected function runner_messages(): array {
		return array(
			'invalid_url' => __( 'Please provide a valid URL.', 'presswow-seo' ),
			/* translators: %s: error message */
			'fetch_error' => __( 'Could not fetch URL: %s', 'presswow-seo' ),
		);
	}

	/**
	 * @return array<string, Audit_Check_Interface>
	 */
	protected function build_checks(): array {
		$instances = array_merge(
			array(
				new Checks\Google_Preview(),
				new Checks\Social_Networks_Preview(),
				new Checks\Messaging_Apps_Preview(),
				new Checks\Oembed_Preview(),
				new Checks\Meta_Tags_Check(),
				new Checks\Heading_Structure_Check(),
				new Checks\Image_Check(),
				new Checks\Connection_Check(),
				new Checks\Search_Visibility_Check(),
				new Checks\Language_Check( $this->language_provider ),
				new Checks\Cache_Headers_Check(),
				new Checks\Mixed_Content_Check(),
				new Checks\Broken_Links_Check(),
				new Checks\Sitemap_Check(),
				new Checks\Robots_Txt_Check(),
				new Checks\Json_Ld_Check(),
				new Checks\Open_Graph_Check(),
				new Checks\Twitter_Cards_Check(),
			),
			Checks\Google_News_Check::all(),
			array( new Checks\Eeat_Check() )
		);

		$checks = array();
		foreach ( $instances as $check ) {
			$checks[ $check->get_id() ] = $check;
		}
		return $checks;
	}

	protected function build_init_response_data( string $url, array $fetch_result, Url_Fetcher $fetcher, string $session_id ): array {
		$data             = parent::build_init_response_data( $url, $fetch_result, $fetcher, $session_id );
		$is_local         = $fetcher->is_local_url( $url );
		$post_id          = $is_local ? url_to_postid( $url ) : 0;
		$data['is_local'] = $is_local;
		$data['edit_url'] = $post_id > 0 ? (string) get_edit_post_link( $post_id, 'raw' ) : '';

		return $data;
	}
}
