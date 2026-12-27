<?php
/**
 * Rich schema graph node builder and location field resolver.
 *
 * @package PressWOW\SEO\Features\SchemaPost
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\SchemaPost;

use PressWOW\SEO\Options\Settings_Repository;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Singular_Schema_Snapshot;
use PressWOW\SEO\Schema\Site_Entity;

/**
 * Builds rich schema-type and FAQPage JSON-LD nodes for singular posts.
 */
final class Rich_Schema_Builder {

	/**
	 * Build all rich-type and FAQPage nodes for the current singular request.
	 *
	 * @param Schema_Context                                       $context                 Current request context.
	 * @param array<int, string>                                   $types                   Resolved schema type slugs.
	 * @param array<string, mixed>                                 $raw_data                Raw `_pwseo_schema_data` payload.
	 * @param array<int, array<string, string>>                    $block_items             Details-block FAQ items.
	 * @param \Closure(int, string): (array<string, mixed>|null)   $author_resolver         Per-type author resolver.
	 * @param \Closure(): (array<string, mixed>|null)              $website_author_resolver Site organization resolver.
	 * @return array<int, array<string, mixed>>
	 */
	public function build_nodes(
		Schema_Context $context,
		array $types,
		array $raw_data,
		array $block_items,
		\Closure $author_resolver,
		\Closure $website_author_resolver,
	): array {
		$post     = $context->get_post();
		$snapshot = $context->get_singular_snapshot();
		if ( null === $post || null === $snapshot ) {
			return array();
		}

		$faq_data = is_array( $raw_data['FAQPage'] ?? null ) ? $raw_data['FAQPage'] : array();
		$has_faq  = $this->has_faq_items( $faq_data, $block_items );

		if ( empty( $types ) && ! $has_faq ) {
			return array();
		}

		$all_data = Schema_Type_Catalog::normalize_schema_data( $raw_data );

		$page       = $context->get_canonical_url();
		$home       = $context->get_home_url();
		$locale     = $context->get_locale();
		$webpage_id = Schema_Ids::webpage( $page );

		$nodes = array();

		// Author archive URL of the queried post: used to recognise the WP-user
		// Person entity that the 'user' author source emits, so it becomes a ref.
		$author_url = get_author_posts_url( (int) $post->post_author );

		foreach ( $types as $type ) {
			$type_data = (array) ( $all_data[ $type ] ?? array() );
			$resolved  = $this->resolve_type_data( $type, $type_data );
			$schema    = $this->build_type_schema( $type, $snapshot, $resolved, $author_resolver );
			if ( ! is_array( $schema ) || array() === $schema ) {
				continue;
			}

			$decorated = $this->decorate_rich_node(
				$schema,
				$type,
				$page,
				$home,
				$webpage_id,
				$locale,
				$author_url,
				$website_author_resolver
			);

			// A LocalBusiness backed by the site's own configured business Location
			// is the same entity as the site Organization. Route it to the
			// canonical #organization @id so the collector merges them into one
			// rich business node instead of emitting a duplicate. Keep the
			// page->business mainEntityOfPage link only on the front page, where
			// the page is genuinely about the business.
			if ( $this->is_site_business_node( $type, $type_data ) ) {
				$decorated['@id'] = Schema_Ids::organization( $home );
				if ( ! $context->is_front_page() ) {
					unset( $decorated['mainEntityOfPage'] );
				}
			}

			$nodes[] = $decorated;
		}

		// Auto-append the FAQPage node only when FAQ items actually exist.
		// FAQPage is not in Schema_Type_Catalog::TYPES so it is never part of $types above; we
		// preserve manually stored items and merge the Details-block items.
		if ( $has_faq ) {
			$faq_schema = $this->build_faq_schema( $snapshot, $faq_data, $block_items );

			if ( is_array( $faq_schema ) && array() !== $faq_schema ) {
				$faq_schema['@id']              = Schema_Ids::node( $page, 'faqpage' );
				$faq_schema['mainEntityOfPage'] = Schema_Ids::ref( $webpage_id );
				$faq_schema['inLanguage']       = $locale;
				$nodes[]                        = $faq_schema;
			}
		}

		return $nodes;
	}

	/**
	 * Get saved Location records that can be used by schema fields.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_valid_locations(): array {
		$raw       = Settings_Repository::shared()->array( 'pwseo_locations' );
		$locations = array();

		foreach ( $raw as $id => $location ) {
			if ( ! is_array( $location ) ) {
				continue;
			}

			$locations[ (string) $id ] = $location;
		}

		return $locations;
	}

	/**
	 * Get the only saved Location ID when exactly one valid Location exists.
	 *
	 * @return string Location ID, or empty string when there is none or more than one.
	 */
	public function get_single_saved_location_id(): string {
		$ids = array_keys( $this->get_valid_locations() );

		return 1 === count( $ids ) ? (string) $ids[0] : '';
	}

