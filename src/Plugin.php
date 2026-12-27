<?php
/**
 * Main plugin orchestrator.
 *
 * @package PressWOW\SEO
 */

declare( strict_types=1 );

namespace PressWOW\SEO;

use PressWOW\SEO\Abilities\Abilities_Registrar;
use PressWOW\SEO\Admin\Audiences_Page;
use PressWOW\SEO\Admin\Bulk_Edit_AI;
use PressWOW\SEO\Admin\Entity_DataViews;
use PressWOW\SEO\Admin\Feature_Manager;
use PressWOW\SEO\Admin\Locations_Page;
use PressWOW\SEO\Admin\Person_Profile_Fields;
use PressWOW\SEO\Admin\Post_Row_Actions;
use PressWOW\SEO\Admin\Settings_Page;
use PressWOW\SEO\Audit\Audit_Page;
use PressWOW\SEO\Audit\Audit_Runner;
use PressWOW\SEO\Audit\Url_Discovery;
use PressWOW\SEO\Feed_Audit\Feed_Audit_Page;
use PressWOW\SEO\Feed_Audit\Feed_Audit_Runner;
use PressWOW\SEO\Features\Feature_Loader;
use PressWOW\SEO\Integrations\AI_Placeholders;
use PressWOW\SEO\Language\Language_Detector;
use PressWOW\SEO\REST\Audience_Generation_Controller;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Services\Audience_Generation_Run_Manager;
use PressWOW\SEO\Services\Audience_Manager;
use PressWOW\SEO\Services\Indexability_Policy;
use PressWOW\SEO\Services\Route_Manifest;
use PressWOW\SEO\Services\Title_Resolver;
use PressWOW\SEO\Options\Settings_Autoload_Migration;
use PressWOW\SEO\Options\Settings_Repository;

/**
 * Plugin singleton class.
 */
final class Plugin {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Services container.
	 *
	 * @var array<string, object>
	 */
	private array $services = array();

	/**
	 * Whether init() has already run for this instance.
	 *
	 * @var bool
	 */
	private bool $initialized = false;

	/**
	 * Get plugin instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor for singleton.
	 */
	private function __construct() {}

	/**
	 * Prevent cloning.
	 *
	 * @return void
	 */
	private function __clone() {}

	/**
	 * Initialize the plugin.
	 *
	 * @return void
	 */
	public function init(): void {
		if ( $this->initialized ) {
			return;
		}

		$this->initialized = true;

		$this->init_shared_services();
		$this->register_shared_hooks();
		$this->register_deferred_audiences();

		if ( is_admin() ) {
			$this->register_admin_ajax_hooks();

			if ( ! wp_doing_ajax() ) {
				$this->init_admin_services();
				$this->register_admin_hooks();
			}
		}
	}

	/**
	 * Initialize services with manual dependency injection.
	 *
	 * @return void
	 */
	private function init_shared_services(): void {
		$this->services['settings_repository'] = Settings_Repository::shared();
		// Language detection.
		$detector          = new Language_Detector();
		$language_provider = $detector->detect();

		$this->services['language_provider'] = $language_provider;

		// Shared services.
		$this->services['indexability_policy'] = new Indexability_Policy( $this->services['settings_repository'] );
		$this->services['title_resolver']      = new Title_Resolver( $language_provider );
		// Unified JSON-LD @graph collector. Providers register themselves during
		// feature loading; core (non-feature) providers are registered below.
		$this->services['graph_collector'] = new Graph_Collector( $language_provider );

		// Feature loading.
		$this->services['feature_manager'] = new Feature_Manager();
		$this->services['feature_loader']  = new Feature_Loader(
			$this->services['feature_manager'],
			$language_provider,
			$this->services['title_resolver'],
			$this->services['graph_collector'],
			$this->services['indexability_policy']
		);

		$this->services['person_profile_fields'] = new Person_Profile_Fields();
		$this->services['ai_placeholders']       = new AI_Placeholders( $this->services['title_resolver'] );
		$this->services['abilities']             = new Abilities_Registrar(
			$this->services['settings_repository'],
			$this->services['title_resolver'],
			$this->services['indexability_policy']
		);
		$this->services['entity_dataviews']      = new Entity_DataViews(
			$this->services['feature_manager']
		);
	}

