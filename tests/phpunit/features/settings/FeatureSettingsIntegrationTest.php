<?php
/**
 * Feature settings integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\Feature_Loader;
use PressWOW\SEO\Features\Feeds\Feed_Family_Registry;
use PressWOW\SEO\Features\Feeds\Feed_Settings;
use PressWOW\SEO\Plugin;

final class FeatureSettingsIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		foreach (
			array(
				Feed_Settings::OPTION_NAME,
				'pwseo_flush_rewrite_rules',
				'pwseo_social_profiles',
				'pwseo_title_separator',
				'pwseo_title_separator_custom',
				'pwseo_title_default_pattern',
				'pwseo_title_pattern_post',
				'pwseo_title_archive_pattern_post',
				'pwseo_social_title_separator',
				'pwseo_social_title_default_pattern',
				'pwseo_social_title_pattern_post',
				'pwseo_social_title_archive_pattern_post',
				'pwseo_robots_global_noindex',
				'pwseo_robots_global_nofollow',
				'pwseo_robots_post_index',
				'pwseo_robots_post_follow',
				'pwseo_robots_page_index',
				'pwseo_robots_page_follow',
				'pwseo_schema_article_post',
				'pwseo_schema_article_page',
				'pwseo_sitemap_excluded_types',
				'pwseo_sitemap_images',
				'pwseo_sitemap_news_name_custom',
				'pwseo_sitemap_news_name',
				'pwseo_llms_txt_enabled',
				'pwseo_llms_txt_content',
			) as $option
		) {
			delete_option( $option );
		}
		parent::tear_down();
	}

	private function get_loader(): Feature_Loader {
		$loader = Plugin::instance()->get_service( 'feature_loader' );
		$this->assertInstanceOf( Feature_Loader::class, $loader );

		return $loader;
	}

	public function test_all_settings_features_render_without_fatals(): void {
		foreach ( $this->get_loader()->get_features() as $slug => $feature ) {
			if ( ! $feature instanceof Settings_Feature_Interface ) {
				continue;
			}

			ob_start();
			$feature->render_settings();
			$output = (string) ob_get_clean();

			$this->assertIsString( $output, $slug );
			$this->assertStringContainsString( 'pwseo', $output, $slug );
		}
	}

	public function test_non_panel_features_do_not_implement_settings_contract(): void {
		$features = $this->get_loader()->get_features();

		$this->assertNotInstanceOf( Settings_Feature_Interface::class, $features['details-faq'] );
		$this->assertNotInstanceOf( Settings_Feature_Interface::class, $features['schema-post'] );
	}

	public function test_feed_settings_render_all_registered_families_and_save_preserves_unavailable(): void {
		$features = $this->get_loader()->get_features();
		$registry = new Feed_Family_Registry();
		$visible  = $registry->get_identifiers();

		ob_start();
		$features['feeds']->render_settings();
		$html = (string) ob_get_clean();

		preg_match_all( '/name="pwseo_enabled_feed_families\[\]"\s+value="([^"]+)"/', $html, $matches );
		$this->assertSame( $visible, $matches[1] ?? array() );
		$this->assertSame( count( $visible ), substr_count( $html, ' checked' ) );

		update_option( Feed_Settings::OPTION_NAME, array( 'search', 'taxonomy__temporarily-unavailable' ), true );
		delete_option( 'pwseo_flush_rewrite_rules' );

		$features['feeds']->save_settings(
			array(
				'pwseo_enabled_feed_families' => array(
					'general',
					'search',
					array( 'taxonomy__category' ),
					'<script>invalid</script>',
					'taxonomy__not-visible',
				),
			)
		);

		$expected   = array_values( array_diff( $visible, array( 'general', 'search' ) ) );
		$expected[] = 'taxonomy__temporarily-unavailable';
		sort( $expected, SORT_STRING );

		$this->assertSame( $expected, get_option( Feed_Settings::OPTION_NAME ) );
		$this->assertFalse( (bool) get_option( 'pwseo_flush_rewrite_rules', false ) );
	}

	public function test_social_profiles_blocks_javascript_urls_and_unknown_networks(): void {
		$features = $this->get_loader()->get_features();

		$features['social-profiles']->save_settings(
			array(
				'pwseo_social' => array(
					'x'       => 'https://x.com/PressWOW',
					'github'  => 'javascript:alert(1)',
					'unknown' => 'https://example.org/nope',
				),
			)
		);

		$this->assertSame( array( 'x' => 'https://x.com/PressWOW' ), get_option( 'pwseo_social_profiles' ) );
	}

	public function test_title_and_social_title_settings_are_sanitized_and_saved(): void {
		$features = $this->get_loader()->get_features();

		$features['title-rewrite']->save_settings(
			array(
				'pwseo_title_separator'            => 'custom',
				'pwseo_title_separator_custom'     => '++',
				'pwseo_title_default_pattern'      => '{title} %% {site}',
				'pwseo_title_pattern_post'         => '{title} | Post',
				'pwseo_title_archive_pattern_post' => '{archive} | Archive',
			)
		);
		$this->assertSame( 'custom', get_option( 'pwseo_title_separator' ) );
		$this->assertSame( '++', get_option( 'pwseo_title_separator_custom' ) );
		$this->assertSame( '{title} %% {site}', get_option( 'pwseo_title_default_pattern' ) );

		$features['social-title']->save_settings(
			array(
				'pwseo_social_title_separator'            => 'dash',
				'pwseo_social_title_default_pattern'      => '{title}',
				'pwseo_social_title_pattern_post'         => '{title} Social',
				'pwseo_social_title_archive_pattern_post' => '{archive} Social',
			)
		);
		$this->assertSame( 'dash', get_option( 'pwseo_social_title_separator' ) );
		$this->assertSame( '{title}', get_option( 'pwseo_social_title_default_pattern' ) );
	}

	public function test_seo_meta_schema_article_sitemap_and_llms_txt_sanitize_saved_settings(): void {
		$features = $this->get_loader()->get_features();

		// seo-meta: global flags stored as '1'/'0', valid per-post-type robots persisted, invalid rejected.
		update_option( 'pwseo_robots_page_index', 'index' );
		$features['seo-meta']->save_settings(
			array(
				'pwseo_robots_global_noindex' => '1',
				'pwseo_robots_post_index'     => 'noindex',
				'pwseo_robots_post_follow'    => 'nofollow',
				'pwseo_robots_page_index'     => 'invalid-directive',
				'pwseo_robots_page_follow'    => array( 'not-a-string' ),
			)
		);
		$this->assertSame( '1', get_option( 'pwseo_robots_global_noindex' ) );
		$this->assertSame( '0', get_option( 'pwseo_robots_global_nofollow' ) );
		$this->assertSame( 'noindex', get_option( 'pwseo_robots_post_index' ) );
		$this->assertSame( 'nofollow', get_option( 'pwseo_robots_post_follow' ) );
		$this->assertSame( 'index', get_option( 'pwseo_robots_page_index' ) );
		$this->assertSame( 'global', get_option( 'pwseo_robots_page_follow' ) );

		// schema-article: allow-listed article types saved, invalid types reset to 'none'.
		$features['schema-article']->save_settings(
			array(
				'pwseo_schema_article_post' => 'NewsArticle',
				'pwseo_schema_article_page' => 'InjectedType<script>',
			)
		);
		$this->assertSame( 'NewsArticle', get_option( 'pwseo_schema_article_post' ) );
		$this->assertSame( 'none', get_option( 'pwseo_schema_article_page' ) );

		// sitemap: excluded post types derived from public types only, HTML stripped from news name, images '1'/'0'.
		$features['sitemap']->save_settings(
			array(
				'pwseo_sitemap_included_types'   => array( 'post', '<script>evil</script>', 'nonexistent_type' ),
				'pwseo_sitemap_images'           => '1',
				'pwseo_sitemap_news_name_custom' => '1',
				'pwseo_sitemap_news_name'        => '<b>Daily</b><script>alert(1)</script> Dispatch',
			)
		);
		$excluded = get_option( 'pwseo_sitemap_excluded_types' );
		$this->assertIsArray( $excluded );
		$this->assertNotContains( 'post', $excluded );
		$this->assertContains( 'page', $excluded );
		$this->assertNotContains( '<script>evil</script>', $excluded );
		$this->assertNotContains( 'nonexistent_type', $excluded );
		$this->assertSame( '1', get_option( 'pwseo_sitemap_images' ) );
		$this->assertSame( 'Daily Dispatch', get_option( 'pwseo_sitemap_news_name' ) );

		$features['sitemap']->save_settings( array( 'pwseo_sitemap_included_types' => array( 'post', 'page' ) ) );
		$this->assertSame( '0', get_option( 'pwseo_sitemap_images' ) );

		// llms-txt: strips HTML/script tags while preserving Markdown blockquote ">".
		$features['llms-txt']->save_settings(
			array(
				'pwseo_llms_txt_enabled' => '1',
				'pwseo_llms_txt_content' => "# Site Guide\n\n> Public summary with <b>bold</b><script>alert(1)</script>",
			)
		);
		$saved_llms = (string) get_option( 'pwseo_llms_txt_content' );
		$this->assertStringContainsString( '# Site Guide', $saved_llms );
		$this->assertStringContainsString( '> Public summary with bold', $saved_llms );
		$this->assertStringNotContainsString( '<script>', $saved_llms );
		$this->assertStringNotContainsString( '<b>', $saved_llms );
	}
}
