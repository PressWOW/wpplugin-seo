<?php
/**
 * End-to-end matrix tests for all rich schema-post types in the unified @graph.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;

final class RichTypeMatrixTest extends Schema_Graph_TestCase {

	private function disable_default_article(): void {
		update_option( 'pwseo_schema_article_post', 'none' );
	}

	/**
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @return array<string, mixed>|null
	 */
	private function rich_node( array $graph, string $page, string $type ): ?array {
		return $this->node_by_id( $graph, Schema_Ids::node( $page, strtolower( $type ) ) );
	}

	/**
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @return array<string, mixed>
	 */
	private function assert_rich_node_shell( array $graph, string $page, string $type ): array {
		$node = $this->rich_node( $graph, $page, $type );
		$this->assertNotNull( $node, "Expected a {$type} node with the canonical @id." );
		$this->assertSame( Schema_Ids::node( $page, strtolower( $type ) ), $node['@id'] );
		$this->assertSame( Schema_Ids::webpage( $page ), $node['mainEntityOfPage']['@id'] ?? null );
		$this->assertArrayHasKey( 'inLanguage', $node );
		$this->assertNotSame( '', (string) $node['inLanguage'] );

		return $node;
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: callable}>
	 */
	public static function rich_type_provider(): array {
		return array(
			'Product'             => array(
				'Product',
				'Wireless Headphones',
				array( 'price' => '129.99', 'currency' => 'EUR', 'availability' => 'InStock', 'sku' => 'WH-1000' ),
				static function ( self $t, array $n ): void {
					$t->assertSame( 'Wireless Headphones', $n['name'] );
					$t->assertSame( 'Offer', $n['offers']['@type'] );
					$t->assertSame( '129.99', $n['offers']['price'] );
					$t->assertSame( 'EUR', $n['offers']['priceCurrency'] );
					$t->assertSame( 'https://schema.org/InStock', $n['offers']['availability'] );
					$t->assertSame( 'WH-1000', $n['sku'] );
					$t->assertArrayNotHasKey( 'aggregateRating', $n );
				},
			),
			'Event'               => array(
				'Event',
				'Summer Festival',
				array(
					'startDate'          => '2026-09-01T18:00',
					'endDate'            => '2026-09-01T23:00',
					'attendanceMode'     => 'Mixed',
					'virtualLocationUrl' => 'https://example.org/live',
					'eventStatus'        => 'Scheduled',
					'offerPrice'         => '49.00',
					'offerCurrency'      => 'CHF',
					'offerUrl'           => 'https://example.org/tickets',
					'performerName'      => 'The Band',
				),
				static function ( self $t, array $n ): void {
					$t->assertSame( 'Summer Festival', $n['name'] );
					$t->assertStringStartsWith( '2026-09-01T18:00', (string) $n['startDate'] );
					$t->assertSame( 'https://schema.org/MixedEventAttendanceMode', $n['eventAttendanceMode'] );
					$t->assertSame( 'https://schema.org/EventScheduled', $n['eventStatus'] );
					$t->assertSame( 'VirtualLocation', $n['location']['@type'] );
					$t->assertSame( 'https://example.org/live', $n['location']['url'] );
					$t->assertSame( 'Person', $n['performer']['@type'] );
					$t->assertSame( 'The Band', $n['performer']['name'] );
					$t->assertSame( '49.00', $n['offers']['price'] );
				},
			),
			'Recipe'              => array(
				'Recipe',
				'Chocolate Cake',
				array(
					'prepTime'     => '20',
					'cookTime'     => '40',
					'recipeYield'  => '8 servings',
					'ingredients'  => "200g flour\n100g sugar\n3 eggs",
					'instructions' => "Mix dry ingredients\nAdd eggs\nBake at 180C",
					'calories'     => '350',
				),
				static function ( self $t, array $n ): void {
					$t->assertSame( array( '200g flour', '100g sugar', '3 eggs' ), $n['recipeIngredient'] );
					$t->assertCount( 3, $n['recipeInstructions'] );
					$t->assertSame( 'HowToStep', $n['recipeInstructions'][0]['@type'] );
					$t->assertSame( 'Mix dry ingredients', $n['recipeInstructions'][0]['text'] );
					$t->assertSame( 'PT20M', $n['prepTime'] );
					$t->assertSame( 'PT40M', $n['cookTime'] );
					$t->assertSame( '8 servings', $n['recipeYield'] );
					$t->assertSame( 'NutritionInformation', $n['nutrition']['@type'] );
					$t->assertSame( '350', $n['nutrition']['calories'] );
				},
			),
			'VideoObject'         => array(
				'VideoObject',
				'How-To Video',
				array(
					'videoUrl'     => 'https://example.com/video.mp4',
					'thumbnailUrl' => 'https://example.com/thumb.jpg',
					'duration'     => '5:30',
					'embedUrl'     => 'https://example.com/embed/abc',
				),
				static function ( self $t, array $n ): void {
					$t->assertSame( 'How-To Video', $n['name'] );
					$t->assertNotSame( '', (string) ( $n['uploadDate'] ?? '' ) );
					$t->assertSame( 'https://example.com/video.mp4', $n['contentUrl'] );
					$t->assertSame( 'https://example.com/thumb.jpg', $n['thumbnailUrl'] );
					$t->assertSame( 'PT5M30S', $n['duration'] );
					$t->assertSame( 'https://example.com/embed/abc', $n['embedUrl'] );
				},
			),
			'JobPosting'          => array(
				'JobPosting',
				'Senior Engineer',
				array(
					'isRemote'       => '1',
					'employmentType' => 'FULL_TIME',
					'salaryMin'      => '60000',
					'salaryMax'      => '80000',
					'salaryCurrency' => 'EUR',
					'salaryUnit'     => 'YEAR',
					'validThrough'   => '2026-12-31',
				),
				static function ( self $t, array $n ): void {
					$t->assertSame( 'Senior Engineer', $n['title'] );
					$t->assertNotSame( '', (string) ( $n['datePosted'] ?? '' ) );
					$t->assertSame( 'TELECOMMUTE', $n['jobLocationType'] );
					$t->assertSame( Site_Entity::ref( home_url( '/' ) ), $n['hiringOrganization'] );
					$t->assertSame( 'FULL_TIME', $n['employmentType'] );
					$t->assertSame( 'MonetaryAmount', $n['baseSalary']['@type'] );
					$t->assertSame( 'EUR', $n['baseSalary']['currency'] );
					$t->assertSame( '60000', $n['baseSalary']['value']['minValue'] );
					$t->assertSame( '80000', $n['baseSalary']['value']['maxValue'] );
					$t->assertSame( 'YEAR', $n['baseSalary']['value']['unitText'] );
					$t->assertSame( '2026-12-31', $n['validThrough'] );
				},
			),
			'Course'              => array(
				'Course',
				'Intro to SEO',
				array( 'providerName' => 'PressWOW Academy', 'providerUrl' => 'https://academy.example.com', 'coursePrice' => '49.99', 'courseCurrency' => 'USD' ),
				static function ( self $t, array $n, string $page ): void {
					$t->assertSame( 'Intro to SEO', $n['name'] );
					$t->assertSame( 'Organization', $n['provider']['@type'] );
					$t->assertSame( 'PressWOW Academy', $n['provider']['name'] );
					$t->assertSame( 'https://academy.example.com', $n['provider']['sameAs'] );
					$t->assertSame( Schema_Ids::node( $page, 'course-provider' ), $n['provider']['@id'] );
					$t->assertSame( '49.99', $n['offers']['price'] );
					$t->assertSame( 'USD', $n['offers']['priceCurrency'] );
				},
			),
			'SoftwareApplication' => array(
				'SoftwareApplication',
				'TaskMaster App',
				array( 'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'iOS, Android', 'appPrice' => '0', 'appCurrency' => 'USD', 'appRatingValue' => '4.8', 'appReviewCount' => '12' ),
				static function ( self $t, array $n ): void {
					$t->assertSame( 'TaskMaster App', $n['name'] );
					$t->assertSame( 'BusinessApplication', $n['applicationCategory'] );
					$t->assertSame( 'iOS, Android', $n['operatingSystem'] );
					$t->assertSame( '0', $n['offers']['price'] );
					$t->assertSame( 'USD', $n['offers']['priceCurrency'] );
					$t->assertSame( '4.8', $n['aggregateRating']['ratingValue'] );
				},
			),
			'Movie'               => array(
				'Movie',
				'The Great Film',
				array( 'director' => 'Jane Director', 'dateCreated' => '2025-05-01', 'movieDuration' => '2h 10min', 'contentRating' => 'PG-13' ),
				static function ( self $t, array $n ): void {
					$t->assertSame( 'The Great Film', $n['name'] );
					$t->assertSame( 'Person', $n['director']['@type'] );
					$t->assertSame( 'Jane Director', $n['director']['name'] );
					$t->assertSame( '2025-05-01', $n['dateCreated'] );
					$t->assertSame( '2h 10min', $n['duration'] );
					$t->assertSame( 'PG-13', $n['contentRating'] );
					$t->assertArrayNotHasKey( 'aggregateRating', $n );
				},
			),
			'Service'             => array(
				'Service',
				'Plumbing Service',
				array( 'serviceType' => 'Emergency Plumbing', 'providerName' => 'Acme Plumbers' ),
				static function ( self $t, array $n, string $page ): void {
					$t->assertSame( 'Plumbing Service', $n['name'] );
					$t->assertSame( 'Emergency Plumbing', $n['serviceType'] );
					$t->assertSame( 'Organization', $n['provider']['@type'] );
					$t->assertSame( 'Acme Plumbers', $n['provider']['name'] );
					$t->assertSame( Schema_Ids::node( $page, 'service-provider' ), $n['provider']['@id'] );
				},
			),
			'LocalBusiness'       => array(
				'LocalBusiness',
				'Our Shop',
				array( '_location_id' => 'loc_1' ),
				static function ( self $t, array $n ): void {
					$t->assertSame( 'LocalBusiness', $n['@type'] );
					$t->assertSame( 'Test Business', $n['name'] );
					$t->assertSame( 'PostalAddress', $n['address']['@type'] );
					$t->assertSame( '1 Test Street', $n['address']['streetAddress'] );
					$t->assertSame( 'Testville', $n['address']['addressLocality'] );
					$t->assertSame( '12345', $n['address']['postalCode'] );
					$t->assertSame( 'TS', $n['address']['addressRegion'] );
					$t->assertSame( 'CH', $n['address']['addressCountry'] );
					$t->assertSame( '+1-555-100-2000', $n['telephone'] );
					$t->assertSame( '$$$', $n['priceRange'] );
				},
			),
		);
	}

	/**
	 * @dataProvider rich_type_provider
	 *
	 * @param array<string, mixed> $data Per-type field values.
	 */
	public function test_rich_type_matrix( string $type, string $title, array $data, callable $assert_fields ): void {
		$this->disable_default_article();
		if ( 'LocalBusiness' === $type ) {
			$this->set_location( array( 'phone' => '+1-555-100-2000', 'price_range' => '$$$' ) );
			update_option( 'pwseo_schema_location', '' );
		}

		$post_id = $this->make_post( array( 'post_title' => $title ) );
		$this->set_schema_types( $post_id, array( $type ), array( $type => $data ) );

		$page  = (string) get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, $type );
		$assert_fields( $this, $node, $page );
	}

	public function test_product_offer_and_conditional_aggregate_rating(): void {
		$this->disable_default_article();

		$rated_id = $this->make_post( array( 'post_title' => 'Rated Product' ) );
		$this->set_schema_types(
			$rated_id,
			array( 'Product' ),
			array( 'Product' => array( 'price' => '49.95', 'currency' => 'USD', 'availability' => 'OutOfStock', 'ratingValue' => '4.5', 'reviewCount' => '128' ) )
		);
		$page  = (string) get_permalink( $rated_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();
		$node = $this->assert_rich_node_shell( $graph, $page, 'Product' );
		$this->assertSame( 'https://schema.org/OutOfStock', $node['offers']['availability'] );
		$this->assertSame( 'AggregateRating', $node['aggregateRating']['@type'] );
		$this->assertSame( '4.5', $node['aggregateRating']['ratingValue'] );
		$this->assertSame( '128', $node['aggregateRating']['reviewCount'] );

		$half_id = $this->make_post( array( 'post_title' => 'Half-Rated Product' ) );
		$this->set_schema_types( $half_id, array( 'Product' ), array( 'Product' => array( 'price' => '12.00', 'currency' => 'USD', 'ratingValue' => '3.0' ) ) );
		$half_page  = (string) get_permalink( $half_id );
		$half_graph = $this->graph_for( $half_page );
		$this->assertGraphInvariants();
		$this->assertArrayNotHasKey( 'aggregateRating', $this->assert_rich_node_shell( $half_graph, $half_page, 'Product' ) );
	}

	public function test_multiple_rich_types_and_blogposting_coexist_with_distinct_ids(): void {
		$post_id = $this->make_post( array( 'post_title' => 'Triple Threat' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Recipe', 'VideoObject', 'Product' ),
			array(
				'Recipe'      => array( 'ingredients' => "Flour\nWater", 'instructions' => "Mix\nBake" ),
				'VideoObject' => array( 'videoUrl' => 'https://example.com/v.mp4' ),
				'Product'     => array( 'price' => '5.00', 'currency' => 'GBP' ),
			)
		);

		$page  = (string) get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$this->assertNotNull( $this->node_of_type( $graph, 'BlogPosting' ) );
		$ids = array(
			$this->assert_rich_node_shell( $graph, $page, 'Recipe' )['@id'],
			$this->assert_rich_node_shell( $graph, $page, 'VideoObject' )['@id'],
			$this->assert_rich_node_shell( $graph, $page, 'Product' )['@id'],
		);
		$this->assertCount( 3, array_unique( $ids ) );
	}

	public function test_location_backed_types_single_location_auto_default_and_explicit_clear(): void {
		$this->disable_default_article();
		$this->set_location(
			array(
				'business_type' => 'ProfessionalService',
				'service_areas' => array( array( 'name' => 'Zurich' ), array( 'name' => 'Bern' ) ),
				'price_range'   => '50-200 CHF',
			)
		);
		update_option( 'pwseo_schema_location', '' );

		// Explicit _location_id populates Event Place address and Service areaServed/priceRange.
		$post_id = $this->make_post( array( 'post_title' => 'Venue Event' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Event', 'Service' ),
			array(
				'Event'   => array( '_location_id' => 'loc_1', 'startDate' => '2026-11-11T20:00', 'attendanceMode' => 'Offline' ),
				'Service' => array( '_location_id' => 'loc_1', 'serviceType' => 'Consulting' ),
			)
		);
		$page  = (string) get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$event = $this->assert_rich_node_shell( $graph, $page, 'Event' );
		$this->assertSame( 'https://schema.org/OfflineEventAttendanceMode', $event['eventAttendanceMode'] );
		$this->assertSame( 'Place', $event['location']['@type'] );
		$this->assertSame( 'Test Business', $event['location']['name'] );
		$this->assertSame( '1 Test Street, Testville, TS, 12345, CH', $event['location']['address'] );

		$service = $this->assert_rich_node_shell( $graph, $page, 'Service' );
		$this->assertSame( 'Zurich, Bern', $service['areaServed'] );
		$this->assertSame( '50-200 CHF', $service['priceRange'] );

		// Single saved location auto-defaults when _location_id is omitted.
		$auto_id = $this->make_post( array( 'post_title' => 'Auto Default' ) );
		$this->set_schema_types( $auto_id, array( 'LocalBusiness', 'Service' ), array( 'LocalBusiness' => array(), 'Service' => array() ) );
		$auto_page  = (string) get_permalink( $auto_id );
		$auto_graph = $this->graph_for( $auto_page );
		$this->assertGraphInvariants();
		$this->assertSame( 'ProfessionalService', $this->assert_rich_node_shell( $auto_graph, $auto_page, 'LocalBusiness' )['@type'] );
		$this->assertSame( 'Zurich, Bern', $this->assert_rich_node_shell( $auto_graph, $auto_page, 'Service' )['areaServed'] );

		// Explicit _location_id => '' clears the single-location default.
		$cleared_id = $this->make_post( array( 'post_title' => 'Cleared Location' ) );
		$this->set_schema_types(
			$cleared_id,
			array( 'LocalBusiness', 'Service' ),
			array( 'LocalBusiness' => array( '_location_id' => '' ), 'Service' => array( '_location_id' => '' ) )
		);
		$cleared_page  = (string) get_permalink( $cleared_id );
		$cleared_graph = $this->graph_for( $cleared_page );
		$this->assertGraphInvariants();
		$this->assertNull( $this->rich_node( $cleared_graph, $cleared_page, 'LocalBusiness' ) );
		$cleared_service = $this->assert_rich_node_shell( $cleared_graph, $cleared_page, 'Service' );
		$this->assertArrayNotHasKey( 'areaServed', $cleared_service );
		$this->assertArrayNotHasKey( 'priceRange', $cleared_service );
	}

	public function test_service_defaults_to_post_title_never_seo_title_and_site_org_provider(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'Emergency Plumbing' ) );
		update_post_meta( $post_id, '_pwseo_title', 'SEO Title Must Not Be Service Type' );
		$this->set_schema_types( $post_id, array( 'Service' ), array( 'Service' => array() ) );

		$page  = (string) get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$service = $this->assert_rich_node_shell( $graph, $page, 'Service' );
		$this->assertSame( 'Emergency Plumbing', $service['serviceType'] );
		$this->assertSame( array( '@id' => Schema_Ids::organization( home_url( '/' ) ) ), $service['provider'] );
	}

	public function test_author_resolution_for_rich_types(): void {
		$this->disable_default_article();
		$author_id = $this->make_author( array( 'display_name' => 'Chef Remy' ) );
		$post_id   = $this->make_post( array( 'post_title' => 'Ratatouille', 'post_author' => $author_id ) );
		$this->set_schema_types( $post_id, array( 'Recipe' ), array( 'Recipe' => array( 'ingredients' => "Tomato\nZucchini" ) ) );

		$page      = (string) get_permalink( $post_id );
		$graph     = $this->graph_for( $page );
		$this->assertGraphInvariants();
		$person_id = Schema_Ids::person_author( get_author_posts_url( $author_id ) );
		$this->assertSame( $person_id, $this->assert_rich_node_shell( $graph, $page, 'Recipe' )['author']['@id'] ?? null );
		$this->assertNotNull( $this->node_by_id( $graph, $person_id ) );

		update_option( 'pwseo_schema_author_default', 'website' );
		$site_post = $this->make_post( array( 'post_title' => 'Site Authored' ) );
		$this->set_schema_types(
			$site_post,
			array( 'VideoObject', 'SoftwareApplication' ),
			array(
				'VideoObject'         => array( 'videoUrl' => 'https://example.com/v.mp4' ),
				'SoftwareApplication' => array( 'applicationCategory' => 'UtilitiesApplication' ),
			)
		);
		$site_page  = (string) get_permalink( $site_post );
		$site_graph = $this->graph_for( $site_page );
		$this->assertGraphInvariants();
		$org_id = Site_Entity::id( home_url( '/' ) );
		$this->assertSame( $org_id, $this->assert_rich_node_shell( $site_graph, $site_page, 'VideoObject' )['author']['@id'] ?? null );
		$this->assertSame( $org_id, $this->assert_rich_node_shell( $site_graph, $site_page, 'SoftwareApplication' )['author']['@id'] ?? null );
	}

	public function test_empty_data_unknown_type_and_ungated_output(): void {
		$this->disable_default_article();
		update_option( 'pwseo_schema_post_enabled', array( 'Product', 'Event' ) );

		// Empty Movie data emits valid shell even when Movie is absent from pwseo_schema_post_enabled; Bogus is ignored.
		$post_id = $this->make_post( array( 'post_title' => 'Mixed Bag' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Bogus', 'Movie', 'Product' ),
			array(
				'Movie'   => array(),
				'Product' => array( 'price' => '7.00', 'currency' => 'USD' ),
			)
		);

		$page  = (string) get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$this->assertNull( $this->rich_node( $graph, $page, 'Bogus' ) );
		$this->assertNull( $this->node_of_type( $graph, 'Bogus' ) );
		$this->assertNotNull( $this->rich_node( $graph, $page, 'Product' ) );

		$movie = $this->assert_rich_node_shell( $graph, $page, 'Movie' );
		$this->assertSame( 'Mixed Bag', $movie['name'] );
		$this->assertArrayNotHasKey( 'director', $movie );
		$this->assertArrayNotHasKey( 'aggregateRating', $movie );
	}
}