	/** Compose the audience store once for administrator and REST consumers. */
	private function init_audience_services(): void {
		$this->services['audience_manager'] ??= new Audience_Manager();
	}

	/** Compose administrator pages without eagerly instantiating AJAX audit runners. */
	private function init_admin_services(): void {
		$this->services['settings_migration'] ??= new Settings_Autoload_Migration();
		$this->init_audience_services();
		$this->services['settings_page']    ??= new Settings_Page( $this->services['feature_loader'] );
		$this->services['locations_page']   ??= new Locations_Page();
		$this->services['audiences_page']   ??= new Audiences_Page( $this->services['audience_manager'] );
		$this->services['post_row_actions'] ??= new Post_Row_Actions();
		$this->services['bulk_edit_ai']     ??= new Bulk_Edit_AI();
		$this->services['audit_page']       ??= new Audit_Page( new Url_Discovery( $this->services['language_provider'] ) );
		$this->services['feed_audit_page']  ??= new Feed_Audit_Page();
	}

	/** Compose the audience-generation REST graph only for REST dispatch. */
	private function init_rest_services(): void {
		if ( isset( $this->services['audience_generation_controller'] ) ) {
			return;
		}

		$this->init_audience_services();
		$this->services['audience_generation_run_manager'] = new Audience_Generation_Run_Manager(
			$this->services['audience_manager']
		);
		$this->services['audience_generation_controller']  = new Audience_Generation_Controller(
			$this->services['audience_generation_run_manager']
		);
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	private function register_shared_hooks(): void {
		Route_Manifest::register_hooks();

		// Feature loader runs on both admin and frontend.
		$this->services['feature_loader']->register_hooks();
		$this->services['ai_placeholders']->register_hooks();
		$this->register_core_graph_providers();

		// Person profile fields: registers user-meta on init (REST) and the
		// user-edit screen UI (which only fires in admin).
		$this->services['person_profile_fields']->register_hooks();
		$this->services['abilities']->register_hooks();
		$this->services['entity_dataviews']->register_hooks();
	}

	/** Register lazy AJAX proxies so audit graphs load only during audit AJAX requests. */
	private function register_admin_ajax_hooks(): void {
		add_action( 'wp_ajax_pwseo_audit_init', array( $this, 'handle_audit_init_ajax' ) );
		add_action( 'wp_ajax_pwseo_audit_run', array( $this, 'handle_audit_run_ajax' ) );
		add_action( 'wp_ajax_pwseo_feed_audit_init', array( $this, 'handle_feed_audit_init_ajax' ) );
		add_action( 'wp_ajax_pwseo_feed_audit_run', array( $this, 'handle_feed_audit_run_ajax' ) );
	}

	/** Register administrator pages. */
	private function register_admin_hooks(): void {
		$this->services['settings_migration']->register_hooks();
		$this->services['settings_page']->register_hooks();
		$this->services['locations_page']->register_hooks();
		$this->services['audiences_page']->register_hooks();
		$this->services['post_row_actions']->register_hooks();
		$this->services['audit_page']->register_hooks();
		$this->services['feed_audit_page']->register_hooks();
		$this->services['bulk_edit_ai']->register_hooks();
	}

	/** Lazily dispatch the site audit initialization AJAX handler. */
	public function handle_audit_init_ajax(): void {
		$runner = $this->get_service( 'audit_runner' );
		if ( $runner instanceof Audit_Runner ) {
			$runner->handle_audit_init();
		}
	}

	/** Lazily dispatch the site audit check execution AJAX handler. */
	public function handle_audit_run_ajax(): void {
		$runner = $this->get_service( 'audit_runner' );
		if ( $runner instanceof Audit_Runner ) {
			$runner->handle_audit_run();
		}
	}

	/** Lazily dispatch the feed audit initialization AJAX handler. */
	public function handle_feed_audit_init_ajax(): void {
		$runner = $this->get_service( 'feed_audit_runner' );
		if ( $runner instanceof Feed_Audit_Runner ) {
			$runner->handle_audit_init();
		}
	}

	/** Lazily dispatch the feed audit check execution AJAX handler. */
	public function handle_feed_audit_run_ajax(): void {
		$runner = $this->get_service( 'feed_audit_runner' );
		if ( $runner instanceof Feed_Audit_Runner ) {
			$runner->handle_audit_run();
		}
	}

	/** Register lazy REST and frontend audience entry points. */
	private function register_deferred_audiences(): void {
		add_action( 'rest_api_init', array( $this, 'register_rest_hooks' ), 5 );

		if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			add_action( 'wp', array( $this, 'register_frontend_hooks' ), 0 );
		}
	}

