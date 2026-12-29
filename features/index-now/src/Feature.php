<?php
/**
 * IndexNow feature.
 *
 * @package PressWOW\SEO\Features\IndexNow
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\IndexNow;

use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\Settings_UI;
use PressWOW\SEO\Options\Settings_Repository;
use PressWOW\SEO\Services\Public_Route;
use PressWOW\SEO\Services\Route_Manifest;

/**
 * IndexNow URL notification, verification file serving, and ping-service controls.
 */
class Feature implements Feature_Interface, Settings_Feature_Interface {

	private Public_Route $public_route;
	private File_Verification $file_verification;
	private Url_Lifecycle_Planner $lifecycle_planner;
	private IndexNow_Client $indexnow_client;

	/** @var array<int, string> */
	private array $before_urls = array();

	private const META_KEY                    = '_pwseo_indexnow_last_ping';
	private const RECENT_SUBMISSIONS_META_KEY = '_pwseo_indexnow_recent_submissions';
	private const OPT_ENABLED                 = 'pwseo_indexnow_enabled';
	private const OPT_API_KEY                 = 'pwseo_indexnow_api_key';
	private const OPT_PING_ENABLED            = 'pwseo_ping_services_enabled';
	private const COOLDOWN_SECONDS            = 600;

	public function __construct(
		?Language_Provider_Interface $language_provider = null,
		?Url_Lifecycle_Planner $lifecycle_planner = null,
		?IndexNow_Client $indexnow_client = null,
	) {
		unset( $language_provider );
		$this->file_verification = new File_Verification();
		$this->public_route      = new Public_Route( 'pwseo_indexnow_key', array( '1' ) );
		$this->lifecycle_planner = $lifecycle_planner ?? new Url_Lifecycle_Planner();
		$this->indexnow_client   = $indexnow_client ?? new IndexNow_Client();
	}

