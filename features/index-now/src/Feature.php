<?php
/**
 * IndexNow feature.
 *
 * Notifies search engines via the IndexNow protocol when public URLs are
 * published, updated, moved, or removed. Also provides a toggle for WordPress
 * built-in ping services.
 *
 * @package PressWOW\SEO\Features\IndexNow
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\IndexNow;

use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Services\Public_Route;
use PressWOW\SEO\Services\Route_Manifest;

/**
 * IndexNow feature implementation.
 */
class Feature implements Feature_Interface, Settings_Feature_Interface {
	/**
	 * Shared public-route delivery policy for the IndexNow key file.
	 */
	private Public_Route $public_route;

	/**
	 * Provider file-verification component.
	 */
	private File_Verification $file_verification;

	/**
	 * Lifecycle semantics independent of WordPress hooks.
	 */
	private Url_Lifecycle_Planner $lifecycle_planner;

	/**
	 * IndexNow batch transport.
	 */
	private IndexNow_Client $indexnow_client;

	/**
	 * Published permalinks captured before WordPress updates the posts table.
	 *
	 * @var array<int, string>
	 */
	private array $before_urls = array();

	/**
	 * Meta key storing the last IndexNow ping timestamp (ISO 8601).
	 */
	private const META_KEY = '_pwseo_indexnow_last_ping';

	/**
	 * Meta map of recent event-and-URL submission signatures.
	 */
	private const RECENT_SUBMISSIONS_META_KEY = '_pwseo_indexnow_recent_submissions';

	/**
	 * Option key for the IndexNow enabled toggle.
	 */
	private const OPT_ENABLED = 'pwseo_indexnow_enabled';

	/**
	 * Option key for the auto-generated API key.
	 */
	private const OPT_API_KEY = 'pwseo_indexnow_api_key';

	/**
	 * Option key for the ping services enabled toggle.
	 */
	private const OPT_PING_ENABLED = 'pwseo_ping_services_enabled';

	/**
	 * Minimum seconds between identical event-and-URL submissions.
	 */
	private const COOLDOWN_SECONDS = 600; // 10 minutes.

	/**
	 * Constructor.
	 *
	 * The language provider keeps this feature compatible with the shared
	 * feature loader. File verification is language-independent.
	 *
	 * @param Language_Provider_Interface|null $language_provider Shared language provider.
	 * @param Url_Lifecycle_Planner|null        $lifecycle_planner Lifecycle planner override for tests.
	 * @param IndexNow_Client|null              $indexnow_client   Batch client override for tests.
	 */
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

	// -------------------------------------------------------------------------
	// Feature_Interface
	// -------------------------------------------------------------------------

	/**
	 * Get feature name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Indexing & Site Verification', 'presswow-seo' );
	}

	/**
	 * Get a beginner-friendly description for the settings page.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Notify search engines, serve verification files, and control WordPress ping services.', 'presswow-seo' );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		$this->file_verification->register_hooks();

		// Serve the API key verification file dynamically.
		add_action( 'init', array( $this, 'register_rewrite_rules' ) );
		$this->public_route->register_renderer( array( $this, 'serve_key_file' ) );
		add_filter( 'pwmlang_excluded_paths', array( $this, 'filter_multilanguage_excluded_paths' ) );

		// Capture before-state, then plan and submit the complete URL lifecycle.
		add_action( 'wp_trash_post', array( $this, 'capture_before_trash' ), 10, 2 );
		add_action( 'pre_post_update', array( $this, 'capture_before_update' ), 10, 2 );
		add_action( 'transition_post_status', array( $this, 'handle_status_transition' ), 10, 3 );
		add_action( 'post_updated', array( $this, 'handle_post_updated' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'handle_before_delete' ), 10, 2 );

		// Suppress WP ping services lazily when ping_sites is read.
		add_filter( 'option_ping_sites', array( $this, 'filter_ping_sites' ) );
	}

	/**
	 * Suppress WordPress ping services when disabled without querying settings on boot.
	 *
	 * @param mixed $value Stored ping_sites option value.
	 * @return mixed
	 */
	public function filter_ping_sites( mixed $value ): mixed {
		return $this->is_ping_services_enabled() ? $value : '';
	}

