<?php
/**
 * PressWOW Multi-Language provider tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Language {

	/** @var array<string, mixed> */
	$GLOBALS['pwseo_pwmlang_test_values'] = array();

	function pwmlang_get_languages( bool $active_only = true ): array {
		return (array) ( $GLOBALS['pwseo_pwmlang_test_values']['languages'] ?? array() );
	}

	function pwmlang_get_language( string $code ): ?array {
		return $GLOBALS['pwseo_pwmlang_test_values']['language'][ $code ] ?? null;
	}

	function pwmlang_get_current_language(): string {
		return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['current'] ?? '' );
	}

	function pwmlang_get_default_language(): string {
		return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['default'] ?? '' );
	}

	function pwmlang_get_language_home_url( string $code ): string {
		return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['homes'][ $code ] ?? '' );
	}

	function pwmlang_get_post_language( int $post_id ): string {
		return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['post_language'][ $post_id ] ?? '' );
	}

	function pwmlang_get_term_language( int $term_id ): string {
		return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['term_language'][ $term_id ] ?? '' );
	}

	function pwmlang_get_post_type_mode( string $post_type ): string {
		return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['post_type_mode'][ $post_type ] ?? 'off' );
	}

	function pwmlang_get_taxonomy_mode( string $taxonomy ): string {
		return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['taxonomy_mode'][ $taxonomy ] ?? 'off' );
	}

	function pwmlang_get_post_translations( int $post_id ): array {
		return (array) ( $GLOBALS['pwseo_pwmlang_test_values']['post_translations'][ $post_id ] ?? array() );
	}

	function pwmlang_get_term_translations( int $term_id, string $taxonomy ): array {
		return (array) ( $GLOBALS['pwseo_pwmlang_test_values']['term_translations'][ $taxonomy ][ $term_id ] ?? array() );
	}

	function pwmlang_get_post_translation( int $post_id, string $language ): int {
		return (int) ( pwmlang_get_post_translations( $post_id )[ $language ] ?? 0 );
	}

	function pwmlang_get_term_translation( int $term_id, string $taxonomy, string $language ): int {
		return (int) ( pwmlang_get_term_translations( $term_id, $taxonomy )[ $language ] ?? 0 );
	}

	function pwmlang_get_exact_post_url( int $post_id ): string {
		return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['post_urls'][ $post_id ] ?? '' );
	}

	function pwmlang_get_exact_term_url( int $term_id, string $taxonomy ): string {
		return (string) ( $GLOBALS['pwseo_pwmlang_test_values']['term_urls'][ $taxonomy ][ $term_id ] ?? '' );
	}

	function pwmlang_with_language( string $language, callable $callback ): mixed {
		$GLOBALS['pwseo_pwmlang_test_values']['with_language'] = $language;
		return $callback();
	}

	function pwmlang_with_all_languages( callable $callback ): mixed {
		$GLOBALS['pwseo_pwmlang_test_values']['with_all_languages'] = true;
		return $callback();
	}
}

namespace {
	function pwmlang_get_languages( bool $active_only = true ): array { return \PressWOW\SEO\Language\pwmlang_get_languages( $active_only ); }
	function pwmlang_get_language( string $code ): ?array { return \PressWOW\SEO\Language\pwmlang_get_language( $code ); }
	function pwmlang_get_current_language(): string { return \PressWOW\SEO\Language\pwmlang_get_current_language(); }
	function pwmlang_get_default_language(): string { return \PressWOW\SEO\Language\pwmlang_get_default_language(); }
	function pwmlang_get_language_home_url( string $code ): string { return \PressWOW\SEO\Language\pwmlang_get_language_home_url( $code ); }
	function pwmlang_get_post_language( int $post_id ): string { return \PressWOW\SEO\Language\pwmlang_get_post_language( $post_id ); }
	function pwmlang_get_term_language( int $term_id ): string { return \PressWOW\SEO\Language\pwmlang_get_term_language( $term_id ); }
	function pwmlang_get_post_type_mode( string $post_type ): string { return \PressWOW\SEO\Language\pwmlang_get_post_type_mode( $post_type ); }
	function pwmlang_get_taxonomy_mode( string $taxonomy ): string { return \PressWOW\SEO\Language\pwmlang_get_taxonomy_mode( $taxonomy ); }
	function pwmlang_get_post_translations( int $post_id ): array { return \PressWOW\SEO\Language\pwmlang_get_post_translations( $post_id ); }
	function pwmlang_get_term_translations( int $term_id, string $taxonomy ): array { return \PressWOW\SEO\Language\pwmlang_get_term_translations( $term_id, $taxonomy ); }
	function pwmlang_get_post_translation( int $post_id, string $language ): int { return \PressWOW\SEO\Language\pwmlang_get_post_translation( $post_id, $language ); }
	function pwmlang_get_term_translation( int $term_id, string $taxonomy, string $language ): int { return \PressWOW\SEO\Language\pwmlang_get_term_translation( $term_id, $taxonomy, $language ); }
	function pwmlang_get_exact_post_url( int $post_id ): string { return \PressWOW\SEO\Language\pwmlang_get_exact_post_url( $post_id ); }
	function pwmlang_get_exact_term_url( int $term_id, string $taxonomy ): string { return \PressWOW\SEO\Language\pwmlang_get_exact_term_url( $term_id, $taxonomy ); }
	function pwmlang_with_language( string $language, callable $callback ): mixed { return \PressWOW\SEO\Language\pwmlang_with_language( $language, $callback ); }
	function pwmlang_with_all_languages( callable $callback ): mixed { return \PressWOW\SEO\Language\pwmlang_with_all_languages( $callback ); }
	function pll_languages_list( array $args = array() ): array { return array( 'en', 'de' ); }
}

