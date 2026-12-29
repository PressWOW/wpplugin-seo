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
use PressWOW\SEO\Options\Settings_Repository;
use PressWOW\SEO\REST\Audience_Generation_Controller;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Providers\Person_Provider;
use PressWOW\SEO\Schema\Providers\WebPage_Provider;
use PressWOW\SEO\Services\Audience_Generation_Run_Manager;
use PressWOW\SEO\Services\Audience_Manager;
use PressWOW\SEO\Services\Indexability_Policy;
use PressWOW\SEO\Services\Route_Manifest;
use PressWOW\SEO\Services\Title_Resolver;

/**
 * Plugin singleton class.
 */
final class Plugin {

	private static ?Plugin $instance = null;

	/** @var array<string, object> */
	private array $services = array();

	private bool $initialized             = false;
	private bool $frontend_hooks_attached = false;

	public static function instance(): self {
		self::$instance ??= new self();

		return self::$instance;
	}

	private function __construct() {}

	private function __clone() {}

	public function init(): void {
		if ( $this->initialized ) {
			return;
		}

		$this->initialized = true;

		$this->init_shared_services();
		$this->register_shared_hooks();
		$this->register_deferred_hooks();

		if ( is_admin() ) {
			$this->register_admin_ajax_hooks();

			if ( ! wp_doing_ajax() ) {
				$this->register_admin_hooks();
			}
		}
	}

	private function init_shared_services(): void {
		$settings          = Settings_Repository::shared();
		$language_provider = ( new Language_Detector() )->detect();
		$policy            = new Indexability_Policy( $settings );
		$title_resolver    = new Title_Resolver( $language_provider );
		$graph_collector   = new Graph_Collector( $language_provider );
		$feature_manager   = new Feature_Manager();

		$this->services = array(
			'settings_repository'   => $settings,
			'language_provider'     => $language_provider,
			'indexability_policy'   => $policy,
			'title_resolver'        => $title_resolver,
			'graph_collector'       => $graph_collector,
			'feature_manager'       => $feature_manager,
			'feature_loader'        => new Feature_Loader( $feature_manager, $language_provider, $title_resolver, $graph_collector, $policy ),
			'person_profile_fields' => new Person_Profile_Fields(),
			'ai_placeholders'       => new AI_Placeholders( $title_resolver ),
			'abilities'             => new Abilities_Registrar( $settings, $title_resolver, $policy ),
			'entity_dataviews'      => new Entity_DataViews( $feature_manager ),
		);
	}

	private function register_shared_hooks(): void {
		Route_Manifest::register_hooks();

		foreach ( array( 'feature_loader', 'ai_placeholders', 'person_profile_fields', 'abilities', 'entity_dataviews' ) as $name ) {
			$this->services[ $name ]->register_hooks();
		}
	}

	private function register_admin_ajax_hooks(): void {
		add_action( 'wp_ajax_pwseo_audit_init', fn () => $this->dispatch_runner( 'audit_runner', 'handle_audit_init' ) );
		add_action( 'wp_ajax_pwseo_audit_run', fn () => $this->dispatch_runner( 'audit_runner', 'handle_audit_run' ) );
		add_action( 'wp_ajax_pwseo_feed_audit_init', fn () => $this->dispatch_runner( 'feed_audit_runner', 'handle_audit_init' ) );
		add_action( 'wp_ajax_pwseo_feed_audit_run', fn () => $this->dispatch_runner( 'feed_audit_runner', 'handle_audit_run' ) );
	}

	private function register_admin_hooks(): void {
		foreach ( array( 'settings_page', 'locations_page', 'audiences_page', 'post_row_actions', 'audit_page', 'feed_audit_page', 'bulk_edit_ai' ) as $name ) {
			$service = $this->get_service( $name );
			if ( null !== $service && method_exists( $service, 'register_hooks' ) ) {
				$service->register_hooks();
			}
		}
	}

	private function dispatch_runner( string $service_name, string $method ): void {
		$runner = $this->get_service( $service_name );
		if ( null !== $runner && method_exists( $runner, $method ) ) {
			$runner->$method();
		}
	}

	private function register_deferred_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_rest_hooks' ), 5 );

		if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			add_action( 'wp', array( $this, 'register_frontend_hooks' ), 0 );
		}
	}

	public function register_rest_hooks(): void {
		$controller = $this->get_service( 'audience_generation_controller' );
		if ( $controller instanceof Audience_Generation_Controller ) {
			$controller->register_routes();
		}
	}

	public function register_frontend_hooks(): void {
		if ( $this->frontend_hooks_attached ) {
			return;
		}
		$this->frontend_hooks_attached = true;

		$collector = $this->services['graph_collector'] ?? null;
		$language  = $this->services['language_provider'] ?? null;
		if ( ! $collector instanceof Graph_Collector || ! $language instanceof Contracts\Language_Provider_Interface ) {
			return;
		}

		$collector->register_provider( new Person_Provider(), 20 );
		$collector->register_provider( new WebPage_Provider( $language ), 30 );
		$collector->register_hooks();
	}

	/**
	 * Lazily compose and return a service without registering its hooks.
	 */
	public function get_service( string $name ): ?object {
		if ( isset( $this->services[ $name ] ) ) {
			return $this->services[ $name ];
		}

		$service = match ( $name ) {
			'settings_page' => isset( $this->services['feature_loader'] ) && $this->services['feature_loader'] instanceof Feature_Loader
			? new Settings_Page( $this->services['feature_loader'] )
			: null,
			'locations_page' => new Locations_Page(),
			'audience_manager' => new Audience_Manager(),
			'audiences_page' => new Audiences_Page( $this->require_audience_manager() ),
			'post_row_actions' => new Post_Row_Actions(),
			'bulk_edit_ai' => new Bulk_Edit_AI(),
			'audit_runner' => new Audit_Runner(
				isset( $this->services['language_provider'] ) && $this->services['language_provider'] instanceof Contracts\Language_Provider_Interface
					? $this->services['language_provider']
					: null
			),
			'audit_page' => isset( $this->services['language_provider'] ) && $this->services['language_provider'] instanceof Contracts\Language_Provider_Interface
			? new Audit_Page( new Url_Discovery( $this->services['language_provider'] ) )
			: null,
			'feed_audit_runner' => new Feed_Audit_Runner(),
			'feed_audit_page' => new Feed_Audit_Page(),
			'audience_generation_run_manager' => new Audience_Generation_Run_Manager( $this->require_audience_manager() ),
			'audience_generation_controller' => new Audience_Generation_Controller( $this->require_run_manager() ),
			default => null,
		};

		if ( null !== $service ) {
			$this->services[ $name ] = $service;
		}

		return $service;
	}

	private function require_audience_manager(): Audience_Manager {
		$manager = $this->get_service( 'audience_manager' );
		assert( $manager instanceof Audience_Manager );

		return $manager;
	}

	private function require_run_manager(): Audience_Generation_Run_Manager {
		$manager = $this->get_service( 'audience_generation_run_manager' );
		assert( $manager instanceof Audience_Generation_Run_Manager );

		return $manager;
	}
}