	/**
	 * Dispatch a rich-type schema builder for one type slug.
	 *
	 * @param string                                             $type            Schema type slug.
	 * @param Singular_Schema_Snapshot                           $snapshot        Shared singular input.
	 * @param array<string, mixed>                               $resolved        Resolved field data.
	 * @param \Closure(int, string): (array<string, mixed>|null) $author_resolver Per-type author resolver.
	 * @return array<string, mixed>|null
	 */
	private function build_type_schema(
		string $type,
		Singular_Schema_Snapshot $snapshot,
		array $resolved,
		\Closure $author_resolver,
	): ?array {
		return match ( $type ) {
			'Product'             => $this->build_product_schema( $snapshot, $resolved ),
			'Event'               => $this->build_event_schema( $snapshot, $resolved ),
			'Recipe'              => $this->build_recipe_schema( $snapshot, $resolved, $author_resolver ),
			'VideoObject'         => $this->build_videoobject_schema( $snapshot, $resolved, $author_resolver ),
			'JobPosting'          => $this->build_jobposting_schema( $snapshot, $resolved ),
			'Course'              => $this->build_course_schema( $snapshot, $resolved ),
			'SoftwareApplication' => $this->build_softwareapplication_schema( $snapshot, $resolved, $author_resolver ),
			'LocalBusiness'       => $this->build_localbusiness_schema( $snapshot, $resolved ),
			'Movie'               => $this->build_movie_schema( $snapshot, $resolved ),
			'Service'             => $this->build_service_schema( $snapshot, $resolved ),
			default               => null,
		};
	}

	/**
	 * Add graph metadata and convert org/user entities to references on a rich node.
	 *
	 * @param array<string, mixed>                    $node                    Builder output for one rich type.
	 * @param string                                  $type                    Schema type slug (e.g. 'Product').
	 * @param string                                  $page                    Canonical page URL.
	 * @param string                                  $home                    Site home URL.
	 * @param string                                  $webpage_id              WebPage node `@id`.
	 * @param string                                  $locale                  BCP-47 locale.
	 * @param string                                  $author_url              Author archive URL of the queried post.
	 * @param \Closure(): (array<string, mixed>|null) $website_author_resolver Site organization resolver.
	 * @return array<string, mixed>
	 */
	private function decorate_rich_node(
		array $node,
		string $type,
		string $page,
		string $home,
		string $webpage_id,
		string $locale,
		string $author_url,
		\Closure $website_author_resolver,
	): array {
		$node['@id']              = Schema_Ids::node( $page, strtolower( $type ) );
		$node['mainEntityOfPage'] = Schema_Ids::ref( $webpage_id );
		$node['inLanguage']       = $locale;

		// Convert org/user-owned entity properties to graph references.
		foreach ( array( 'author', 'publisher', 'provider', 'organizer', 'hiringOrganization', 'brand' ) as $key ) {
			if ( ! isset( $node[ $key ] ) || ! is_array( $node[ $key ] ) ) {
				continue;
			}

			$node[ $key ] = $this->link_entity_property(
				$node[ $key ],
				$type,
				$key,
				$page,
				$home,
				$author_url,
				$website_author_resolver
			);
		}

		return $node;
	}

	/**
	 * Shape an org/user-owned entity property as a graph reference.
	 *
	 * @param array<string, mixed>                    $entity                  The inline entity array.
	 * @param string                                  $type                    Schema type slug owning the property.
	 * @param string                                  $key                     Property key (author/publisher/…).
	 * @param string                                  $page                    Canonical page URL.
	 * @param string                                  $home                    Site home URL.
	 * @param string                                  $author_url              Author archive URL of the queried post.
	 * @param \Closure(): (array<string, mixed>|null) $website_author_resolver Site organization resolver.
	 * @return array<string, mixed>
	 */
	private function link_entity_property(
		array $entity,
		string $type,
		string $key,
		string $page,
		string $home,
		string $author_url,
		\Closure $website_author_resolver,
	): array {
		$entity_type = (string) ( $entity['@type'] ?? '' );

		// A WordPress-user Person (resolved 'user' author source) carries the post
		// author's archive URL — reference the Person node owned by the Person provider.
		if ( 'Person' === $entity_type && '' !== $author_url && (string) ( $entity['url'] ?? '' ) === $author_url ) {
			return Schema_Ids::ref( Schema_Ids::person_author( $author_url ) );
		}

		// The site organization (the 'website' author source / site-name fallback)
		// references the shared site entity.
		if ( 'Organization' === $entity_type && $this->is_site_organization_entity( $entity, $website_author_resolver ) ) {
			return Site_Entity::ref( $home );
		}

		// Any other custom entity stays inline but gains a stable @id.
		if ( ! isset( $entity['@id'] ) ) {
			$entity['@id'] = Schema_Ids::node( $page, strtolower( $type ) . '-' . strtolower( $key ) );
		}

		return $entity;
	}

	/**
	 * Whether an inline Organization entity represents the site organization.
	 *
	 * @param array<string, mixed>                    $entity                  Organization entity array.
	 * @param \Closure(): (array<string, mixed>|null) $website_author_resolver Site organization resolver.
	 * @return bool
	 */
	private function is_site_organization_entity( array $entity, \Closure $website_author_resolver ): bool {
		$name = (string) ( $entity['name'] ?? '' );
		if ( '' === $name ) {
			return false;
		}

		$website_author = $website_author_resolver();
		$site_name      = is_array( $website_author ) ? (string) ( $website_author['name'] ?? '' ) : '';

		return '' !== $site_name && $site_name === $name;
	}

	/**
	 * Return true when the post has any FAQ items, either manually stored in
	 * _pwseo_schema_data or derived from FAQ-flagged Details blocks.
	 *
	 * @param array<string, mixed>              $faq_data    Stored FAQ data.
	 * @param array<int, array<string, string>> $block_items Details-block FAQ items.
	 * @return bool
	 */
	private function has_faq_items( array $faq_data, array $block_items ): bool {
		$stored_items = $faq_data['faqItems'] ?? array();

		if ( is_array( $stored_items ) && ! empty( $stored_items ) ) {
			return true;
		}

		return ! empty( $block_items );
	}

