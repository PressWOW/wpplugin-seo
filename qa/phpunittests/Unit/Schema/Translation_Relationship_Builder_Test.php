<?php
/**
 * Translation relationship builder unit tests.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Translation_Relationship_Builder;

/** Minimal configurable provider fake for relationship tests. */
final class Translation_Relationship_Provider_Fake implements Language_Provider_Interface {

	/**
	 * @param array<array-key, mixed> $translations Provider map returned at runtime.
	 * @param array<int, string>      $urls         Exact URLs keyed by post identifier.
	 */
	public function __construct(
		private string $mode,
		private string $current_language,
		private string $default_language,
		private array $translations,
		private array $urls,
	) {}

	public function get_active_languages(): array { return array_keys( $this->translations ); }
	public function get_current_language(): string { return $this->current_language; }
	public function get_default_language(): string { return $this->default_language; }
	public function get_language_name( string $locale ): string { return $locale; }
	public function get_language_flag( string $locale ): string { return ''; }
	public function is_multilingual(): bool { return count( $this->translations ) > 1; }
	public function get_language_locale( string $language ): string { return $language; }
	public function get_language_home_url( string $language ): string { return 'https://example.test/' . $language . '/'; }
	public function get_post_language( int $post_id ): string { return $this->current_language; }
	public function get_post_type_mode( string $post_type ): string { return $this->mode; }
	public function get_post_translations( int $post_id ): array { return $this->translations; }
	public function get_post_translation( int $post_id, string $language ): int { return (int) ( $this->translations[ $language ] ?? 0 ); }
	public function get_term_translation( int $term_id, string $taxonomy, string $language ): int { return 0; }
	public function get_exact_post_url( int $post_id ): string { return $this->urls[ $post_id ] ?? ''; }
	public function get_exact_term_url( int $term_id, string $taxonomy ): string { return ''; }
	public function add_language_query_arg( array $args, string $language ): array { return $args + array( 'language' => $language ); }
	public function with_language( string $language, callable $callback ): mixed { return $callback(); }
}

final class Translation_Relationship_Builder_Test extends TestCase {

	/** @var array<int, string> */
	private array $urls = array(
		10 => 'https://example.test/exact/en/source/',
		20 => 'https://example.test/exact/de/translation/',
		30 => 'https://example.test/exact/fr/translation/',
	);

	/** @var array<string, int> */
	private array $translations = array(
		'en' => 10,
		'de' => 20,
		'fr' => 30,
	);

	public function test_source_exposes_each_actual_translation(): void {
		$builder = $this->make_builder( 'linked', 'en' );

		$this->assertSame(
			array(
				'workTranslation' => array(
					Schema_Ids::ref( Schema_Ids::node( $this->urls[20], 'webpage' ) ),
					Schema_Ids::ref( Schema_Ids::node( $this->urls[30], 'webpage' ) ),
				),
			),
			$builder->build_for_post( 10, 'post', 'webpage' )
		);
	}

	/**
	 * @dataProvider translated_post_provider
	 */
	public function test_translated_works_point_only_to_source( string $language, int $post_id ): void {
		$builder = $this->make_builder( 'linked', $language );

		$this->assertSame(
			array(
				'translationOfWork' => Schema_Ids::ref(
					Schema_Ids::node( $this->urls[10], 'article' )
				),
			),
			$builder->build_for_post( $post_id, 'post', 'article' )
		);
	}

	/** @return array<string, array{string, int}> */
	public function translated_post_provider(): array {
		return array(
			'first translation'   => array( 'de', 20 ),
			'sibling translation' => array( 'fr', 30 ),
		);
	}

	/**
	 * @dataProvider non_linked_modes
	 */
	public function test_non_linked_modes_emit_nothing( string $mode ): void {
		$this->assertSame( array(), $this->make_builder( $mode, 'en' )->build_for_post( 10, 'post', 'webpage' ) );
	}

	/** @return array<string, array{string}> */
	public function non_linked_modes(): array {
		return array(
			'integrated' => array( 'integrated' ),
			'off'        => array( 'off' ),
		);
	}

	/**
	 * @dataProvider invalid_maps
	 *
	 * @param array<array-key, mixed> $translations Translation map.
	 */
	public function test_invalid_or_incomplete_maps_emit_nothing( array $translations, string $current_language, int $post_id ): void {
		$builder = $this->make_builder( 'linked', $current_language, $translations );

		$this->assertSame( array(), $builder->build_for_post( $post_id, 'post', 'webpage' ) );
	}

	/** @return array<string, array{array<array-key, mixed>, string, int}> */
	public function invalid_maps(): array {
		return array(
			'missing source'       => array( array( 'de' => 20, 'fr' => 30 ), 'de', 20 ),
			'mismatched current'   => array( array( 'en' => 10, 'de' => 21 ), 'de', 20 ),
			'duplicate membership' => array( array( 'en' => 10, 'de' => 10 ), 'en', 10 ),
			'empty language'       => array( array( '' => 10, 'de' => 20 ), 'de', 20 ),
			'non-positive id'      => array( array( 'en' => 10, 'de' => 0 ), 'en', 10 ),
			'non-integer id'       => array( array( 'en' => 10, 'de' => '20' ), 'en', 10 ),
		);
	}

	public function test_source_omits_only_translation_with_missing_exact_url(): void {
		$urls = $this->urls;
		unset( $urls[20] );

		$this->assertSame(
			array(
				'workTranslation' => array(
					Schema_Ids::ref( Schema_Ids::node( $this->urls[30], 'webpage' ) ),
				),
			),
			$this->make_builder( 'linked', 'en', null, $urls )->build_for_post( 10, 'post', 'webpage' )
		);
	}

	public function test_translation_without_exact_source_url_emits_nothing(): void {
		$urls = $this->urls;
		unset( $urls[10] );

		$this->assertSame( array(), $this->make_builder( 'linked', 'de', null, $urls )->build_for_post( 20, 'post', 'article' ) );
	}

	/**
	 * @param array<array-key, mixed>|null $translations Optional translation map override.
	 * @param array<int, string>|null      $urls         Optional URL map override.
	 */
	private function make_builder( string $mode, string $current_language, ?array $translations = null, ?array $urls = null ): Translation_Relationship_Builder {
		return new Translation_Relationship_Builder(
			new Translation_Relationship_Provider_Fake(
				$mode,
				$current_language,
				'en',
				$translations ?? $this->translations,
				$urls ?? $this->urls
			)
		);
	}
}