namespace PressWOW\SEO\Tests {

	use PHPUnit\Framework\TestCase;
	use PressWOW\SEO\Language\Language_Detector;
	use PressWOW\SEO\Language\PressWOW_Multilanguage_Provider;

	final class PressWOW_Multilanguage_Provider_Test extends TestCase {

		protected function setUp(): void {
			$GLOBALS['pwseo_pwmlang_test_values'] = array(
				'languages' => array(
					array( 'code' => 'en', 'locale' => 'en_US', 'name' => 'English', 'flag_url' => 'https://example.test/en.svg' ),
					array( 'code' => 'de', 'locale' => 'de_DE', 'name' => 'Deutsch', 'flag_url' => 'https://example.test/de.svg' ),
				),
				'language' => array(
					'en' => array( 'code' => 'en', 'locale' => 'en_US', 'name' => 'English', 'flag_url' => 'https://example.test/en.svg' ),
					'de' => array( 'code' => 'de', 'locale' => 'de_DE', 'name' => 'Deutsch', 'flag_url' => 'https://example.test/de.svg' ),
				),
				'current' => 'de',
				'default' => 'en',
				'homes' => array( 'de' => 'https://example.test/de/' ),
				'post_language' => array( 10 => 'en' ),
				'term_language' => array( 20 => 'de' ),
				'post_type_mode' => array( 'post' => 'linked', 'page' => 'integrated' ),
				'taxonomy_mode' => array( 'category' => 'linked' ),
				'post_translations' => array( 10 => array( 'en' => 10, 'de' => 11 ) ),
				'term_translations' => array( 'category' => array( 20 => array( 'en' => 19, 'de' => 20 ) ) ),
				'post_urls' => array( 10 => 'https://example.test/en/post/' ),
				'term_urls' => array( 'category' => array( 20 => 'https://example.test/de/category/news/' ) ),
			);
		}

		public function test_exposes_documented_language_and_object_contracts(): void {
			$provider = new PressWOW_Multilanguage_Provider();

			$this->assertSame( array( 'en', 'de' ), $provider->get_active_languages() );
			$this->assertSame( 'de', $provider->get_current_language() );
			$this->assertSame( 'en', $provider->get_default_language() );
			$this->assertSame( 'Deutsch', $provider->get_language_name( 'de' ) );
			$this->assertSame( 'de_DE', $provider->get_language_locale( 'de' ) );
			$this->assertSame( 'https://example.test/de.svg', $provider->get_language_flag( 'de' ) );
			$this->assertSame( 'https://example.test/de/', $provider->get_language_home_url( 'de' ) );
			$this->assertSame( 'en', $provider->get_post_language( 10 ) );
			$this->assertSame( 'de', $provider->get_term_language( 20 ) );
			$this->assertSame( 'linked', $provider->get_post_type_mode( 'post' ) );
			$this->assertSame( 'integrated', $provider->get_post_type_mode( 'page' ) );
			$this->assertSame( 'linked', $provider->get_taxonomy_mode( 'category' ) );
			$this->assertSame( array( 'en' => 10, 'de' => 11 ), $provider->get_post_translations( 10 ) );
			$this->assertSame( 19, $provider->get_term_translation( 20, 'category', 'en' ) );
			$this->assertSame( 'https://example.test/en/post/', $provider->get_exact_post_url( 10 ) );
			$this->assertSame( 'https://example.test/de/category/news/', $provider->get_exact_term_url( 20, 'category' ) );
		}

		public function test_uses_documented_query_context_callbacks(): void {
			$provider = new PressWOW_Multilanguage_Provider();

			$this->assertSame( array( 'post_type' => 'post', 'language' => 'de' ), $provider->add_language_query_arg( array( 'post_type' => 'post' ), 'de' ) );
			$this->assertSame( 'scoped', $provider->with_language( 'de', static fn(): string => 'scoped' ) );
			$this->assertSame( 'all', $provider->with_all_languages( static fn(): string => 'all' ) );
			$this->assertSame( 'de', $GLOBALS['pwseo_pwmlang_test_values']['with_language'] );
			$this->assertTrue( $GLOBALS['pwseo_pwmlang_test_values']['with_all_languages'] );
		}

		public function test_detector_prefers_presswow_when_both_providers_are_present(): void {
			defined( 'PWMLANG_VERSION' ) || define( 'PWMLANG_VERSION', '0.1-test' );
			defined( 'POLYLANG_VERSION' ) || define( 'POLYLANG_VERSION', 'test' );

			$this->assertInstanceOf( PressWOW_Multilanguage_Provider::class, ( new Language_Detector() )->detect() );
		}
	}
}