	// -------------------------------------------------------------------------
	// Location Resolution
	// -------------------------------------------------------------------------

	/**
	 * Whether a rich node is the site's own business (and so should merge into
	 * the canonical #organization node rather than emit a duplicate entity).
	 *
	 * @param string               $type      Schema type slug.
	 * @param array<string, mixed> $type_data Stored field data for this type.
	 * @return bool
	 */
	private function is_site_business_node( string $type, array $type_data ): bool {
		if ( 'LocalBusiness' !== $type ) {
			return false;
		}

		$site_location = Settings_Repository::shared()->string( 'pwseo_schema_location' );
		if ( '' === $site_location ) {
			return false;
		}

		return $this->resolve_effective_location_id( $type_data ) === $site_location;
	}

	/**
	 * Resolve the effective Location ID for a type's data, mirroring
	 * get_schema_location(): an explicit `_location_id`, or the single saved
	 * Location when none is set explicitly.
	 *
	 * @param array<string, mixed> $type_data Stored field data for one schema type.
	 * @return string Effective Location ID, or empty string.
	 */
	private function resolve_effective_location_id( array $type_data ): string {
		$has_explicit = array_key_exists( '_location_id', $type_data );
		$location_id  = (string) ( $type_data['_location_id'] ?? '' );

		if ( '' === $location_id && ! $has_explicit ) {
			$location_id = $this->get_single_saved_location_id();
		}

		return $location_id;
	}

	/**
	 * Load the Location array selected in a type's data via `_location_id`.
	 *
	 * @param array<string, mixed> $type_data Stored field data for one schema type.
	 * @return array<string, mixed>|null Location array, or null if none / invalid.
	 */
	private function get_schema_location( array $type_data ): ?array {
		$location_id = $this->resolve_effective_location_id( $type_data );

		if ( '' === $location_id ) {
			return null;
		}

		$locations = $this->get_valid_locations();

		return $locations[ $location_id ] ?? null;
	}

	/**
	 * Walk the field definitions for a schema type and fill any location-backed
	 * fields from the selected Location, leaving non-location fields untouched.
	 *
	 * @param string               $type      Schema type slug (e.g. 'LocalBusiness').
	 * @param array<string, mixed> $type_data Raw stored field data.
	 * @return array<string, mixed> Resolved field data.
	 */
	private function resolve_type_data( string $type, array $type_data ): array {
		$fields = Schema_Type_Catalog::fields( $type );

		$has_location_fields = false;
		foreach ( $fields as $field_def ) {
			if ( 'location' === ( $field_def['source'] ?? '' ) ) {
				$has_location_fields = true;
				break;
			}
		}

		if ( ! $has_location_fields ) {
			return $type_data;
		}

		$location = $this->get_schema_location( $type_data );

		foreach ( $fields as $field_key => $field_def ) {
			if ( 'location' !== ( $field_def['source'] ?? '' ) ) {
				continue;
			}

			if ( null === $location ) {
				// No valid location: clear the location-backed field so builders skip it.
				$type_data[ $field_key ] = '';
				continue;
			}

			$resolved                = $this->resolve_location_field_value( $field_def, $location );
			$type_data[ $field_key ] = $resolved ?? '';
		}

		return $type_data;
	}

	/**
	 * Resolve a single field value from a Location array.
	 *
	 * @param array<string, mixed> $field_def Field definition from Schema_Type_Catalog::TYPES.
	 * @param array<string, mixed> $location  Location data array.
	 * @return string|null Resolved value, or null if definition lacks a resolver.
	 */
	private function resolve_location_field_value( array $field_def, array $location ): ?string {
		if ( isset( $field_def['locationResolver'] ) ) {
			return $this->apply_location_resolver( (string) $field_def['locationResolver'], $location );
		}

		if ( isset( $field_def['locationField'] ) ) {
			return (string) ( $location[ $field_def['locationField'] ] ?? '' );
		}

		return null;
	}

	/**
	 * Apply a named location resolver to produce a string value.
	 *
	 * @param string               $resolver Resolver name ('locationName', 'formattedAddress', 'serviceAreasText').
	 * @param array<string, mixed> $location Location data array.
	 * @return string
	 */
	private function apply_location_resolver( string $resolver, array $location ): string {
		switch ( $resolver ) {
			case 'locationName':
				// Best available name: use location's own name when name_custom is set,
				// falling back to the WP site name to avoid an empty value.
				if ( ! empty( $location['name_custom'] ) ) {
					$name = trim( (string) ( $location['name'] ?? '' ) );
					if ( '' !== $name ) {
						return $name;
					}
				}
				return (string) get_bloginfo( 'name' );

			case 'formattedAddress':
				return $this->format_location_address( $location );

			case 'serviceAreasText':
				return $this->get_location_service_areas_text( $location );

			default:
				return '';
		}
	}

	/**
	 * Build a single readable address string from Location fields.
	 *
	 * @param array<string, mixed> $location Location data array.
	 * @return string Comma-separated address parts, or empty string.
	 */
	private function format_location_address( array $location ): string {
		$parts = array();

		foreach ( array( 'street', 'city', 'region', 'postal', 'country' ) as $key ) {
			$val = trim( (string) ( $location[ $key ] ?? '' ) );
			if ( '' !== $val ) {
				$parts[] = $val;
			}
		}

		return implode( ', ', $parts );
	}

