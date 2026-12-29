<?php
/**
 * Shared audience storage and sanitization service.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

use PressWOW\SEO\Options\Settings_Repository;

/**
 * Manages reusable audience records.
 */
class Audience_Manager {

	private const OPTION_KEY = 'pwseo_audiences';

	/** @var array<int, string> */
	public const FIELDS = array( 'name', 'problems', 'goals', 'fears', 'dreams', 'social_pressure', 'demographics' );

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public function get_audiences(): array {
		return array_filter( Settings_Repository::shared()->array( self::OPTION_KEY ), 'is_array' );
	}

	/**
	 * @param array<string, array<string, mixed>> $audiences Audiences data.
	 */
	public function save_audiences( array $audiences ): void {
		Settings_Repository::shared()->update( self::OPTION_KEY, $audiences );
	}

	public function create_audience_id(): string {
		return uniqid( 'aud_', true );
	}

	/**
	 * @param array<string, mixed> $raw Raw audience data.
	 * @return array<string, string>
	 */
	public function sanitize_audience( array $raw ): array {
		$sanitized = array();
		foreach ( self::FIELDS as $field ) {
			$value               = is_scalar( $raw[ $field ] ?? null ) ? (string) $raw[ $field ] : '';
			$sanitized[ $field ] = 'name' === $field ? sanitize_text_field( $value ) : sanitize_textarea_field( $value );
		}

		return $sanitized;
	}

	/**
	 * @param array<string, mixed> $audience Raw audience data.
	 */
	public function add_audience( array $audience ): string {
		return $this->add_audience_record( $audience )['id'];
	}

	/**
	 * @param array<string, mixed> $audience Raw audience data.
	 * @return array{id: string, audience: array<string, string>}
	 */
	public function add_audience_record( array $audience ): array {
		$audience_id = $this->create_audience_id();

		return array(
			'id'       => $audience_id,
			'audience' => $this->persist_audience( $audience_id, $audience ),
		);
	}

	/**
	 * @param array<string, mixed> $audience Raw audience data.
	 */
	public function update_audience( string $audience_id, array $audience ): void {
		$this->persist_audience( $audience_id, $audience );
	}

	public function delete_audience( string $audience_id ): bool {
		$audiences = $this->get_audiences();
		if ( ! isset( $audiences[ $audience_id ] ) ) {
			return false;
		}

		unset( $audiences[ $audience_id ] );
		$this->save_audiences( $audiences );

		return true;
	}

	/**
	 * @param array<string, mixed> $audience Raw audience data.
	 * @return array<string, string>
	 */
	private function persist_audience( string $audience_id, array $audience ): array {
		$audiences                 = $this->get_audiences();
		$saved_audience            = $this->sanitize_audience( $audience );
		$audiences[ $audience_id ] = $saved_audience;
		$this->save_audiences( $audiences );

		return $saved_audience;
	}
}
