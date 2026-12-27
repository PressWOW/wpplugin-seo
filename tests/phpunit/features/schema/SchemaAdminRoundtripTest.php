<?php
/**
 * Admin round-trip tests for the new schema settings and Person profile fields.
 *
 * These exercise the admin RENDER and SAVE paths directly (not just the schema
 * output given options), catching fatals or field/option mismatches on the
 * Settings screen and the user-edit screen.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Admin\Person_Profile_Fields;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Plugin;

final class SchemaAdminRoundtripTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		$_POST = array();
		$_GET  = array();
	}

	private function schema_feature(): Settings_Feature_Interface {
		$loader  = Plugin::instance()->get_service( 'feature_loader' );
		$feature = $loader?->get_feature( 'schema' );
		$this->assertInstanceOf( Settings_Feature_Interface::class, $feature );

		return $feature;
	}

	public function test_schema_settings_render_includes_new_controls(): void {
		ob_start();
		$this->schema_feature()->render_settings();
		$html = (string) ob_get_clean();

		$this->assertNotSame( '', $html, 'Settings render must produce output without fatals.' );

		// Site-representation toggle + its user picker.
		$this->assertStringContainsString( 'name="pwseo_schema_site_represents"', $html );
		$this->assertStringContainsString( 'name="pwseo_schema_site_person_user"', $html );

		// Organization extension fields.
		foreach ( array(
			'pwseo_schema_org_legal_name',
			'pwseo_schema_org_alternate_name',
			'pwseo_schema_org_founding_date',
			'pwseo_schema_org_employees',
			'pwseo_schema_org_vat_id',
			'pwseo_schema_website_alternate_name',
		) as $field ) {
			$this->assertStringContainsString( 'name="' . $field . '"', $html, "Missing settings field: {$field}" );
		}
	}

	public function test_schema_settings_save_persists_site_representation_and_org_fields(): void {
		$owner = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$this->schema_feature()->save_settings(
			array(
				'pwseo_schema_site_represents'        => 'person',
				'pwseo_schema_site_person_user'       => (string) $owner,
				'pwseo_schema_org_legal_name'         => 'Example Holdings AG',
				'pwseo_schema_org_alternate_name'     => 'Example',
				'pwseo_schema_org_founding_date'      => '2014-05-01',
				'pwseo_schema_org_employees'          => '42',
				'pwseo_schema_org_vat_id'             => 'CHE-123.456.789',
				'pwseo_schema_website_alternate_name' => 'Example Site',
			)
		);

		$this->assertSame( 'person', get_option( 'pwseo_schema_site_represents' ) );
		$this->assertSame( $owner, (int) get_option( 'pwseo_schema_site_person_user' ) );
		$this->assertSame( 'Example Holdings AG', get_option( 'pwseo_schema_org_legal_name' ) );
		$this->assertSame( 'Example', get_option( 'pwseo_schema_org_alternate_name' ) );
		$this->assertSame( '2014-05-01', get_option( 'pwseo_schema_org_founding_date' ) );
		$this->assertSame( '42', (string) get_option( 'pwseo_schema_org_employees' ) );
		$this->assertSame( 'CHE-123.456.789', get_option( 'pwseo_schema_org_vat_id' ) );
		$this->assertSame( 'Example Site', get_option( 'pwseo_schema_website_alternate_name' ) );

		// An invalid representation value normalizes to organization.
		$this->schema_feature()->save_settings( array( 'pwseo_schema_site_represents' => 'bogus' ) );
		$this->assertSame( 'organization', get_option( 'pwseo_schema_site_represents' ) );
	}

	public function test_person_profile_fields_render_and_save_roundtrip(): void {
		$fields = new Person_Profile_Fields();

		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$target = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Profile Subject',
			)
		);
		wp_set_current_user( $admin );

		// Render must not fatal and must expose the curated fields.
		$user = get_userdata( $target );
		ob_start();
		$fields->render_fields( $user );
		$html = (string) ob_get_clean();

		$this->assertNotSame( '', $html );
		foreach ( array(
			'pwseo_person_given_name',
			'pwseo_person_family_name',
			'pwseo_person_job_title',
			'pwseo_person_knows_about',
			'pwseo_person_same_as',
		) as $field ) {
			$this->assertStringContainsString( $field, $html, "Missing profile field: {$field}" );
		}

		// Save round-trip with a valid nonce and capability.
		$_POST                                  = array();
		$_POST['pwseo_person_profile_nonce']    = wp_create_nonce( 'pwseo_person_profile' );
		$_POST['pwseo_person_given_name']       = 'Jane';
		$_POST['pwseo_person_family_name']      = 'Doe';
		$_POST['pwseo_person_job_title']        = 'Engineer';
		$_POST['pwseo_person_knows_about']      = 'SEO, Schema';
		$_POST['pwseo_person_same_as']          = "https://example.com/jane\nhttps://github.com/jane";

		$fields->save_fields( $target );

		$this->assertSame( 'Jane', get_user_meta( $target, 'pwseo_person_given_name', true ) );
		$this->assertSame( 'Doe', get_user_meta( $target, 'pwseo_person_family_name', true ) );
		$this->assertSame( 'Engineer', get_user_meta( $target, 'pwseo_person_job_title', true ) );

		// sameAs keeps its newlines (textarea sanitizer, not text field).
		$same_as = (string) get_user_meta( $target, 'pwseo_person_same_as', true );
		$this->assertStringContainsString( "\n", $same_as, 'sameAs must preserve newlines between URLs.' );
		$this->assertStringContainsString( 'https://example.com/jane', $same_as );
		$this->assertStringContainsString( 'https://github.com/jane', $same_as );
	}

	public function test_person_profile_save_rejected_without_nonce(): void {
		$fields = new Person_Profile_Fields();
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$target = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $admin );

		$_POST                            = array();
		$_POST['pwseo_person_given_name'] = 'ShouldNotSave';
		// No nonce field set.
		$fields->save_fields( $target );

		$this->assertSame( '', get_user_meta( $target, 'pwseo_person_given_name', true ) );
	}
}