	/**
	 * Build a comma-separated list of service area names from Location data.
	 *
	 * @param array<string, mixed> $location Location data array.
	 * @return string
	 */
	private function get_location_service_areas_text( array $location ): string {
		$areas = $location['service_areas'] ?? array();
		if ( ! is_array( $areas ) || empty( $areas ) ) {
			return '';
		}

		$names = array();
		foreach ( $areas as $area ) {
			if ( ! is_array( $area ) ) {
				continue;
			}
			$name = trim( (string) ( $area['name'] ?? '' ) );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}

		return implode( ', ', $names );
	}

	// -------------------------------------------------------------------------
	// Type-Specific Schema Builders
	// -------------------------------------------------------------------------

	/**
	 * Build Product schema.
	 *
	 * @param Singular_Schema_Snapshot $snapshot Shared singular input.
	 * @param array<string, mixed>     $data     Stored field data.
	 * @return array<string, mixed>
	 */
	private function build_product_schema( Singular_Schema_Snapshot $snapshot, array $data ): array {
		$base   = $snapshot->get_rich_base_data();
		$schema = array(
			'@type' => 'Product',
			'name'  => $base['name'],
		);

		if ( ! empty( $base['description'] ) ) {
			$schema['description'] = $base['description'];
		}
		if ( ! empty( $base['image'] ) ) {
			$schema['image'] = $base['image'];
		}

		// Offers.
		$price    = $data['price'] ?? '';
		$currency = $data['currency'] ?? '';
		if ( '' !== $price && '' !== $currency ) {
			$offer        = array(
				'@type'         => 'Offer',
				'price'         => $price,
				'priceCurrency' => $currency,
			);
			$availability = $data['availability'] ?? '';
			if ( '' !== $availability ) {
				$offer['availability'] = 'https://schema.org/' . $availability;
			}
			$schema['offers'] = $offer;
		}

		if ( ! empty( $data['brand'] ) ) {
			$schema['brand'] = array(
				'@type' => 'Brand',
				'name'  => $data['brand'],
			);
		}
		if ( ! empty( $data['sku'] ) ) {
			$schema['sku'] = $data['sku'];
		}

		// Aggregate rating.
		$rating = $data['ratingValue'] ?? '';
		$count  = $data['reviewCount'] ?? '';
		if ( '' !== $rating && '' !== $count ) {
			$schema['aggregateRating'] = array(
				'@type'       => 'AggregateRating',
				'ratingValue' => $rating,
				'reviewCount' => $count,
			);
		}

		return $schema;
	}

	/**
	 * Build Event schema.
	 *
	 * @param Singular_Schema_Snapshot $snapshot Shared singular input.
	 * @param array<string, mixed>     $data     Stored field data.
	 * @return array<string, mixed>
	 */
	private function build_event_schema( Singular_Schema_Snapshot $snapshot, array $data ): array {
		$base   = $snapshot->get_rich_base_data();
		$schema = array(
			'@type' => 'Event',
			'name'  => $base['name'],
		);

		if ( ! empty( $base['description'] ) ) {
			$schema['description'] = $base['description'];
		}
		if ( ! empty( $base['image'] ) ) {
			$schema['image'] = $base['image'];
		}

		if ( ! empty( $data['startDate'] ) ) {
			$schema['startDate'] = $this->append_timezone_offset( $data['startDate'] );
		}
		if ( ! empty( $data['endDate'] ) ) {
			$schema['endDate'] = $this->append_timezone_offset( $data['endDate'] );
		}

		// Location based on attendance mode.
		$mode = $data['attendanceMode'] ?? '';
		if ( 'Online' === $mode ) {
			$schema['eventAttendanceMode'] = 'https://schema.org/OnlineEventAttendanceMode';
			$virtual_url                   = (string) ( $data['virtualLocationUrl'] ?? '' );
			if ( '' !== $virtual_url ) {
				$schema['location'] = array(
					'@type' => 'VirtualLocation',
					'url'   => $virtual_url,
				);
			}
		} elseif ( 'Mixed' === $mode ) {
			$schema['eventAttendanceMode'] = 'https://schema.org/MixedEventAttendanceMode';
			$this->add_place_location( $schema, $data );
			$virtual_url = (string) ( $data['virtualLocationUrl'] ?? '' );
			if ( '' !== $virtual_url ) {
				$virtual_location = array(
					'@type' => 'VirtualLocation',
					'url'   => $virtual_url,
				);
				if ( isset( $schema['location'] ) ) {
					// Both physical and virtual: emit as an array.
					$schema['location'] = array( $schema['location'], $virtual_location );
				} else {
					$schema['location'] = $virtual_location;
				}
			}
		} else {
			if ( 'Offline' === $mode ) {
				$schema['eventAttendanceMode'] = 'https://schema.org/OfflineEventAttendanceMode';
			}
			$this->add_place_location( $schema, $data );
		}

		// Status.
		$status_map = array(
			'Scheduled'   => 'https://schema.org/EventScheduled',
			'Cancelled'   => 'https://schema.org/EventCancelled',
			'Rescheduled' => 'https://schema.org/EventRescheduled',
			'Postponed'   => 'https://schema.org/EventPostponed',
		);
		$status     = $data['eventStatus'] ?? '';
		if ( isset( $status_map[ $status ] ) ) {
			$schema['eventStatus'] = $status_map[ $status ];
		}

		// Offers.
		$offer_price    = $data['offerPrice'] ?? '';
		$offer_currency = $data['offerCurrency'] ?? '';
		if ( '' !== $offer_price ) {
			$offer = array(
				'@type' => 'Offer',
				'price' => $offer_price,
			);
			if ( '' !== $offer_currency ) {
				$offer['priceCurrency'] = $offer_currency;
			}
			if ( ! empty( $data['offerUrl'] ) ) {
				$offer['url'] = $data['offerUrl'];
			}
			$schema['offers'] = $offer;
		}

		// Performer.
		if ( ! empty( $data['performerName'] ) ) {
			$schema['performer'] = array(
				'@type' => 'Person',
				'name'  => $data['performerName'],
			);
		}

		return $schema;
	}

