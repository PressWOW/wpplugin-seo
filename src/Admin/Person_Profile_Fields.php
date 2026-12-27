<?php
/**
 * Person schema fields on the WordPress user-profile screen.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

/**
 * Adds a native-looking "Schema / Person details" section to the user edit
 * screen and persists the curated `pwseo_person_*` meta the Person provider
 * reads to build Person nodes.
 *
 * Core fields (display name, biographical info, website) are reused rather than
 * duplicated; only schema-specific Person properties live here.
 */
final class Person_Profile_Fields {

	/**
	 * Nonce action for the profile fields.
	 *
	 * @var string
	 */
	private const NONCE_ACTION = 'pwseo_person_profile';

	/**
	 * Nonce request field name.
	 *
	 * @var string
	 */
	private const NONCE_FIELD = 'pwseo_person_profile_nonce';

	/**
	 * Single-line text meta keys, label and group.
	 *
	 * @var array<string, array{label: string, group: string}>
	 */
	private const TEXT_FIELDS = array(
		'pwseo_person_given_name'     => array(
			'label' => 'Given name',
			'group' => 'identity',
		),
		'pwseo_person_family_name'    => array(
			'label' => 'Family name',
			'group' => 'identity',
		),
		'pwseo_person_alternate_name' => array(
			'label' => 'Alternate name / handle',
			'group' => 'identity',
		),
		'pwseo_person_job_title'      => array(
			'label' => 'Job title',
			'group' => 'identity',
		),
		'pwseo_person_knows_about'    => array(
			'label' => 'Knows about (comma-separated)',
			'group' => 'about',
		),
		'pwseo_person_knows_language' => array(
			'label' => 'Knows language',
			'group' => 'about',
		),
		'pwseo_person_nationality'    => array(
			'label' => 'Nationality',
			'group' => 'place',
		),
		'pwseo_person_home_location'  => array(
			'label' => 'Home location (country)',
			'group' => 'place',
		),
		'pwseo_person_affiliation'    => array(
			'label' => 'Affiliation',
			'group' => 'place',
		),
		'pwseo_person_alumni_of'      => array(
			'label' => 'Alumni of',
			'group' => 'place',
		),
	);

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'show_user_profile', array( $this, 'render_fields' ) );
		add_action( 'edit_user_profile', array( $this, 'render_fields' ) );
		add_action( 'personal_options_update', array( $this, 'save_fields' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_fields' ) );
		add_action( 'init', array( $this, 'register_meta' ) );
	}

	/**
	 * Register the Person meta for REST exposure.
	 *
	 * @return void
	 */
	public function register_meta(): void {
		$keys   = array_keys( self::TEXT_FIELDS );
		$keys[] = 'pwseo_person_short_bio';
		$keys[] = 'pwseo_person_same_as';

		foreach ( $keys as $key ) {
			// sameAs is a multi-line list of URLs; it must keep newlines, so it
			// uses the textarea sanitizer instead of sanitize_text_field (which
			// would collapse newlines and merge the URLs into one broken value).
			$sanitizer = 'pwseo_person_same_as' === $key ? 'sanitize_textarea_field' : 'sanitize_text_field';

			register_meta(
				'user',
				$key,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => $sanitizer,
					'auth_callback'     => static function ( mixed $allowed, mixed $meta_key, mixed $object_id ): bool {
						unset( $allowed, $meta_key );
						$user_id = is_numeric( $object_id ) ? (int) $object_id : 0;

						return $user_id > 0 && current_user_can( 'edit_user', $user_id );
					},
				)
			);
		}
	}

	/**
	 * Render the Person details section.
	 *
	 * @param mixed $user Edited user.
	 * @return void
	 */
	public function render_fields( mixed $user ): void {
		if ( ! $user instanceof \WP_User || ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		echo '<h2>' . esc_html__( 'Schema / Person details', 'presswow-seo' ) . '</h2>';

		$this->render_group(
			$user,
			__( 'Identity', 'presswow-seo' ),
			array(
				'pwseo_person_given_name',
				'pwseo_person_family_name',
				'pwseo_person_alternate_name',
				'pwseo_person_job_title',
			)
		);

		echo '<h3>' . esc_html__( 'About', 'presswow-seo' ) . '</h3>';
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->render_textarea_row(
			$user,
			'pwseo_person_short_bio',
			__( 'Short bio', 'presswow-seo' ),
			__( 'A concise one-line description (disambiguatingDescription).', 'presswow-seo' )
		);
		$this->render_text_row( $user, 'pwseo_person_knows_about', __( 'Knows about (comma-separated)', 'presswow-seo' ) );
		$this->render_text_row( $user, 'pwseo_person_knows_language', __( 'Knows language', 'presswow-seo' ) );
		echo '</tbody></table>';

		$this->render_group(
			$user,
			__( 'Place &amp; affiliation', 'presswow-seo' ),
			array(
				'pwseo_person_nationality',
				'pwseo_person_home_location',
				'pwseo_person_affiliation',
				'pwseo_person_alumni_of',
			)
		);

		echo '<h3>' . esc_html__( 'Profiles', 'presswow-seo' ) . '</h3>';
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->render_textarea_row(
			$user,
			'pwseo_person_same_as',
			__( 'Profile URLs (sameAs)', 'presswow-seo' ),
			__( 'One URL per line.', 'presswow-seo' )
		);
		echo '</tbody></table>';
	}

	/**
	 * Render a labelled group of single-line text fields inside a form table.
	 *
	 * @param \WP_User      $user  Edited user.
	 * @param string        $title Group heading.
	 * @param array<string> $keys  Meta keys to render.
	 * @return void
	 */
	private function render_group( \WP_User $user, string $title, array $keys ): void {
		echo '<h3>' . esc_html( $title ) . '</h3>';
		echo '<table class="form-table" role="presentation"><tbody>';

		foreach ( $keys as $key ) {
			$label = isset( self::TEXT_FIELDS[ $key ] ) ? self::TEXT_FIELDS[ $key ]['label'] : $key;
			$this->render_text_row( $user, $key, __( $label, 'presswow-seo' ) ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- labels come from a fixed internal map.
		}

		echo '</tbody></table>';
	}

	/**
	 * Render a single text input row.
	 *
	 * @param \WP_User $user  Edited user.
	 * @param string   $key   Meta key.
	 * @param string   $label Field label.
	 * @return void
	 */
	private function render_text_row( \WP_User $user, string $key, string $label ): void {
		$value = (string) get_user_meta( $user->ID, $key, true );
		printf(
			'<tr><th><label for="%1$s">%2$s</label></th><td><input type="text" name="%1$s" id="%1$s" value="%3$s" class="regular-text" /></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $value )
		);
	}

	/**
	 * Render a single textarea row.
	 *
	 * @param \WP_User $user        Edited user.
	 * @param string   $key         Meta key.
	 * @param string   $label       Field label.
	 * @param string   $description Help text under the field.
	 * @return void
	 */
	private function render_textarea_row( \WP_User $user, string $key, string $label, string $description ): void {
		$value = (string) get_user_meta( $user->ID, $key, true );
		printf(
			'<tr><th><label for="%1$s">%2$s</label></th><td><textarea name="%1$s" id="%1$s" rows="4" class="regular-text">%3$s</textarea><p class="description">%4$s</p></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_textarea( $value ),
			esc_html( $description )
		);
	}

	/**
	 * Persist the submitted Person meta.
	 *
	 * @param mixed $user_id Edited user id.
	 * @return void
	 */
	public function save_fields( mixed $user_id ): void {
		$user_id = is_numeric( $user_id ) ? (int) $user_id : 0;
		if ( $user_id <= 0 || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}

		$raw_nonce = $_POST[ self::NONCE_FIELD ] ?? null;
		$nonce     = is_string( $raw_nonce ) ? sanitize_text_field( wp_unslash( $raw_nonce ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		// Single-line text fields.
		foreach ( array_keys( self::TEXT_FIELDS ) as $key ) {
			$this->save_text( $user_id, $key );
		}

		// Short bio (single-line text).
		$this->save_text( $user_id, 'pwseo_person_short_bio' );

		// sameAs: newline-separated, each URL sanitized; stored newline-joined.
		$raw_same_as = $_POST['pwseo_person_same_as'] ?? null;
		$raw         = is_string( $raw_same_as ) ? wp_unslash( $raw_same_as ) : '';
		$lines       = array();
		$split       = preg_split( '/\r\n|\r|\n/', $raw );
		if ( is_array( $split ) ) {
			foreach ( $split as $line ) {
				$url = esc_url_raw( trim( $line ) );
				if ( '' !== $url ) {
					$lines[] = $url;
				}
			}
		}
		update_user_meta( $user_id, 'pwseo_person_same_as', wp_slash( implode( "\n", $lines ) ) );
	}

	/**
	 * Sanitize and persist a single-line text meta value from the request.
	 *
	 * @param int    $user_id User id.
	 * @param string $key     Meta key.
	 * @return void
	 */
	private function save_text( int $user_id, string $key ): void {
		// Nonce is verified by the sole caller save_fields() before this runs.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw_value = $_POST[ $key ] ?? null;
		$value     = is_string( $raw_value ) ? sanitize_text_field( wp_unslash( $raw_value ) ) : '';
		update_user_meta( $user_id, $key, wp_slash( $value ) );
	}
}