	/**
	 * Render the settings form content.
	 *
	 * @return void
	 */
	public function render_settings(): void {
		$enabled      = $this->is_enabled();
		$api_key      = $this->get_api_key();
		$ping_enabled = $this->is_ping_services_enabled();

		$this->render_indexnow_section( $enabled, $api_key );
		$this->file_verification->render_settings();
		$this->render_ping_services_section( $ping_enabled );
	}

	/**
	 * Save settings from POST data.
	 *
	 * @param array<string, mixed> $post_data POST data.
	 * @return void
	 */
	public function save_settings( array $post_data ): void {
		$was_enabled = $this->is_enabled();
		$enabled     = ! empty( $post_data[ self::OPT_ENABLED ] );
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( self::OPT_ENABLED, $enabled );

		if ( $enabled ) {
			$this->get_api_key();
		}

		if ( $was_enabled !== $enabled ) {
			Public_Route::schedule_rewrite_flush();
		}

		$ping_enabled = ! empty( $post_data[ self::OPT_PING_ENABLED ] );
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( self::OPT_PING_ENABLED, $ping_enabled );

		foreach ( $this->file_verification->save_settings( $post_data ) as $code => $message ) {
			add_settings_error( File_Verification::SETTINGS_ERROR_GROUP, $code, $message, 'error' );
		}

		Route_Manifest::sync();
	}

	// -------------------------------------------------------------------------
	// Rewrite Rules & Key File
	// -------------------------------------------------------------------------

	/**
	 * Register the rewrite rule for the IndexNow key verification file.
	 *
	 * The rule is only added when IndexNow is enabled AND an API key exists.
	 *
	 * @return void
	 */
	public function register_rewrite_rules(): void {
		$manifest = Route_Manifest::get();

		if ( ! $manifest['indexnow_enabled'] || '' === $manifest['indexnow_key'] ) {
			return;
		}

		$api_key = $manifest['indexnow_key'];

		add_rewrite_tag( '%pwseo_indexnow_key%', '([01])' );
		add_rewrite_rule(
			'^' . preg_quote( $api_key, '/' ) . '\.txt$',
			'index.php?pwseo_indexnow_key=1',
			'top'
		);
	}

