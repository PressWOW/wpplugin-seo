<?php
/**
 * Language provider integration tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Language\Language_Detector;
use PressWOW\SEO\Language\Null_Provider;

final class LanguageProviderIntegrationTest extends WP_UnitTestCase {

	public function test_detector_uses_null_provider_without_language_plugin(): void {
		$provider = ( new Language_Detector() )->detect();

		$this->assertInstanceOf( Null_Provider::class, $provider );
		$this->assertFalse( $provider->is_multilingual() );
		$this->assertSame( $provider->get_default_language(), $provider->get_current_language() );
		$this->assertSame( $provider->get_active_languages(), array( $provider->get_current_language() ) );
		$this->assertSame( '', $provider->get_language_flag( $provider->get_current_language() ) );
		$this->assertNotSame( '', $provider->get_language_name( $provider->get_current_language() ) );
	}
}
