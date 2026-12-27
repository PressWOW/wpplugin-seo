<?php
/**
 * End-to-end matrix tests for the rich schema-post types in the unified @graph.
 *
 * Each rich type assigned to a singular post must emit exactly one node with a
 * stable `@id` (Schema_Ids::node( $page, strtolower( $type ) )), a
 * `mainEntityOfPage` reference to the WebPage node, an `inLanguage` tag, and its
 * own Google-required properties built from `_pwseo_schema_data[ $type ]`.
 *
 * Tests render the REAL combined wp_head output of the fully-booted plugin and
 * assert first-principles behavior. Location-backed fields are populated from the
 * selected Location via `_location_id`. Author-bearing types resolve their author
 * to a Person ref (user source) or the site Organization (website source).
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;

/**
 * Rich schema-type coverage matrix.
 */
final class RichTypeMatrixTest extends Schema_Graph_TestCase {

	/* --------------------------------------------------------------------- */
	/* Helpers                                                                */
	/* --------------------------------------------------------------------- */

	/**
	 * Suppress the default BlogPosting Article node so a scenario can isolate a
	 * single rich type. Posts emit BlogPosting by default; 'none' disables it.
	 *
	 * @return void
	 */
	private function disable_default_article(): void {
		update_option( 'pwseo_schema_article_post', 'none' );
	}

	/**
	 * The rich node for a type on the current page: looked up by its stable @id.
	 *
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @param string                           $page  Canonical page URL.
	 * @param string                           $type  Schema type slug.
	 * @return array<string, mixed>|null
	 */
	private function rich_node( array $graph, string $page, string $type ): ?array {
		return $this->node_by_id( $graph, Schema_Ids::node( $page, strtolower( $type ) ) );
	}

	/**
	 * Assert a rich node exists with the canonical @id, @type, the WebPage
	 * mainEntityOfPage reference and an inLanguage tag.
	 *
	 * @param array<int, array<string, mixed>> $graph Graph nodes.
	 * @param string                           $page  Canonical page URL.
	 * @param string                           $type  Schema type slug.
	 * @return array<string, mixed> The asserted node.
	 */
	private function assert_rich_node_shell( array $graph, string $page, string $type ): array {
		$node = $this->rich_node( $graph, $page, $type );
		$this->assertNotNull( $node, "Expected a {$type} node with the canonical @id." );

		$this->assertSame(
			Schema_Ids::node( $page, strtolower( $type ) ),
			$node['@id'],
			"{$type} @id must be Schema_Ids::node( page, strtolower(type) )."
		);
		$this->assertSame(
			Schema_Ids::webpage( $page ),
			$node['mainEntityOfPage']['@id'] ?? null,
			"{$type} mainEntityOfPage must reference the WebPage node."
		);
		$this->assertArrayHasKey( 'inLanguage', $node, "{$type} must carry inLanguage." );
		$this->assertNotSame( '', (string) $node['inLanguage'], "{$type} inLanguage must be non-empty." );

		return $node;
	}

	/* --------------------------------------------------------------------- */
	/* 1. Each rich type alone with realistic required data                   */
	/* --------------------------------------------------------------------- */

