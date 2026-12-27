<?php
/**
 * Schema post graph-node matrix integration tests.
 *
 * Verifies the schema-post Feature contributes correctly linked rich-type and
 * FAQPage nodes to the unified JSON-LD @graph (Phase 0 design): every rich type
 * still carries its required properties (rich-result safety) and now sits in the
 * graph with a stable `@id`, a `mainEntityOfPage` reference to the WebPage, and
 * `inLanguage`. Multiple types coexist in one returned node list, and FAQ items
 * from a Details block still appear in the FAQPage node.
 *
 * @package PressWOW\SEO\Tests
 */

declare( strict_types=1 );

use PressWOW\SEO\Language\Null_Provider;
use PressWOW\SEO\Features\SchemaPost\Feature as Schema_Post_Feature;
use PressWOW\SEO\Plugin;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;
use PressWOW\SEO\Services\Details_FAQ_Service;

final class SchemaPostOutputMatrixTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		$_GET  = array();
		$_POST = array();
		update_option( 'pwseo_schema_post_enabled', array( 'Product', 'Event' ) );
		delete_option( 'pwseo_schema_post_default_post' );
		delete_option( 'pwseo_schema_author_default' );
		delete_option( 'pwseo_schema_author_custom_name' );
		delete_option( 'pwseo_schema_author_custom_url' );
		delete_option( 'pwseo_schema_author_custom_image' );
		delete_option( 'pwseo_schema_author_pt_post' );
		delete_option( 'pwseo_schema_author_type_Recipe' );
		delete_option( 'pwseo_locations' );
		delete_option( 'pwseo_schema_site_represents' );
	}

	/**
	 * Build a minimal single-language provider for context construction.
	 *
	 * @param string $current Current language slug.
	 * @return Null_Provider
	 */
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

	private function get_feature(): Schema_Post_Feature {
		$loader  = Plugin::instance()->get_service( 'feature_loader' );
		$feature = $loader?->get_feature( 'schema-post' );
		$this->assertInstanceOf( Schema_Post_Feature::class, $feature );

		return $feature;
	}

	private function invoke_private( object $object, string $method, array $args = array() ): mixed {
		$reflection = new ReflectionMethod( $object, $method );

		return $reflection->invokeArgs( $object, $args );
	}

	/**
	 * Render a post and build the schema-post nodes through the collector pipeline.
	 *
	 * @param array<int, string>            $types    Schema types to assign.
	 * @param array<string, array<mixed>>   $data     Stored schema data.
	 * @param string                        $title    Post title.
	 * @param bool                          $wire_faq Whether to wire the Details FAQ service.
	 * @return array<int, array<string, mixed>> The graph nodes the feature provided.
	 */
	private function graph_nodes_for_post( array $types, array $data, string $title = 'Schema Matrix Post', bool $wire_faq = false ): array {
		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => 'Schema matrix body.',
			)
		);

		update_post_meta( $post_id, '_pwseo_description', 'Schema matrix description.' );
		update_post_meta( $post_id, '_pwseo_schema_types', $types );
		update_post_meta( $post_id, '_pwseo_schema_data', $data );

		return $this->build_nodes_for( $post_id, $wire_faq );
	}

	/**
	 * Build the schema-post nodes for an existing post through the collector.
	 *
	 * @param int  $post_id  Post to render.
	 * @param bool $wire_faq Whether to wire the Details FAQ service.
	 * @return array<int, array<string, mixed>>
	 */
	private function build_nodes_for( int $post_id, bool $wire_faq = false ): array {
		$lang    = $this->make_language_provider();
		$feature = new Schema_Post_Feature( $lang );

		if ( $wire_faq ) {
			$feature->set_details_faq_service( new Details_FAQ_Service() );
		}

		$collector = new Graph_Collector( $lang );
		$collector->register_provider( $feature );

		$this->go_to( get_permalink( $post_id ) );

		$graph = $collector->build_graph( Schema_Context::for_current_request( $lang ) );

		return $graph['@graph'];
	}

	/**
	 * Find the first node of a given @type in a node list.
	 *
	 * @param array<int, array<string, mixed>> $nodes Node list.
	 * @param string                           $type  Schema @type to match.
	 * @return array<string, mixed>|null
	 */
	private function node_of_type( array $nodes, string $type ): ?array {
		foreach ( $nodes as $node ) {
			if ( ( $node['@type'] ?? '' ) === $type ) {
				return $node;
			}
		}

		return null;
	}

	/**
	 * Assert a rich node carries the graph metadata every node must have.
	 *
	 * @param array<string, mixed> $node     The node under test.
	 * @param string               $fragment Expected @id fragment (lowercased type).
	 * @param string               $page     Canonical page URL.
	 * @return void
	 */
	private function assert_graph_metadata( array $node, string $fragment, string $page ): void {
		$this->assertSame( Schema_Ids::node( $page, $fragment ), $node['@id'] );
		$this->assertSame(
			array( '@id' => Schema_Ids::webpage( $page ) ),
			$node['mainEntityOfPage']
		);
		$this->assertArrayHasKey( 'inLanguage', $node );
		$this->assertNotSame( '', $node['inLanguage'] );
	}

	public function test_event_recipe_and_video_nodes_coexist_with_required_props_and_links(): void {
		$author_id = self::factory()->user->create( array( 'display_name' => 'Recipe Author' ) );

		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Schema Matrix Post',
				'post_content' => 'Schema matrix body.',
				'post_author'  => $author_id,
			)
		);
		update_post_meta( $post_id, '_pwseo_description', 'Schema matrix description.' );
		update_post_meta( $post_id, '_pwseo_schema_types', array( 'Event', 'Recipe', 'VideoObject' ) );
		update_post_meta(
			$post_id,
			'_pwseo_schema_data',
			array(
				'Event'       => array(
					'startDate'          => '2026-06-01T09:30',
					'endDate'            => '2026-06-01T11:00',
					'locationName'       => 'PressWOW Hall',
					'locationAddress'    => 'Main Street 1, Zurich',
					'attendanceMode'     => 'Mixed',
					'virtualLocationUrl' => 'https://example.org/live',
					'eventStatus'        => 'Scheduled',
					'offerPrice'         => '49.00',
					'offerCurrency'      => 'CHF',
					'offerUrl'           => 'https://example.org/tickets',
					'performerName'      => 'PressWOW Team',
				),
				'Recipe'      => array(
					'prepTime'       => '15',
					'cookTime'       => '30',
					'recipeYield'    => '4 servings',
					'recipeCategory' => 'Dinner',
					'recipeCuisine'  => 'Swiss',
					'ingredients'    => "Flour\nWater",
					'instructions'   => "Mix\nBake",
					'calories'       => '250',
				),
				'VideoObject' => array(
					'videoUrl'     => 'https://example.org/video.mp4',
					'thumbnailUrl' => 'https://example.org/thumb.jpg',
					'duration'     => '5:30',
					'embedUrl'     => 'https://example.org/embed/video',
				),
			)
		);

		$nodes = $this->build_nodes_for( $post_id );
		$page  = get_permalink( $post_id );

		// All three rich types coexist in one returned node list.
		$event  = $this->node_of_type( $nodes, 'Event' );
		$recipe = $this->node_of_type( $nodes, 'Recipe' );
		$video  = $this->node_of_type( $nodes, 'VideoObject' );
		$this->assertNotNull( $event );
		$this->assertNotNull( $recipe );
		$this->assertNotNull( $video );

		// Required props preserved (rich-result safety). Location-backed Event
		// fields resolve empty here (no Location configured), so Mixed mode emits
		// just the VirtualLocation; the attendance mode + virtual URL are intact.
		$this->assertSame( 'https://schema.org/MixedEventAttendanceMode', $event['eventAttendanceMode'] );
		$this->assertSame( 'VirtualLocation', $event['location']['@type'] );
		$this->assertSame( 'https://example.org/live', $event['location']['url'] );
		$this->assertSame( 'PT15M', $recipe['prepTime'] );
		$this->assertStringContainsString( 'Flour', implode( ' ', $recipe['recipeIngredient'] ) );
		$this->assertSame( 'PT5M30S', $video['duration'] );
		$this->assertSame( 'https://example.org/video.mp4', $video['contentUrl'] );

		// Graph metadata on every node.
		$this->assert_graph_metadata( $event, 'event', $page );
		$this->assert_graph_metadata( $recipe, 'recipe', $page );
		$this->assert_graph_metadata( $video, 'videoobject', $page );

		// The Recipe/Video author is a WP user → referenced Person @id.
		$person_ref = array( '@id' => Schema_Ids::person_author( get_author_posts_url( $author_id ) ) );
		$this->assertSame( $person_ref, $recipe['author'] );
		$this->assertSame( $person_ref, $video['author'] );
	}

	public function test_job_course_software_movie_and_service_nodes_carry_required_props(): void {
		$nodes = $this->graph_nodes_for_post(
			array( 'JobPosting', 'Course', 'SoftwareApplication', 'Movie', 'Service' ),
			array(
				'JobPosting'          => array(
					'hiringOrg'      => 'PressWOW GmbH',
					'jobLocation'    => 'Zurich, Switzerland',
					'isRemote'       => '1',
					'employmentType' => 'FULL_TIME',
					'salaryMin'      => '90000',
					'salaryMax'      => '120000',
					'salaryCurrency' => 'CHF',
					'salaryUnit'     => 'YEAR',
					'validThrough'   => '2026-12-31',
				),
				'Course'              => array(
					'providerName'   => 'PressWOW Academy',
					'providerUrl'    => 'https://example.org/academy',
					'coursePrice'    => '199',
					'courseCurrency' => 'CHF',
				),
				'SoftwareApplication' => array(
					'applicationCategory' => 'BusinessApplication',
					'operatingSystem'     => 'Web',
					'appPrice'            => '29',
					'appCurrency'         => 'CHF',
					'appRatingValue'      => '4.8',
					'appReviewCount'      => '12',
				),
				'Movie'               => array(
					'director'         => 'A. Director',
					'dateCreated'      => '2026-01-01',
					'movieDuration'    => '2h 30min',
					'movieRatingValue' => '8.5',
					'movieReviewCount' => '42',
					'contentRating'    => 'PG-13',
				),
				'Service'             => array(
					'serviceType'  => 'SEO Consulting',
					'providerName' => 'PressWOW',
					'areaServed'   => 'Europe',
					'priceRange'   => '$$',
				),
			),
			'Rich Schema Matrix'
		);

		$job     = $this->node_of_type( $nodes, 'JobPosting' );
		$course  = $this->node_of_type( $nodes, 'Course' );
		$app     = $this->node_of_type( $nodes, 'SoftwareApplication' );
		$movie   = $this->node_of_type( $nodes, 'Movie' );
		$service = $this->node_of_type( $nodes, 'Service' );

		$this->assertNotNull( $job );
		$this->assertNotNull( $course );
		$this->assertNotNull( $app );
		$this->assertNotNull( $movie );
		$this->assertNotNull( $service );

		// Required props preserved.
		$this->assertSame( 'TELECOMMUTE', $job['jobLocationType'] );
		$this->assertSame( 'PressWOW Academy', $course['provider']['name'] );
		$this->assertSame( 'BusinessApplication', $app['applicationCategory'] );
		$this->assertSame( 'A. Director', $movie['director']['name'] );
		$this->assertSame( 'SEO Consulting', $service['serviceType'] );

		$page = get_permalink( get_queried_object_id() );

		// JobPosting's hiringOrg is location-resolved; with no Location it falls
		// back to the site name, so it links to the shared site entity @id.
		$this->assertSame( Site_Entity::ref( home_url( '/' ) ), $job['hiringOrganization'] );

		// Course/Service providers carry a custom name → inline, with a stable @id.
		$this->assertSame( Schema_Ids::node( $page, 'course-provider' ), $course['provider']['@id'] );
		$this->assertSame( Schema_Ids::node( $page, 'service-provider' ), $service['provider']['@id'] );

		// Graph metadata.
		$this->assert_graph_metadata( $job, 'jobposting', $page );
		$this->assert_graph_metadata( $course, 'course', $page );
		$this->assert_graph_metadata( $app, 'softwareapplication', $page );
		$this->assert_graph_metadata( $movie, 'movie', $page );
		$this->assert_graph_metadata( $service, 'service', $page );
	}

	public function test_service_node_uses_post_title_and_site_provider_defaults(): void {
		update_option( 'blogname', 'PressWOW Provider Site' );

		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Emergency Plumbing',
				'post_content' => 'Emergency plumbing service body.',
			)
		);

		update_post_meta( $post_id, '_pwseo_title', 'SEO Title Must Not Be Service Type' );
		update_post_meta( $post_id, '_pwseo_schema_types', array( 'Service' ) );
		update_post_meta( $post_id, '_pwseo_schema_data', array( 'Service' => array() ) );

		$nodes   = $this->build_nodes_for( $post_id );
		$service = $this->node_of_type( $nodes, 'Service' );
		$this->assertNotNull( $service );

		$this->assertSame( 'Emergency Plumbing', $service['serviceType'] );
		// The site-name provider becomes a reference to the shared site entity.
		$this->assertSame(
			array( '@id' => Schema_Ids::organization( home_url( '/' ) ) ),
			$service['provider']
		);
	}

	public function test_sanitize_schema_types_and_data_drop_unknown_values(): void {
		$feature = $this->get_feature();

		$this->assertSame( array( 'Product', 'Event', 'Product' ), $feature->sanitize_schema_types( array( 'Product', 'Bad', 'Event', 'Product' ) ) );

		$this->assertSame(
			array(
				'Product' => array(
					'price'    => '29',
					'currency' => 'CHF',
				),
			),
			$feature->sanitize_schema_data(
				array(
					'Product' => array(
						'price'    => '<b>29</b>',
						'currency' => 'CHF',
						'unknown'  => 'drop',
					),
					'Unknown' => array( 'price' => '1' ),
				)
			)
		);
	}

	public function test_settings_defaults_and_author_resolution_priority(): void {
		$feature = $this->get_feature();

		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$feature->save_settings(
			array(
				'pwseo_schema_post_enabled'        => array( 'Product', 'Recipe', 'LocalBusiness', 'Bad' ),
				'pwseo_schema_post_default_post'   => 'Recipe',
				'pwseo_schema_post_default_page'   => 'Event',
				'pwseo_schema_author_default'      => 'custom',
				'pwseo_schema_author_custom_name'  => '<b>Global Author</b>',
				'pwseo_schema_author_custom_url'   => 'https://example.org/global-author/?x=<bad>',
				'pwseo_schema_author_custom_image' => (string) $attachment_id,
				'pwseo_schema_author_pt_post'      => 'website',
				'pwseo_schema_author_type_Recipe'  => 'user',
			)
		);

		$this->assertSame( array( 'Product', 'Recipe', 'LocalBusiness' ), get_option( 'pwseo_schema_post_enabled' ) );
		$this->assertSame( 'Recipe', $feature->get_default_type( 'post' ) );
		$this->assertSame( '', $feature->get_default_type( 'page' ) );
		$this->assertArrayHasKey( 'Recipe', $feature->get_enabled_types() );
		$this->assertArrayNotHasKey( 'Event', $feature->get_enabled_types() );
		$this->assertSame( 'custom', get_option( 'pwseo_schema_author_default' ) );
		$this->assertSame( 'Global Author', get_option( 'pwseo_schema_author_custom_name' ) );

		$author_id = self::factory()->user->create(
			array(
				'display_name' => 'Post Author',
			)
		);
		$post_id   = self::factory()->post->create(
			array(
				'post_author' => $author_id,
			)
		);

		$recipe_author = $feature->get_resolved_author( $post_id, 'Recipe' );
		$this->assertSame( 'website', $recipe_author['source'] );
		$this->assertSame( 'Organization', $recipe_author['author']['@type'] );

		update_post_meta( $post_id, '_pwseo_schema_author_source', 'custom' );
		update_post_meta( $post_id, '_pwseo_schema_author_name', 'Per Post Author' );
		update_post_meta( $post_id, '_pwseo_schema_author_url', 'https://example.org/per-post/' );

		$custom_author = $feature->get_resolved_author( $post_id, 'Recipe' );
		$this->assertSame( 'custom', $custom_author['source'] );
		$this->assertSame( 'Per Post Author', $custom_author['author']['name'] );
		$this->assertSame( 'https://example.org/per-post/', $feature->get_open_graph_author( $post_id )['url'] );

		ob_start();
		$feature->render_settings();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Available Schema Types', $html );
		$this->assertStringContainsString( 'Default Schema Types', $html );
		$this->assertStringContainsString( 'Author Information', $html );
		$this->assertStringContainsString( 'Global Author', $html );
	}

	public function test_location_backed_localbusiness_node_and_sidebar_locations(): void {
		$feature = $this->get_feature();

		update_option( 'pwseo_schema_post_enabled', array( 'LocalBusiness', 'Service' ) );
		update_option(
			'pwseo_locations',
			array(
				'loc_1' => array(
					'internal_name' => 'Zurich HQ',
					'name_custom'   => true,
					'name'          => 'PressWOW Zurich',
					'business_type' => 'ProfessionalService',
					'street'        => 'Main Street 1',
					'city'          => 'Zurich',
					'region'        => 'ZH',
					'postal'        => '8000',
					'country'       => 'CH',
					'phone'         => '+41 44 123 45 67',
					'price_range'   => '$$',
					'service_areas' => array(
						array( 'name' => 'Switzerland' ),
						array( 'name' => 'Germany' ),
					),
				),
				'bad'   => 'ignored',
			)
		);

		$locations = $this->invoke_private( $feature, 'get_sidebar_locations' );
		$this->assertSame(
			array(
				array(
					'value'       => 'loc_1',
					'label'       => 'Zurich HQ',
					'description' => 'Zurich, CH',
				),
			),
			$locations
		);

		$nodes = $this->graph_nodes_for_post(
			array( 'LocalBusiness', 'Service' ),
			array(
				'LocalBusiness' => array( '_location_id' => 'loc_1' ),
				'Service'       => array(
					'_location_id' => 'loc_1',
					'serviceType'  => 'Strategy',
				),
			),
			'Location Schema'
		);

		$business = $this->node_of_type( $nodes, 'ProfessionalService' );
		$this->assertNotNull( $business );
		$this->assertSame( 'PressWOW Zurich', $business['name'] );
		$this->assertSame( 'Main Street 1', $business['address']['streetAddress'] );
		$this->assertSame( '+41 44 123 45 67', $business['telephone'] );

		$service = $this->node_of_type( $nodes, 'Service' );
		$this->assertNotNull( $service );
		$this->assertSame( 'Switzerland, Germany', $service['areaServed'] );

		$page = get_permalink( get_queried_object_id() );
		// LocalBusiness @id uses the type fragment 'localbusiness' (slug), not the resolved @type.
		$this->assert_graph_metadata( $business, 'localbusiness', $page );
		$this->assert_graph_metadata( $service, 'service', $page );
	}

	public function test_single_saved_location_defaults_until_explicitly_cleared(): void {
		update_option( 'pwseo_schema_post_enabled', array( 'LocalBusiness', 'Service' ) );
		update_option(
			'pwseo_locations',
			array(
				'loc_only' => array(
					'internal_name' => 'Only Location',
					'name_custom'   => true,
					'name'          => 'Only Location Business',
					'business_type' => 'ProfessionalService',
					'street'        => 'Only Street 1',
					'city'          => 'Basel',
					'postal'        => '4000',
					'country'       => 'CH',
					'price_range'   => '$$$',
					'service_areas' => array(
						array( 'name' => 'Basel' ),
					),
				),
			)
		);

		$default_nodes    = $this->graph_nodes_for_post(
			array( 'LocalBusiness', 'Service' ),
			array(
				'LocalBusiness' => array(),
				'Service'       => array(),
			),
			'Single Location Default'
		);
		$default_business = $this->node_of_type( $default_nodes, 'ProfessionalService' );
		$default_service  = $this->node_of_type( $default_nodes, 'Service' );

		$this->assertNotNull( $default_business );
		$this->assertSame( 'Only Location Business', $default_business['name'] );
		$this->assertSame( 'Only Street 1', $default_business['address']['streetAddress'] );
		$this->assertNotNull( $default_service );
		$this->assertSame( 'Basel', $default_service['areaServed'] );
		$this->assertSame( '$$$', $default_service['priceRange'] );

		$cleared_nodes    = $this->graph_nodes_for_post(
			array( 'LocalBusiness', 'Service' ),
			array(
				'LocalBusiness' => array( '_location_id' => '' ),
				'Service'       => array( '_location_id' => '' ),
			),
			'Single Location Cleared'
		);
		$cleared_business = $this->node_of_type( $cleared_nodes, 'ProfessionalService' );
		$cleared_service  = $this->node_of_type( $cleared_nodes, 'Service' );

		// Cleared location: no LocalBusiness node, and the Service drops location-backed props.
		$this->assertNull( $cleared_business );
		$this->assertNotNull( $cleared_service );
		$this->assertSame( 'Single Location Cleared', $cleared_service['serviceType'] );
		$this->assertArrayNotHasKey( 'areaServed', $cleared_service );
		$this->assertArrayNotHasKey( 'priceRange', $cleared_service );
	}

	public function test_faqpage_node_includes_stored_and_details_block_items_deduplicated(): void {
		$details_block = '<!-- wp:details {"pwseoIsFaqQuestion":true,"summary":"Block question?"} -->'
		. '<details class="wp-block-details"><summary>Block question?</summary>'
		. '<p>Block answer from the Details block.</p></details>'
		. '<!-- /wp:details -->';

		$post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'FAQ Graph Post',
				'post_content' => $details_block,
			)
		);

		$faq_meta          = array(
			'FAQPage' => array(
				'faqItems' => array(
					array(
						'question' => 'What is PressWOW?',
						'answer'   => 'A publishing toolkit.',
					),
					array(
						'question' => 'What is PressWOW?',
						'answer'   => 'Duplicate answer.',
					),
					array(
						'question' => '',
						'answer'   => 'Ignored.',
					),
				),
			),
		);
		$preserve_faq_meta = static fn(): array => $faq_meta;
		add_filter( 'sanitize_post_meta__pwseo_schema_data', $preserve_faq_meta, 10, 1 );
		update_post_meta( $post_id, '_pwseo_schema_data', $faq_meta );
		remove_filter( 'sanitize_post_meta__pwseo_schema_data', $preserve_faq_meta );

		// Wire the Details FAQ service so block-derived items are collected.
		$nodes = $this->build_nodes_for( $post_id, true );
		$page  = get_permalink( $post_id );

		$faq = $this->node_of_type( $nodes, 'FAQPage' );
		$this->assertNotNull( $faq );

		// Graph metadata on the FAQPage node.
		$this->assertSame( Schema_Ids::node( $page, 'faqpage' ), $faq['@id'] );
		$this->assertSame( array( '@id' => Schema_Ids::webpage( $page ) ), $faq['mainEntityOfPage'] );
		$this->assertArrayHasKey( 'inLanguage', $faq );

		$questions = array_map(
			static fn( array $entity ): string => (string) $entity['name'],
			$faq['mainEntity']
		);

		// Stored item present, deduplicated to a single occurrence.
		$this->assertSame( 1, count( array_keys( $questions, 'What is PressWOW?', true ) ) );
		// Details-block item present in the same FAQPage node.
		$this->assertContains( 'Block question?', $questions );
		// Empty-question item dropped.
		$this->assertNotContains( '', $questions );
	}

	public function test_classic_save_normalizes_data_and_meta_box_renders_enabled_fields(): void {
		$feature  = $this->get_feature();
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		set_current_screen( 'post' );
		update_option( 'pwseo_schema_post_enabled', array( 'Product', 'LocalBusiness' ) );
		update_option( 'pwseo_schema_post_default_post', 'Product' );
		update_option(
			'pwseo_locations',
			array(
				'loc_1' => array(
					'internal_name' => 'Saved Location',
					'city'          => 'Bern',
					'country'       => 'CH',
				),
			)
		);

		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$post    = get_post( $post_id );
		$this->assertInstanceOf( WP_Post::class, $post );

		$_POST = array(
			'_pwseo_schema_nonce'         => wp_create_nonce( 'pwseo_save_schema_post' ),
			'_pwseo_schema_type'          => 'BadType',
			'_pwseo_schema_types'         => array( 'Product', 'BadType', 'LocalBusiness' ),
			'_pwseo_schema_data'          => array(
				'product'       => array(
					'price'       => '<b>19</b>',
					'currency'    => 'CHF',
					'ratingvalue' => '4.6',
				),
				'localbusiness' => array(
					'_location_id' => 'loc_1',
					'businessname' => '<b>Ignored direct field</b>',
				),
			),
			'_pwseo_schema_author_source' => 'bad-source',
			'_pwseo_schema_author_name'   => '<b>Classic Author</b>',
			'_pwseo_schema_author_url'    => 'https://example.org/classic/?x=<bad>',
			'_pwseo_schema_author_image'  => 'https://example.org/classic.jpg',
		);

		$feature->handle_save_post( $post_id, $post );

		$this->assertSame( '', get_post_meta( $post_id, '_pwseo_schema_type', true ) );
		$this->assertSame( array( 'Product', 'LocalBusiness' ), get_post_meta( $post_id, '_pwseo_schema_types', true ) );
		$this->assertSame(
			array(
				'Product'       => array(
					'price'       => '19',
					'currency'    => 'CHF',
					'ratingValue' => '4.6',
				),
				'LocalBusiness' => array(
					'_location_id' => 'loc_1',
					'businessName' => 'Ignored direct field',
				),
			),
			get_post_meta( $post_id, '_pwseo_schema_data', true )
		);
		$this->assertSame( '', get_post_meta( $post_id, '_pwseo_schema_author_source', true ) );
		$this->assertSame( 'Classic Author', get_post_meta( $post_id, '_pwseo_schema_author_name', true ) );
	}

	public function test_normalize_on_edit_and_bulk_field_validation(): void {
		$feature  = $this->get_feature();
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$post_id = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		update_post_meta(
			$post_id,
			'_pwseo_schema_data',
			array(
				'videoobject' => array(
					'videourl'     => 'https://example.org/video.mp4',
					'thumbnailurl' => 'https://example.org/thumb.jpg',
					'unknown'      => 'drop',
				),
			)
		);

		$_GET['post'] = (string) $post_id;
		$feature->maybe_normalize_post_schema_data();

		$this->assertSame(
			array(
				'VideoObject' => array(
					'videoUrl'     => 'https://example.org/video.mp4',
					'thumbnailUrl' => 'https://example.org/thumb.jpg',
				),
			),
			get_post_meta( $post_id, '_pwseo_schema_data', true )
		);

		update_option( 'pwseo_schema_post_enabled', array( 'Product' ) );
		$fields = $feature->register_bulk_fields( array(), 'post' );
		$this->assertCount( 1, $fields );
		$this->assertSame(
			array(
				''        => 'None',
				'Product' => 'Product',
			),
			$fields[0]['options']
		);
		$this->assertTrue( $fields[0]['validate']( 'Product', $post_id, $fields[0] ) );
		$this->assertInstanceOf( WP_Error::class, $fields[0]['validate']( 'BadType', $post_id, $fields[0] ) );
		$this->assertSame( array(), $feature->register_bulk_fields( array(), 'attachment' ) );
	}

	public function test_get_resolved_author_skips_schema_type_lookup_when_schema_type_is_empty(): void {
		$feature   = $this->get_feature();
		$author_id = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Fallback Author',
			)
		);
		$post_id   = self::factory()->post->create(
			array(
				'post_author' => $author_id,
				'post_status' => 'publish',
			)
		);

		update_option( 'pwseo_schema_author_default', 'user' );
		update_option( 'pwseo_schema_author_type_', 'website' );

		try {
			$resolved = $feature->get_resolved_author( $post_id, '' );
			$this->assertSame( 'user', $resolved['source'] );
			$this->assertIsArray( $resolved['author'] );
			$this->assertSame( 'Fallback Author', $resolved['author']['name'] );
		} finally {
			delete_option( 'pwseo_schema_author_type_' );
			delete_option( 'pwseo_schema_author_default' );
		}
	}
}