	/** Compose REST services before the controller registers routes. */
	public function register_rest_hooks(): void {
		$this->init_rest_services();
		$this->services['audience_generation_controller']->register_hooks();
	}

	/** Register graph output only after a frontend query is resolved. */
	public function register_frontend_hooks(): void {
		$this->services['graph_collector']->register_hooks();
	}

	/**
	 * Register core (non-feature) graph node providers.
	 *
	 * Feature providers self-register during feature loading; the page-level
	 * WebPage and Person providers are wired here because they are not features.
	 *
	 * @return void
	 */
	private function register_core_graph_providers(): void {
		$collector = $this->services['graph_collector'];

		// Person nodes (author / profile subject / site person): priority 20.
		$collector->register_provider(
			new \PressWOW\SEO\Schema\Providers\Person_Provider(),
			20
		);

		// WebPage / CollectionPage / ProfilePage for the current page: priority 30.
		$collector->register_provider(
			new \PressWOW\SEO\Schema\Providers\WebPage_Provider( $this->services['language_provider'] ),
			30
		);
	}

	/**
	 * Get a service from the container, lazily composing only the requested entry without registering hooks.
	 *
	 * @param string $name Service name.
	 * @return object|null
	 */
	public function get_service( string $name ): ?object {
		if ( isset( $this->services[ $name ] ) ) {
			return $this->services[ $name ];
		}

		switch ( $name ) {
			case 'settings_migration':
				$this->services['settings_migration'] = new Settings_Autoload_Migration();
				break;
			case 'settings_page':
				if ( isset( $this->services['feature_loader'] ) ) {
					$this->services['settings_page'] = new Settings_Page( $this->services['feature_loader'] );
				}
				break;
			case 'locations_page':
				$this->services['locations_page'] = new Locations_Page();
				break;
			case 'audiences_page':
				$this->init_audience_services();
				$this->services['audiences_page'] = new Audiences_Page( $this->services['audience_manager'] );
				break;
			case 'post_row_actions':
				$this->services['post_row_actions'] = new Post_Row_Actions();
				break;
			case 'bulk_edit_ai':
				$this->services['bulk_edit_ai'] = new Bulk_Edit_AI();
				break;
			case 'audit_runner':
				$this->services['audit_runner'] = new Audit_Runner( $this->services['language_provider'] ?? null );
				break;
			case 'audit_page':
				if ( isset( $this->services['language_provider'] ) ) {
					$this->services['audit_page'] = new Audit_Page( new Url_Discovery( $this->services['language_provider'] ) );
				}
				break;
			case 'feed_audit_runner':
				$this->services['feed_audit_runner'] = new Feed_Audit_Runner();
				break;
			case 'feed_audit_page':
				$this->services['feed_audit_page'] = new Feed_Audit_Page();
				break;
			case 'audience_manager':
				$this->init_audience_services();
				break;
			case 'audience_generation_run_manager':
			case 'audience_generation_controller':
				$this->init_rest_services();
				break;
		}

		return $this->services[ $name ] ?? null;
	}
}