	/**
	 * Serve the IndexNow API key verification file.
	 *
	 * Responds to /{api-key}.txt with the key as plain text.
	 *
	 * @return void
	 */
	public function serve_key_file(): void {
		if ( ! get_query_var( 'pwseo_indexnow_key' ) ) {
			return;
		}

		$api_key = $this->get_api_key();

		if ( '' === $api_key ) {
			status_header( 404 );
			exit;
		}

		header( 'Content-Type: text/plain; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );

		echo esc_html( $api_key );
		exit;
	}

	// -------------------------------------------------------------------------
	// Post Status & Update Hooks
	// -------------------------------------------------------------------------

	/**
	 * Capture the published permalink before WordPress changes the posts table.
	 *
	 * @param mixed $post_id Post ID being updated.
	 * @param mixed $data    Prepared post data.
	 * @return void
	 */
	public function capture_before_update( mixed $post_id, mixed $data ): void {
		unset( $data );
		if ( is_numeric( $post_id ) && (int) $post_id > 0 ) {
			$this->capture_published_url( (int) $post_id );
		}
	}

	/**
	 * Capture the original permalink before WordPress adds its trash suffix.
	 *
	 * WordPress changes the stored slug before `pre_post_update` runs during a
	 * trash operation, so the earlier trash hook owns this special snapshot.
	 *
	 * @param mixed $post_id         Post ID being trashed.
	 * @param mixed $previous_status Status before trashing.
	 * @return void
	 */
	public function capture_before_trash( mixed $post_id, mixed $previous_status ): void {
		if ( 'publish' !== $previous_status || ! is_numeric( $post_id ) || (int) $post_id <= 0 ) {
			return;
		}

		$this->capture_published_url( (int) $post_id );
	}

	/**
	 * Plan publication and removal events from a status transition.
	 *
	 * @param mixed $new_status New post status.
	 * @param mixed $old_status Old post status.
	 * @param mixed $post       Post object.
	 * @return void
	 */
	public function handle_status_transition( mixed $new_status, mixed $old_status, mixed $post ): void {
		if ( ! $post instanceof \WP_Post || ! is_string( $new_status ) || ! is_string( $old_status ) ) {
			return;
		}

		$before_url = $this->before_urls[ $post->ID ] ?? ( 'publish' === $old_status ? (string) get_permalink( $post ) : '' );
		$after_url  = 'publish' === $new_status ? (string) get_permalink( $post ) : '';
		$records    = $this->lifecycle_planner->plan_transition( $new_status, $old_status, $before_url, $after_url );

		$this->dispatch_records( $post, $records );
	}

	/**
	 * Plan published updates and permalink moves after WordPress saves the post.
	 *
	 * @param mixed $post_id     Post ID.
	 * @param mixed $post_after  Post object after update.
	 * @param mixed $post_before Post object before update.
	 * @return void
	 */
	public function handle_post_updated( mixed $post_id, mixed $post_after, mixed $post_before ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $post_id <= 0 || ! $post_after instanceof \WP_Post || ! $post_before instanceof \WP_Post ) {
			return;
		}

		$before_url = $this->before_urls[ $post_id ] ?? ( 'publish' === $post_before->post_status ? (string) get_permalink( $post_before ) : '' );
		$after_url  = 'publish' === $post_after->post_status ? (string) get_permalink( $post_after ) : '';
		$records    = $this->lifecycle_planner->plan_update(
			$post_before->post_status,
			$post_after->post_status,
			$before_url,
			$after_url
		);

		unset( $this->before_urls[ $post_id ] );
		$this->dispatch_records( $post_after, $records );
	}

	/**
	 * Plan direct deletion while the published post and permalink still exist.
	 *
	 * @param mixed $post_id Post ID being deleted.
	 * @param mixed $post    Post object before deletion.
	 * @return void
	 */
	public function handle_before_delete( mixed $post_id, mixed $post ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $post_id <= 0 || ! $post instanceof \WP_Post ) {
			return;
		}
		$url     = $this->before_urls[ $post_id ] ?? (string) get_permalink( $post );
		$records = $this->lifecycle_planner->plan_deletion( $post->post_status, $url );

