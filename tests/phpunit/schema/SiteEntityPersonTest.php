<?php
/**
 * End-to-end JSON-LD @graph tests for site entities (Organization, LocalBusiness,
 * site Person, WebSite) and author Person nodes.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;

final class SiteEntityPersonTest extends Schema_Graph_TestCase {

	private function set_custom_org_logo(): int {
		$attachment_id = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		update_option( 'pwseo_schema_org_logo_custom', true );
		update_option( 'pwseo_schema_org_logo', $attachment_id );

		return $attachment_id;
	}

	public function test_organization_with_logo_emits_referenced_logo_node(): void {
		$logo_id = $this->set_custom_org_logo();
		$logo    = (string) wp_get_attachment_url( $logo_id );
		$post_id = $this->make_post();

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$home = home_url( '/' );
		$org  = $this->node_by_id( $graph, Schema_Ids::organization( $home ) );
		$this->assertNotNull( $org );
		$this->assertSame( 'Organization', $org['@type'] );
		$this->assertSame( get_bloginfo( 'name' ), $org['name'] );
		$this->assertSame( $home, $org['url'] );
		$this->assertArrayHasKey( 'inLanguage', $org );
		$this->assertSame( Schema_Ids::logo( $home ), $org['logo']['@id'] );

		$logo_node = $this->node_by_id( $graph, Schema_Ids::logo( $home ) );
		$this->assertNotNull( $logo_node );
		$this->assertSame( 'ImageObject', $logo_node['@type'] );
		$this->assertSame( $logo, $logo_node['url'] );
		$this->assertSame( $logo, $logo_node['contentUrl'] );

		$website = $this->node_by_id( $graph, Schema_Ids::website( $home ) );
		$this->assertNotNull( $website );
		$this->assertSame( Schema_Ids::organization( $home ), $website['publisher']['@id'] );
	}

	public function test_organization_without_logo_omits_logo_node(): void {
		update_option( 'pwseo_schema_org_logo_custom', false );
		update_option( 'pwseo_schema_org_logo', 0 );
		remove_theme_mod( 'custom_logo' );

		$post_id = $this->make_post();
		$graph   = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$home = home_url( '/' );
		$org  = $this->node_by_id( $graph, Schema_Ids::organization( $home ) );
		$this->assertNotNull( $org );
		$this->assertArrayNotHasKey( 'logo', $org );
		$this->assertNull( $this->node_by_id( $graph, Schema_Ids::logo( $home ) ) );
	}

	public function test_organization_extension_fields_and_social_profiles(): void {
		update_option( 'pwseo_schema_org_legal_name', 'Test Business AG' );
		update_option( 'pwseo_schema_org_alternate_name', 'TB' );
		update_option( 'pwseo_schema_org_founding_date', '2010-04-01' );
		update_option( 'pwseo_schema_org_vat_id', 'CHE-123.456.789' );
		update_option( 'pwseo_schema_org_employees', '42' );
		update_option( 'pwseo_schema_org_slogan', 'We test things.' );
		update_option(
			'pwseo_social_profiles',
			array(
				'facebook' => 'https://facebook.com/testbiz',
				'linkedin' => 'https://linkedin.com/company/testbiz',
			)
		);

		$post_id = $this->make_post();
		$graph   = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$org = $this->node_by_id( $graph, Schema_Ids::organization( home_url( '/' ) ) );
		$this->assertNotNull( $org );
		$this->assertSame( 'Test Business AG', $org['legalName'] );
		$this->assertSame( 'TB', $org['alternateName'] );
		$this->assertSame( '2010-04-01', $org['foundingDate'] );
		$this->assertSame( 'CHE-123.456.789', $org['vatID'] );
		$this->assertSame( 'We test things.', $org['slogan'] );
		$this->assertSame( array( '@type' => 'QuantitativeValue', 'value' => '42' ), $org['numberOfEmployees'] );
		$this->assertArrayNotHasKey( 'taxID', $org, 'Unset extension fields must be omitted.' );
		$this->assertContains( 'https://facebook.com/testbiz', $org['sameAs'] );
		$this->assertContains( 'https://linkedin.com/company/testbiz', $org['sameAs'] );

		update_option( 'pwseo_schema_org_tax_id', 'TAX-999' );
		$graph_tax = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertSame( 'TAX-999', $this->node_by_id( $graph_tax, Schema_Ids::organization( home_url( '/' ) ) )['taxID'] );
	}

	public function test_website_search_action_alternate_name_and_disable_toggle(): void {
		$home    = home_url( '/' );
		$post_id = $this->make_post();
		$url     = (string) get_permalink( $post_id );

		update_option( 'pwseo_schema_website_searchbox', true );
		update_option( 'pwseo_schema_website_alternate_name', 'AltName' );

		$graph = $this->graph_for( $url );
		$this->assertGraphInvariants();
		$website = $this->node_by_id( $graph, Schema_Ids::website( $home ) );
		$this->assertNotNull( $website );
		$this->assertSame( 'AltName', $website['alternateName'] );
		$this->assertSame( 'SearchAction', $website['potentialAction']['@type'] );
		$this->assertStringContainsString( '{search_term_string}', (string) $website['potentialAction']['target'] );
		$this->assertArrayHasKey( 'query-input', $website['potentialAction'] );

		update_option( 'pwseo_schema_website_searchbox', false );
		$graph_off = $this->graph_for( $url );
		$this->assertGraphInvariants();
		$this->assertArrayNotHasKey( 'potentialAction', $this->node_by_id( $graph_off, Schema_Ids::website( $home ) ) );

		update_option( 'pwseo_schema_website_enabled', '0' );
		$graph_disabled = $this->graph_for( $url );
		$this->assertNull( $this->node_of_type( $graph_disabled, 'WebSite' ), 'Disabled website must omit WebSite node.' );
	}

	public function test_location_emits_full_local_business_details(): void {
		$logo_id = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		update_option( 'pwseo_social_profiles', array( 'linkedin' => 'https://linkedin.com/company/example' ) );

		$this->set_location(
			array(
				'business_type'       => 'ProfessionalService',
				'name'                => 'PressWOW Zurich',
				'url_custom'          => true,
				'url'                 => 'https://example.org/zurich/',
				'desc_custom'         => true,
				'description'         => 'Zurich service office.',
				'logo_custom'         => true,
				'logo'                => $logo_id,
				'email_custom'        => true,
				'email'               => 'zurich@example.org',
				'phone'               => '+41 44 000 00 00',
				'street'              => 'Main Street 1',
				'city'                => 'Zurich',
				'postal'              => '8000',
				'region'              => 'ZH',
				'country'             => 'CH',
				'lat'                 => '47.3769',
				'lng'                 => '8.5417',
				'price_range'         => '$$',
				'currencies_accepted' => 'CHF, EUR',
				'payment_accepted'    => 'Cash, Credit Card',
				'slogan'              => 'We deliver.',
				'hours'               => array(
					0 => array( 'slots' => array( array( 'open' => '09:00', 'close' => '17:00' ) ) ),
					1 => array( 'closed' => true ),
					9 => array( 'slots' => array( array( 'open' => '10:00', 'close' => '12:00' ) ) ),
				),
				'service_areas'       => array(
					array( 'type' => 'City', 'name' => 'Zurich' ),
					array( 'type' => 'Unknown', 'name' => 'Lake Region' ),
					array( 'type' => 'Country', 'name' => '' ),
				),
			)
		);

		$post_id = $this->make_post();
		$graph   = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$home = home_url( '/' );
		$site = $this->node_by_id( $graph, Schema_Ids::organization( $home ) );
		$this->assertNotNull( $site );
		$this->assertSame( 'ProfessionalService', $site['@type'] );
		$this->assertSame( 'PressWOW Zurich', $site['name'] );
		$this->assertSame( 'https://example.org/zurich/', $site['url'] );
		$this->assertSame( Schema_Ids::logo( $home ), $site['logo']['@id'] );
		$this->assertSame( 'Zurich service office.', $site['description'] );
		$this->assertSame( 'zurich@example.org', $site['email'] );
		$this->assertSame( '+41 44 000 00 00', $site['telephone'] );
		$this->assertSame( array( 'https://linkedin.com/company/example' ), $site['sameAs'] );
		$this->assertSame(
			array(
				'@type'           => 'PostalAddress',
				'streetAddress'   => 'Main Street 1',
				'addressLocality' => 'Zurich',
				'addressRegion'   => 'ZH',
				'postalCode'      => '8000',
				'addressCountry'  => 'CH',
			),
			$site['address']
		);
		$this->assertSame( 'GeoCoordinates', $site['geo']['@type'] );
		$this->assertSame( 47.3769, $site['geo']['latitude'] );
		$this->assertSame( 8.5417, $site['geo']['longitude'] );
		$this->assertSame( '$$', $site['priceRange'] );
		$this->assertSame( 'CHF, EUR', $site['currenciesAccepted'] );
		$this->assertSame( 'Cash, Credit Card', $site['paymentAccepted'] );
		$this->assertSame( 'We deliver.', $site['slogan'] );

		// Closed day (1) and invalid day index (9) are ignored; only Monday slot remains.
		$this->assertCount( 1, $site['openingHoursSpecification'] );
		$this->assertSame( 'OpeningHoursSpecification', $site['openingHoursSpecification'][0]['@type'] );
		$this->assertSame( 'Monday', $site['openingHoursSpecification'][0]['dayOfWeek'] );
		$this->assertSame( '09:00', $site['openingHoursSpecification'][0]['opens'] );

		// Unknown area type falls back to City; blank name is dropped.
		$this->assertSame(
			array(
				array( '@type' => 'City', 'name' => 'Zurich' ),
				array( '@type' => 'City', 'name' => 'Lake Region' ),
			),
			$site['areaServed']
		);
		$this->assertSame( Schema_Ids::organization( $home ), $this->node_by_id( $graph, Schema_Ids::website( $home ) )['publisher']['@id'] );
	}

	public function test_site_person_mode_without_and_with_location(): void {
		$owner   = $this->make_author( array( 'role' => 'administrator', 'display_name' => 'Site Owner' ) );
		$post_id = $this->make_post();
		$home    = home_url( '/' );
		$this->set_site_person( $owner );

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$site_person = $this->node_by_id( $graph, Schema_Ids::site_person( $home ) );
		$this->assertNotNull( $site_person );
		$this->assertSame( 'Person', $site_person['@type'] );
		$this->assertSame( 'Site Owner', $site_person['name'] );
		$this->assertArrayNotHasKey( 'worksFor', $site_person, 'Site Person must not link worksFor to itself.' );
		$this->assertNull( $this->node_by_id( $graph, Schema_Ids::organization( $home ) ) );
		$this->assertSame( Schema_Ids::site_person( $home ), $this->node_by_id( $graph, Schema_Ids::website( $home ) )['publisher']['@id'] );
		$this->assertSame( Schema_Ids::site_person( $home ), $this->node_of_type( $graph, 'BlogPosting' )['publisher']['@id'] );

		$this->set_location( array( 'business_type' => 'Restaurant' ) );
		$graph_loc = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$this->assertSame( 'Restaurant', $this->node_by_id( $graph_loc, Schema_Ids::organization( $home ) )['@type'] ?? null );
		$this->assertNotNull( $this->node_by_id( $graph_loc, Schema_Ids::site_person( $home ) ) );
	}

	public function test_author_person_curated_meta_and_works_for(): void {
		$author_id = $this->make_author(
			array( 'display_name' => 'Curated Author', 'description' => 'The long biography.' ),
			array(
				'given_name'     => 'Curated',
				'family_name'    => 'Author',
				'job_title'      => 'Writer',
				'short_bio'      => 'Writes things.',
				'knows_about'    => 'SEO, Schema, WordPress',
				'knows_language' => 'en',
				'nationality'    => 'Switzerland',
				'home_location'  => 'Zurich',
				'affiliation'    => 'Test Co',
				'alumni_of'      => 'Test University',
			)
		);
		$post_id = $this->make_post( array( 'post_author' => $author_id ) );
		$home    = home_url( '/' );

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$person = $this->node_by_id( $graph, Schema_Ids::person_author( get_author_posts_url( $author_id ) ) );
		$this->assertNotNull( $person );
		$this->assertSame( 'Curated', $person['givenName'] );
		$this->assertSame( 'Author', $person['familyName'] );
		$this->assertSame( 'Writer', $person['jobTitle'] );
		$this->assertSame( 'Writes things.', $person['disambiguatingDescription'] );
		$this->assertSame( 'The long biography.', $person['description'] );
		$this->assertSame( array( 'SEO', 'Schema', 'WordPress' ), $person['knowsAbout'] );
		$this->assertSame( 'en', $person['knowsLanguage'] );
		$this->assertSame( array( '@type' => 'Country', 'name' => 'Switzerland' ), $person['nationality'] );
		$this->assertSame( array( '@type' => 'Place', 'name' => 'Zurich' ), $person['homeLocation'] );
		$this->assertSame( array( '@type' => 'Organization', 'name' => 'Test Co' ), $person['affiliation'] );
		$this->assertSame( array( '@type' => 'Organization', 'name' => 'Test University' ), $person['alumniOf'] );
		$this->assertSame( Site_Entity::ref( $home ), $person['worksFor'] );
	}

	public function test_author_same_as_dedupes_and_drops_blanks(): void {
		$author_id = $this->make_author(
			array( 'display_name' => 'Linked Author', 'user_url' => 'https://author.example/home' ),
			array( 'same_as' => "https://a.com/x\nhttps://b.com/y\n\nhttps://a.com/x" )
		);
		$post_id = $this->make_post( array( 'post_author' => $author_id ) );

		$graph = $this->graph_for( (string) get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$same_as = $this->node_by_id( $graph, Schema_Ids::person_author( get_author_posts_url( $author_id ) ) )['sameAs'];
		$this->assertContains( 'https://author.example/home', $same_as );
		$this->assertContains( 'https://a.com/x', $same_as );
		$this->assertContains( 'https://b.com/y', $same_as );
		$this->assertSame( array_values( array_unique( $same_as ) ), array_values( $same_as ) );
		$this->assertNotContains( '', $same_as );
	}

	public function test_person_image_uses_custom_then_avatar_fallback(): void {
		$custom_author = $this->make_author( array( 'display_name' => 'Imaged Author' ), array( 'image' => 'https://cdn.example/me.jpg' ) );
		$custom_post   = $this->make_post( array( 'post_author' => $custom_author ) );

		$graph  = $this->graph_for( (string) get_permalink( $custom_post ) );
		$this->assertGraphInvariants();
		$person = $this->node_by_id( $graph, Schema_Ids::person_author( get_author_posts_url( $custom_author ) ) );
		$this->assertSame( 'ImageObject', $person['image']['@type'] );
		$this->assertSame( 'https://cdn.example/me.jpg', $person['image']['url'] );

		$plain_author = $this->make_author( array( 'display_name' => 'Plain Author' ) );
		$plain_post   = $this->make_post( array( 'post_author' => $plain_author ) );

		$graph2  = $this->graph_for( (string) get_permalink( $plain_post ) );
		$this->assertGraphInvariants();
		$person2 = $this->node_by_id( $graph2, Schema_Ids::person_author( get_author_posts_url( $plain_author ) ) );
		$this->assertSame( 'ImageObject', $person2['image']['@type'] );
		$this->assertNotEmpty( $person2['image']['url'] );
	}

	public function test_minimal_author_and_distinct_author_ids(): void {
		$author_a = $this->make_author( array( 'display_name' => 'Bare Author', 'description' => '', 'user_url' => '' ) );
		$author_b = $this->make_author( array( 'display_name' => 'Author B' ) );
		$post_a   = $this->make_post( array( 'post_author' => $author_a ) );
		$post_b   = $this->make_post( array( 'post_author' => $author_b ) );

		$graph_a = $this->graph_for( (string) get_permalink( $post_a ) );
		$this->assertGraphInvariants();
		$person_a = $this->node_by_id( $graph_a, Schema_Ids::person_author( get_author_posts_url( $author_a ) ) );
		$this->assertNotNull( $person_a );
		$this->assertSame( 'Bare Author', $person_a['name'] );
		$this->assertSame( get_author_posts_url( $author_a ), $person_a['url'] );
		foreach ( array( 'givenName', 'familyName', 'jobTitle', 'disambiguatingDescription', 'knowsAbout', 'description' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $person_a );
		}

		$graph_b  = $this->graph_for( (string) get_permalink( $post_b ) );
		$this->assertGraphInvariants();
		$person_b = $this->node_by_id( $graph_b, Schema_Ids::person_author( get_author_posts_url( $author_b ) ) );
		$this->assertNotNull( $person_b );
		$this->assertNotSame( $person_a['@id'], $person_b['@id'] );
	}
}
