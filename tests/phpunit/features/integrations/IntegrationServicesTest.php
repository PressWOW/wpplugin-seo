<?php
/**
 * Cross-plugin integration service tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Connectors\Jetpack_Connector;
use PressWOW\SEO\Integrations\AI_Placeholders;
use PressWOW\SEO\Language\Language_Detector;
use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Services\Title_Resolver;

final class IntegrationServicesTest extends WP_UnitTestCase {

	public function test_jetpack_connector_reads_writes_and_reverse_syncs_meta(): void {
		$post_id   = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$connector = new Jetpack_Connector();

		$connector->write_meta(
			$post_id,
			array(
				'_pwseo_title'       => 'Jetpack Title',
				'_pwseo_description' => 'Jetpack Description',
				'_pwseo_noindex'     => true,
			)
		);

		$this->assertSame( 'Jetpack Title', get_post_meta( $post_id, 'jetpack_seo_html_title', true ) );
		$this->assertSame( 'Jetpack Description', get_post_meta( $post_id, 'advanced_seo_description', true ) );
		$this->assertSame( '1', get_post_meta( $post_id, 'jetpack_seo_noindex', true ) );

		$this->assertSame(
			array(
				'_pwseo_title'       => 'Jetpack Title',
				'_pwseo_description' => 'Jetpack Description',
				'_pwseo_noindex'     => true,
			),
			$connector->read_meta( $post_id )
		);

		$active = new class() extends Jetpack_Connector {
			public function is_active(): bool {
				return true;
			}
		};
		$active->on_meta_update( 1, $post_id, 'advanced_seo_description', 'Synced Back' );
		$active->on_meta_update( 2, $post_id, 'jetpack_seo_noindex', '' );

		$this->assertSame( 'Synced Back', get_post_meta( $post_id, '_pwseo_description', true ) );
		$this->assertSame( '', get_post_meta( $post_id, '_pwseo_noindex', true ) );
	}

	public function test_ai_placeholders_register_separator_aliases(): void {
		update_option( 'pwseo_title_separator', 'custom' );
		update_option( 'pwseo_title_separator_custom', '//' );

		$placeholders = ( new AI_Placeholders( new Title_Resolver( new Null_Provider() ) ) )->register_placeholders( array() );

		$this->assertArrayHasKey( 'separator', $placeholders );
		$this->assertArrayHasKey( 'title_separator', $placeholders );
		$this->assertSame( '//', $placeholders['separator']( array() ) );
		$this->assertSame( '//', $placeholders['title_separator']( array() ) );
	}

	public function test_null_provider_and_language_detector_fallback_are_stable(): void {
		$provider = new Null_Provider();

		$this->assertSame( array( 'en' ), $provider->get_active_languages() );
		$this->assertSame( 'en', $provider->get_current_language() );
		$this->assertSame( 'en', $provider->get_default_language() );
		$this->assertFalse( $provider->is_multilingual() );
		$this->assertSame( '', $provider->get_language_flag( 'en' ) );
		$this->assertNotSame( '', $provider->get_language_name( 'en' ) );

		$this->assertInstanceOf( Null_Provider::class, ( new Language_Detector() )->detect() );
	}
}
