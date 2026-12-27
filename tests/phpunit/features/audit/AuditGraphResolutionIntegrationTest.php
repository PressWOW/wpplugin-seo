<?php
/**
 * End-to-end audit tests for @graph @id reference resolution.
 *
 * These tests take the plugin's REAL unified JSON-LD @graph for representative
 * pages, serialize it into a `<script type="application/ld+json">` block exactly
 * as wp_head would, and feed that HTML through the full audit pipeline
 * (Meta_Extractor flatten + ref-resolution -> Schema_Validator -> Checks ->
 * Schema_Presenter). They prove that author / publisher / image references are
 * resolved into inline entity data instead of bare @id stubs, that validation
 * reports the plugin's own output as GREEN, and that the presenter renders the
 * linked entity data.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Audit\Checks\Eeat_Check;
use PressWOW\SEO\Audit\Checks\Google_News_Check;
use PressWOW\SEO\Audit\Checks\Google_Preview;
use PressWOW\SEO\Audit\Checks\Json_Ld_Check;
use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Meta_Extractor;
use PressWOW\SEO\Audit\Schema_Presenter;
use PressWOW\SEO\Audit\Schema_Validator;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Features\Schema\Feature as Schema_Feature;
use PressWOW\SEO\Features\SchemaArticle\Feature as Schema_Article_Feature;
use PressWOW\SEO\Features\SchemaPost\Feature as Schema_Post_Feature;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Providers\Person_Provider;
use PressWOW\SEO\Schema\Providers\WebPage_Provider;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;

final class AuditGraphResolutionIntegrationTest extends WP_UnitTestCase {

	/**
	 * Build a fetcher that returns one fixed HTML body for any audited URL.
	 */
	private function fetcher( string $body ): Url_Fetcher {
		return new class( $body ) extends Url_Fetcher {
			public function __construct( private string $body ) {}

			public function fetch( string $url ): array|\WP_Error {
				return array(
					'body'        => $this->body,
					'status_code' => 200,
					'headers'     => array( 'content-type' => 'text/html; charset=UTF-8' ),
				);
			}

			public function get_body( string $url ): string {
				return $this->body;
			}

			public function get_status_code( string $url ): int {
				return 200;
			}

			public function get_headers( string $url ): array {
				return array( 'content-type' => 'text/html; charset=UTF-8' );
			}
		};
	}

	private function make_language_provider( string $current = 'en' ): Null_Provider {
		return new class( $current ) extends Null_Provider {
			public function __construct( private string $current ) {}

			public function get_active_languages(): array {
				return array( $this->current );
			}

			public function get_current_language(): string {
				return $this->current;
			}

			public function get_default_language(): string {
				return $this->current;
			}
		};
	}

	/**
	 * Build the REAL unified @graph for the current request using the live
	 * providers and schema features, then wrap it in a JSON-LD script block —
	 * the exact HTML wp_head emits and the audit fetches.
	 *
	 * @return string A minimal HTML document carrying the unified @graph.
	 */
	private function render_graph_html( string $url, string $lang_attr = 'en-US' ): string {
		$lang      = $this->make_language_provider();
		$collector = new Graph_Collector( $lang );

		// Live core providers (Person, WebPage) plus the schema features that
		// assemble Organization/WebSite and the Article node. This mirrors the
		// production registration in Plugin::register_core_graph_providers().
		$collector->register_provider( new Person_Provider(), 20 );
		$collector->register_provider( new WebPage_Provider(), 30 );
		$collector->register_provider( new Schema_Feature( $lang ), 10 );

		$schema_post    = new Schema_Post_Feature( $lang );
		$schema_article = new Schema_Article_Feature( $lang );
		$schema_article->set_schema_post_feature( $schema_post );
		$collector->register_provider( $schema_article, 50 );

		$graph = $collector->build_graph( Schema_Context::for_current_request( $lang ) );

		$json = wp_json_encode( $graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );
		$this->assertIsString( $json );

		return '<!doctype html><html lang="' . esc_attr( $lang_attr ) . '"><head>'
		. '<title>Graph Page</title>'
		. '<script type="application/ld+json">' . $json . '</script>'
		. '</head><body><h1>Graph Page</h1></body></html>';
	}

	/**
	 * Locate the first flattened item of a given @type.
	 *
	 * @param array<int, array<string, mixed>> $items Flattened JSON-LD items.
	 * @param string                           $type  Schema @type.
	 * @return array<string, mixed>|null
	 */
	private function find_item( array $items, string $type ): ?array {
		foreach ( $items as $item ) {
			$item_type = $item['@type'] ?? '';
			if ( $item_type === $type ) {
				return $item;
			}
			if ( is_array( $item_type ) && in_array( $type, $item_type, true ) ) {
				return $item;
			}
		}

		return null;
	}

	public function test_blog_post_graph_resolves_author_publisher_and_image(): void {
		update_option( 'pwseo_schema_article_post', 'BlogPosting' );
		update_option( 'pwseo_schema_website_enabled', true );
		update_option( 'blogname', 'Graph Test Publisher' );

		$author_id = self::factory()->user->create(
			array(
				'display_name' => 'Jane Reporter',
				'role'         => 'author',
			)
		);
		$post_id   = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'A Linked Blog Post',
				'post_content' => 'Some body copy about the audit pipeline and linked entities.',
				'post_author'  => $author_id,
			)
		);

		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		set_post_thumbnail( $post_id, $attachment_id );

		$url = (string) get_permalink( $post_id );
		$this->go_to( $url );

		$html = $this->render_graph_html( $url );
		$meta = new Meta_Extractor( $html, $url );

		$items   = $meta->get_json_ld();
		$article = $this->find_item( $items, 'BlogPosting' );
		$this->assertNotNull( $article, 'Article node must be present in the flattened graph.' );

		// Author was a bare @id stub in the raw graph; after resolution it is the
		// full Person node with a real name.
		$this->assertIsArray( $article['author'] );
		$this->assertSame( 'Person', $article['author']['@type'] );
		$this->assertSame( 'Jane Reporter', $article['author']['name'] );
		$this->assertArrayHasKey( '@id', $article['author'] );

		// Publisher resolved to the Organization node.
		$this->assertIsArray( $article['publisher'] );
		$publisher_type = $article['publisher']['@type'];
		$this->assertContains(
			is_array( $publisher_type ) ? ( $publisher_type[0] ?? '' ) : $publisher_type,
			array( 'Organization', 'LocalBusiness' )
		);
		$this->assertSame( 'Graph Test Publisher', $article['publisher']['name'] );

		// Image resolved to the primary ImageObject with a real URL.
		$this->assertIsArray( $article['image'] );
		$this->assertSame( 'ImageObject', $article['image']['@type'] );
		$this->assertArrayHasKey( 'url', $article['image'] );
		$this->assertStringStartsWith( 'http', (string) $article['image']['url'] );

		// isPartOf / mainEntityOfPage resolved to the WebPage node.
		$this->assertIsArray( $article['isPartOf'] );
		$this->assertSame( 'WebPage', $article['isPartOf']['@type'] );
	}

	public function test_validator_reports_resolved_article_as_green(): void {
		update_option( 'pwseo_schema_article_post', 'Article' );
		update_option( 'pwseo_schema_website_enabled', true );

		$author_id     = self::factory()->user->create( array( 'display_name' => 'Green Author' ) );
		$post_id       = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Green Article',
				'post_author' => $author_id,
			)
		);
		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		set_post_thumbnail( $post_id, $attachment_id );

		$url = (string) get_permalink( $post_id );
		$this->go_to( $url );

		$html = $this->render_graph_html( $url );
		$meta = new Meta_Extractor( $html, $url );

		$validator = new Schema_Validator();
		$article   = $this->find_item( $meta->get_json_ld(), 'Article' );
		$this->assertNotNull( $article );

		$validation = $validator->validate( $article );

		$this->assertSame( 'green', $validation['status'], 'Resolved article should validate green.' );
		$this->assertContains( 'author', $validation['present_recommended'] );
		$this->assertContains( 'image', $validation['present_recommended'] );
		$this->assertContains( 'headline', $validation['present_recommended'] );
		$this->assertContains( 'datePublished', $validation['present_recommended'] );
		$this->assertSame( array(), $validation['missing_recommended'] );
	}

	public function test_json_ld_check_reports_green_and_presenter_shows_entity_data(): void {
		update_option( 'pwseo_schema_article_post', 'BlogPosting' );
		update_option( 'pwseo_schema_website_enabled', true );
		update_option( 'blogname', 'Presenter Publisher' );

		$author_id     = self::factory()->user->create( array( 'display_name' => 'Visible Byline' ) );
		$post_id       = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Presented Post',
				'post_author' => $author_id,
			)
		);
		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		set_post_thumbnail( $post_id, $attachment_id );

		$url = (string) get_permalink( $post_id );
		$this->go_to( $url );

		$html    = $this->render_graph_html( $url );
		$fetcher = $this->fetcher( $html );

		// Json_Ld_Check runs the same flatten + resolve path. It aggregates over the
		// whole graph, so the overall status is green or yellow (a non-Article node
		// may lack an optional recommended field) but never red on valid output.
		$result = ( new Json_Ld_Check() )->run( $fetcher, $url );
		$this->assertNotSame( Audit_Result::STATUS_RED, $result->status );
		// The author Person name (resolved entity data) appears in the rendered cards.
		$this->assertStringContainsString( 'Visible Byline', $result->html );
		$this->assertStringContainsString( 'Presenter Publisher', $result->html );

		// Presenter on the resolved article alone shows linked entity data, not a bare @id.
		$meta      = new Meta_Extractor( $html, $url );
		$article   = $this->find_item( $meta->get_json_ld(), 'BlogPosting' );
		$presenter = new Schema_Presenter();
		$validator = new Schema_Validator();
		$card      = $presenter->render_card( $article, $validator->validate( $article ) );

		$this->assertStringContainsString( 'Visible Byline', $card );
		$this->assertStringContainsString( 'Presenter Publisher', $card );
	}

	public function test_google_news_checks_read_resolved_author_and_publisher(): void {
		update_option( 'pwseo_schema_article_post', 'NewsArticle' );
		update_option( 'pwseo_schema_website_enabled', true );
		update_option( 'blogname', 'News Desk' );

		$author_id = self::factory()->user->create( array( 'display_name' => 'News Author' ) );
		$post_id   = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Breaking Story',
				'post_author' => $author_id,
			)
		);

		$url = (string) get_permalink( $post_id );
		$this->go_to( $url );

		$html    = $this->render_graph_html( $url );
		$fetcher = $this->fetcher( $html );

		$byline = ( new Google_News_Check( Google_News_Check::RULE_BYLINE ) )->run( $fetcher, $url );
		$this->assertSame( Audit_Result::STATUS_GREEN, $byline->status );
		// The resolved author name is rendered, not the "Author object found" fallback.
		$this->assertStringContainsString( 'News Author', $byline->html );
		$this->assertStringNotContainsString( 'Author object found', $byline->html );

		$publisher = ( new Google_News_Check( Google_News_Check::RULE_PUBLISHER ) )->run( $fetcher, $url );
		$this->assertSame( Audit_Result::STATUS_GREEN, $publisher->status );
		$this->assertStringContainsString( 'News Desk', $publisher->html );
		$this->assertStringNotContainsString( 'Publisher object found', $publisher->html );
	}

	public function test_eeat_author_extraction_uses_resolved_person(): void {
		update_option( 'pwseo_schema_article_post', 'Article' );

		$author_id = self::factory()->user->create( array( 'display_name' => 'Eeat Author' ) );
		$post_id   = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Eeat Post',
				'post_author' => $author_id,
			)
		);

		$url = (string) get_permalink( $post_id );
		$this->go_to( $url );

		$html = $this->render_graph_html( $url );
		$meta = new Meta_Extractor( $html, $url );

		$check      = new Eeat_Check();
		$reflection = new ReflectionMethod( $check, 'extract_meta_author' );
		$author     = $reflection->invoke( $check, $meta );

		// Before resolution this returned '' (the stub had no name). Now it
		// surfaces the resolved Person name.
		$this->assertSame( 'Eeat Author', $author );
	}

	public function test_homepage_graph_resolves_website_publisher(): void {
		update_option( 'pwseo_schema_website_enabled', true );
		update_option( 'blogname', 'Homepage Org' );

		$url = home_url( '/' );
		$this->go_to( $url );

		$html = $this->render_graph_html( $url );
		$meta = new Meta_Extractor( $html, $url );

		$items   = $meta->get_json_ld();
		$website = $this->find_item( $items, 'WebSite' );
		$this->assertNotNull( $website );

		// WebSite.publisher was an @id ref to the Organization; now resolved inline.
		$this->assertIsArray( $website['publisher'] );
		$publisher_type = $website['publisher']['@type'];
		$this->assertContains(
			is_array( $publisher_type ) ? ( $publisher_type[0] ?? '' ) : $publisher_type,
			array( 'Organization', 'LocalBusiness' )
		);
		$this->assertSame( 'Homepage Org', $website['publisher']['name'] );

		// Google_Preview knowledge panel renders the resolved organization name.
		$fetcher = $this->fetcher( $html );
		$preview = ( new Google_Preview() )->run( $fetcher, $url );
		$this->assertStringContainsString( 'Homepage Org', $preview->html );
	}
}
