<?php
/**
 * Feature loader.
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
use PressWOW\SEO\Services\Indexability_Policy;
use PressWOW\SEO\Services\Sitemap_Image;
use PressWOW\SEO\Services\Sitemap_News;
use PressWOW\SEO\Services\Sitemap_Video;
use PressWOW\SEO\Services\Title_Resolver;

/**
 * Loads discovered feature manifests and registers their hooks.
 */
class Feature_Loader {

	/** @var array<int, string> */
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

	/** @var array<string, Feature_Interface> */
	private array $features = array();

	public function __construct(
		private Feature_Manager $feature_manager,
		private Language_Provider_Interface $language_provider,
		private Title_Resolver $title_resolver,
		private Graph_Collector $graph_collector,
		private Indexability_Policy $indexability_policy,
	) {}

	public function register_hooks(): void {
		$this->load_features();
	}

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

			if ( method_exists( $instance, 'set_title_resolver' ) ) {
				$instance->set_title_resolver( $this->title_resolver );
			}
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

		$schema_post = $this->features['schema-post'] ?? null;
		if ( $schema_post instanceof SchemaPost\Feature ) {
			$schema_article = $this->features['schema-article'] ?? null;
			if ( $schema_article instanceof SchemaArticle\Feature ) {
				$schema_article->set_schema_post_feature( $schema_post );
			}

			$seo_meta = $this->features['seo-meta'] ?? null;
			if ( $seo_meta instanceof SeoMeta\Feature ) {
				$seo_meta->set_schema_post_feature( $schema_post );
			}

			$details_faq = $this->features['details-faq'] ?? null;
			if ( $details_faq instanceof DetailsFaq\Feature ) {
				$schema_post->set_details_faq_service( $details_faq->get_service() );
			}
		}

		$sitemap = $this->features['sitemap'] ?? null;
		if ( $sitemap instanceof Sitemap\Feature ) {
			$sitemap->set_sitemap_image( new Sitemap_Image() );
			( new Sitemap_News( $this->language_provider, $this->indexability_policy ) )->register_hooks();
			( new Sitemap_Video( $this->indexability_policy ) )->register_hooks();
		}
	}

	/** @return array<string, Feature_Interface> */
	public function get_features(): array {
		$ordered  = array();
		$position = array_flip( self::DISPLAY_ORDER );

		foreach ( self::DISPLAY_ORDER as $slug ) {
			if ( isset( $this->features[ $slug ] ) ) {
				$ordered[ $slug ] = $this->features[ $slug ];
			}
		}

		foreach ( $this->features as $slug => $feature ) {
			if ( ! isset( $position[ $slug ] ) ) {
				$ordered[ $slug ] = $feature;
			}
		}

		return $ordered;
	}

	public function get_feature( string $slug ): ?Feature_Interface {
		return $this->features[ $slug ] ?? null;
	}
}
