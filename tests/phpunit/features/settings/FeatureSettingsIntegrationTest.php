<?php
/**
 * Feature settings integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\Feeds\Feed_Family_Registry;
use PressWOW\SEO\Features\Feeds\Feed_Settings;
use PressWOW\SEO\Features\Feature_Loader;
use PressWOW\SEO\Plugin;

final class FeatureSettingsIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( Feed_Settings::OPTION_NAME );
		delete_option( 'pwseo_flush_rewrite_rules' );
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

	public function test_feed_settings_render_enabled_families_by_default(): void {
		$features = $this->get_loader()->get_features();

		$this->assertArrayHasKey( 'feeds', $features );
		$this->assertInstanceOf( Settings_Feature_Interface::class, $features['feeds'] );
		$this->assertSame( 'Feeds', $features['feeds']->get_name() );
		$this->assertSame( 'Control which WordPress feeds remain publicly available.', $features['feeds']->get_description() );

		ob_start();
		$features['feeds']->render_settings();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'General', $html );
		$this->assertStringContainsString( 'Taxonomy Feeds', $html );
		$this->assertStringContainsString( 'Post Type Feeds', $html );
		foreach ( array( 'General', 'Taxonomy Feeds', 'Post Type Feeds' ) as $heading ) {
			$this->assertMatchesRegularExpression(
				'/<fieldset class="pwseo-feed-family-group">\s*<legend class="pwseo-section-heading">\s*' . preg_quote( $heading, '/' ) . '\s*<\/legend>/',
				$html
			);
		}
		$this->assertSame( 3, substr_count( $html, '<fieldset class="pwseo-feed-family-group">' ) );
		$this->assertSame( ( new Feed_Family_Registry() )->get_identifiers(), $this->feed_identifiers_in_markup( $html ) );
		$this->assertSame( count( ( new Feed_Family_Registry() )->get_identifiers() ), substr_count( $html, ' checked' ) );

		foreach ( ( new Feed_Family_Registry() )->get_families() as $family ) {
			$this->assertStringContainsString( esc_html( $family['label'] ), $html );
		}
	}

	public function test_feed_settings_save_sanitizes_submission_preserves_unavailable_families_and_skips_rewrite_flush(): void {
		$features = $this->get_loader()->get_features();
		$visible  = ( new Feed_Family_Registry() )->get_identifiers();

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

		$expected = array_values( array_diff( $visible, array( 'general', 'search' ) ) );
		$expected[] = 'taxonomy__temporarily-unavailable';
		sort( $expected, SORT_STRING );

		$this->assertSame( $expected, get_option( Feed_Settings::OPTION_NAME ) );
		$this->assertFalse( (bool) get_option( 'pwseo_flush_rewrite_rules', false ) );
	}

	/**
	 * @return array<int, string>
	 */
	private function feed_identifiers_in_markup( string $html ): array {
		preg_match_all( '/name="pwseo_enabled_feed_families\[\]"\s+value="([^"]+)"/', $html, $matches );

		return $matches[1] ?? array();
	}

	public function test_schema_types_settings_render_requested_section_order(): void {
		$features = $this->get_loader()->get_features();

		$this->assertArrayHasKey( 'schema-article', $features );
		$feature = $features['schema-article'];
		$this->assertInstanceOf( Settings_Feature_Interface::class, $feature );
		$this->assertSame( 'Schema Types', $feature->get_name() );

		ob_start();
		$feature->render_settings();
		$html = (string) ob_get_clean();

		$previous_position = -1;
		foreach ( array( 'Available Schema Types', 'Default Schema Types', 'Article Types', 'Author Information' ) as $heading ) {
			$position = strpos( $html, $heading );

			$this->assertIsInt( $position, $heading );
			$this->assertGreaterThan( $previous_position, $position, $heading );

			$previous_position = $position;
		}
	}

	public function test_core_feature_settings_are_sanitized_and_saved(): void {
		$features = $this->get_loader()->get_features();

		$this->assertArrayHasKey( 'seo-meta', $features );
		$this->assertArrayHasKey( 'sitemap', $features );
		$this->assertArrayHasKey( 'llms-txt', $features );
		$this->assertArrayHasKey( 'social-profiles', $features );
		$this->assertArrayHasKey( 'index-now', $features );
		$this->assertArrayHasKey( 'cornerstone', $features );

		$features['seo-meta']->save_settings(
			array(
				'pwseo_robots_global_noindex' => '1',
				'pwseo_robots_global_nofollow' => '1',
				'pwseo_robots_post_index'     => 'noindex',
				'pwseo_robots_post_follow'    => 'follow',
			)
		);
		$this->assertTrue( (bool) get_option( 'pwseo_robots_global_noindex' ) );
		$this->assertTrue( (bool) get_option( 'pwseo_robots_global_nofollow' ) );
		$this->assertSame( 'noindex', get_option( 'pwseo_robots_post_index' ) );
		$this->assertSame( 'follow', get_option( 'pwseo_robots_post_follow' ) );

		$features['sitemap']->save_settings(
			array(
				'pwseo_sitemap_included_types' => array( 'post' ),
				'pwseo_sitemap_images'         => '1',
				'pwseo_sitemap_news_name_custom' => '1',
				'pwseo_sitemap_news_name'      => '<b>News Name</b>',
			)
		);
		$this->assertSame( array( 'page' ), get_option( 'pwseo_sitemap_excluded_types' ) );
		$this->assertTrue( (bool) get_option( 'pwseo_sitemap_images' ) );
		$this->assertSame( 'News Name', get_option( 'pwseo_sitemap_news_name' ) );

		$features['llms-txt']->save_settings(
			array(
				'pwseo_llms_txt_enabled' => '1',
				'pwseo_llms_txt_content' => "# Hello\n<script>bad()</script>",
			)
		);
		$this->assertTrue( (bool) get_option( 'pwseo_llms_txt_enabled' ) );
		$this->assertSame( '# Hello', get_option( 'pwseo_llms_txt_content' ) );

		$features['social-profiles']->save_settings(
			array(
				'pwseo_social' => array(
					'x'        => 'https://x.com/PressWOW',
					'github'   => 'javascript:alert(1)',
					'unknown'  => 'https://example.org/nope',
				),
			)
		);
		$this->assertSame( array( 'x' => 'https://x.com/PressWOW' ), get_option( 'pwseo_social_profiles' ) );

		$features['index-now']->save_settings(
			array(
				'pwseo_indexnow_enabled'              => '1',
				'pwseo_ping_services_enabled'         => '1',
				'pwseo_google_verification_filename'  => 'google-settings.html',
				'pwseo_google_verification_content'   => 'google-site-verification: google-settings.html',
				'pwseo_bing_verification_content'     => '<users><user>BING_Settings-123</user></users>',
			)
		);
		$this->assertTrue( (bool) get_option( 'pwseo_indexnow_enabled' ) );
		$this->assertTrue( (bool) get_option( 'pwseo_ping_services_enabled' ) );
		$this->assertSame( 'google-settings.html', get_option( 'pwseo_google_verification_filename' ) );
		$this->assertSame( '<users><user>BING_Settings-123</user></users>', get_option( 'pwseo_bing_verification_content' ) );

		$features['cornerstone']->save_settings( array( 'pwseo_cornerstone_enabled' => '1' ) );
		$this->assertTrue( (bool) get_option( 'pwseo_cornerstone_enabled' ) );
	}

	public function test_title_schema_and_breadcrumb_settings_are_sanitized_and_saved(): void {
		$features = $this->get_loader()->get_features();

		$features['title-rewrite']->save_settings(
			array(
				'pwseo_title_separator'             => 'custom',
				'pwseo_title_separator_custom'      => '++',
				'pwseo_title_default_pattern'       => '{title} %% {site}',
				'pwseo_title_pattern_post'          => '{title} | Post',
				'pwseo_title_archive_pattern_post'  => '{archive} | Archive',
			)
		);
		$this->assertSame( 'custom', get_option( 'pwseo_title_separator' ) );
		$this->assertSame( '++', get_option( 'pwseo_title_separator_custom' ) );
		$this->assertSame( '{title} %% {site}', get_option( 'pwseo_title_default_pattern' ) );

		$features['social-title']->save_settings(
			array(
				'pwseo_social_title_separator'        => 'dash',
				'pwseo_social_title_default_pattern'  => '{title}',
				'pwseo_social_title_pattern_post'     => '{title} Social',
				'pwseo_social_title_archive_pattern_post' => '{archive} Social',
			)
		);
		$this->assertSame( 'dash', get_option( 'pwseo_social_title_separator' ) );
		$this->assertSame( '{title}', get_option( 'pwseo_social_title_default_pattern' ) );

		$features['breadcrumbs']->save_settings(
			array(
				'pwseo_breadcrumb_separator'          => 'custom',
				'pwseo_breadcrumb_separator_custom'   => ' / ',
				'pwseo_breadcrumb_show_home'          => '1',
				'pwseo_breadcrumb_include_current'    => '1',
				'pwseo_breadcrumb_max_visible_levels' => '3',
				'pwseo_breadcrumb_min_visible_items'  => '2',
				'pwseo_breadcrumb_home_title_en'      => '<b>Start</b>',
			)
		);
		$this->assertSame( 'custom', get_option( 'pwseo_breadcrumb_separator' ) );
		$this->assertSame( '/', trim( (string) get_option( 'pwseo_breadcrumb_separator_custom' ) ) );
		$this->assertSame( 3, get_option( 'pwseo_breadcrumb_max_visible_levels' ) );
		$this->assertSame( 'Start', get_option( 'pwseo_breadcrumb_home_title_en' ) );

		$features['schema']->save_settings(
			array(
				'pwseo_schema_org_name_custom'    => '1',
				'pwseo_schema_org_name_en'        => '<b>PressWOW</b>',
				'pwseo_schema_org_url_custom'     => '1',
				'pwseo_schema_org_url_en'         => 'https://example.org/company',
				'pwseo_schema_org_desc_custom'    => '1',
				'pwseo_schema_org_description_en' => '<p>Useful SEO</p>',
				'pwseo_schema_website_enabled'    => '1',
				'pwseo_schema_website_searchbox'  => '1',
			)
		);
		$this->assertSame( 'PressWOW', get_option( 'pwseo_schema_org_name_en' ) );
		$this->assertSame( 'https://example.org/company', get_option( 'pwseo_schema_org_url_en' ) );
		$this->assertTrue( (bool) get_option( 'pwseo_schema_website_enabled' ) );

		$features['schema-post']->save_settings(
			array(
				'pwseo_schema_post_enabled'        => array( 'Product', 'Event', 'Invalid' ),
				'pwseo_schema_post_default_post'   => 'Product',
				'pwseo_schema_author_default'      => 'custom',
				'pwseo_schema_author_custom_name'  => '<b>Author</b>',
				'pwseo_schema_author_custom_url'   => 'https://example.org/author',
				'pwseo_schema_author_custom_image' => '123',
				'pwseo_schema_author_pt_post'      => 'website',
				'pwseo_schema_author_type_Product' => 'custom',
			)
		);
		$this->assertSame( array( 'Product', 'Event' ), get_option( 'pwseo_schema_post_enabled' ) );
		$this->assertSame( 'Product', get_option( 'pwseo_schema_post_default_post' ) );
		$this->assertSame( 'custom', get_option( 'pwseo_schema_author_default' ) );
		$this->assertSame( 'Author', get_option( 'pwseo_schema_author_custom_name' ) );
		$this->assertSame( 'website', get_option( 'pwseo_schema_author_pt_post' ) );
	}
}