	public function get_name(): string {
		return __( 'Indexing & Site Verification', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Notify search engines, serve verification files, and control WordPress ping services.', 'presswow-seo' );
	}

	public function register_hooks(): void {
		$this->file_verification->register_hooks();
		$this->public_route->register_renderer( array( $this, 'serve_key_file' ) );

		add_action( 'init', array( $this, 'register_rewrite_rules' ) );
		add_filter( 'pwmlang_excluded_paths', array( $this, 'filter_multilanguage_excluded_paths' ) );
		add_action( 'wp_trash_post', array( $this, 'capture_before_trash' ), 10, 2 );
		add_action( 'pre_post_update', array( $this, 'capture_before_update' ), 10, 2 );
		add_action( 'transition_post_status', array( $this, 'handle_status_transition' ), 10, 3 );
		add_action( 'post_updated', array( $this, 'handle_post_updated' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'handle_before_delete' ), 10, 2 );
		add_filter( 'option_ping_sites', array( $this, 'filter_ping_sites' ) );
	}

	public function filter_ping_sites( mixed $value ): mixed {
		return Settings_Repository::shared()->bool( self::OPT_PING_ENABLED, true ) ? $value : '';
	}

	public function render_settings(): void {
		$api_key = $this->get_api_key();

		Settings_UI::section( __( 'IndexNow', 'presswow-seo' ), false );
		Settings_UI::checkbox(
			self::OPT_ENABLED,
			__( 'Enable IndexNow', 'presswow-seo' ),
			$this->is_enabled(),
			__( 'Automatically notify participating search engines (Bing, Yandex, Naver, Seznam and others) when you publish content or change the URL of published content.', 'presswow-seo' )
		);

		if ( '' !== $api_key ) {
			$key_url = home_url( '/' . $api_key . '.txt' );
			echo '<div class="pwseo-field"><label class="pwseo-field__label">' . esc_html__( 'API Key', 'presswow-seo' ) . '</label><p><code>' . esc_html( $api_key ) . '</code></p><p class="pwseo-field__description">';
			/* translators: %s: URL to the key verification file */
			printf( esc_html__( 'Verification file: %s', 'presswow-seo' ), '<a href="' . esc_url( $key_url ) . '" target="_blank" rel="noopener">' . esc_html( $key_url ) . '</a>' );
			echo '</p></div>';
		}

		$this->file_verification->render_settings();

		Settings_UI::section( __( 'WordPress Ping Services', 'presswow-seo' ) );
		Settings_UI::checkbox(
			self::OPT_PING_ENABLED,
			__( 'Enable WordPress ping services', 'presswow-seo' ),
			Settings_Repository::shared()->bool( self::OPT_PING_ENABLED, true ),
			__( 'When enabled, WordPress notifies blog directories and search services (configured in Settings > Writing) each time you publish a new post.', 'presswow-seo' )
		);
	}

	/** @param array<string, mixed> $post_data POST data. */
	public function save_settings( array $post_data ): void {
		$errors = array();

		Route_Manifest::without_auto_sync(
			function () use ( $post_data, &$errors ): void {
				$settings    = Settings_Repository::shared();
				$was_enabled = $this->is_enabled();
				$enabled     = ! empty( $post_data[ self::OPT_ENABLED ] );
				$settings->update( self::OPT_ENABLED, $enabled ? '1' : '0' );

				if ( $enabled ) {
					$this->get_api_key();
				}
				if ( $was_enabled !== $enabled ) {
					Public_Route::schedule_rewrite_flush();
				}

				$settings->update( self::OPT_PING_ENABLED, ! empty( $post_data[ self::OPT_PING_ENABLED ] ) ? '1' : '0' );
				$errors = $this->file_verification->save_settings( $post_data );
			}
		);

		foreach ( $errors as $code => $message ) {
			add_settings_error( File_Verification::SETTINGS_ERROR_GROUP, $code, $message, 'error' );
		}
	}

	public function register_rewrite_rules(): void {
		$manifest = Route_Manifest::get();
		if ( ! $manifest['indexnow_enabled'] || '' === $manifest['indexnow_key'] ) {
			return;
		}

		add_rewrite_tag( '%pwseo_indexnow_key%', '([01])' );
		add_rewrite_rule( '^' . preg_quote( $manifest['indexnow_key'], '/' ) . '\.txt$', 'index.php?pwseo_indexnow_key=1', 'top' );
	}

	public function serve_key_file(): void {
		if ( ! get_query_var( 'pwseo_indexnow_key' ) ) {
			return;
		}

		$api_key = $this->is_enabled() ? Settings_Repository::shared()->string( self::OPT_API_KEY ) : '';
		if ( '' === $api_key ) {
			status_header( 404 );
			nocache_headers();
			exit;
		}

		header( 'Content-Type: text/plain; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Content-Type-Options: nosniff' );
		echo esc_html( $api_key );
		exit;
	}

	public function capture_before_update( mixed $post_id, mixed $data ): void {
		unset( $data );
		$id = $this->valid_enabled_post_id( $post_id );
		if ( $id > 0 ) {
			$this->capture_published_url( $id );
		}
	}

	public function capture_before_trash( mixed $post_id, mixed $previous_status ): void {
		$id = 'publish' === $previous_status ? $this->valid_enabled_post_id( $post_id ) : 0;
		if ( $id > 0 ) {
			$this->capture_published_url( $id );
		}
	}

	public function handle_status_transition( mixed $new_status, mixed $old_status, mixed $post ): void {
		if ( ! $this->is_enabled() || ! $post instanceof \WP_Post || ! is_string( $new_status ) || ! is_string( $old_status ) || $new_status === $old_status ) {
			return;
		}

		$before_url = $this->before_urls[ $post->ID ] ?? ( 'publish' === $old_status ? (string) get_permalink( $post ) : '' );
		$after_url  = 'publish' === $new_status ? (string) get_permalink( $post ) : '';
		$this->dispatch_records( $post, $this->lifecycle_planner->plan_transition( $new_status, $old_status, $before_url, $after_url ) );
	}

	public function handle_post_updated( mixed $post_id, mixed $post_after, mixed $post_before ): void {
		$id = $this->valid_enabled_post_id( $post_id );
		if ( 0 === $id || ! $post_after instanceof \WP_Post || ! $post_before instanceof \WP_Post ) {
			return;
		}

		$before_url = $this->consume_before_url( $id, $post_before );
		if ( 'publish' === $post_before->post_status && 'publish' === $post_after->post_status ) {
			$this->dispatch_records( $post_after, $this->lifecycle_planner->plan_update( $post_before->post_status, $post_after->post_status, $before_url, (string) get_permalink( $post_after ) ) );
		}
	}

	public function handle_before_delete( mixed $post_id, mixed $post ): void {
		$id = $this->valid_enabled_post_id( $post_id );
		if ( 0 === $id || ! $post instanceof \WP_Post ) {
			return;
		}

		$url = $this->consume_before_url( $id, $post );
		if ( 'publish' === $post->post_status ) {
			$this->dispatch_records( $post, $this->lifecycle_planner->plan_deletion( $post->post_status, $url ) );
		}
	}

	private function valid_enabled_post_id( mixed $post_id ): int {
		return ( $this->is_enabled() && is_numeric( $post_id ) && (int) $post_id > 0 ) ? (int) $post_id : 0;
	}

	private function consume_before_url( int $post_id, \WP_Post $fallback_post ): string {
		$url = $this->before_urls[ $post_id ] ?? ( 'publish' === $fallback_post->post_status ? (string) get_permalink( $fallback_post ) : '' );
		unset( $this->before_urls[ $post_id ] );

		return $url;
	}

	/** @param array<int, array{url: string, event: string}> $records Planned lifecycle records. */
	private function dispatch_records( \WP_Post $post, array $records ): void {
		$api_key = ( array() !== $records && $this->is_enabled() && $this->is_supported_post( $post ) ) ? $this->get_api_key() : '';
		if ( '' === $api_key ) {
			return;
		}

		$now                 = time();
		$pruned              = false;
		$recent_submissions  = $this->get_recent_submissions( $post->ID, $now, $pruned );
		$eligible_records    = array();
		$eligible_signatures = array();

		foreach ( $records as $record ) {
			$url   = trim( $record['url'] );
			$event = trim( $record['event'] );
			if ( '' === $url || '' === $event ) {
				continue;
			}
			$signature = hash( 'sha256', $event . "\0" . $url );
			if ( ! isset( $recent_submissions[ $signature ] ) ) {
				$eligible_records[]                = $record;
				$eligible_signatures[ $signature ] = $now;
			}
		}

		if ( array() === $eligible_records ) {
			if ( $pruned ) {
				$this->store_recent_submissions( $post->ID, $recent_submissions );
			}
			return;
		}

		if ( true !== $this->indexnow_client->submit( wp_list_pluck( $eligible_records, 'url' ), $api_key ) ) {
			return;
		}

		$this->store_recent_submissions( $post->ID, array_merge( $recent_submissions, $eligible_signatures ) );
		update_post_meta( $post->ID, self::META_KEY, wp_slash( gmdate( 'c', $now ) ) );
	}

	private function is_supported_post( \WP_Post $post ): bool {
		$post_type = get_post_type_object( $post->post_type );

		return $post_type instanceof \WP_Post_Type && $post_type->public && ! wp_is_post_revision( $post->ID ) && ! wp_is_post_autosave( $post->ID );
	}

	private function capture_published_url( int $post_id ): void {
		if ( isset( $this->before_urls[ $post_id ] ) ) {
			return;
		}
		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status && $this->is_supported_post( $post ) ) {
			$this->before_urls[ $post_id ] = (string) get_permalink( $post );
		}
	}