	public function test_product_alone_emits_offer_with_price_and_currency(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'Wireless Headphones' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Product' ),
			array(
				'Product' => array(
					'price'        => '129.99',
					'currency'     => 'EUR',
					'availability' => 'InStock',
					'sku'          => 'WH-1000',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'Product' );
		$this->assertSame( 'Wireless Headphones', $node['name'] );

		$this->assertArrayHasKey( 'offers', $node, 'Product must have offers.' );
		$this->assertSame( 'Offer', $node['offers']['@type'] );
		$this->assertSame( '129.99', $node['offers']['price'] );
		$this->assertSame( 'EUR', $node['offers']['priceCurrency'] );
		$this->assertSame( 'https://schema.org/InStock', $node['offers']['availability'] );
		$this->assertSame( 'WH-1000', $node['sku'] );

		// No rating supplied => aggregateRating omitted entirely.
		$this->assertArrayNotHasKey( 'aggregateRating', $node );
	}

	public function test_event_alone_emits_start_date_and_location(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'Summer Festival' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Event' ),
			array(
				'Event' => array(
					'startDate'       => '2026-09-01T18:00',
					'endDate'         => '2026-09-01T23:00',
					'locationName'    => 'Central Park',
					'locationAddress' => 'New York, NY, USA',
					'attendanceMode'  => 'Offline',
					'eventStatus'     => 'Scheduled',
					'performerName'   => 'The Band',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'Event' );
		$this->assertSame( 'Summer Festival', $node['name'] );

		// startDate gets the site timezone offset appended.
		$this->assertArrayHasKey( 'startDate', $node );
		$this->assertStringStartsWith( '2026-09-01T18:00', $node['startDate'] );

		// locationName/locationAddress are location-backed (source=location): they
		// only populate from a selected Location, covered by the location test.
		$this->assertSame( 'https://schema.org/OfflineEventAttendanceMode', $node['eventAttendanceMode'] );
		$this->assertSame( 'https://schema.org/EventScheduled', $node['eventStatus'] );
		$this->assertSame( 'Person', $node['performer']['@type'] );
		$this->assertSame( 'The Band', $node['performer']['name'] );
	}

	public function test_recipe_alone_emits_ingredients_and_instructions(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'Chocolate Cake' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Recipe' ),
			array(
				'Recipe' => array(
					'prepTime'     => '20',
					'cookTime'     => '40',
					'recipeYield'  => '8 servings',
					'ingredients'  => "200g flour\n100g sugar\n3 eggs",
					'instructions' => "Mix dry ingredients\nAdd eggs\nBake at 180C",
					'calories'     => '350',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'Recipe' );

		$this->assertSame(
			array( '200g flour', '100g sugar', '3 eggs' ),
			$node['recipeIngredient']
		);

		$this->assertCount( 3, $node['recipeInstructions'] );
		$this->assertSame( 'HowToStep', $node['recipeInstructions'][0]['@type'] );
		$this->assertSame( 'Mix dry ingredients', $node['recipeInstructions'][0]['text'] );

		// Minutes converted to ISO 8601 durations.
		$this->assertSame( 'PT20M', $node['prepTime'] );
		$this->assertSame( 'PT40M', $node['cookTime'] );
		$this->assertSame( '8 servings', $node['recipeYield'] );
		$this->assertSame( 'NutritionInformation', $node['nutrition']['@type'] );
		$this->assertSame( '350', $node['nutrition']['calories'] );
	}

	public function test_videoobject_alone_emits_name_uploaddate_and_urls(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'How-To Video' ) );
		$this->set_schema_types(
			$post_id,
			array( 'VideoObject' ),
			array(
				'VideoObject' => array(
					'videoUrl'     => 'https://example.com/video.mp4',
					'thumbnailUrl' => 'https://example.com/thumb.jpg',
					'duration'     => '5:30',
					'embedUrl'     => 'https://example.com/embed/abc',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'VideoObject' );
		$this->assertSame( 'How-To Video', $node['name'] );
		$this->assertArrayHasKey( 'uploadDate', $node );
		$this->assertNotSame( '', (string) $node['uploadDate'] );
		$this->assertSame( 'https://example.com/video.mp4', $node['contentUrl'] );
		$this->assertSame( 'https://example.com/thumb.jpg', $node['thumbnailUrl'] );
		$this->assertSame( 'PT5M30S', $node['duration'] );
		$this->assertSame( 'https://example.com/embed/abc', $node['embedUrl'] );
	}

	public function test_jobposting_alone_emits_title_org_location_and_dateposted(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'Senior Engineer' ) );
		$this->set_schema_types(
			$post_id,
			array( 'JobPosting' ),
			array(
				'JobPosting' => array(
					'hiringOrg'      => 'Acme Corp',
					'jobLocation'    => 'Berlin, Germany',
					'employmentType' => 'FULL_TIME',
					'salaryMin'      => '60000',
					'salaryMax'      => '80000',
					'salaryCurrency' => 'EUR',
					'salaryUnit'     => 'YEAR',
					'validThrough'   => '2026-12-31',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'JobPosting' );

		// JobPosting uses `title` (not `name`) as its primary label.
		$this->assertSame( 'Senior Engineer', $node['title'] );
		$this->assertArrayHasKey( 'datePosted', $node );
		$this->assertNotSame( '', (string) $node['datePosted'] );

		// hiringOrg and jobLocation are location-backed (source=location); with no
		// Location selected, hiringOrganization falls back to the site entity (a
		// linked @id reference) and jobLocation is omitted. Assert only that the
		// hiring organization is present; direct fields are asserted below.
		$this->assertArrayHasKey( 'hiringOrganization', $node );

		$this->assertSame( 'FULL_TIME', $node['employmentType'] );
		$this->assertSame( 'MonetaryAmount', $node['baseSalary']['@type'] );
		$this->assertSame( 'EUR', $node['baseSalary']['currency'] );
		$this->assertSame( '60000', $node['baseSalary']['value']['minValue'] );
		$this->assertSame( '80000', $node['baseSalary']['value']['maxValue'] );
		$this->assertSame( 'YEAR', $node['baseSalary']['value']['unitText'] );
		$this->assertSame( '2026-12-31', $node['validThrough'] );
	}

	public function test_course_alone_emits_name_and_provider(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'Intro to SEO' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Course' ),
			array(
				'Course' => array(
					'providerName'   => 'PressWOW Academy',
					'providerUrl'    => 'https://academy.example.com',
					'coursePrice'    => '49.99',
					'courseCurrency' => 'USD',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'Course' );
		$this->assertSame( 'Intro to SEO', $node['name'] );

		$this->assertSame( 'Organization', $node['provider']['@type'] );
		$this->assertSame( 'PressWOW Academy', $node['provider']['name'] );
		$this->assertSame( 'https://academy.example.com', $node['provider']['sameAs'] );

		$this->assertSame( 'Offer', $node['offers']['@type'] );
		$this->assertSame( '49.99', $node['offers']['price'] );
		$this->assertSame( 'USD', $node['offers']['priceCurrency'] );
	}

	public function test_softwareapplication_alone_emits_name_offers_and_category(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'TaskMaster App' ) );
		$this->set_schema_types(
			$post_id,
			array( 'SoftwareApplication' ),
			array(
				'SoftwareApplication' => array(
					'applicationCategory' => 'BusinessApplication',
					'operatingSystem'     => 'iOS, Android',
					'appPrice'            => '0',
					'appCurrency'         => 'USD',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'SoftwareApplication' );
		$this->assertSame( 'TaskMaster App', $node['name'] );
		$this->assertSame( 'BusinessApplication', $node['applicationCategory'] );
		$this->assertSame( 'iOS, Android', $node['operatingSystem'] );

		// appPrice '0' is non-empty so offers must be present.
		$this->assertSame( 'Offer', $node['offers']['@type'] );
		$this->assertSame( '0', $node['offers']['price'] );
		$this->assertSame( 'USD', $node['offers']['priceCurrency'] );
	}

	public function test_movie_alone_emits_name_and_optional_props(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'The Great Film' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Movie' ),
			array(
				'Movie' => array(
					'director'      => 'Jane Director',
					'dateCreated'   => '2025-05-01',
					'movieDuration' => '2h 10min',
					'contentRating' => 'PG-13',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'Movie' );
		$this->assertSame( 'The Great Film', $node['name'] );
		$this->assertSame( 'Person', $node['director']['@type'] );
		$this->assertSame( 'Jane Director', $node['director']['name'] );
		$this->assertSame( '2025-05-01', $node['dateCreated'] );
		$this->assertSame( '2h 10min', $node['duration'] );
		$this->assertSame( 'PG-13', $node['contentRating'] );
		$this->assertArrayNotHasKey( 'aggregateRating', $node );
	}

	public function test_service_alone_emits_servicetype_and_provider(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'Plumbing Service' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Service' ),
			array(
				'Service' => array(
					'serviceType'  => 'Emergency Plumbing',
					'providerName' => 'Acme Plumbers',
					'areaServed'   => 'Greater Berlin',
					'priceRange'   => '$$',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'Service' );
		$this->assertSame( 'Plumbing Service', $node['name'] );
		$this->assertSame( 'Emergency Plumbing', $node['serviceType'] );
		$this->assertSame( 'Organization', $node['provider']['@type'] );
		$this->assertSame( 'Acme Plumbers', $node['provider']['name'] );
		// areaServed and priceRange are location-backed (source=location) and only
		// populate from a selected Location (covered by the location test).
	}

	public function test_localbusiness_alone_with_location_emits_address(): void {
		// LocalBusiness requires a Location; this also covers the type "alone".
		$this->disable_default_article();
		$this->set_location();
		$location_key = 'loc_1';
		// Make this page's business a distinct (non-site) business so it stays a
		// standalone LocalBusiness node; the same-location merge into #organization
		// is covered by BusinessDedupTest.
		update_option( 'pwseo_schema_location', '' );

		$post_id = $this->make_post( array( 'post_title' => 'Our Shop' ) );
		$this->set_schema_types(
			$post_id,
			array( 'LocalBusiness' ),
			array(
				'LocalBusiness' => array(
					'_location_id' => $location_key,
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		// LocalBusiness uses 'localbusiness' as its @id fragment.
		$node = $this->assert_rich_node_shell( $graph, $page, 'LocalBusiness' );
		$this->assertSame( 'LocalBusiness', $node['@type'] );
		$this->assertSame( 'Test Business', $node['name'] );

		$this->assertSame( 'PostalAddress', $node['address']['@type'] );
		$this->assertSame( '1 Test Street', $node['address']['streetAddress'] );
		$this->assertSame( 'Testville', $node['address']['addressLocality'] );
		$this->assertSame( '12345', $node['address']['postalCode'] );
		$this->assertSame( 'TS', $node['address']['addressRegion'] );
		$this->assertSame( 'CH', $node['address']['addressCountry'] );
	}

	/* --------------------------------------------------------------------- */
	/* 2. Combination of two rich types                                       */
	/* --------------------------------------------------------------------- */

	public function test_product_and_event_combination_emits_distinct_nodes(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'Launch Bundle' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Product', 'Event' ),
			array(
				'Product' => array(
					'price'    => '99.00',
					'currency' => 'USD',
				),
				'Event'   => array(
					'startDate'    => '2026-10-10T09:00',
					'locationName' => 'Expo Center',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$product = $this->assert_rich_node_shell( $graph, $page, 'Product' );
		$event   = $this->assert_rich_node_shell( $graph, $page, 'Event' );

		// Distinct @ids.
		$this->assertNotSame( $product['@id'], $event['@id'] );
		$this->assertSame( '99.00', $product['offers']['price'] );
		$this->assertStringStartsWith( '2026-10-10T09:00', $event['startDate'] );
	}

	/* --------------------------------------------------------------------- */
	/* 3. Combination of three rich types                                     */
	/* --------------------------------------------------------------------- */

	public function test_recipe_video_product_combination_all_present(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'Triple Threat' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Recipe', 'VideoObject', 'Product' ),
			array(
				'Recipe'      => array(
					'ingredients'  => "Flour\nWater",
					'instructions' => "Mix\nBake",
				),
				'VideoObject' => array(
					'videoUrl' => 'https://example.com/v.mp4',
				),
				'Product'     => array(
					'price'    => '5.00',
					'currency' => 'GBP',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$recipe  = $this->assert_rich_node_shell( $graph, $page, 'Recipe' );
		$video   = $this->assert_rich_node_shell( $graph, $page, 'VideoObject' );
		$product = $this->assert_rich_node_shell( $graph, $page, 'Product' );

		$ids = array( $recipe['@id'], $video['@id'], $product['@id'] );
		$this->assertCount( 3, array_unique( $ids ), 'All three @ids must be distinct.' );
	}

	/* --------------------------------------------------------------------- */
	/* 4. Rich type + default BlogPosting coexist                             */
	/* --------------------------------------------------------------------- */

	public function test_rich_type_coexists_with_default_blogposting(): void {
		// Do NOT disable the default article; BlogPosting must coexist.
		$post_id = $this->make_post( array( 'post_title' => 'Coexisting Post' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Product' ),
			array(
				'Product' => array(
					'price'    => '10.00',
					'currency' => 'CHF',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$this->assertNotNull( $this->node_of_type( $graph, 'BlogPosting' ), 'Default BlogPosting must appear.' );
		$product = $this->assert_rich_node_shell( $graph, $page, 'Product' );
		$this->assertSame( 'CHF', $product['offers']['priceCurrency'] );
	}

	/* --------------------------------------------------------------------- */
	/* 5. Location-backed LocalBusiness (full address/geo/hours/priceRange)    */
	/* --------------------------------------------------------------------- */

	public function test_localbusiness_resolves_full_location_fields(): void {
		$this->disable_default_article();
		$this->set_location(
			array(
				'phone'       => '+1-555-100-2000',
				'price_range' => '$$$',
			)
		);
		// Distinct (non-site) business -> standalone LocalBusiness node; the
		// same-location merge into #organization is covered by BusinessDedupTest.
		update_option( 'pwseo_schema_location', '' );

		$post_id = $this->make_post( array( 'post_title' => 'Flagship Store' ) );
		$this->set_schema_types(
			$post_id,
			array( 'LocalBusiness' ),
			array(
				'LocalBusiness' => array(
					'_location_id' => 'loc_1',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'LocalBusiness' );

		// Business name resolved from the Location (name_custom = true).
		$this->assertSame( 'Test Business', $node['name'] );

		$this->assertSame( '1 Test Street', $node['address']['streetAddress'] );
		$this->assertSame( 'Testville', $node['address']['addressLocality'] );
		$this->assertSame( '12345', $node['address']['postalCode'] );
		$this->assertSame( 'TS', $node['address']['addressRegion'] );
		$this->assertSame( 'CH', $node['address']['addressCountry'] );

		// Phone and priceRange resolved from the Location.
		$this->assertSame( '+1-555-100-2000', $node['telephone'] );
		$this->assertSame( '$$$', $node['priceRange'] );
	}

	/* --------------------------------------------------------------------- */
	/* 6. Location-backed Event + Service derive props from Location          */
	/* --------------------------------------------------------------------- */

	public function test_event_resolves_location_address_from_location(): void {
		$this->disable_default_article();
		$this->set_location();

		$post_id = $this->make_post( array( 'post_title' => 'Venue Event' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Event' ),
			array(
				'Event' => array(
					'_location_id'   => 'loc_1',
					'startDate'      => '2026-11-11T20:00',
					'attendanceMode' => 'Offline',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'Event' );

		// locationName resolves to the Location name; locationAddress to its formatted address.
		$this->assertSame( 'Place', $node['location']['@type'] );
		$this->assertSame( 'Test Business', $node['location']['name'] );
		$this->assertSame( '1 Test Street, Testville, TS, 12345, CH', $node['location']['address'] );
	}

	public function test_service_resolves_areaserved_from_location_service_areas(): void {
		$this->disable_default_article();
		$this->set_location(
			array(
				'service_areas' => array(
					array( 'name' => 'Zurich' ),
					array( 'name' => 'Bern' ),
				),
				'price_range'   => '50-200 CHF',
			)
		);

		$post_id = $this->make_post( array( 'post_title' => 'Local Service' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Service' ),
			array(
				'Service' => array(
					'_location_id' => 'loc_1',
					'serviceType'  => 'Consulting',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'Service' );
		$this->assertSame( 'Consulting', $node['serviceType'] );
		$this->assertSame( 'Zurich, Bern', $node['areaServed'] );
		$this->assertSame( '50-200 CHF', $node['priceRange'] );
	}

	/* --------------------------------------------------------------------- */
	/* 7. Author-bearing types resolve to Person ref or site org              */
	/* --------------------------------------------------------------------- */

	public function test_recipe_author_resolves_to_person_ref(): void {
		// Default author source is 'user' (option deleted in set_up).
		$this->disable_default_article();
		$author_id = $this->make_author( array( 'display_name' => 'Chef Remy' ) );
		$post_id   = $this->make_post(
			array(
				'post_title'  => 'Ratatouille',
				'post_author' => $author_id,
			)
		);
		$this->set_schema_types(
			$post_id,
			array( 'Recipe' ),
			array(
				'Recipe' => array(
					'ingredients' => "Tomato\nZucchini",
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node       = $this->assert_rich_node_shell( $graph, $page, 'Recipe' );
		$person_id  = Schema_Ids::person_author( get_author_posts_url( $author_id ) );

		// author is a pure @id reference to the Person node owned by the Person provider.
		$this->assertSame( $person_id, $node['author']['@id'] ?? null, 'Recipe author must be a Person ref.' );
		$this->assertNotNull( $this->node_by_id( $graph, $person_id ), 'Referenced Person node must exist.' );
	}

	public function test_videoobject_and_software_author_resolve_to_site_org_when_website_source(): void {
		update_option( 'pwseo_schema_author_default', 'website' );
		$this->disable_default_article();

		$post_id = $this->make_post( array( 'post_title' => 'Site Authored' ) );
		$this->set_schema_types(
			$post_id,
			array( 'VideoObject', 'SoftwareApplication' ),
			array(
				'VideoObject'         => array(
					'videoUrl' => 'https://example.com/v.mp4',
				),
				'SoftwareApplication' => array(
					'applicationCategory' => 'UtilitiesApplication',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$home  = home_url( '/' );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$video    = $this->assert_rich_node_shell( $graph, $page, 'VideoObject' );
		$software = $this->assert_rich_node_shell( $graph, $page, 'SoftwareApplication' );

		$org_ref = Site_Entity::ref( $home );

		// author links to the shared site organization entity.
		$this->assertSame( $org_ref['@id'], $video['author']['@id'] ?? null );
		$this->assertSame( $org_ref['@id'], $software['author']['@id'] ?? null );
		$this->assertNotNull( $this->node_by_id( $graph, $org_ref['@id'] ), 'Site org node must exist.' );
	}

	/* --------------------------------------------------------------------- */
	/* 8. Empty data still emits a valid shell node                           */
	/* --------------------------------------------------------------------- */

	public function test_type_with_empty_data_still_emits_valid_shell(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'Bare Movie' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Movie' ),
			array(
				'Movie' => array(),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		// Invariants prove there are no empty strings/arrays anywhere.
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'Movie' );
		$this->assertSame( 'Movie', $node['@type'] );
		$this->assertSame( 'Bare Movie', $node['name'] );

		// Optional builder props omitted when no data supplied.
		$this->assertArrayNotHasKey( 'director', $node );
		$this->assertArrayNotHasKey( 'aggregateRating', $node );
	}

	/* --------------------------------------------------------------------- */
	/* 9. Unknown type slug is ignored                                        */
	/* --------------------------------------------------------------------- */

	public function test_unknown_type_slug_is_ignored(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'Mixed Bag' ) );
		// 'Bogus' is not in SCHEMA_TYPES; only Product should survive resolution.
		$this->set_schema_types(
			$post_id,
			array( 'Bogus', 'Product' ),
			array(
				'Product' => array(
					'price'    => '7.00',
					'currency' => 'USD',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$this->assertNull( $this->rich_node( $graph, $page, 'Bogus' ), 'Bogus type must not emit a node.' );
		$this->assertNull( $this->node_of_type( $graph, 'Bogus' ) );
		$this->assertNotNull( $this->rich_node( $graph, $page, 'Product' ), 'Valid Product still emits.' );
	}

	/* --------------------------------------------------------------------- */
	/* 10. Output is not gated by the editor-enabled option                   */
	/* --------------------------------------------------------------------- */

	public function test_output_not_gated_by_editor_enabled_option(): void {
		$this->disable_default_article();

		// Enabled list EXCLUDES Movie (only the editor UI is gated, not output).
		update_option( 'pwseo_schema_post_enabled', array( 'Product', 'Event' ) );

		$post_id = $this->make_post( array( 'post_title' => 'Ungated Movie' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Movie' ),
			array(
				'Movie' => array(
					'director' => 'Some Director',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		// Movie still outputs despite being absent from pwseo_schema_post_enabled.
		$node = $this->assert_rich_node_shell( $graph, $page, 'Movie' );
		$this->assertSame( 'Some Director', $node['director']['name'] );
	}

	/* --------------------------------------------------------------------- */
	/* 11. Product Offer + AggregateRating safety                             */
	/* --------------------------------------------------------------------- */

	public function test_product_offer_wellformed_and_aggregaterating_conditional(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'Rated Product' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Product' ),
			array(
				'Product' => array(
					'price'        => '49.95',
					'currency'     => 'USD',
					'availability' => 'OutOfStock',
					'ratingValue'  => '4.5',
					'reviewCount'  => '128',
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'Product' );

		// Offer is well-formed with availability mapped to a schema.org URL.
		$this->assertSame( 'Offer', $node['offers']['@type'] );
		$this->assertSame( '49.95', $node['offers']['price'] );
		$this->assertSame( 'USD', $node['offers']['priceCurrency'] );
		$this->assertSame( 'https://schema.org/OutOfStock', $node['offers']['availability'] );

		// aggregateRating present only because both ratingValue and reviewCount given.
		$this->assertSame( 'AggregateRating', $node['aggregateRating']['@type'] );
		$this->assertSame( '4.5', $node['aggregateRating']['ratingValue'] );
		$this->assertSame( '128', $node['aggregateRating']['reviewCount'] );
	}

	public function test_product_aggregaterating_omitted_when_only_rating_given(): void {
		$this->disable_default_article();
		$post_id = $this->make_post( array( 'post_title' => 'Half-Rated Product' ) );
		$this->set_schema_types(
			$post_id,
			array( 'Product' ),
			array(
				'Product' => array(
					'price'       => '12.00',
					'currency'    => 'USD',
					'ratingValue' => '3.0',
					// reviewCount intentionally missing.
				),
			)
		);

		$page  = get_permalink( $post_id );
		$graph = $this->graph_for( $page );
		$this->assertGraphInvariants();

		$node = $this->assert_rich_node_shell( $graph, $page, 'Product' );
		$this->assertArrayNotHasKey(
			'aggregateRating',
			$node,
			'aggregateRating must be omitted unless both ratingValue and reviewCount are provided.'
		);
	}
}