		unset( $this->before_urls[ $post_id ] );
		$this->dispatch_records( $post, $records );
	}

	// -------------------------------------------------------------------------
	// Ping Logic
	// -------------------------------------------------------------------------

	/**
	 * Submit eligible lifecycle records and record exact event-and-URL cooldowns.
	 *
	 * @param \WP_Post                                            $post    Related post.
	 * @param array<int, array{url: string, event: string}> $records Planned lifecycle records.
	 * @return void
	 */
	private function dispatch_records( \WP_Post $post, array $records ): void {
		if ( array() === $records || ! $this->is_enabled() || ! $this->is_supported_post( $post ) ) {
			return;
		}

		$api_key = $this->get_api_key();
		if ( '' === $api_key ) {
			return;
		}

		$now                 = time();
		$recent_submissions  = $this->get_recent_submissions( $post->ID, $now );
		$eligible_records    = array();
		$eligible_signatures = array();

		foreach ( $records as $record ) {
			$url   = trim( $record['url'] );
			$event = trim( $record['event'] );
			if ( '' === $url || '' === $event ) {
				continue;
			}

			$signature = hash( 'sha256', $event . "\0" . $url );
			if ( isset( $recent_submissions[ $signature ] ) ) {
				continue;
			}

			$eligible_records[]                = $record;
			$eligible_signatures[ $signature ] = $now;
		}

		if ( array() === $eligible_records ) {
			return;
		}

		$result = $this->indexnow_client->submit( wp_list_pluck( $eligible_records, 'url' ), $api_key );
		if ( true !== $result ) {
			return;
		}

		$this->store_recent_submissions( $post->ID, array_merge( $recent_submissions, $eligible_signatures ) );
		update_post_meta( $post->ID, self::META_KEY, wp_slash( gmdate( 'c', $now ) ) );
	}

	/**
	 * Check whether a post belongs to a public type and is not generated content.
	 *
	 * @param \WP_Post $post Post object.
	 * @return bool
	 */
	private function is_supported_post( \WP_Post $post ): bool {
		$post_type = get_post_type_object( $post->post_type );

		return $post_type instanceof \WP_Post_Type
		&& $post_type->public
		&& ! wp_is_post_revision( $post->ID )
		&& ! wp_is_post_autosave( $post->ID );
	}

	/**
	 * Store the current permalink when the object is a supported published post.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function capture_published_url( int $post_id ): void {
		if ( isset( $this->before_urls[ $post_id ] ) ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || ! $this->is_supported_post( $post ) ) {
			return;
		}

		$this->before_urls[ $post_id ] = (string) get_permalink( $post );
	}

	/**
	 * Read and prune recent submission signatures.
	 *
	 * @param int $post_id Post ID.
	 * @param int $now     Current Unix timestamp.
	 * @return array<string, int> Active signature timestamps.
	 */
	private function get_recent_submissions( int $post_id, int $now ): array {
		$stored = get_post_meta( $post_id, self::RECENT_SUBMISSIONS_META_KEY, true );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$recent = array();
		foreach ( $stored as $signature => $timestamp ) {
			if ( ! is_string( $signature ) || ! is_numeric( $timestamp ) ) {
				continue;
			}

			$timestamp = (int) $timestamp;
			if ( 0 < $timestamp && ( $now - $timestamp ) < self::COOLDOWN_SECONDS ) {
				$recent[ $signature ] = $timestamp;
			}
		}

		if ( $recent !== $stored ) {
			$this->store_recent_submissions( $post_id, $recent );
		}

		return $recent;
	}

	/**
	 * Persist or remove the recent submission map.
	 *
	 * @param int                $post_id     Post ID.
	 * @param array<string, int> $submissions Signature timestamps.
	 * @return void
	 */
	private function store_recent_submissions( int $post_id, array $submissions ): void {
		if ( array() === $submissions ) {
			delete_post_meta( $post_id, self::RECENT_SUBMISSIONS_META_KEY );
			return;
		}

		update_post_meta( $post_id, self::RECENT_SUBMISSIONS_META_KEY, wp_slash( $submissions ) );
	}

	// -------------------------------------------------------------------------
	// Settings Rendering
	// -------------------------------------------------------------------------

	/**
	 * Render the IndexNow settings section.
	 *
	 * @param bool   $enabled Whether IndexNow is enabled.
	 * @param string $api_key The auto-generated API key.
	 * @return void
	 */
	private function render_indexnow_section( bool $enabled, string $api_key ): void {
		$key_url = '' !== $api_key
		? home_url( '/' . $api_key . '.txt' )
		: '';
		?>
		<div class="pwseo-section-heading">
		<?php esc_html_e( 'IndexNow', 'presswow-seo' ); ?>
		</div>

		<div class="pwseo-field">
			<div class="pwseo-field__checkbox-group">
				<label>
					<input
						type="checkbox"
						name="<?php echo esc_attr( self::OPT_ENABLED ); ?>"
						value="1"
		<?php checked( $enabled ); ?>
					>
		<?php esc_html_e( 'Enable IndexNow', 'presswow-seo' ); ?>
				</label>
			</div>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Automatically notify participating search engines (Bing, Yandex, Naver, Seznam and others) when you publish content or change the URL of published content.', 'presswow-seo' ); ?>
			</p>
		</div>

		<?php if ( '' !== $api_key ) : ?>
			<div class="pwseo-field">
				<label class="pwseo-field__label">
			<?php esc_html_e( 'API Key', 'presswow-seo' ); ?>
				</label>
				<p>
					<code><?php echo esc_html( $api_key ); ?></code>
				</p>
				<p class="pwseo-field__description">
			<?php
			printf(
						/* translators: %s: URL to the key verification file */
				esc_html__( 'Verification file: %s', 'presswow-seo' ),
				'<a href="' . esc_url( $key_url ) . '" target="_blank" rel="noopener">' . esc_html( $key_url ) . '</a>'
			);
			?>
				</p>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render the WP Ping Services settings section.
	 *
	 * @param bool $enabled Whether ping services are enabled.
	 * @return void
	 */
	private function render_ping_services_section( bool $enabled ): void {
		?>
		<hr class="pwseo-divider">

		<div class="pwseo-section-heading">
		<?php esc_html_e( 'WordPress Ping Services', 'presswow-seo' ); ?>
		</div>

		<div class="pwseo-field">
			<div class="pwseo-field__checkbox-group">
				<label>
					<input
						type="checkbox"
						name="<?php echo esc_attr( self::OPT_PING_ENABLED ); ?>"
						value="1"
		<?php checked( $enabled ); ?>
					>
		<?php esc_html_e( 'Enable WordPress ping services', 'presswow-seo' ); ?>
				</label>
			</div>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'When enabled, WordPress notifies blog directories and search services (configured in Settings > Writing) each time you publish a new post.', 'presswow-seo' ); ?>
			</p>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Register root verification and IndexNow paths excluded from language-folder routing.
	 *
	 * @param mixed $paths Existing excluded paths and patterns.
	 * @return array<int, string>
	 */
	public function filter_multilanguage_excluded_paths( mixed $paths ): array {
		$paths   = is_array( $paths ) ? $paths : array();
		$paths[] = '/BingSiteAuth.xml';
		$paths[] = '#^google[a-z0-9]+\.html$#i';

		$settings        = \PressWOW\SEO\Options\Settings_Repository::shared();
		$google_filename = $settings->string( 'pwseo_google_verification_filename' );
		if ( '' !== $google_filename ) {
			$paths[] = '/' . ltrim( $google_filename, '/' );
		}

		if ( $this->is_enabled() ) {
			$api_key = $settings->string( self::OPT_API_KEY );
			if ( '' !== $api_key ) {
				$paths[] = '/' . ltrim( $api_key, '/' ) . '.txt';
			}
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Whether IndexNow is enabled.
	 *
	 * @return bool
	 */
	private function is_enabled(): bool {
		return \PressWOW\SEO\Options\Settings_Repository::shared()->bool( self::OPT_ENABLED );
	}

	/**
	 * Whether WP ping services are enabled.
	 *
	 * Defaults to true so that existing WP behavior is preserved until
	 * the user explicitly disables it.
	 *
	 * @return bool
	 */
	private function is_ping_services_enabled(): bool {
		return \PressWOW\SEO\Options\Settings_Repository::shared()->bool( self::OPT_PING_ENABLED, true );
	}

	/**
	 * Get the IndexNow API key, generating one on first access.
	 *
	 * @return string The API key (8-128 hex chars, lowercase + digits + dashes).
	 */
	private function get_api_key(): string {
		$key = \PressWOW\SEO\Options\Settings_Repository::shared()->string( self::OPT_API_KEY );

		if ( '' !== $key ) {
			return $key;
		}

		// Generate a 32-character hex key.
		$key = bin2hex( random_bytes( 16 ) );

		\PressWOW\SEO\Options\Settings_Repository::shared()->update( self::OPT_API_KEY, $key, null, false );

		// Schedule a rewrite flush so the key file endpoint is registered.
		Public_Route::schedule_rewrite_flush();

		return $key;
	}
}
