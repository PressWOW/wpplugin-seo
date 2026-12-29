<?php
/**
 * PressWOW Multi-Language provider tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

namespace {
	/** @var array<string, mixed> */
	$GLOBALS['pwseo_pwmlang_test_values'] = array();

	if ( ! function_exists( 'pwmlang_get_languages' ) ) {
		function pwmlang_get_languages( bool $active_only = true ): array { return (array) ( $GLOBALS['pwseo_pwmlang_test_values']['languages'] ?? array() ); }
	}
	if ( ! function_exists( 'pwmlang_get_language' ) ) {
		function pwmlang_get_language( string $code ): ?array { return $GLOBALS['pwseo_pwmlang_test_values']['language'][ $code ] ?? null; }
	}
	if ( ! function_exists( 'pwmlang_get_current_language' ) ) {
		function pwmlang_get_current_language(): string { return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['current'] ?? '' ); }
	}
	if ( ! function_exists( 'pwmlang_get_default_language' ) ) {
		function pwmlang_get_default_language(): string { return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['default'] ?? '' ); }
	}
	if ( ! function_exists( 'pwmlang_get_language_home_url' ) ) {
		function pwmlang_get_language_home_url( string $code ): string { return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['homes'][ $code ] ?? '' ); }
	}
	if ( ! function_exists( 'pwmlang_get_post_language' ) ) {
		function pwmlang_get_post_language( int $post_id ): string { return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['post_language'][ $post_id ] ?? '' ); }
	}
	if ( ! function_exists( 'pwmlang_get_post_type_mode' ) ) {
		function pwmlang_get_post_type_mode( string $post_type ): string { return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['post_type_mode'][ $post_type ] ?? 'off' ); }
	}
	if ( ! function_exists( 'pwmlang_get_post_translations' ) ) {
		function pwmlang_get_post_translations( int $post_id ): array { return (array) ( $GLOBALS['pwseo_pwmlang_test_values']['post_translations'][ $post_id ] ?? array() ); }
	}
	if ( ! function_exists( 'pwmlang_get_post_translation' ) ) {
		function pwmlang_get_post_translation( int $post_id, string $language ): int { return (int) ( pwmlang_get_post_translations( $post_id )[ $language ] ?? 0 ); }
	}
	if ( ! function_exists( 'pwmlang_get_term_translation' ) ) {
		function pwmlang_get_term_translation( int $term_id, string $taxonomy, string $language ): int { return (int) ( $GLOBALS['pwseo_pwmlang_test_values']['term_translations'][ $taxonomy ][ $term_id ][ $language ] ?? 0 ); }
	}
	if ( ! function_exists( 'pwmlang_get_exact_post_url' ) ) {
		function pwmlang_get_exact_post_url( int $post_id ): string { return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['post_urls'][ $post_id ] ?? '' ); }
	}
	if ( ! function_exists( 'pwmlang_get_exact_term_url' ) ) {
		function pwmlang_get_exact_term_url( int $term_id, string $taxonomy ): string { return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['term_urls'][ $taxonomy ][ $term_id ] ?? '' ); }
	}
	if ( ! function_exists( 'pwmlang_with_language' ) ) {
		function pwmlang_with_language( string $language, callable $callback ): mixed {
			$GLOBALS['pwseo_pwmlang_test_values']['with_language'] = $language;
			return $callback();
		}
	}
}

namespace PressWOW\SEO\Tests {

	use PHPUnit\Framework\TestCase;
	use PressWOW\SEO\Language\Language_Detector;
	use PressWOW\SEO\Language\PressWOW_Multilanguage_Provider;

	final class PressWOW_Multilanguage_Provider_Test extends TestCase {

		protected function setUp(): void {
			$en = array( 'code' => 'en', 'locale' => 'en_US', 'name' => 'English', 'flag_url' => 'https://example.test/en.svg' );
			$de = array( 'code' => 'de', 'locale' => 'de_DE', 'name' => 'Deutsch', 'flag_url' => 'https://example.test/de.svg' );

			$GLOBALS['pwseo_pwmlang_test_values'] = array(
				'languages'         => array( $en, $de ),
				'language'          => array( 'en' => $en, 'de' => $de ),
				'current'           => 'de',
				'default'           => 'en',
				'homes'             => array( 'de' => 'https://example.test/de/' ),
				'post_language'     => array( 10 => 'en' ),
				'post_type_mode'    => array( 'post' => 'linked', 'page' => 'integrated' ),
				'post_translations' => array( 10 => array( 'en' => 10, 'de' => 11 ) ),
				'term_translations' => array( 'category' => array( 20 => array( 'en' => 19, 'de' => 20 ) ) ),
				'post_urls'         => array( 10 => 'https://example.test/en/post/' ),
				'term_urls'         => array( 'category' => array( 20 => 'https://example.test/de/category/news/' ) ),
			);
		}

		public function test_delegates_language_and_object_contracts(): void {
			$provider = new PressWOW_Multilanguage_Provider();

			$this->assertTrue( $provider->is_multilingual() );
			$this->assertSame( array( 'en', 'de' ), $provider->get_active_languages() );
			$this->assertSame( 'de', $provider->get_current_language() );
			$this->assertSame( 'en', $provider->get_default_language() );
			$this->assertSame( 'Deutsch', $provider->get_language_name( 'de' ) );
			$this->assertSame( 'de_DE', $provider->get_language_locale( 'de' ) );
			$this->assertSame( 'https://example.test/de.svg', $provider->get_language_flag( 'de' ) );
			$this->assertSame( 'https://example.test/de/', $provider->get_language_home_url( 'de' ) );
			$this->assertSame( 'en', $provider->get_post_language( 10 ) );
			$this->assertSame( 'linked', $provider->get_post_type_mode( 'post' ) );
			$this->assertSame( 'integrated', $provider->get_post_type_mode( 'page' ) );
			$this->assertSame( array( 'en' => 10, 'de' => 11 ), $provider->get_post_translations( 10 ) );
			$this->assertSame( 11, $provider->get_post_translation( 10, 'de' ) );
			$this->assertSame( 19, $provider->get_term_translation( 20, 'category', 'en' ) );
			$this->assertSame( 'https://example.test/en/post/', $provider->get_exact_post_url( 10 ) );
			$this->assertSame( 'https://example.test/de/category/news/', $provider->get_exact_term_url( 20, 'category' ) );
		}

		/**
		 * @runInSeparateProcess
		 * @preserveGlobalState disabled
		 */
		public function test_query_scoping_and_detector_resolution(): void {
			defined( 'PWMLANG_VERSION' ) || define( 'PWMLANG_VERSION', '0.1-test' );
			$provider = ( new Language_Detector() )->detect();

			$this->assertInstanceOf( PressWOW_Multilanguage_Provider::class, $provider );
			$this->assertSame( array( 'post_type' => 'post', 'language' => 'de' ), $provider->add_language_query_arg( array( 'post_type' => 'post' ), 'de' ) );
			$this->assertSame( 'scoped', $provider->with_language( 'de', static fn(): string => 'scoped' ) );
			$this->assertSame( 'de', $GLOBALS['pwseo_pwmlang_test_values']['with_language'] );
		}
	}
}