	/**
	 * Add a Place location to the schema.
	 *
	 * @param array<string, mixed> &$schema Schema array (modified by reference).
	 * @param array<string, mixed>  $data   Field data.
	 * @return void
	 */
	private function add_place_location( array &$schema, array $data ): void {
		$name    = $data['locationName'] ?? '';
		$address = $data['locationAddress'] ?? '';

		if ( '' === $name && '' === $address ) {
			return;
		}

		$location = array( '@type' => 'Place' );
		if ( '' !== $name ) {
			$location['name'] = $name;
		}
		if ( '' !== $address ) {
			$location['address'] = $address;
		}

		$schema['location'] = $location;
	}

	/**
	 * Build Recipe schema.
	 *
	 * @param Singular_Schema_Snapshot                           $snapshot        Shared singular input.
	 * @param array<string, mixed>                               $data            Stored field data.
	 * @param \Closure(int, string): (array<string, mixed>|null) $author_resolver Per-type author resolver.
	 * @return array<string, mixed>
	 */
	private function build_recipe_schema(
		Singular_Schema_Snapshot $snapshot,
		array $data,
		\Closure $author_resolver,
	): array {
		$base    = $snapshot->get_rich_base_data();
		$post_id = $snapshot->get_post_id();
		$schema  = array(
			'@type' => 'Recipe',
			'name'  => $base['name'],
		);

		if ( ! empty( $base['description'] ) ) {
			$schema['description'] = $base['description'];
		}
		if ( ! empty( $base['image'] ) ) {
			$schema['image'] = $base['image'];
		}

		// Author.
		$author = $author_resolver( $post_id, 'Recipe' );
		if ( null !== $author ) {
			$schema['author'] = $author;
		}

		$schema['datePublished'] = $snapshot->get_published_date();

		// Time fields (convert minutes to ISO 8601 duration).
		foreach ( array( 'prepTime', 'cookTime', 'totalTime' ) as $time_key ) {
			$minutes = (int) ( $data[ $time_key ] ?? 0 );
			if ( $minutes > 0 ) {
				$schema[ $time_key ] = 'PT' . $minutes . 'M';
			}
		}

		if ( ! empty( $data['recipeYield'] ) ) {
			$schema['recipeYield'] = $data['recipeYield'];
		}
		if ( ! empty( $data['recipeCategory'] ) ) {
			$schema['recipeCategory'] = $data['recipeCategory'];
		}
		if ( ! empty( $data['recipeCuisine'] ) ) {
			$schema['recipeCuisine'] = $data['recipeCuisine'];
		}

		// Ingredients (one per line).
		if ( ! empty( $data['ingredients'] ) ) {
			$lines                      = preg_split( '/\r?\n/', (string) $data['ingredients'] );
			$schema['recipeIngredient'] = array_values( array_filter( array_map( 'trim', false !== $lines ? $lines : array() ) ) );
		}

		// Instructions (one step per line → HowToStep).
		if ( ! empty( $data['instructions'] ) ) {
			$steps                        = preg_split( '/\r?\n/', (string) $data['instructions'] );
			$schema['recipeInstructions'] = array_values(
				array_map(
					static fn( string $step ): array => array(
						'@type' => 'HowToStep',
						'text'  => trim( $step ),
					),
					array_filter( array_map( 'trim', false !== $steps ? $steps : array() ) )
				)
			);
		}

		if ( ! empty( $data['calories'] ) ) {
			$schema['nutrition'] = array(
				'@type'    => 'NutritionInformation',
				'calories' => $data['calories'],
			);
		}

		return $schema;
	}

	/**
	 * Build VideoObject schema.
	 *
	 * @param Singular_Schema_Snapshot                           $snapshot        Shared singular input.
	 * @param array<string, mixed>                               $data            Stored field data.
	 * @param \Closure(int, string): (array<string, mixed>|null) $author_resolver Per-type author resolver.
	 * @return array<string, mixed>
	 */
	private function build_videoobject_schema(
		Singular_Schema_Snapshot $snapshot,
		array $data,
		\Closure $author_resolver,
	): array {
		$base    = $snapshot->get_rich_base_data();
		$post_id = $snapshot->get_post_id();
		$schema  = array(
			'@type' => 'VideoObject',
			'name'  => $base['name'],
		);

		if ( ! empty( $base['description'] ) ) {
			$schema['description'] = $base['description'];
		}

		$schema['uploadDate'] = $snapshot->get_published_date();

		if ( ! empty( $data['videoUrl'] ) ) {
			$schema['contentUrl'] = $data['videoUrl'];
		}
		if ( ! empty( $data['thumbnailUrl'] ) ) {
			$schema['thumbnailUrl'] = $data['thumbnailUrl'];
		} elseif ( ! empty( $base['image'] ) ) {
			$schema['thumbnailUrl'] = $base['image'];
		}
		if ( ! empty( $data['duration'] ) ) {
			$schema['duration'] = $this->parse_duration_to_iso8601( $data['duration'] );
		}
		if ( ! empty( $data['embedUrl'] ) ) {
			$schema['embedUrl'] = $data['embedUrl'];
		}

		// Author.
		$author = $author_resolver( $post_id, 'VideoObject' );
		if ( null !== $author ) {
			$schema['author'] = $author;
		}

		return $schema;
	}

