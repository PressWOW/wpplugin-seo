<?php
/**
 * End-to-end JSON-LD @graph tests for the site entity (Organization /
 * LocalBusiness / site Person) and the Person nodes.
 *
 * Renders the real combined wp_head output of the fully-booted plugin and
 * asserts the first-principles behaviour of the site representation and Person
 * provider against the configured options and curated user meta.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;

/**
 * Site-entity and Person graph integration scenarios.
 */
final class SiteEntityPersonTest extends Schema_Graph_TestCase {

	/* --------------------------------------------------------------------- */
	/* Helpers                                                                */
	/* --------------------------------------------------------------------- */

	/**
	 * Create a real attachment and select it as the custom Organization logo.
	 *
	 * Uses the `pwseo_schema_org_logo_custom` override so the test does not
	 * depend on the active theme's `custom_logo` theme mod.
	 *
	 * @return int Attachment ID.
	 */
	private function set_custom_org_logo(): int {
		$attachment_id = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );

		update_option( 'pwseo_schema_org_logo_custom', true );
		update_option( 'pwseo_schema_org_logo', $attachment_id );

		return $attachment_id;
	}

	/* --------------------------------------------------------------------- */
	/* Organization site entity                                               */
	/* --------------------------------------------------------------------- */

	/**
	 * Scenario 1: Default Organization with a configured logo.
	 */
	public function test_organization_with_logo_emits_referenced_logo_node(): void {
		$this->set_custom_org_logo();
		$post_id = $this->make_post();

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$home = home_url( '/' );

		$org = $this->node_by_id( $graph, Schema_Ids::organization( $home ) );
		$this->assertNotNull( $org, 'Organization site entity must be present.' );
		$this->assertSame( 'Organization', $org['@type'] );
		$this->assertSame( get_bloginfo( 'name' ), $org['name'] );
		$this->assertSame( $home, $org['url'] );

		// Logo is a pure @id reference to the logo ImageObject node.
		$this->assertSame( Schema_Ids::logo( $home ), $org['logo']['@id'] );

		$logo_node = $this->node_by_id( $graph, Schema_Ids::logo( $home ) );
		$this->assertNotNull( $logo_node, 'Referenced logo ImageObject node must exist.' );
		$this->assertSame( 'ImageObject', $logo_node['@type'] );
		$this->assertNotEmpty( $logo_node['url'] );

		// WebSite.publisher routes to the Organization in organization mode.
		$website = $this->node_by_id( $graph, Schema_Ids::website( $home ) );
		$this->assertNotNull( $website );
		$this->assertSame( Schema_Ids::organization( $home ), $website['publisher']['@id'] );
	}

	/**
	 * Scenario 2: Organization with no logo configured.
	 */
	public function test_organization_without_logo_has_no_logo_node(): void {
		// Ensure neither the custom logo nor the theme mod resolve a logo.
		update_option( 'pwseo_schema_org_logo_custom', false );
		update_option( 'pwseo_schema_org_logo', 0 );
		remove_theme_mod( 'custom_logo' );

		$post_id = $this->make_post();

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$home = home_url( '/' );

		$org = $this->node_by_id( $graph, Schema_Ids::organization( $home ) );
		$this->assertNotNull( $org );
		$this->assertArrayNotHasKey( 'logo', $org, 'Organization must not carry a logo when none is configured.' );

		$this->assertNull(
			$this->node_by_id( $graph, Schema_Ids::logo( $home ) ),
			'No logo ImageObject node should be emitted without a logo.'
		);
	}

	/**
	 * Scenario 3: Optional Organization extension fields appear when set.
	 */
	public function test_organization_extension_fields_appear_when_set(): void {
		update_option( 'pwseo_schema_org_legal_name', 'Test Business AG' );
		update_option( 'pwseo_schema_org_alternate_name', 'TB' );
		update_option( 'pwseo_schema_org_founding_date', '2010-04-01' );
		update_option( 'pwseo_schema_org_vat_id', 'CHE-123.456.789' );
		update_option( 'pwseo_schema_org_employees', '42' );
		update_option( 'pwseo_schema_org_slogan', 'We test things.' );
		// taxID intentionally left blank to assert empty fields are omitted.

		$post_id = $this->make_post();

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$org = $this->node_by_id( $graph, Schema_Ids::organization( home_url( '/' ) ) );
		$this->assertNotNull( $org );

		$this->assertSame( 'Test Business AG', $org['legalName'] );
		$this->assertSame( 'TB', $org['alternateName'] );
		$this->assertSame( '2010-04-01', $org['foundingDate'] );
		$this->assertSame( 'CHE-123.456.789', $org['vatID'] );
		$this->assertSame( 'We test things.', $org['slogan'] );

		// Employees become a QuantitativeValue node.
		$this->assertSame(
			array(
				'@type' => 'QuantitativeValue',
				'value' => '42',
			),
			$org['numberOfEmployees']
		);

		// Unset extension fields are omitted entirely.
		$this->assertArrayNotHasKey( 'taxID', $org );
	}

	/**
	 * Scenario 4: Social profiles populate Organization.sameAs.
	 */
	public function test_social_profiles_populate_organization_same_as(): void {
		update_option(
			'pwseo_social_profiles',
			array(
				'facebook' => 'https://facebook.com/testbiz',
				'linkedin' => 'https://linkedin.com/company/testbiz',
			)
		);

		$post_id = $this->make_post();

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$org = $this->node_by_id( $graph, Schema_Ids::organization( home_url( '/' ) ) );
		$this->assertNotNull( $org );
		$this->assertIsArray( $org['sameAs'] );
		$this->assertContains( 'https://facebook.com/testbiz', $org['sameAs'] );
		$this->assertContains( 'https://linkedin.com/company/testbiz', $org['sameAs'] );
	}

	/* --------------------------------------------------------------------- */
	/* WebSite node                                                           */
	/* --------------------------------------------------------------------- */

	/**
	 * Scenario 5: WebSite SearchAction appears only when the searchbox is on.
	 */
	public function test_website_search_action_respects_searchbox_setting(): void {
		$home = home_url( '/' );

		// Enabled: a SearchAction with target + query-input is emitted.
		update_option( 'pwseo_schema_website_searchbox', true );
		$post_id = $this->make_post();

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$website = $this->node_by_id( $graph, Schema_Ids::website( $home ) );
		$this->assertNotNull( $website );
		$this->assertArrayHasKey( 'potentialAction', $website );
		$this->assertSame( 'SearchAction', $website['potentialAction']['@type'] );
		$this->assertArrayHasKey( 'target', $website['potentialAction'] );
		$this->assertArrayHasKey( 'query-input', $website['potentialAction'] );

		// Disabled: no potentialAction at all.
		update_option( 'pwseo_schema_website_searchbox', false );

		$graph_off = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$website_off = $this->node_by_id( $graph_off, Schema_Ids::website( $home ) );
		$this->assertNotNull( $website_off );
		$this->assertArrayNotHasKey( 'potentialAction', $website_off );
	}

	/**
	 * Scenario 6: The WebSite @id is identical on the home page and a post.
	 */
	public function test_website_id_is_stable_across_pages(): void {
		$post_id = $this->make_post();
		$home    = home_url( '/' );

		$home_graph = $this->graph_for( $home );
		$this->assertGraphInvariants();
		$home_website = $this->node_by_id( $home_graph, Schema_Ids::website( $home ) );
		$this->assertNotNull( $home_website );

		$post_graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();
		$post_website = $this->node_by_id( $post_graph, Schema_Ids::website( $home ) );
		$this->assertNotNull( $post_website );

		$this->assertSame( $home_website['@id'], $post_website['@id'] );
		$this->assertSame( Schema_Ids::website( $home ), $post_website['@id'] );
	}

	/* --------------------------------------------------------------------- */
	/* LocalBusiness                                                          */
	/* --------------------------------------------------------------------- */

	/**
	 * Scenario 7: A selected location upgrades the site entity to LocalBusiness.
	 */
	public function test_location_emits_local_business_with_full_details(): void {
		$this->set_location(
			array(
				'business_type'  => 'Restaurant',
				'street'         => '5 Market Street',
				'city'           => 'Testville',
				'postal'         => '8000',
				'region'         => 'ZH',
				'country'        => 'CH',
				'lat'            => '47.3769',
				'lng'            => '8.5417',
				'price_range'    => '$$',
				'hours'          => array(
					0 => array(
						'slots' => array(
							array(
								'open'  => '09:00',
								'close' => '17:00',
							),
						),
					),
				),
				'service_areas'  => array(
					array(
						'type' => 'City',
						'name' => 'Zurich',
					),
				),
			)
		);

		$post_id = $this->make_post();

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$home = home_url( '/' );

		// The site entity node still lives at the organization @id but is typed
		// as the configured LocalBusiness subtype.
		$site = $this->node_by_id( $graph, Schema_Ids::organization( $home ) );
		$this->assertNotNull( $site );
		$this->assertSame( 'Restaurant', $site['@type'] );

		// PostalAddress with every part.
		$this->assertSame( 'PostalAddress', $site['address']['@type'] );
		$this->assertSame( '5 Market Street', $site['address']['streetAddress'] );
		$this->assertSame( 'Testville', $site['address']['addressLocality'] );
		$this->assertSame( '8000', $site['address']['postalCode'] );
		$this->assertSame( 'ZH', $site['address']['addressRegion'] );
		$this->assertSame( 'CH', $site['address']['addressCountry'] );

		// GeoCoordinates.
		$this->assertSame( 'GeoCoordinates', $site['geo']['@type'] );
		$this->assertSame( 47.3769, $site['geo']['latitude'] );
		$this->assertSame( 8.5417, $site['geo']['longitude'] );

		// Opening hours (at least one spec).
		$this->assertIsArray( $site['openingHoursSpecification'] );
		$this->assertNotEmpty( $site['openingHoursSpecification'] );
		$this->assertSame( 'OpeningHoursSpecification', $site['openingHoursSpecification'][0]['@type'] );

		// Service area + price range.
		$this->assertSame( 'Zurich', $site['areaServed'][0]['name'] );
		$this->assertSame( '$$', $site['priceRange'] );

		// Publisher references still resolve to the LocalBusiness node.
		$website = $this->node_by_id( $graph, Schema_Ids::website( $home ) );
		$this->assertSame( Schema_Ids::organization( $home ), $website['publisher']['@id'] );
	}

	/* --------------------------------------------------------------------- */
	/* Site represents a person                                               */
	/* --------------------------------------------------------------------- */

	/**
	 * Scenario 8: Person mode without a location omits the Organization.
	 */
	public function test_site_person_without_location_omits_organization(): void {
		$owner = $this->make_author(
			array(
				'role'         => 'administrator',
				'display_name' => 'Site Owner',
			)
		);
		$this->set_site_person( $owner );

		$post_id = $this->make_post();

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$home = home_url( '/' );

		// Site Person node exists; Organization-as-site-entity is absent.
		$site_person = $this->node_by_id( $graph, Schema_Ids::site_person( $home ) );
		$this->assertNotNull( $site_person );
		$this->assertSame( 'Person', $site_person['@type'] );
		$this->assertSame( 'Site Owner', $site_person['name'] );

		$this->assertNull(
			$this->node_by_id( $graph, Schema_Ids::organization( $home ) ),
			'Organization site entity must be omitted in person mode without a location.'
		);

		// WebSite.publisher routes to the site Person.
		$website = $this->node_by_id( $graph, Schema_Ids::website( $home ) );
		$this->assertSame( Schema_Ids::site_person( $home ), $website['publisher']['@id'] );

		// The post Article publisher also routes to the site Person.
		$article = $this->node_of_type( $graph, 'BlogPosting' );
		$this->assertNotNull( $article );
		$this->assertSame( Schema_Ids::site_person( $home ), $article['publisher']['@id'] );
	}

	/**
	 * Scenario 9: Person mode WITH a location keeps both LocalBusiness and Person.
	 */
	public function test_site_person_with_location_keeps_both_nodes(): void {
		$owner = $this->make_author(
			array(
				'role'         => 'administrator',
				'display_name' => 'Owner Operator',
			)
		);
		$this->set_site_person( $owner );
		$this->set_location( array( 'business_type' => 'LocalBusiness' ) );

		$post_id = $this->make_post();

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$home = home_url( '/' );

		// Both the LocalBusiness (site entity @id) and the site Person exist.
		$business = $this->node_by_id( $graph, Schema_Ids::organization( $home ) );
		$this->assertNotNull( $business );
		$this->assertSame( 'LocalBusiness', $business['@type'] );

		$site_person = $this->node_by_id( $graph, Schema_Ids::site_person( $home ) );
		$this->assertNotNull( $site_person );
		$this->assertSame( 'Person', $site_person['@type'] );
	}

	/* --------------------------------------------------------------------- */
	/* Author Person nodes                                                    */
	/* --------------------------------------------------------------------- */

	/**
	 * Scenario 10: Full curated author Person meta is shaped correctly.
	 */
	public function test_author_person_full_curated_meta(): void {
		$author_id = $this->make_author(
			array(
				'display_name' => 'Curated Author',
				'description'  => 'The long biography.',
			),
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

		$post_id    = $this->make_post( array( 'post_author' => $author_id ) );
		$author_url = get_author_posts_url( $author_id );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$person = $this->node_by_id( $graph, Schema_Ids::person_author( $author_url ) );
		$this->assertNotNull( $person );

		$this->assertSame( 'Curated', $person['givenName'] );
		$this->assertSame( 'Author', $person['familyName'] );
		$this->assertSame( 'Writer', $person['jobTitle'] );
		$this->assertSame( 'Writes things.', $person['disambiguatingDescription'] );
		$this->assertSame( 'The long biography.', $person['description'] );

		// knowsAbout is a comma-split array.
		$this->assertSame( array( 'SEO', 'Schema', 'WordPress' ), $person['knowsAbout'] );
		$this->assertSame( 'en', $person['knowsLanguage'] );

		// Typed sub-objects.
		$this->assertSame(
			array(
				'@type' => 'Country',
				'name'  => 'Switzerland',
			),
			$person['nationality']
		);
		$this->assertSame(
			array(
				'@type' => 'Place',
				'name'  => 'Zurich',
			),
			$person['homeLocation']
		);
		$this->assertSame(
			array(
				'@type' => 'Organization',
				'name'  => 'Test Co',
			),
			$person['affiliation']
		);
		$this->assertSame(
			array(
				'@type' => 'Organization',
				'name'  => 'Test University',
			),
			$person['alumniOf']
		);
	}

	/**
	 * Scenario 11: sameAs combines the user URL and curated lines, de-duplicated.
	 */
	public function test_author_same_as_dedupes_and_drops_blanks(): void {
		$author_id = $this->make_author(
			array(
				'display_name' => 'Linked Author',
				'user_url'     => 'https://author.example/home',
			),
			array(
				'same_as' => "https://a.com/x\nhttps://b.com/y\n\nhttps://a.com/x",
			)
		);

		$post_id    = $this->make_post( array( 'post_author' => $author_id ) );
		$author_url = get_author_posts_url( $author_id );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$person = $this->node_by_id( $graph, Schema_Ids::person_author( $author_url ) );
		$this->assertNotNull( $person );

		$same_as = $person['sameAs'];
		$this->assertContains( 'https://author.example/home', $same_as );
		$this->assertContains( 'https://a.com/x', $same_as );
		$this->assertContains( 'https://b.com/y', $same_as );

		// Duplicate removed, no empty entries.
		$this->assertSame( array_values( array_unique( $same_as ) ), array_values( $same_as ) );
		$this->assertNotContains( '', $same_as );
		$this->assertSame( 1, count( array_keys( $same_as, 'https://a.com/x', true ) ) );
	}

	/**
	 * Scenario 12: A custom Person image overrides the gravatar fallback.
	 */
	public function test_person_image_uses_custom_then_avatar_fallback(): void {
		// Custom image set.
		$custom_author = $this->make_author(
			array( 'display_name' => 'Imaged Author' ),
			array( 'image' => 'https://cdn.example/me.jpg' )
		);
		$custom_post = $this->make_post( array( 'post_author' => $custom_author ) );

		$graph = $this->graph_for( get_permalink( $custom_post ) );
		$this->assertGraphInvariants();

		$person = $this->node_by_id( $graph, Schema_Ids::person_author( get_author_posts_url( $custom_author ) ) );
		$this->assertNotNull( $person );
		$this->assertSame( 'ImageObject', $person['image']['@type'] );
		$this->assertSame( 'https://cdn.example/me.jpg', $person['image']['url'] );

		// No custom image: avatar fallback present as an ImageObject with a url.
		$plain_author = $this->make_author( array( 'display_name' => 'Plain Author' ) );
		$plain_post   = $this->make_post( array( 'post_author' => $plain_author ) );

		$graph2 = $this->graph_for( get_permalink( $plain_post ) );
		$this->assertGraphInvariants();

		$person2 = $this->node_by_id( $graph2, Schema_Ids::person_author( get_author_posts_url( $plain_author ) ) );
		$this->assertNotNull( $person2 );
		$this->assertArrayHasKey( 'image', $person2 );
		$this->assertSame( 'ImageObject', $person2['image']['@type'] );
		$this->assertNotEmpty( $person2['image']['url'] );
	}

	/**
	 * Scenario 13: A minimal author yields a Person with no empty keys.
	 */
	public function test_minimal_author_person_has_no_empty_keys(): void {
		$author_id = $this->make_author(
			array(
				'display_name' => 'Bare Author',
				'description'  => '',
				'user_url'     => '',
			)
		);
		$post_id = $this->make_post( array( 'post_author' => $author_id ) );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$person = $this->node_by_id( $graph, Schema_Ids::person_author( get_author_posts_url( $author_id ) ) );
		$this->assertNotNull( $person );
		$this->assertSame( 'Bare Author', $person['name'] );
		$this->assertSame( get_author_posts_url( $author_id ), $person['url'] );

		// No curated meta means none of these keys are present.
		foreach ( array( 'givenName', 'familyName', 'jobTitle', 'disambiguatingDescription', 'knowsAbout', 'description' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $person, "Minimal author must not carry {$key}." );
		}
	}

	/**
	 * Scenario 14: An author archive emits a ProfilePage referencing the Person.
	 */
	public function test_author_archive_profile_page_references_person(): void {
		$author_id = $this->make_author( array( 'display_name' => 'Archive Author' ) );
		$this->make_post( array( 'post_author' => $author_id ) );

		$author_url = get_author_posts_url( $author_id );

		$graph = $this->graph_for( $author_url );
		$this->assertGraphInvariants();

		$person = $this->node_by_id( $graph, Schema_Ids::person_author( $author_url ) );
		$this->assertNotNull( $person, 'Queried author Person must exist on the archive.' );
		$this->assertSame( 'Archive Author', $person['name'] );

		$profile = $this->node_of_type( $graph, 'ProfilePage' );
		$this->assertNotNull( $profile, 'Author archive must emit a ProfilePage.' );
		$this->assertSame( Schema_Ids::person_author( $author_url ), $profile['mainEntity']['@id'] );
	}

	/**
	 * Scenario 15: Two posts by different authors yield distinct Person nodes.
	 */
	public function test_multiple_authors_have_distinct_person_ids(): void {
		$author_a = $this->make_author( array( 'display_name' => 'Author A' ) );
		$author_b = $this->make_author( array( 'display_name' => 'Author B' ) );

		$post_a = $this->make_post( array( 'post_author' => $author_a ) );
		$post_b = $this->make_post( array( 'post_author' => $author_b ) );

		$url_a = get_author_posts_url( $author_a );
		$url_b = get_author_posts_url( $author_b );

		$graph_a = $this->graph_for( get_permalink( $post_a ) );
		$this->assertGraphInvariants();
		$person_a = $this->node_by_id( $graph_a, Schema_Ids::person_author( $url_a ) );
		$this->assertNotNull( $person_a );
		$this->assertSame( 'Author A', $person_a['name'] );

		$graph_b = $this->graph_for( get_permalink( $post_b ) );
		$this->assertGraphInvariants();
		$person_b = $this->node_by_id( $graph_b, Schema_Ids::person_author( $url_b ) );
		$this->assertNotNull( $person_b );
		$this->assertSame( 'Author B', $person_b['name'] );

		$this->assertNotSame( $person_a['@id'], $person_b['@id'] );
	}

	/**
	 * Scenario 16: worksFor links to the org in organization mode, not in person mode.
	 */
	public function test_works_for_links_org_but_not_self_for_site_person(): void {
		$home = home_url( '/' );

		// Organization mode: a post author Person links worksFor to the org.
		$author_id = $this->make_author( array( 'display_name' => 'Employed Author' ) );
		$post_id   = $this->make_post( array( 'post_author' => $author_id ) );

		$graph = $this->graph_for( get_permalink( $post_id ) );
		$this->assertGraphInvariants();

		$person = $this->node_by_id( $graph, Schema_Ids::person_author( get_author_posts_url( $author_id ) ) );
		$this->assertNotNull( $person );
		$this->assertSame( Site_Entity::ref( $home ), $person['worksFor'] );
		$this->assertSame( Schema_Ids::organization( $home ), $person['worksFor']['@id'] );

		// Person mode: the site Person does not link worksFor to itself.
		$owner = $this->make_author(
			array(
				'role'         => 'administrator',
				'display_name' => 'Self Owner',
			)
		);
		$this->set_site_person( $owner );

		$person_post = $this->make_post();
		$graph2      = $this->graph_for( get_permalink( $person_post ) );
		$this->assertGraphInvariants();

		$site_person = $this->node_by_id( $graph2, Schema_Ids::site_person( $home ) );
		$this->assertNotNull( $site_person );
		$this->assertArrayNotHasKey( 'worksFor', $site_person );
	}
}
