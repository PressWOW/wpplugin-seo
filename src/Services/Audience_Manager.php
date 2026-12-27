<?php
/**
 * Shared audience storage and sanitization service.
 *
 * @package PressWOW\SEO\Services
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Services;

/**
 * Manages reusable audience records.
 */
class Audience_Manager {

	/**
	 * Option key for audiences data.
	 */
	private const OPTION_KEY = 'pwseo_audiences';

	/**
	 * Get all audiences.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_audiences(): array {
		$audiences = \PressWOW\SEO\Options\Settings_Repository::shared()->array( self::OPTION_KEY );

		return array_filter( $audiences, 'is_array' );
	}

	/**
	 * Save all audiences.
	 *
	 * @param array<string, array<string, mixed>> $audiences Audiences data.
	 * @return void
	 */
	public function save_audiences( array $audiences ): void {
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( self::OPTION_KEY, $audiences );
	}

	/**
	 * Create a new audience ID.
	 *
	 * @return string
	 */
	public function create_audience_id(): string {
		return uniqid( 'aud_', true );
	}

	/**
	 * Sanitize audience data.
	 *
	 * @param array<string, mixed> $raw Raw audience data.
	 * @return array<string, string>
	 */
	public function sanitize_audience( array $raw ): array {
		return array(
			'name'            => sanitize_text_field( $raw['name'] ?? '' ),
			'problems'        => sanitize_textarea_field( $raw['problems'] ?? '' ),
			'goals'           => sanitize_textarea_field( $raw['goals'] ?? '' ),
			'fears'           => sanitize_textarea_field( $raw['fears'] ?? '' ),
			'dreams'          => sanitize_textarea_field( $raw['dreams'] ?? '' ),
			'social_pressure' => sanitize_textarea_field( $raw['social_pressure'] ?? '' ),
			'demographics'    => sanitize_textarea_field( $raw['demographics'] ?? '' ),
		);
	}

	/**
	 * Add a new audience and persist it.
	 *
	 * @param array<string, mixed> $audience Raw audience data.
	 * @return string
	 */
	public function add_audience( array $audience ): string {
		$record = $this->add_audience_record( $audience );

		return $record['id'];
	}

	/**
	 * Add a new audience and return the saved record.
	 *
	 * @param array<string, mixed> $audience Raw audience data.
	 * @return array{id:string, audience:array<string, string>}
	 */
	public function add_audience_record( array $audience ): array {
		$audience_id    = $this->create_audience_id();
		$saved_audience = $this->persist_audience( $audience_id, $audience );

		return array(
			'id'       => $audience_id,
			'audience' => $saved_audience,
		);
	}

	/**
	 * Update an existing audience and persist it.
	 *
	 * @param string               $audience_id Audience ID.
	 * @param array<string, mixed> $audience    Raw audience data.
	 * @return void
	 */
	public function update_audience( string $audience_id, array $audience ): void {
		$this->persist_audience( $audience_id, $audience );
	}

	/**
	 * Delete an audience and persist the change.
	 *
	 * @param string $audience_id Audience ID.
	 * @return bool
	 */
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
	 * Sanitize and persist an audience entry.
	 *
	 * @param string               $audience_id Audience ID.
	 * @param array<string, mixed> $audience    Raw audience data.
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