	/** @return array<string, int> */
	private function get_recent_submissions( int $post_id, int $now, bool &$pruned ): array {
		$stored = get_post_meta( $post_id, self::RECENT_SUBMISSIONS_META_KEY, true );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$recent = array();
		foreach ( $stored as $signature => $timestamp ) {
			if ( is_string( $signature ) && is_numeric( $timestamp ) && (int) $timestamp > 0 && ( $now - (int) $timestamp ) < self::COOLDOWN_SECONDS ) {
				$recent[ $signature ] = (int) $timestamp;
			}
		}
		$pruned = ( $recent !== $stored );

		return $recent;
	}

	/** @param array<string, int> $submissions */
	private function store_recent_submissions( int $post_id, array $submissions ): void {
		if ( array() === $submissions ) {
			delete_post_meta( $post_id, self::RECENT_SUBMISSIONS_META_KEY );
			return;
		}
		update_post_meta( $post_id, self::RECENT_SUBMISSIONS_META_KEY, wp_slash( $submissions ) );
	}

	/** @return array<int, string> */
	public function filter_multilanguage_excluded_paths( mixed $paths ): array {
		$paths           = is_array( $paths ) ? $paths : array();
		$manifest        = Route_Manifest::get();
		$paths[]         = '/BingSiteAuth.xml';
		$paths[]         = '#^google[a-z0-9]+\.html$#i';
		$google_filename = '' !== $manifest['google_filename'] ? $manifest['google_filename'] : $manifest['google_excluded_filename'];

		if ( '' !== $google_filename ) {
			$paths[] = '/' . ltrim( $google_filename, '/' );
		}
		if ( $manifest['indexnow_enabled'] && '' !== $manifest['indexnow_key'] ) {
			$paths[] = '/' . ltrim( $manifest['indexnow_key'], '/' ) . '.txt';
		}

		return array_values( array_unique( $paths ) );
	}

	private function is_enabled(): bool {
		return Settings_Repository::shared()->bool( self::OPT_ENABLED );
	}

	private function get_api_key(): string {
		$settings = Settings_Repository::shared();
		$key      = $settings->string( self::OPT_API_KEY );
		if ( '' !== $key ) {
			return $key;
		}

		$key = bin2hex( random_bytes( 16 ) );
		$settings->update( self::OPT_API_KEY, $key, null, false );
		Public_Route::schedule_rewrite_flush();

		return $key;
	}
}
