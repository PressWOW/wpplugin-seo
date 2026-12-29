<?php
/**
 * Integration tests for PressWOW Multi-Language provider behavior in PressWOW SEO.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Tests\Multilingual;

use PressWOW\SEO\Audit\Url_Discovery;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\Cornerstone\Feature as Cornerstone_Feature;
use PressWOW\SEO\Features\Cornerstone\Taxonomies\Cornerstone_Taxonomy;
use PressWOW\SEO\Features\Feature_Loader;
use PressWOW\SEO\Features\LlmsTxt\Feature as Llms_Txt_Feature;
use PressWOW\SEO\Language\Language_Detector;
use PressWOW\SEO\Language\PressWOW_Multilanguage_Provider;
use PressWOW\SEO\Plugin;
use WP_Post;
use WP_REST_Request;
use WP_REST_Server;
use WP_UnitTestCase;

final class PresswowMultilanguageIntegrationTest extends WP_UnitTestCase {
	private const DEFAULT_OPTIONS = array(
		'show_on_front' => 'posts', 'pwseo_cornerstone_enabled' => '1', 'pwseo_llms_txt_enabled' => '1',
		'pwseo_llms_txt_content' => '# Provider matrix', 'pwseo_schema_article_post' => 'BlogPosting',
		'pwseo_breadcrumb_show_home' => '1', 'pwseo_breadcrumb_include_current' => '1',
		'pwseo_breadcrumb_home_title_en' => 'Home EN', 'pwseo_breadcrumb_home_title_de' => 'Startseite DE',
	);
	private ?WP_REST_Server $previous_rest_server = null;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		global $wp_rest_server;
		$this->previous_rest_server = $wp_rest_server instanceof WP_REST_Server ? $wp_rest_server : null;
		$wp_rest_server             = new WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$this->set_permalink_structure( '/%postname%/' );
		foreach ( self::DEFAULT_OPTIONS as $option => $value ) {
			update_option( $option, $value );
		}
		if ( ! taxonomy_exists( Cornerstone_Feature::TAXONOMY ) ) {
			( new Cornerstone_Taxonomy() )->register();
		}
		$cornerstone = $this->feature( 'cornerstone' );
		if ( $cornerstone instanceof Cornerstone_Feature && ! has_filter( 'pwmlang_post_taxonomy_assignments', array( $cornerstone, 'register_multilanguage_taxonomy_assignment' ) ) ) {
			$cornerstone->register_hooks();
		}
		$this->configure_presswow( array( 'post' => 'linked', 'page' => 'linked' ), array( Cornerstone_Feature::TAXONOMY => 'linked' ) );
		flush_rewrite_rules( false );
	}

	public function tear_down(): void {
		$en_home = pwmlang_get_language_home_url( 'en' );
		if ( '' !== $en_home ) {
			$this->go_to( $en_home );
		}
		global $wp_rest_server;
		$wp_rest_server = $this->previous_rest_server;
		foreach ( array( 'pwseo_cornerstone_enabled', 'pwseo_llms_txt_enabled', 'pwseo_llms_txt_content', 'pwseo_schema_article_post', 'pwseo_breadcrumb_home_title_en', 'pwseo_breadcrumb_home_title_de' ) as $option ) {
			delete_option( $option );
		}
		wp_cache_flush();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_only_presswow_multilanguage_provider_is_active(): void {
		$detected = ( new Language_Detector() )->detect();
		self::assertInstanceOf( PressWOW_Multilanguage_Provider::class, $detected );
		self::assertInstanceOf( PressWOW_Multilanguage_Provider::class, $this->language_provider() );
		self::assertTrue( defined( 'PWMLANG_VERSION' ) );
		self::assertFalse( defined( 'POLYLANG_VERSION' ) );
		self::assertFalse( function_exists( 'pll_languages_list' ) );
		self::assertSame( array( 'en', 'de' ), $detected->get_active_languages() );
		self::assertSame( 'en', $detected->get_default_language() );
		self::assertTrue( $detected->is_multilingual() );
	}

	public function test_language_aware_settings_render_provider_names_and_flags(): void {
		$social_html      = $this->render_feature_settings( 'social-title' );
		$breadcrumbs_html = $this->render_feature_settings( 'breadcrumbs' );
		self::assertMatchesRegularExpression( '/<label[^>]+for="pwseo-social-homepage-en"[^>]*>[^<]*English[^<]*<\/label>/', $social_html );
		self::assertMatchesRegularExpression( '/<label[^>]+for="pwseo-social-homepage-de"[^>]*>[^<]*Deutsch[^<]*<\/label>/', $social_html );
		foreach ( array( 'en', 'de' ) as $language ) {
			$expected_flag = $this->language_provider()->get_language_flag( $language );
			self::assertMatchesRegularExpression( '#^https?://#', $expected_flag );
			$pattern = sprintf( '#<button[^>]+class="[^"]*pwseo-lang-tab[^"]*"[^>]+data-lang="%s"[^>]*>.*?<img[^>]+src="%s"[^>]*>#s', preg_quote( $language, '#' ), preg_quote( esc_url( $expected_flag ), '#' ) );
			self::assertMatchesRegularExpression( $pattern, $social_html );
			self::assertMatchesRegularExpression( $pattern, $breadcrumbs_html );
		}
	}

	public function test_linked_mode_emits_schema_relationships_locales_and_localized_breadcrumbs(): void {
		$source_id = $this->create_post( 'Matrix English Post', '<!-- wp:presswow-seo/breadcrumb /--><p>English body.</p>', 'post', 'matrix-en-post' );
		$target_id = $this->create_linked_translation( $source_id, 'de', 'Matrix Deutsch Post', '<!-- wp:presswow-seo/breadcrumb /--><p>Deutscher Inhalt.</p>' );
		$urls      = array( 'en' => pwmlang_get_exact_post_url( $source_id ), 'de' => pwmlang_get_exact_post_url( $target_id ) );
		$homes     = array( 'en' => pwmlang_get_language_home_url( 'en' ), 'de' => pwmlang_get_language_home_url( 'de' ) );
		self::assertNotSame( $urls['en'], $urls['de'] );
		self::assertStringContainsString( '/en/', $urls['en'] );
		self::assertStringContainsString( '/de/', $urls['de'] );

		$cases = array(
			'en' => array( $source_id, 'en-US', 'en_US', 'Home EN', $urls['de'], 'workTranslation', 'translationOfWork' ),
			'de' => array( $target_id, 'de-DE', 'de_DE', 'Startseite DE', $urls['en'], 'translationOfWork', 'workTranslation' ),
		);
		foreach ( $cases as $lang => list( $post_id, $in_lang, $og_locale, $home_label, $other, $rel, $empty ) ) {
			$head    = $this->capture_head( $urls[ $lang ] );
			$graph   = $this->extract_graph( $head );
			$webpage = $this->node_of_type( $graph, 'WebPage' );
			$article = $this->node_of_type( $graph, 'BlogPosting' );
			self::assertIsArray( $webpage );
			self::assertIsArray( $article );
			self::assertSame( array( $other . '#webpage' ), $this->relationship_ids( $webpage, $rel ) );
			self::assertSame( array(), $this->relationship_ids( $webpage, $empty ) );
			self::assertSame( array( $other . '#article' ), $this->relationship_ids( $article, $rel ) );
			self::assertSame( array(), $this->relationship_ids( $article, $empty ) );
			self::assertSame( $in_lang, $webpage['inLanguage'] ?? null );
			self::assertSame( $in_lang, $article['inLanguage'] ?? null );
			self::assertSame( $og_locale, $this->meta_content( $head, 'property', 'og:locale' ) );
			$this->assert_breadcrumb_home( $post_id, $homes[ $lang ], $home_label );
		}
	}

	public function test_cornerstone_assignment_propagates_to_linked_sibling_and_llms_txt_lists_alternates(): void {
		$source_id = $this->create_post( 'Cornerstone English', '<p>English body.</p>', 'post', 'cornerstone-en' );
		$target_id = $this->create_linked_translation( $source_id, 'de', 'Cornerstone Deutsch', '<p>Deutscher Inhalt.</p>' );
		$terms     = $this->create_linked_cornerstone_terms( 'Matrix Articles EN', 'Matrix Artikel DE' );
		$checks    = array(
			array( 'linked', pwmlang_get_post_type_mode( 'post' ) ), array( 'linked', pwmlang_get_taxonomy_mode( Cornerstone_Feature::TAXONOMY ) ),
			array( 'en', pwmlang_get_post_language( $source_id ) ), array( 'de', pwmlang_get_post_language( $target_id ) ),
			array( 'en', pwmlang_get_term_language( $terms['en'] ) ), array( 'de', pwmlang_get_term_language( $terms['de'] ) ),
		);
		foreach ( $checks as list( $expected, $actual ) ) {
			self::assertSame( $expected, $actual );
		}
		$registration = apply_filters( 'pwmlang_post_taxonomy_assignments', array(), 'post' );
		self::assertSame( array( 'copy' => true, 'link' => true ), $registration[ Cornerstone_Feature::TAXONOMY ] ?? null );
		self::assertNotWPError( wp_set_object_terms( $source_id, array( $terms['en'] ), Cornerstone_Feature::TAXONOMY ) );
		self::assertContains( $terms['de'], $this->cornerstone_term_ids( $target_id, 'de' ) );
		clean_term_cache( array( $terms['en'], $terms['de'] ), Cornerstone_Feature::TAXONOMY );

		$output = $this->build_llms_txt();
		self::assertStringContainsString( pwmlang_get_exact_post_url( $source_id ), $output );
		self::assertStringContainsString( '| [DE](' . pwmlang_get_exact_post_url( $target_id ) . ')', $output );
	}

	public function test_linked_audit_url_discovery_lists_language_homes_and_translated_pages(): void {
		$en_page    = $this->create_post( 'Audit English Page', '<p>English page.</p>', 'page', 'audit-en-page' );
		$de_page    = $this->create_linked_translation( $en_page, 'de', 'Audit Deutsch Page', '<p>Deutsche Seite.</p>' );
		$discovered = array_column( ( new Url_Discovery( $this->language_provider() ) )->get_urls(), 'url' );
		foreach ( array( pwmlang_get_language_home_url( 'en' ), pwmlang_get_language_home_url( 'de' ), pwmlang_get_exact_post_url( $en_page ), pwmlang_get_exact_post_url( $de_page ) ) as $expected_url ) {
			self::assertContains( $expected_url, $discovered );
		}
	}

	public function test_integrated_mode_localizes_schema_meta_breadcrumbs_audit_and_llms_without_fake_siblings(): void {
		$this->configure_presswow( array( 'post' => 'linked', 'page' => 'integrated' ), array( Cornerstone_Feature::TAXONOMY => 'linked' ) );
		flush_rewrite_rules( false );
		$page_id = $this->create_post( '[de]Integriert Deutsch[/de][en]Integrated English[/en]', '<!-- wp:presswow-seo/breadcrumb /--><p>[de]Integrierter Inhalt[/de][en]Integrated body[/en]</p>', 'page', 'matrix-integrated' );
		update_post_meta( $page_id, '_pwseo_title', '[de]SEO Integriert DE[/de][en]Integrated SEO EN[/en]' );
		update_post_meta( $page_id, '_pwseo_description', '[de]Integrierte Beschreibung DE[/de][en]Integrated description EN[/en]' );
		$urls  = array( 'en' => pwmlang_with_language( 'en', static fn(): string => pwmlang_get_exact_post_url( $page_id ) ), 'de' => pwmlang_with_language( 'de', static fn(): string => pwmlang_get_exact_post_url( $page_id ) ) );
		$homes = array( 'en' => pwmlang_get_language_home_url( 'en' ), 'de' => pwmlang_get_language_home_url( 'de' ) );
		self::assertNotSame( $urls['en'], $urls['de'] );
		$cases = array(
			'en' => array( 'Integrated English', 'Integrated SEO EN', 'Integrated description EN', 'en-US', 'en_US', 'Home EN' ),
			'de' => array( 'Integriert Deutsch', 'SEO Integriert DE', 'Integrierte Beschreibung DE', 'de-DE', 'de_DE', 'Startseite DE' ),
		);
		foreach ( $cases as $lang => list( $title, $seo_title, $description, $in_lang, $og_locale, $home_label ) ) {
			$head    = $this->capture_head( $urls[ $lang ] );
			$webpage = $this->node_of_type( $this->extract_graph( $head ), 'WebPage' );
			self::assertIsArray( $webpage );
			self::assertSame( $title, $webpage['name'] ?? null );
			self::assertSame( $in_lang, $webpage['inLanguage'] ?? null );
			self::assertSame( array(), $this->relationship_ids( $webpage, 'workTranslation' ) );
			self::assertSame( array(), $this->relationship_ids( $webpage, 'translationOfWork' ) );
			self::assertStringContainsString( $seo_title, $this->extract_title( $head ) );
			self::assertStringContainsString( $seo_title, $this->meta_content( $head, 'property', 'og:title' ) );
			foreach ( array( array( 'name', 'description', $description ), array( 'property', 'og:description', $description ), array( 'property', 'og:locale', $og_locale ) ) as list( $a, $v, $exp ) ) {
				self::assertSame( $exp, $this->meta_content( $head, $a, $v ) );
			}
			self::assertStringContainsString( $title, $this->assert_breadcrumb_home( $page_id, $homes[ $lang ], $home_label ) );
		}
		$discovered = array_column( ( new Url_Discovery( $this->language_provider() ) )->get_urls(), 'url' );
		self::assertContains( $urls['en'], $discovered );
		self::assertContains( $urls['de'], $discovered );
		$terms = $this->create_linked_cornerstone_terms( 'Integrated Articles EN', 'Integrierte Artikel DE' );
		self::assertNotWPError( pwmlang_with_language( 'en', static fn(): array|\WP_Error => wp_set_object_terms( $page_id, array( $terms['en'] ), Cornerstone_Feature::TAXONOMY ) ) );
		clean_term_cache( array( $terms['en'], $terms['de'] ), Cornerstone_Feature::TAXONOMY );
		$lines           = array_values( array_filter( explode( "\n", $this->build_llms_txt() ), static fn( string $line ): bool => str_contains( $line, $urls['en'] ) ) );
		$integrated_line = $lines[0] ?? null;
		self::assertIsString( $integrated_line );
		self::assertStringContainsString( 'Integrated English', $integrated_line );
		self::assertStringNotContainsString( $urls['de'], $integrated_line );
		self::assertStringNotContainsString( '| [DE]', $integrated_line );
	}

	public function test_off_mode_cornerstone_writes_leave_formerly_linked_siblings_untouched(): void {
		$source_page = $this->create_post( 'Off Mode Source EN', '<p>English.</p>', 'page', 'off-mode-en' );
		$target_page = $this->create_linked_translation( $source_page, 'de', 'Off Mode Target DE', '<p>Deutsch.</p>' );
		$terms       = $this->create_linked_cornerstone_terms( 'Off Mode Articles EN', 'Off Mode Artikel DE' );

		$linked_map = pwmlang_get_post_translations( $source_page );
		ksort( $linked_map );
		self::assertSame( array( 'de' => $target_page, 'en' => $source_page ), $linked_map );
		$this->configure_presswow( array( 'post' => 'linked' ), array( Cornerstone_Feature::TAXONOMY => 'linked' ) );
		self::assertSame( 'off', pwmlang_get_post_type_mode( 'page' ) );
		self::assertSame( array(), pwmlang_get_post_translations( $source_page ) );
		self::assertSame( array(), pwmlang_get_post_translations( $target_page ) );
		self::assertNotWPError( wp_set_object_terms( $source_page, array( $terms['en'] ), Cornerstone_Feature::TAXONOMY ) );

		$target_terms_de = $this->cornerstone_term_ids( $target_page, 'de' );
		self::assertContains( $terms['en'], $this->cornerstone_term_ids( $source_page, 'en' ) );
		self::assertNotContains( $terms['de'], $target_terms_de );
		self::assertNotContains( $terms['en'], $target_terms_de );
		self::assertNotContains( $terms['en'], $this->cornerstone_term_ids( $target_page, 'en' ) );
	}

	private function configure_presswow( array $post_type_modes, array $taxonomy_modes ): void {
		$settings = get_option( 'pwmlang_settings', array() );
		$settings = array_merge( is_array( $settings ) ? $settings : array(), array(
			'languages' => array(
				'en' => array( 'code' => 'en', 'locale' => 'en_US', 'name' => 'English', 'native_name' => 'English', 'direction' => 'ltr', 'position' => 0, 'active' => true, 'flag' => 'en' ),
				'de' => array( 'code' => 'de', 'locale' => 'de_DE', 'name' => 'Deutsch', 'native_name' => 'Deutsch', 'direction' => 'ltr', 'position' => 1, 'active' => true, 'flag' => 'de' ),
			),
			'default_language' => 'en', 'post_type_modes' => $post_type_modes, 'taxonomy_modes' => $taxonomy_modes,
		) );
		update_option( 'pwmlang_settings', $settings, false );
		wp_cache_flush_group( 'pwmlang_languages' );
		$provider = $this->language_provider();
		if ( $provider instanceof PressWOW_Multilanguage_Provider ) {
			$provider->reset_cache();
		}
	}

	private function language_provider(): Language_Provider_Interface {
		$provider = Plugin::instance()->get_service( 'language_provider' );
		self::assertInstanceOf( Language_Provider_Interface::class, $provider );
		return $provider;
	}

	private function feature( string $slug ): ?object {
		$loader = Plugin::instance()->get_service( 'feature_loader' );
		self::assertInstanceOf( Feature_Loader::class, $loader );
		return $loader->get_feature( $slug );
	}

	private function render_feature_settings( string $slug ): string {
		$feature = $this->feature( $slug );
		self::assertInstanceOf( Settings_Feature_Interface::class, $feature );
		ob_start();
		$feature->render_settings();
		return (string) ob_get_clean();
	}

	private function create_post( string $title, string $content, string $post_type = 'post', string $slug = '' ): int {
		$args = array( 'post_type' => $post_type, 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content );
		return (int) self::factory()->post->create( '' !== $slug ? array_merge( $args, array( 'post_name' => $slug ) ) : $args );
	}

	private function rest_post( string $route, array $body, int $expected_status, array $query = array() ): array {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_query_params( $query );
		$request->set_body_params( $body );
		$response = rest_do_request( $request );
		self::assertSame( $expected_status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		return (array) $response->get_data();
	}

	private function create_linked_translation( int $source_id, string $language, string $title, string $content ): int {
		self::assertTrue( pwmlang_set_post_language( $source_id, 'en' ) );
		$target_id = (int) $this->rest_post( '/pwmlang/v1/translations/posts/' . $source_id . '/create', array( 'language' => $language ), 201 )['id'];
		self::assertNotWPError( wp_update_post( array( 'ID' => $target_id, 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content ), true ) );
		return $target_id;
	}

	private function create_linked_cornerstone_terms( string $en_name, string $de_name ): array {
		$en_term = wp_insert_term( $en_name, Cornerstone_Feature::TAXONOMY );
		$de_term = wp_insert_term( $de_name, Cornerstone_Feature::TAXONOMY );
		self::assertIsArray( $en_term );
		self::assertIsArray( $de_term );
		$en_id = (int) $en_term['term_id'];
		$de_id = (int) $de_term['term_id'];
		self::assertTrue( pwmlang_set_term_language( $en_id, Cornerstone_Feature::TAXONOMY, 'en' ) );
		self::assertTrue( pwmlang_set_term_language( $de_id, Cornerstone_Feature::TAXONOMY, 'de' ) );
		$this->rest_post( '/pwmlang/v1/translations/term/' . $en_id . '/link', array( 'target_id' => $de_id, 'language' => 'de' ), 200, array( 'taxonomy' => Cornerstone_Feature::TAXONOMY ) );
		return array( 'en' => $en_id, 'de' => $de_id );
	}

	private function cornerstone_term_ids( int $post_id, string $language ): array {
		return pwmlang_with_language( $language, static fn(): array => wp_get_object_terms( $post_id, Cornerstone_Feature::TAXONOMY, array( 'fields' => 'ids' ) ) );
	}

	private function capture_head( string $url ): string {
		$this->go_to( $url );
		self::assertTrue( is_singular(), 'Expected singular query for URL: ' . $url );
		$collector = Plugin::instance()->get_service( 'graph_collector' );
		if ( $collector instanceof \PressWOW\SEO\Schema\Graph_Collector && ! has_action( 'wp_head', array( $collector, 'output_graph' ) ) ) {
			$collector->register_hooks();
		}
		ob_start();
		do_action( 'wp_head' );
		return (string) ob_get_clean();
	}

	private function extract_graph( string $head ): array {
		preg_match_all( '#<script type="application/ld\+json">(.*?)</script>#s', $head, $matches );
		self::assertCount( 1, $matches[1], 'Expected exactly one JSON-LD block.' );
		$decoded = json_decode( $matches[1][0], true );
		self::assertIsArray( $decoded );
		self::assertArrayHasKey( '@graph', $decoded );
		self::assertIsArray( $decoded['@graph'] );
		return $decoded['@graph'];
	}

	private function node_of_type( array $graph, string $type ): ?array {
		foreach ( $graph as $node ) {
			$node_type = $node['@type'] ?? null;
			if ( $type === $node_type || ( is_array( $node_type ) && in_array( $type, $node_type, true ) ) ) {
				return $node;
			}
		}
		return null;
	}

	private function relationship_ids( array $node, string $key ): array {
		$value = $node[ $key ] ?? null;
		$items = is_array( $value ) ? ( isset( $value['@id'] ) ? array( $value ) : $value ) : array();
		return array_values( array_filter( array_map( static fn( mixed $i ): ?string => is_array( $i ) && isset( $i['@id'] ) && is_string( $i['@id'] ) ? $i['@id'] : null, $items ) ) );
	}

	private function extract_title( string $head ): string {
		return 1 === preg_match( '#<title[^>]*>(.*?)</title>#is', $head, $m ) ? html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
	}

	private function meta_content( string $head, string $attr, string $value ): string {
		$pattern = sprintf( '#<meta\s+[^>]*%s="%s"[^>]*content="([^"]*)"[^>]*>#i', preg_quote( $attr, '#' ), preg_quote( $value, '#' ) );
		return 1 === preg_match( $pattern, $head, $m ) ? html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
	}

	private function assert_breadcrumb_home( int $post_id, string $expected_href, string $expected_label ): string {
		$post = get_post( $post_id );
		self::assertInstanceOf( WP_Post::class, $post );
		$html = do_blocks( $post->post_content );
		self::assertSame( 1, preg_match( '#<a\s+[^>]*href="([^"]+)"[^>]*>(.*?)</a>#is', $html, $m ), 'Expected breadcrumb home link in: ' . $html );
		self::assertSame( $expected_href, html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		self::assertSame( $expected_label, trim( wp_strip_all_tags( html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) );
		return $html;
	}

	private function build_llms_txt(): string {
		$feature = $this->feature( 'llms-txt' );
		self::assertInstanceOf( Llms_Txt_Feature::class, $feature );
		return (string) pwmlang_with_language( 'en', static fn(): string => $feature->build_output() );
	}
}
