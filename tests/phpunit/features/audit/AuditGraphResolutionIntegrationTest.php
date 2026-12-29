<?php
/**
 * End-to-end audit tests for @graph @id reference resolution.
 *
 * Takes the plugin's real unified JSON-LD @graph for representative pages,
 * serializes it into a `<script type="application/ld+json">` block as wp_head
 * does, and feeds that HTML through the full audit pipeline
 * (Meta_Extractor -> Schema_Validator -> Checks -> Schema_Presenter).
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Checks\Google_News_Check;
use PressWOW\SEO\Audit\Checks\Google_Preview;
use PressWOW\SEO\Audit\Checks\Json_Ld_Check;
use PressWOW\SEO\Audit\Meta_Extractor;
use PressWOW\SEO\Audit\Schema_Presenter;
use PressWOW\SEO\Audit\Schema_Validator;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Features\Schema\Feature as Schema_Feature;
use PressWOW\SEO\Features\SchemaArticle\Feature as Schema_Article_Feature;
use PressWOW\SEO\Features\SchemaPost\Feature as Schema_Post_Feature;
use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Providers\Person_Provider;
use PressWOW\SEO\Schema\Providers\WebPage_Provider;
use PressWOW\SEO\Schema\Schema_Context;

final class AuditGraphResolutionIntegrationTest extends WP_UnitTestCase {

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

	private function create_post_with_thumbnail( string $title, string $author_name, string $content = '' ): int {
		$author_id = self::factory()->user->create(
			array(
				'display_name' => $author_name,
				'role'         => 'author',
			)
		);
		$post_id   = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $content,
				'post_author'  => $author_id,
			)
		);
		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		set_post_thumbnail( $post_id, $attachment_id );

		return $post_id;
	}

	private function render_graph_html( string $lang_attr = 'en-US' ): string {
		$lang      = $this->make_language_provider();
		$collector = new Graph_Collector( $lang );

		$collector->register_provider( new Person_Provider(), 20 );
		$collector->register_provider( new WebPage_Provider(), 30 );
		$collector->register_provider( new Schema_Feature( $lang ), 10 );

		$schema_post    = new Schema_Post_Feature( $lang );
		$schema_article = new Schema_Article_Feature( $lang );
		$schema_article->set_schema_post_feature( $schema_post );
		$collector->register_provider( $schema_article, 50 );

		$graph = $collector->build_graph( Schema_Context::for_current_request( $lang ) );
		$json  = wp_json_encode( $graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );
		$this->assertIsString( $json );

		return '<!doctype html><html lang="' . esc_attr( $lang_attr ) . '"><head>'
			. '<title>Graph Page</title>'
			. '<script type="application/ld+json">' . $json . '</script>'
			. '</head><body><h1>Graph Page</h1></body></html>';
	}

	/**
	 * @param array<int, array<string, mixed>> $items Flattened JSON-LD items.
	 * @return array<string, mixed>|null
	 */
	private function find_item( array $items, string $type ): ?array {
		foreach ( $items as $item ) {
			$item_type = $item['@type'] ?? '';
			if ( $item_type === $type || ( is_array( $item_type ) && in_array( $type, $item_type, true ) ) ) {
				return $item;
			}
		}

		return null;
	}

	public function test_blog_post_graph_resolves_author_publisher_and_image(): void {
		update_option( 'pwseo_schema_article_post', 'BlogPosting' );
		update_option( 'pwseo_schema_website_enabled', true );
		update_option( 'blogname', 'Graph Test Publisher' );

		$post_id = $this->create_post_with_thumbnail(
			'A Linked Blog Post',
			'Jane Reporter',
			'Some body copy about the audit pipeline and linked entities.'
		);
		$url     = (string) get_permalink( $post_id );
		$this->go_to( $url );

		$meta    = new Meta_Extractor( $this->render_graph_html(), $url );
		$article = $this->find_item( $meta->get_json_ld(), 'BlogPosting' );
		$this->assertNotNull( $article );

		$this->assertIsArray( $article['author'] );
		$this->assertSame( 'Person', $article['author']['@type'] );
		$this->assertSame( 'Jane Reporter', $article['author']['name'] );
		$this->assertArrayHasKey( '@id', $article['author'] );

		$this->assertIsArray( $article['publisher'] );
		$publisher_type = $article['publisher']['@type'];
		$this->assertContains(
			is_array( $publisher_type ) ? ( $publisher_type[0] ?? '' ) : $publisher_type,
			array( 'Organization', 'LocalBusiness' )
		);
		$this->assertSame( 'Graph Test Publisher', $article['publisher']['name'] );

		$this->assertIsArray( $article['image'] );
		$this->assertSame( 'ImageObject', $article['image']['@type'] );
		$this->assertStringStartsWith( 'http', (string) ( $article['image']['url'] ?? '' ) );

		$this->assertIsArray( $article['isPartOf'] );
		$this->assertSame( 'WebPage', $article['isPartOf']['@type'] );
	}

	public function test_validator_json_ld_check_and_presenter_handle_resolved_article(): void {
		update_option( 'pwseo_schema_article_post', 'BlogPosting' );
		update_option( 'pwseo_schema_website_enabled', true );
		update_option( 'blogname', 'Presenter Publisher' );

		$post_id = $this->create_post_with_thumbnail( 'Presented Post', 'Visible Byline' );
		$url     = (string) get_permalink( $post_id );
		$this->go_to( $url );

		$html    = $this->render_graph_html();
		$meta    = new Meta_Extractor( $html, $url );
		$article = $this->find_item( $meta->get_json_ld(), 'BlogPosting' );
		$this->assertNotNull( $article );

		$validator  = new Schema_Validator();
		$validation = $validator->validate( $article );
		$this->assertSame( 'green', $validation['status'] );
		$this->assertContains( 'author', $validation['present_recommended'] );
		$this->assertContains( 'image', $validation['present_recommended'] );
		$this->assertContains( 'headline', $validation['present_recommended'] );
		$this->assertContains( 'datePublished', $validation['present_recommended'] );
		$this->assertSame( array(), $validation['missing_recommended'] );

		$result = ( new Json_Ld_Check() )->run( $this->fetcher( $html ), $url );
		$this->assertNotSame( Audit_Result::STATUS_RED, $result->status );
		$this->assertStringContainsString( 'Visible Byline', $result->html );
		$this->assertStringContainsString( 'Presenter Publisher', $result->html );

		$card = ( new Schema_Presenter() )->render_card( $article, $validation );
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
		$url       = (string) get_permalink( $post_id );
		$this->go_to( $url );

		$fetcher = $this->fetcher( $this->render_graph_html() );

		$byline = ( new Google_News_Check( Google_News_Check::RULE_BYLINE ) )->run( $fetcher, $url );
		$this->assertSame( Audit_Result::STATUS_GREEN, $byline->status );
		$this->assertStringContainsString( 'News Author', $byline->html );

		$publisher = ( new Google_News_Check( Google_News_Check::RULE_PUBLISHER ) )->run( $fetcher, $url );
		$this->assertSame( Audit_Result::STATUS_GREEN, $publisher->status );
		$this->assertStringContainsString( 'News Desk', $publisher->html );
	}

	public function test_homepage_graph_resolves_website_publisher_and_preview(): void {
		update_option( 'pwseo_schema_website_enabled', true );
		update_option( 'blogname', 'Homepage Org' );

		$url = home_url( '/' );
		$this->go_to( $url );

		$html    = $this->render_graph_html();
		$meta    = new Meta_Extractor( $html, $url );
		$website = $this->find_item( $meta->get_json_ld(), 'WebSite' );
		$this->assertNotNull( $website );

		$this->assertIsArray( $website['publisher'] );
		$publisher_type = $website['publisher']['@type'];
		$this->assertContains(
			is_array( $publisher_type ) ? ( $publisher_type[0] ?? '' ) : $publisher_type,
			array( 'Organization', 'LocalBusiness' )
		);
		$this->assertSame( 'Homepage Org', $website['publisher']['name'] );

		$preview = ( new Google_Preview() )->run( $this->fetcher( $html ), $url );
		$this->assertStringContainsString( 'Homepage Org', $preview->html );
	}
}