	/**
	 * Build FAQ schema.
	 *
	 * Merges manually stored FAQ items (from the sidebar repeater) with items
	 * automatically derived from FAQ-flagged Details blocks in the post content.
	 *
	 * @param Singular_Schema_Snapshot          $snapshot    Shared singular input.
	 * @param array<string, mixed>              $data        Stored field data.
	 * @param array<int, array<string, string>> $block_items Details-block FAQ items.
	 * @return array<string, mixed>|null Schema array, or null when there are no valid items.
	 */
	private function build_faq_schema( Singular_Schema_Snapshot $snapshot, array $data, array $block_items ): ?array {
		$base   = $snapshot->get_rich_base_data();
		$schema = array(
			'@type'      => 'FAQPage',
			'name'       => $base['name'],
			'url'        => $base['url'],
			'mainEntity' => array(),
		);

		$stored_items = $data['faqItems'] ?? array();

		$items = array_merge(
			is_array( $stored_items ) ? $stored_items : array(),
			$block_items
		);

		$seen_questions = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$question = trim( $item['question'] ?? '' );
			$answer   = trim( $item['answer'] ?? '' );

			if ( '' === $question || '' === $answer ) {
				continue;
			}

			$question_key = strtolower( $question );
			if ( isset( $seen_questions[ $question_key ] ) ) {
				continue;
			}
			$seen_questions[ $question_key ] = true;

			$schema['mainEntity'][] = array(
				'@type'          => 'Question',
				'name'           => $question,
				'acceptedAnswer' => array(
					'@type' => 'Answer',
					'text'  => $answer,
				),
			);
		}

		if ( empty( $schema['mainEntity'] ) ) {
			return null;
		}

