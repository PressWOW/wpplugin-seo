<?php
/**
 * Person schema fields on the WordPress user-profile screen.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

/**
 * Adds a "Schema / Person details" section to user profiles and registers REST meta.
 */
final class Person_Profile_Fields {

	private const NONCE_ACTION = 'pwseo_person_profile';
	private const NONCE_FIELD  = 'pwseo_person_profile_nonce';

	/** @var array<int, string> */
	private const TEXT_KEYS = array( 'pwseo_person_given_name', 'pwseo_person_family_name', 'pwseo_person_alternate_name', 'pwseo_person_job_title', 'pwseo_person_short_bio', 'pwseo_person_knows_about', 'pwseo_person_knows_language', 'pwseo_person_nationality', 'pwseo_person_home_location', 'pwseo_person_affiliation', 'pwseo_person_alumni_of' );

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_meta' ) );
		if ( ! is_admin() ) {
			return;
		}

		add_action( 'show_user_profile', array( $this, 'render_fields' ) );
		add_action( 'edit_user_profile', array( $this, 'render_fields' ) );
		add_action( 'personal_options_update', array( $this, 'save_fields' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_fields' ) );
	}

	public function register_meta(): void {
		$auth_callback = static function ( mixed $allowed, mixed $meta_key, mixed $object_id ): bool {
			unset( $allowed, $meta_key );
			$user_id = is_numeric( $object_id ) ? (int) $object_id : 0;

			return $user_id > 0 && current_user_can( 'edit_user', $user_id );
		};

		foreach ( array_merge( self::TEXT_KEYS, array( 'pwseo_person_same_as' ) ) as $key ) {
			register_meta(
				'user',
				$key,
				array(
					'type'              => 'string',
					'single'            => true,
					'show_in_rest'      => true,
					'sanitize_callback' => 'pwseo_person_same_as' === $key ? 'sanitize_textarea_field' : 'sanitize_text_field',
					'auth_callback'     => $auth_callback,
				)
			);
		}
	}

	public function render_fields( mixed $user ): void {
		if ( ! $user instanceof \WP_User || ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}

		$sections = array(
			__( 'Identity', 'presswow-seo' )            => array(
				'pwseo_person_given_name'     => array( __( 'Given name', 'presswow-seo' ) ),
				'pwseo_person_family_name'    => array( __( 'Family name', 'presswow-seo' ) ),
				'pwseo_person_alternate_name' => array( __( 'Alternate name / handle', 'presswow-seo' ) ),
				'pwseo_person_job_title'      => array( __( 'Job title', 'presswow-seo' ) ),
			),
			__( 'About', 'presswow-seo' )               => array(
				'pwseo_person_short_bio'      => array( __( 'Short bio', 'presswow-seo' ), 'textarea', __( 'A concise one-line description (disambiguatingDescription).', 'presswow-seo' ) ),
				'pwseo_person_knows_about'    => array( __( 'Knows about (comma-separated)', 'presswow-seo' ) ),
				'pwseo_person_knows_language' => array( __( 'Knows language', 'presswow-seo' ) ),
			),
			__( 'Place & affiliation', 'presswow-seo' ) => array(
				'pwseo_person_nationality'   => array( __( 'Nationality', 'presswow-seo' ) ),
				'pwseo_person_home_location' => array( __( 'Home location (country)', 'presswow-seo' ) ),
				'pwseo_person_affiliation'   => array( __( 'Affiliation', 'presswow-seo' ) ),
				'pwseo_person_alumni_of'     => array( __( 'Alumni of', 'presswow-seo' ) ),
			),
			__( 'Profiles', 'presswow-seo' )            => array(
				'pwseo_person_same_as' => array( __( 'Profile URLs (sameAs)', 'presswow-seo' ), 'textarea', __( 'One URL per line.', 'presswow-seo' ) ),
			),
		);

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<h2>' . esc_html__( 'Schema / Person details', 'presswow-seo' ) . '</h2>';

		foreach ( $sections as $heading => $fields ) {
			echo '<h3>' . esc_html( $heading ) . '</h3><table class="form-table" role="presentation"><tbody>';
			foreach ( $fields as $key => $field ) {
				$value = (string) get_user_meta( $user->ID, $key, true );
				if ( 'textarea' === ( $field[1] ?? 'text' ) ) {
					printf( '<tr><th><label for="%1$s">%2$s</label></th><td><textarea name="%1$s" id="%1$s" rows="4" class="regular-text">%3$s</textarea><p class="description">%4$s</p></td></tr>', esc_attr( $key ), esc_html( $field[0] ), esc_textarea( $value ), esc_html( $field[2] ?? '' ) );
				} else {
					printf( '<tr><th><label for="%1$s">%2$s</label></th><td><input type="text" name="%1$s" id="%1$s" value="%3$s" class="regular-text" /></td></tr>', esc_attr( $key ), esc_html( $field[0] ), esc_attr( $value ) );
				}
			}
			echo '</tbody></table>';
		}
	}

	public function save_fields( mixed $user_id ): void {
		$user_id = is_numeric( $user_id ) ? (int) $user_id : 0;
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified via Admin_UI::verify_request().
		if ( $user_id <= 0 || ! current_user_can( 'edit_user', $user_id ) || ! Admin_UI::verify_request( $_POST, self::NONCE_ACTION, 'exist', self::NONCE_FIELD ) ) {
			return;
		}

		foreach ( self::TEXT_KEYS as $key ) {
			$value = is_string( $_POST[ $key ] ?? null ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
			update_user_meta( $user_id, $key, wp_slash( $value ) );
		}

		$raw_same_as = is_string( $_POST['pwseo_person_same_as'] ?? null ) ? wp_unslash( $_POST['pwseo_person_same_as'] ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$split = preg_split( '/\r\n|\r|\n/', $raw_same_as );
		$lines = array_filter( array_map( static fn( string $line ): string => esc_url_raw( trim( $line ) ), is_array( $split ) ? $split : array() ) );
		update_user_meta( $user_id, 'pwseo_person_same_as', wp_slash( implode( "\n", $lines ) ) );
	}
}
