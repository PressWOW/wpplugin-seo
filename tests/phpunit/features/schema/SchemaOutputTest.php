<?php
/**
 * SEO JSON-LD @graph integration tests for the schema feature.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\Schema\Feature as Schema_Feature;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;

final class SchemaOutputTest extends WP_UnitTestCase {

	private function make_language_provider( string $current = 'en' ): Null_Provider {
		return new class( $current ) extends Null_Provider {
			public function __construct( private string $current ) {}

			public function get_active_languages(): array {
				return array( $this->current );
			}

			public function get_current_language(): string {
				return $this->current;
			}

			public function get_default_language(): string {
				return $this->current;
			}
		};
	}

	/**
	 * Build the unified @graph for the current request via the collector.
	 *
	 * @return array<int, array<string, mixed>> The @graph node list.
	 */
	private function build_graph_nodes( Schema_Feature $feature ): array {
		$lang      = $this->make_language_provider();
		$collector = new Graph_Collector( $lang );
		$collector->register_provider( $feature );

		$graph = $collector->build_graph( Schema_Context::for_current_request( $lang ) );

		return $graph['@graph'];
	}

	/**
	 * Locate the first node of a given @type in a graph.
	 *
	 * @param array<int, array<string, mixed>> $nodes Graph nodes.
	 * @param string                           $type  Schema @type.
	 * @return array<string, mixed>|null
	 */
	private function find_node( array $nodes, string $type ): ?array {
		foreach ( $nodes as $node ) {
			if ( ( $node['@type'] ?? '' ) === $type ) {
				return $node;
			}
		}

		return null;
	}

	private function make_feature(): Schema_Feature {
		return new Schema_Feature( $this->make_language_provider() );
	}

	public function test_front_page_graph_outputs_script_safe_encoding(): void {
		update_option( 'blogname', 'Schema Test Site' );
		update_option( 'pwseo_schema_org_name_custom', true );
		update_option( 'pwseo_schema_org_name_en', 'Schema </script> Organization' );
		update_option( 'pwseo_schema_website_enabled', true );

		$feature   = $this->make_feature();
		$lang      = $this->make_language_provider();
		$collector = new Graph_Collector( $lang );
		$collector->register_provider( $feature );

		$this->go_to( home_url( '/' ) );

		ob_start();
		$collector->output_graph();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'application/ld+json', $output );
		$this->assertStringContainsString( '"@graph"', $output );
		$this->assertStringContainsString( '"@type":"Organization"', $output );
		$this->assertStringContainsString( 'Schema \\u003C', $output );
		$this->assertStringNotContainsString( 'Schema </script> Organization', $output );
		$this->assertStringContainsString( '"@type":"WebSite"', $output );
	}

	public function test_organization_node_has_id_inlanguage_and_website_publisher_links(): void {
		update_option( 'blogname', 'Linked Site' );
		update_option( 'pwseo_schema_website_enabled', true );

		$this->go_to( home_url( '/' ) );

		$home  = home_url( '/' );
		$nodes = $this->build_graph_nodes( $this->make_feature() );

		$org = $this->find_node( $nodes, 'Organization' );
		$this->assertNotNull( $org );
		$this->assertSame( Schema_Ids::organization( $home ), $org['@id'] );
		$this->assertArrayHasKey( 'inLanguage', $org );

		$website = $this->find_node( $nodes, 'WebSite' );
		$this->assertNotNull( $website );
		$this->assertSame( Schema_Ids::website( $home ), $website['@id'] );
		// Default representation is organization → publisher links to the org @id.
		$this->assertSame( Schema_Ids::organization( $home ), $website['publisher']['@id'] );
		$this->assertArrayHasKey( 'inLanguage', $website );
	}

	public function test_website_node_present_on_singular_page_too(): void {
		update_option( 'pwseo_schema_website_enabled', true );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'A Post',
			)
		);

		$this->go_to( get_permalink( $post_id ) );

		$home  = home_url( '/' );
		$nodes = $this->build_graph_nodes( $this->make_feature() );

		$website = $this->find_node( $nodes, 'WebSite' );
		$this->assertNotNull( $website, 'WebSite node must be emitted on every page.' );
		$this->assertSame( Schema_Ids::website( $home ), $website['@id'] );

		$org = $this->find_node( $nodes, 'Organization' );
		$this->assertNotNull( $org, 'Organization node must be emitted on every page.' );
		$this->assertSame( Schema_Ids::organization( $home ), $org['@id'] );
	}

	public function test_logo_is_emitted_as_referenced_image_object(): void {
		$logo_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$logo    = wp_get_attachment_url( $logo_id );
		$this->assertIsString( $logo );

		update_option( 'pwseo_schema_org_logo_custom', true );
		update_option( 'pwseo_schema_org_logo', $logo_id );

		$this->go_to( home_url( '/' ) );

		$home  = home_url( '/' );
		$nodes = $this->build_graph_nodes( $this->make_feature() );

		$org = $this->find_node( $nodes, 'Organization' );
		$this->assertNotNull( $org );
		// logo is now a reference to the logo ImageObject @id, not a bare URL.
		$this->assertSame( Schema_Ids::logo( $home ), $org['logo']['@id'] );

		$image = $this->find_node( $nodes, 'ImageObject' );
		$this->assertNotNull( $image, 'Logo ImageObject node must be present.' );
		$this->assertSame( Schema_Ids::logo( $home ), $image['@id'] );
		$this->assertSame( $logo, $image['url'] );
		$this->assertSame( $logo, $image['contentUrl'] );
	}

	public function test_site_representation_toggle_switches_publisher_target(): void {
		update_option( 'pwseo_schema_website_enabled', true );

		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		// Person representation: WebSite.publisher should point at the site Person @id.
		update_option( 'pwseo_schema_site_represents', 'person' );
		update_option( 'pwseo_schema_site_person_user', $user_id );

		$this->go_to( home_url( '/' ) );

		$home  = home_url( '/' );
		$nodes = $this->build_graph_nodes( $this->make_feature() );

		$website = $this->find_node( $nodes, 'WebSite' );
		$this->assertNotNull( $website );
		$this->assertSame( Schema_Ids::site_person( $home ), $website['publisher']['@id'] );

		// With no location configured, the Organization node is omitted under person mode.
		$this->assertNull( $this->find_node( $nodes, 'Organization' ) );

		// Switch back to organization representation.
		update_option( 'pwseo_schema_site_represents', 'organization' );

		$nodes_org = $this->build_graph_nodes( $this->make_feature() );
		$website2  = $this->find_node( $nodes_org, 'WebSite' );
		$this->assertNotNull( $website2 );
		$this->assertSame( Schema_Ids::organization( $home ), $website2['publisher']['@id'] );
		$this->assertNotNull( $this->find_node( $nodes_org, 'Organization' ) );
	}

	public function test_person_representation_with_location_still_emits_local_business(): void {
		update_option( 'pwseo_schema_site_represents', 'person' );
		update_option(
			'pwseo_locations',
			array(
				'loc_a' => array(
					'is_local'      => true,
					'business_type' => 'Restaurant',
					'name_custom'   => true,
					'name'          => 'My Restaurant',
					'city'          => 'Zurich',
					'street'        => 'Main 1',
				),
			)
		);
		update_option( 'pwseo_schema_location', 'loc_a' );

		$this->go_to( home_url( '/' ) );

		$home  = home_url( '/' );
		$nodes = $this->build_graph_nodes( $this->make_feature() );

		$biz = $this->find_node( $nodes, 'Restaurant' );
		$this->assertNotNull( $biz, 'A configured LocalBusiness must still emit under person mode.' );
		$this->assertSame( Schema_Ids::organization( $home ), $biz['@id'] );
	}

	public function test_graph_builds_full_local_business_location_data(): void {
		update_option( 'blogname', 'Fallback Site' );
		update_option( 'blogdescription', 'Fallback description.' );
		update_option( 'admin_email', 'admin@example.org' );
		update_option( 'pwseo_social_profiles', array( 'linkedin' => 'https://linkedin.com/company/example' ) );

		$logo_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$logo    = wp_get_attachment_url( $logo_id );
		$this->assertIsString( $logo );

		update_option(
			'pwseo_locations',
			array(
				'loc_zurich' => array(
					'is_local'            => true,
					'business_type'       => 'ProfessionalService',
					'name_custom'         => true,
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
						0 => array(
							'slots' => array(
								array(
									'open'  => '09:00',
									'close' => '17:00',
								),
							),
						),
						1 => array(
							'closed' => true,
						),
						9 => array(
							'slots' => array(
								array(
									'open'  => '10:00',
									'close' => '12:00',
								),
							),
						),
					),
					'service_areas'       => array(
						array(
							'type' => 'City',
							'name' => 'Zurich',
						),
						array(
							'type' => 'Unknown',
							'name' => 'Lake Region',
						),
						array(
							'type' => 'Country',
							'name' => '',
						),
					),
				),
			)
		);
		update_option( 'pwseo_schema_location', 'loc_zurich' );

		$this->go_to( home_url( '/' ) );

		$home  = home_url( '/' );
		$nodes = $this->build_graph_nodes( $this->make_feature() );
		$data  = $this->find_node( $nodes, 'ProfessionalService' );

		$this->assertNotNull( $data );
		$this->assertSame( Schema_Ids::organization( $home ), $data['@id'] );
		$this->assertSame( 'PressWOW Zurich', $data['name'] );
		$this->assertSame( 'https://example.org/zurich/', $data['url'] );
		$this->assertSame( Schema_Ids::logo( $home ), $data['logo']['@id'] );
		$this->assertSame( 'Zurich service office.', $data['description'] );
		$this->assertSame( 'zurich@example.org', $data['email'] );
		$this->assertSame( '+41 44 000 00 00', $data['telephone'] );
		$this->assertSame( array( 'https://linkedin.com/company/example' ), $data['sameAs'] );
		$this->assertSame( 'PostalAddress', $data['address']['@type'] );
		$this->assertSame( 'Zurich', $data['address']['addressLocality'] );
		$this->assertSame( 'GeoCoordinates', $data['geo']['@type'] );
		$this->assertSame( 47.3769, $data['geo']['latitude'] );
		$this->assertSame( '$$', $data['priceRange'] );
		$this->assertSame( 'CHF, EUR', $data['currenciesAccepted'] );
		$this->assertSame( 'Cash, Credit Card', $data['paymentAccepted'] );
		$this->assertSame( 'We deliver.', $data['slogan'] );
		$this->assertSame( 'Monday', $data['openingHoursSpecification'][0]['dayOfWeek'] );
		$this->assertSame( '09:00', $data['openingHoursSpecification'][0]['opens'] );
		$this->assertSame(
			array(
				array(
					'@type' => 'City',
					'name'  => 'Zurich',
				),
				array(
					'@type' => 'City',
					'name'  => 'Lake Region',
				),
			),
			$data['areaServed']
		);
	}

	public function test_organization_extension_fields_emit_when_populated(): void {
		update_option( 'pwseo_schema_org_legal_name', 'PressWOW AG' );
		update_option( 'pwseo_schema_org_alternate_name', 'PW' );
		update_option( 'pwseo_schema_org_founding_date', '2020-01-15' );
		update_option( 'pwseo_schema_org_employees', '42' );
		update_option( 'pwseo_schema_org_vat_id', 'CHE-123' );
		update_option( 'pwseo_schema_org_tax_id', 'TAX-999' );
		update_option( 'pwseo_schema_org_slogan', 'Make it WOW.' );

		$this->go_to( home_url( '/' ) );

		$nodes = $this->build_graph_nodes( $this->make_feature() );
		$org   = $this->find_node( $nodes, 'Organization' );

		$this->assertNotNull( $org );
		$this->assertSame( 'PressWOW AG', $org['legalName'] );
		$this->assertSame( 'PW', $org['alternateName'] );
		$this->assertSame( '2020-01-15', $org['foundingDate'] );
		$this->assertSame( 'CHE-123', $org['vatID'] );
		$this->assertSame( 'TAX-999', $org['taxID'] );
		$this->assertSame( 'Make it WOW.', $org['slogan'] );
		$this->assertSame( 'QuantitativeValue', $org['numberOfEmployees']['@type'] );
		$this->assertSame( '42', $org['numberOfEmployees']['value'] );
	}

	public function test_website_searchbox_and_alternate_name(): void {
		update_option( 'pwseo_schema_website_enabled', true );
		update_option( 'pwseo_schema_website_searchbox', true );
		update_option( 'pwseo_schema_website_alternate_name', 'AltName' );

		$this->go_to( home_url( '/' ) );

		$nodes   = $this->build_graph_nodes( $this->make_feature() );
		$website = $this->find_node( $nodes, 'WebSite' );

		$this->assertNotNull( $website );
		$this->assertSame( 'SearchAction', $website['potentialAction']['@type'] );
		$this->assertStringContainsString( '{search_term_string}', $website['potentialAction']['target'] );
		$this->assertSame( 'AltName', $website['alternateName'] );
	}

	public function test_website_disabled_omits_website_node(): void {
		update_option( 'pwseo_schema_website_enabled', '0' );

		$this->go_to( home_url( '/' ) );

		$nodes = $this->build_graph_nodes( $this->make_feature() );

		$this->assertNull( $this->find_node( $nodes, 'WebSite' ) );
	}

	public function test_settings_rendering_and_media_enqueue(): void {
		$feature = $this->make_feature();

		update_option( 'blogname', 'Fallback Site' );

		$this->assertSame( 'Your Website & Business', $feature->get_name() );
		$this->assertInstanceOf( Settings_Feature_Interface::class, $feature );

		$feature->register_admin_hooks();
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( $feature, 'enqueue_media' ) ) );

		$feature->enqueue_media( 'dashboard_page_nope' );

		update_option(
			'pwseo_locations',
			array(
				'loc_plain' => array(
					'name' => 'Ignored customless name',
					'city' => 'Basel',
				),
			)
		);
		update_option( 'pwseo_schema_location', 'loc_plain' );

		ob_start();
		$feature->render_settings();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Your Website', $html );
		$this->assertStringContainsString( 'Business Location', $html );
		$this->assertStringContainsString( 'Fallback Site', $html );
		$this->assertStringContainsString( 'Site Representation', $html );
		$this->assertStringContainsString( 'pwseo_schema_site_represents', $html );
		$this->assertStringContainsString( 'pwseo_schema_org_legal_name', $html );

		remove_action( 'admin_enqueue_scripts', array( $feature, 'enqueue_media' ) );
	}
}