		return $schema;
	}

	/**
	 * Build JobPosting schema.
	 *
	 * @param Singular_Schema_Snapshot $snapshot Shared singular input.
	 * @param array<string, mixed>     $data     Stored field data.
	 * @return array<string, mixed>
	 */
	private function build_jobposting_schema( Singular_Schema_Snapshot $snapshot, array $data ): array {
		$base   = $snapshot->get_rich_base_data();
		$schema = array(
			'@type' => 'JobPosting',
			'title' => $base['name'],
		);

		if ( ! empty( $base['description'] ) ) {
			$schema['description'] = $base['description'];
		}

		$schema['datePosted'] = $snapshot->get_published_date();

		$hiring_org = $data['hiringOrg'] ?? '';
		if ( '' === $hiring_org ) {
			$hiring_org = get_bloginfo( 'name' );
		}
		if ( '' !== $hiring_org ) {
			$schema['hiringOrganization'] = array(
				'@type' => 'Organization',
				'name'  => $hiring_org,
			);
		}

		// Remote or location.
		$is_remote = ! empty( $data['isRemote'] );
		if ( $is_remote ) {
			$schema['jobLocationType'] = 'TELECOMMUTE';
		}
		if ( ! empty( $data['jobLocation'] ) ) {
			$schema['jobLocation'] = array(
				'@type'   => 'Place',
				'address' => $data['jobLocation'],
			);
		}

		if ( ! empty( $data['employmentType'] ) ) {
			$schema['employmentType'] = $data['employmentType'];
		}

		// Salary.
		$salary_min      = $data['salaryMin'] ?? '';
		$salary_max      = $data['salaryMax'] ?? '';
		$salary_currency = $data['salaryCurrency'] ?? '';
		$salary_unit     = $data['salaryUnit'] ?? '';
		if ( ( '' !== $salary_min || '' !== $salary_max ) && '' !== $salary_currency ) {
			$salary = array(
				'@type'    => 'MonetaryAmount',
				'currency' => $salary_currency,
				'value'    => array(
					'@type' => 'QuantitativeValue',
				),
			);
			if ( '' !== $salary_min && '' !== $salary_max ) {
				$salary['value']['minValue'] = $salary_min;
				$salary['value']['maxValue'] = $salary_max;
			} elseif ( '' !== $salary_min ) {
				$salary['value']['value'] = $salary_min;
			} else {
				$salary['value']['value'] = $salary_max;
			}
			if ( '' !== $salary_unit ) {
				$salary['value']['unitText'] = $salary_unit;
			}
			$schema['baseSalary'] = $salary;
		}

		if ( ! empty( $data['validThrough'] ) ) {
			$schema['validThrough'] = $data['validThrough'];
		}

		return $schema;
	}

	/**
	 * Build Course schema.
	 *
	 * @param Singular_Schema_Snapshot $snapshot Shared singular input.
	 * @param array<string, mixed>     $data     Stored field data.
	 * @return array<string, mixed>
	 */
	private function build_course_schema( Singular_Schema_Snapshot $snapshot, array $data ): array {
		$base   = $snapshot->get_rich_base_data();
		$schema = array(
			'@type' => 'Course',
			'name'  => $base['name'],
		);

		if ( ! empty( $base['description'] ) ) {
			$schema['description'] = $base['description'];
		}

		// Provider (falls back to site name / URL).
		$provider_name = $data['providerName'] ?? '';
		if ( '' === $provider_name ) {
			$provider_name = get_bloginfo( 'name' );
		}
		$provider     = array(
			'@type' => 'Organization',
			'name'  => $provider_name,
		);
		$provider_url = $data['providerUrl'] ?? '';
		if ( '' === $provider_url ) {
			$provider_url = home_url( '/' );
		}
		$provider['sameAs'] = $provider_url;
		$schema['provider'] = $provider;

		// Price.
		$price    = $data['coursePrice'] ?? '';
		$currency = $data['courseCurrency'] ?? '';
		if ( '' !== $price && '' !== $currency ) {
			$schema['offers'] = array(
				'@type'         => 'Offer',
				'price'         => $price,
				'priceCurrency' => $currency,
			);
		}

		return $schema;
	}

	/**
	 * Build SoftwareApplication schema.
	 *
	 * @param Singular_Schema_Snapshot                           $snapshot        Shared singular input.
	 * @param array<string, mixed>                               $data            Stored field data.
	 * @param \Closure(int, string): (array<string, mixed>|null) $author_resolver Per-type author resolver.
	 * @return array<string, mixed>
	 */
	private function build_softwareapplication_schema(
		Singular_Schema_Snapshot $snapshot,
		array $data,
		\Closure $author_resolver,
	): array {
		$base    = $snapshot->get_rich_base_data();
		$post_id = $snapshot->get_post_id();
		$schema  = array(
			'@type' => 'SoftwareApplication',
			'name'  => $base['name'],
		);

		if ( ! empty( $base['description'] ) ) {
			$schema['description'] = $base['description'];
		}
		if ( ! empty( $base['image'] ) ) {
			$schema['image'] = $base['image'];
		}

		if ( ! empty( $data['applicationCategory'] ) ) {
			$schema['applicationCategory'] = $data['applicationCategory'];
		}
		if ( ! empty( $data['operatingSystem'] ) ) {
			$schema['operatingSystem'] = $data['operatingSystem'];
		}

		// Author.
		$author = $author_resolver( $post_id, 'SoftwareApplication' );
		if ( null !== $author ) {
			$schema['author'] = $author;
		}

		// Offers.
		$price    = $data['appPrice'] ?? '';
		$currency = $data['appCurrency'] ?? '';
		if ( '' !== $price && '' !== $currency ) {
			$schema['offers'] = array(
				'@type'         => 'Offer',
				'price'         => $price,
				'priceCurrency' => $currency,
			);
		}

		// Aggregate rating.
		$rating = $data['appRatingValue'] ?? '';
		$count  = $data['appReviewCount'] ?? '';
		if ( '' !== $rating && '' !== $count ) {
			$schema['aggregateRating'] = array(
				'@type'       => 'AggregateRating',
				'ratingValue' => $rating,
				'reviewCount' => $count,
			);
		}

		return $schema;
	}

	/**
	 * Build LocalBusiness schema from a selected Location.
	 *
	 * Returns null when no valid `_location_id` is present so the caller skips output.
	 *
	 * @param Singular_Schema_Snapshot $snapshot Shared singular input.
	 * @param array<string, mixed>     $data     Resolved field data (location-backed fields already populated).
	 * @return array<string, mixed>|null
	 */
	private function build_localbusiness_schema( Singular_Schema_Snapshot $snapshot, array $data ): ?array {
		$location = $this->get_schema_location( $data );
		if ( null === $location ) {
			return null;
		}

		$base = $snapshot->get_rich_base_data();

		$type = trim( (string) ( $location['business_type'] ?? '' ) );
		if ( '' === $type ) {
			$type = 'LocalBusiness';
		}

		$schema = array(
			'@type' => $type,
			'name'  => ! empty( $data['businessName'] ) ? $data['businessName'] : $base['name'],
			'url'   => $base['url'],
		);

		if ( ! empty( $base['description'] ) ) {
			$schema['description'] = $base['description'];
		}
		if ( ! empty( $base['image'] ) ) {
			$schema['image'] = $base['image'];
		}

		$street  = (string) ( $data['streetAddress'] ?? '' );
		$city    = (string) ( $data['city'] ?? '' );
		$postal  = (string) ( $data['postalCode'] ?? '' );
		$country = (string) ( $data['country'] ?? '' );
		$region  = trim( (string) ( $location['region'] ?? '' ) );

		if ( '' !== $street || '' !== $city ) {
			$address = array( '@type' => 'PostalAddress' );
			if ( '' !== $street ) {
				$address['streetAddress'] = $street;
			}
			if ( '' !== $city ) {
				$address['addressLocality'] = $city;
			}
			if ( '' !== $postal ) {
				$address['postalCode'] = $postal;
			}
			if ( '' !== $region ) {
				$address['addressRegion'] = $region;
			}
			if ( '' !== $country ) {
				$address['addressCountry'] = $country;
			}
			$schema['address'] = $address;
		}

		if ( ! empty( $data['phone'] ) ) {
			$schema['telephone'] = $data['phone'];
		}
		if ( ! empty( $data['priceRange'] ) ) {
			$schema['priceRange'] = $data['priceRange'];
		}

		return $schema;
	}

	/**
	 * Build Movie schema.
	 *
	 * @param Singular_Schema_Snapshot $snapshot Shared singular input.
	 * @param array<string, mixed>     $data     Stored field data.
	 * @return array<string, mixed>
	 */
	private function build_movie_schema( Singular_Schema_Snapshot $snapshot, array $data ): array {
		$base   = $snapshot->get_rich_base_data();
		$schema = array(
			'@type' => 'Movie',
			'name'  => $base['name'],
		);

		if ( ! empty( $base['description'] ) ) {
			$schema['description'] = $base['description'];
		}
		if ( ! empty( $base['image'] ) ) {
			$schema['image'] = $base['image'];
		}

		if ( ! empty( $data['director'] ) ) {
			$schema['director'] = array(
				'@type' => 'Person',
				'name'  => $data['director'],
			);
		}
		if ( ! empty( $data['dateCreated'] ) ) {
			$schema['dateCreated'] = $data['dateCreated'];
		}
		if ( ! empty( $data['movieDuration'] ) ) {
			$schema['duration'] = $data['movieDuration'];
		}
		if ( ! empty( $data['contentRating'] ) ) {
			$schema['contentRating'] = $data['contentRating'];
		}

		// Aggregate rating.
		$rating = $data['movieRatingValue'] ?? '';
		$count  = $data['movieReviewCount'] ?? '';
		if ( '' !== $rating && '' !== $count ) {
			$schema['aggregateRating'] = array(
				'@type'       => 'AggregateRating',
				'ratingValue' => $rating,
				'reviewCount' => $count,
			);
		}

		return $schema;
	}

	/**
	 * Build Service schema.
	 *
	 * @param Singular_Schema_Snapshot $snapshot Shared singular input.
	 * @param array<string, mixed>     $data     Stored field data.
	 * @return array<string, mixed>
	 */
	private function build_service_schema( Singular_Schema_Snapshot $snapshot, array $data ): array {
		$base   = $snapshot->get_rich_base_data();
		$schema = array(
			'@type' => 'Service',
			'name'  => $base['name'],
			'url'   => $base['url'],
		);

		if ( ! empty( $base['description'] ) ) {
			$schema['description'] = $base['description'];
		}

		$service_type = (string) ( $data['serviceType'] ?? '' );
		if ( '' === $service_type ) {
			$service_type = (string) $snapshot->get_post()->post_title;
		}
		if ( '' !== $service_type ) {
			$schema['serviceType'] = $service_type;
		}

		$provider_name = $data['providerName'] ?? '';
		if ( '' === $provider_name ) {
			$provider_name = get_bloginfo( 'name' );
		}
		if ( '' !== $provider_name ) {
			$schema['provider'] = array(
				'@type' => 'Organization',
				'name'  => $provider_name,
			);
		}

		if ( ! empty( $data['areaServed'] ) ) {
			$schema['areaServed'] = $data['areaServed'];
		}

		if ( ! empty( $data['priceRange'] ) ) {
			$schema['priceRange'] = $data['priceRange'];
		}

		return $schema;
	}

	/**
	 * Append the site's timezone offset to a datetime-local value.
	 *
	 * Converts '2025-06-15T14:00' to '2025-06-15T14:00+02:00'.
	 *
	 * @param string $datetime Datetime string from datetime-local input.
	 * @return string ISO 8601 datetime with timezone offset.
	 */
	private function append_timezone_offset( string $datetime ): string {
		if ( str_contains( $datetime, '+' ) || str_ends_with( $datetime, 'Z' ) ) {
			return $datetime;
		}

		$dt = date_create_immutable( $datetime, wp_timezone() );
		if ( false === $dt ) {
			return $datetime;
		}

		return $datetime . $dt->format( 'P' );
	}

	/**
	 * Parse a human-readable duration (M:SS or H:MM:SS) to ISO 8601 (PTxHxMxS).
	 *
	 * @param string $duration Human-readable duration string.
	 * @return string ISO 8601 duration or the original string if unparsable.
	 */
	private function parse_duration_to_iso8601( string $duration ): string {
		$duration = trim( $duration );

		// Already in ISO 8601 format.
		if ( str_starts_with( $duration, 'PT' ) ) {
			return $duration;
		}

		// Parse M:SS or H:MM:SS format.
		$parts = explode( ':', $duration );
		$count = count( $parts );

		if ( 2 === $count ) {
			$minutes = (int) $parts[0];
			$seconds = (int) $parts[1];
			$hours   = 0;
		} elseif ( 3 === $count ) {
			$hours   = (int) $parts[0];
			$minutes = (int) $parts[1];
			$seconds = (int) $parts[2];
		} elseif ( is_numeric( $duration ) ) {
			// Try raw seconds.
			$total   = (int) $duration;
			$hours   = intdiv( $total, 3600 );
			$minutes = intdiv( $total % 3600, 60 );
			$seconds = $total % 60;
		} else {
			return $duration;
		}

		$iso = 'PT';
		if ( $hours > 0 ) {
			$iso .= $hours . 'H';
		}
		if ( $minutes > 0 ) {
			$iso .= $minutes . 'M';
		}
		if ( $seconds > 0 || 'PT' === $iso ) {
			$iso .= $seconds . 'S';
		}

		return $iso;
	}
}
