<?php
/**
 * Feature loader.
 *
 * Loads and initializes always-active SEO features.
 *
 * @package PressWOW\SEO\Features
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features;

use PressWOW\SEO\Admin\Feature_Manager;
use PressWOW\SEO\Contracts\Admin_Feature_Interface;
use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Services\Title_Resolver;
use PressWOW\SEO\Services\Indexability_Policy;

/**
 * Loads discovered feature manifests and calls their hook registration methods.
 */
class Feature_Loader {

	/**
	 * Loaded feature instances keyed by slug.
	 *
	 * @var array<string, Feature_Interface>
	 */
	private array $features = array();

	/**
	 * Constructor.
	 *
	 * @param Feature_Manager             $feature_manager   Feature manager instance.
	 * @param Language_Provider_Interface $language_provider Language provider for DI into features.
	 * @param Title_Resolver             $title_resolver    Shared title resolver service.
	 * @param Graph_Collector            $graph_collector   Unified JSON-LD graph collector.
	 * @param Indexability_Policy        $indexability_policy Shared indexability policy.
	 */
	public function __construct(
		private Feature_Manager $feature_manager,
		private Language_Provider_Interface $language_provider,
		private Title_Resolver $title_resolver,
		private Graph_Collector $graph_collector,
		private Indexability_Policy $indexability_policy,
	) {}

	/**
	 * Register hooks — loads all discovered SEO features immediately.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		$this->load_features();
	}

	/**
	 * Load discovered features from their manifests.
	 *
	 * @return void
	 */
	private function load_features(): void {
		foreach ( $this->feature_manager->get_active_slugs() as $slug ) {
			$feature = $this->feature_manager->get_feature( $slug );
			$class   = $feature['feature_class'] ?? '';

			if ( empty( $class ) || ! class_exists( $class ) ) {
				continue;
			}

			$instance = new $class( $this->language_provider );

			if ( ! $instance instanceof Feature_Interface ) {
				continue;
			}

			// Wire Title_Resolver before registering hooks.
			if ( method_exists( $instance, 'set_title_resolver' ) ) {
				$instance->set_title_resolver( $this->title_resolver );
			}

			// Wire the graph collector so schema features can self-register as
			// node providers during register_hooks().
			if ( method_exists( $instance, 'set_graph_collector' ) ) {
				$instance->set_graph_collector( $this->graph_collector );
			}

			if ( method_exists( $instance, 'set_indexability_policy' ) ) {
				$instance->set_indexability_policy( $this->indexability_policy );
			}

			$instance->register_hooks();

			if ( is_admin() && $instance instanceof Admin_Feature_Interface ) {
				$instance->register_admin_hooks();
			}

			$this->features[ $slug ] = $instance;
		}

		// Wire schema-post into schema-article for merged settings rendering.
		$schema_article = $this->features['schema-article'] ?? null;
		$schema_post    = $this->features['schema-post'] ?? null;

		if ( $schema_article instanceof \PressWOW\SEO\Features\SchemaArticle\Feature
			&& $schema_post instanceof \PressWOW\SEO\Features\SchemaPost\Feature
		) {
			$schema_article->set_schema_post_feature( $schema_post );
		}

		$seo_meta = $this->features['seo-meta'] ?? null;

		if ( $seo_meta instanceof \PressWOW\SEO\Features\SeoMeta\Feature
			&& $schema_post instanceof \PressWOW\SEO\Features\SchemaPost\Feature
		) {
			$seo_meta->set_schema_post_feature( $schema_post );
		}

		$details_faq = $this->features['details-faq'] ?? null;

		if ( $details_faq instanceof \PressWOW\SEO\Features\DetailsFaq\Feature
			&& $schema_post instanceof \PressWOW\SEO\Features\SchemaPost\Feature
		) {
			$schema_post->set_details_faq_service( $details_faq->get_service() );
		}

		// Wire Sitemap_Image into sitemap feature.
		$sitemap = $this->features['sitemap'] ?? null;

		if ( $sitemap instanceof \PressWOW\SEO\Features\Sitemap\Feature ) {
			$sitemap->set_sitemap_image( new \PressWOW\SEO\Services\Sitemap_Image() );

			$sitemap_news_service = new \PressWOW\SEO\Services\Sitemap_News( $this->language_provider, $this->indexability_policy );
			$sitemap_news_service->register_hooks();
			$sitemap->set_sitemap_news( $sitemap_news_service );

			$sitemap_video_service = new \PressWOW\SEO\Services\Sitemap_Video( $this->indexability_policy );
			$sitemap_video_service->register_hooks();
			$sitemap->set_sitemap_video( $sitemap_video_service );
		}
	}

	/**
	 * Display order for settings page sections, by SEO importance.
	 *
	 * Features not listed here appear after the listed ones in their original order.
	 *
	 * @var array<int, string>
	 */
	private const DISPLAY_ORDER = array(
		'seo-meta',
		'feeds',
		'cornerstone',
		'title-rewrite',
		'breadcrumbs',
		'social-title',
		'schema',
		'schema-article',
		'schema-post',
		'sitemap',
		'index-now',
		'llms-txt',
		'social-profiles',
	);

	/**
	 * Get all loaded features, sorted by display order.
	 *
	 * @return array<string, Feature_Interface> Features keyed by slug.
	 */
	public function get_features(): array {
		$ordered  = array();
		$position = array_flip( self::DISPLAY_ORDER );

		// Add features in explicit order first.
		foreach ( self::DISPLAY_ORDER as $slug ) {
			if ( isset( $this->features[ $slug ] ) ) {
				$ordered[ $slug ] = $this->features[ $slug ];
			}
		}

		// Append any remaining features not in the explicit order.
		foreach ( $this->features as $slug => $feature ) {
			if ( ! isset( $position[ $slug ] ) ) {
				$ordered[ $slug ] = $feature;
			}
		}

		return $ordered;
	}

	/**
	 * Get a single loaded feature by slug.
	 *
	 * @param string $slug Feature slug.
	 * @return Feature_Interface|null
	 */
	public function get_feature( string $slug ): ?Feature_Interface {
		return $this->features[ $slug ] ?? null;
	}
}
