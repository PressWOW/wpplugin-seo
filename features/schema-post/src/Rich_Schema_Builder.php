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
use PressWOW\SEO\Schema\Schema_Nodes;
use PressWOW\SEO\Schema\Singular_Schema_Snapshot;
use PressWOW\SEO\Schema\Site_Entity;

/**
 * Builds rich schema-type and FAQPage JSON-LD nodes for singular posts.
 */
final class Rich_Schema_Builder {

	/** @var array<int, string> */
	private const LINKABLE_ENTITY_KEYS = array( 'author', 'publisher', 'provider', 'organizer', 'hiringOrganization', 'brand' );

	/** @var array<int, string> */
	private const EVENT_STATUSES = array( 'Scheduled', 'Cancelled', 'Rescheduled', 'Postponed' );

	/** @var array<string, true> */
	private const LOCATION_TYPES = array(
		'Event'         => true,
		'JobPosting'    => true,
		'LocalBusiness' => true,
		'Service'       => true,
	);

	/** @var array<string, array<string, mixed>> */
	private const TYPE_SPECS = array(
		'Product'             => array(
			'image'    => true,
			'offer'    => array( 'price', 'currency', true, 'availability', '' ),
			'entities' => array( 'brand' => array( 'Brand', 'brand' ) ),
			'copy'     => array( 'sku' ),
			'rating'   => array( 'ratingValue', 'reviewCount' ),
		),
		'Event'               => array(
			'image'    => true,
			'offer'    => array( 'offerPrice', 'offerCurrency', false, '', 'offerUrl' ),
			'entities' => array( 'performerName' => array( 'Person', 'performer' ) ),
		),
		'Recipe'              => array(
			'image'  => true,
			'author' => true,
			'date'   => 'datePublished',
			'copy'   => array( 'recipeYield', 'recipeCategory', 'recipeCuisine' ),
		),
		'VideoObject'         => array(
			'author'        => true,
			'date'          => 'uploadDate',
			'copy'          => array( 'videoUrl:contentUrl', 'embedUrl' ),
			'fallback_copy' => array( 'thumbnailUrl' => 'image' ),
			'duration'      => 'duration',
		),
		'JobPosting'          => array(
			'title_key' => 'title',
			'date'      => 'datePosted',
			'copy'      => array( 'employmentType', 'validThrough' ),
			'org'       => array( 'hiringOrganization', 'hiringOrg', '' ),
		),
		'Course'              => array(
			'offer' => array( 'coursePrice', 'courseCurrency', true, '', '' ),
			'org'   => array( 'provider', 'providerName', 'providerUrl' ),
		),
		'SoftwareApplication' => array(
			'image'  => true,
			'author' => true,
			'copy'   => array( 'applicationCategory', 'operatingSystem' ),
			'offer'  => array( 'appPrice', 'appCurrency', true, '', '' ),
			'rating' => array( 'appRatingValue', 'appReviewCount' ),
		),
		'LocalBusiness'       => array(
			'image' => true,
			'url'   => true,
			'copy'  => array( 'phone:telephone', 'priceRange' ),
		),
		'Movie'               => array(
			'image'    => true,
			'entities' => array( 'director' => array( 'Person', 'director' ) ),
			'copy'     => array( 'dateCreated', 'movieDuration:duration', 'contentRating' ),
			'rating'   => array( 'movieRatingValue', 'movieReviewCount' ),
		),
		'Service'             => array(
			'url'           => true,
			'copy'          => array( 'areaServed', 'priceRange' ),
			'fallback_copy' => array( 'serviceType' => 'post_title' ),
			'org'           => array( 'provider', 'providerName', '' ),
		),
	);

	/**
	 * Build all rich-type and FAQPage nodes for the current singular request.
	 *
	 * @param array<int, string>                                 $types                   Resolved schema type slugs.
	 * @param array<array-key, mixed>                            $raw_data                Raw `_pwseo_schema_data` payload.
	 * @param array<int, array<string, string>>                  $block_items             Details-block FAQ items.
	 * @param \Closure(int, string): (array<string, mixed>|null) $author_resolver         Per-type author resolver.
	 * @param \Closure(): (array<string, mixed>|null)            $website_author_resolver Site organization resolver.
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
		if ( null === $post || null === $snapshot || ( array() === $types && array() === $block_items ) ) {
			return array();
		}

		$all_data      = Schema_Type_Catalog::normalize_schema_data( $raw_data );
		$page          = $context->get_canonical_url();
		$home          = $context->get_home_url();
		$locale        = $context->get_locale();
		$webpage_id    = Schema_Ids::webpage( $page );
		$author_url    = $snapshot->get_author_posts_url();
		$site_location = Settings_Repository::shared()->string( 'pwseo_schema_location' );
		$nodes         = array();

		foreach ( $types as $type ) {
			$type_data = (array) ( $all_data[ $type ] ?? array() );
			$schema    = $this->build_type_schema( $type, $snapshot, $this->resolve_type_data( $type, $type_data ), $home, $author_resolver );
			if ( null === $schema || array() === $schema ) {
				continue;
			}

			$decorated = $this->decorate_rich_node( $schema, $type, $page, $home, $webpage_id, $locale, $author_url, $website_author_resolver );
			if ( 'LocalBusiness' === $type && '' !== $site_location && $this->resolve_location_id( $type_data ) === $site_location ) {
				$decorated['@id'] = Schema_Ids::organization( $home );
				if ( ! $context->is_front_page() ) {
					unset( $decorated['mainEntityOfPage'] );
				}
			}
			$nodes[] = $decorated;
		}

		$faq_schema = array() !== $block_items ? $this->build_faq_schema( $snapshot, $block_items ) : null;
		if ( null !== $faq_schema ) {
			$nodes[] = $faq_schema + array(
				'@id'              => Schema_Ids::node( $page, 'faqpage' ),
				'mainEntityOfPage' => Schema_Ids::ref( $webpage_id ),
				'inLanguage'       => $locale,
			);
		}

		return $nodes;
	}

	/** @return array<string, array<string, mixed>> */
	public function get_valid_locations(): array {
		return Schema_Nodes::get_valid_locations();
	}

	public function get_single_saved_location_id(): string {
		$ids = array_keys( Schema_Nodes::get_valid_locations() );

		return 1 === count( $ids ) ? (string) $ids[0] : '';
	}

	/**
	 * @param array<string, mixed>                               $data            Resolved field data.
	 * @param \Closure(int, string): (array<string, mixed>|null) $author_resolver Per-type author resolver.
	 * @return array<string, mixed>|null
	 */
	private function build_type_schema(
		string $type,
		Singular_Schema_Snapshot $snapshot,
		array $data,
		string $home,
		\Closure $author_resolver,
	): ?array {
		$spec = self::TYPE_SPECS[ $type ] ?? null;
		if ( null === $spec ) {
			return null;
		}

		$location = null;
		$out_type = $type;
		if ( 'LocalBusiness' === $type ) {
			$location = $this->get_schema_location( $data );
			if ( null === $location ) {
				return null;
			}
			$business_type = trim( (string) ( $location['business_type'] ?? '' ) );
			$out_type      = '' !== $business_type ? $business_type : 'LocalBusiness';
		}

		$base   = $snapshot->get_rich_base_data();
		$schema = array(
			'@type'                                   => $out_type,
			(string) ( $spec['title_key'] ?? 'name' ) => $base['name'],
		);
		if ( ! empty( $spec['url'] ) ) {
			$schema['url'] = $base['url'];
		}
		if ( ! empty( $base['description'] ) ) {
			$schema['description'] = $base['description'];
		}
		if ( ! empty( $spec['image'] ) && ! empty( $base['image'] ) ) {
			$schema['image'] = $base['image'];
		}
		if ( 'LocalBusiness' === $type && ! empty( $data['businessName'] ) ) {
			$schema['name'] = $data['businessName'];
		}
		if ( ! empty( $spec['author'] ) ) {
			$author = $author_resolver( $snapshot->get_post_id(), $type );
			if ( null !== $author ) {
				$schema['author'] = $author;
			}
		}
		if ( isset( $spec['date'] ) ) {
			$schema[ (string) $spec['date'] ] = $snapshot->get_published_date();
		}

		foreach ( $spec['copy'] ?? array() as $entry ) {
			list( $source_key, $target_prop ) = str_contains( $entry, ':' ) ? explode( ':', $entry, 2 ) : array( $entry, $entry );
			if ( ! empty( $data[ $source_key ] ) ) {
				$schema[ $target_prop ] = $data[ $source_key ];
			}
		}

		foreach ( $spec['fallback_copy'] ?? array() as $field_key => $fallback_source ) {
			$fallback = 'post_title' === $fallback_source ? (string) $snapshot->get_post()->post_title : (string) ( $base[ $fallback_source ] ?? '' );
			$value    = (string) ( $data[ $field_key ] ?? '' );
			$resolved = '' !== $value ? $value : $fallback;
			if ( '' !== $resolved ) {
				$schema[ $field_key ] = $resolved;
			}
		}

		if ( isset( $spec['duration'] ) && ! empty( $data[ $spec['duration'] ] ) ) {
			$duration = Schema_Nodes::format_duration_iso8601( (string) $data[ $spec['duration'] ], false );
			if ( '' !== $duration ) {
				$schema[ $spec['duration'] ] = $duration;
			}
		}

		foreach ( $spec['entities'] ?? array() as $field_key => $entity_spec ) {
			if ( ! empty( $data[ $field_key ] ) ) {
				$schema[ $entity_spec[1] ] = array(
					'@type' => $entity_spec[0],
					'name'  => (string) $data[ $field_key ],
				);
			}
		}

		if ( isset( $spec['org'] ) ) {
			list( $target_prop, $name_key, $url_key ) = $spec['org'];
			$org_name                                 = (string) ( $data[ $name_key ] ?? '' );
			$org_name                                 = '' !== $org_name ? $org_name : (string) get_bloginfo( 'name' );
			if ( '' !== $org_name || '' !== $url_key ) {
				$org = array(
					'@type' => 'Organization',
					'name'  => $org_name,
				);
				if ( '' !== $url_key ) {
					$org['sameAs'] = '' !== (string) ( $data[ $url_key ] ?? '' ) ? (string) $data[ $url_key ] : $home;
				}
				$schema[ $target_prop ] = $org;
			}
		}

		if ( isset( $spec['offer'] ) ) {
			$offer = $this->build_offer( $data, ...$spec['offer'] );
			if ( null !== $offer ) {
				$schema['offers'] = $offer;
			}
		}

		if ( isset( $spec['rating'] ) ) {
			$rating = (string) ( $data[ $spec['rating'][0] ] ?? '' );
			$count  = (string) ( $data[ $spec['rating'][1] ] ?? '' );
			if ( '' !== $rating && '' !== $count ) {
				$schema['aggregateRating'] = array(
					'@type'       => 'AggregateRating',
					'ratingValue' => $rating,
					'reviewCount' => $count,
				);
			}
		}

		match ( $type ) {
			'Event'         => $this->extend_event( $schema, $data ),
			'Recipe'        => $this->extend_recipe( $schema, $data ),
			'JobPosting'    => $this->extend_jobposting( $schema, $data ),
			'LocalBusiness' => $this->extend_local_business( $schema, $location ),
			default         => null,
		};

		return $schema;
	}

	/**
	 * @param array<string, mixed> $data Field values.
	 * @return array<string, mixed>|null
	 */
	private function build_offer(
		array $data,
		string $price_key,
		string $currency_key,
		bool $require_currency = true,
		string $availability_key = '',
		string $url_key = '',
	): ?array {
		$price    = (string) ( $data[ $price_key ] ?? '' );
		$currency = (string) ( $data[ $currency_key ] ?? '' );
		if ( '' === $price || ( $require_currency && '' === $currency ) ) {
			return null;
		}

		$offer = array(
			'@type' => 'Offer',
			'price' => $price,
		);
		if ( '' !== $currency ) {
			$offer['priceCurrency'] = $currency;
		}
		if ( '' !== $availability_key && '' !== (string) ( $data[ $availability_key ] ?? '' ) ) {
			$offer['availability'] = 'https://schema.org/' . (string) $data[ $availability_key ];
		}
		if ( '' !== $url_key && ! empty( $data[ $url_key ] ) ) {
			$offer['url'] = $data[ $url_key ];
		}

		return $offer;
	}

	/**
	 * @param array<string, mixed>      $schema   Schema node.
	 * @param array<string, mixed>|null $location Location record.
	 */
	private function extend_local_business( array &$schema, ?array $location ): void {
		$address = null !== $location ? Schema_Nodes::postal_address( $location ) : null;
		if ( null !== $address ) {
			$schema['address'] = $address;
		}
	}

	/**
	 * @param array<string, mixed> $schema Schema node.
	 * @param array<string, mixed> $data   Resolved field data.
	 */
	private function extend_event( array &$schema, array $data ): void {
		foreach ( array( 'startDate', 'endDate' ) as $date_key ) {
			if ( ! empty( $data[ $date_key ] ) ) {
				$schema[ $date_key ] = $this->append_timezone_offset( (string) $data[ $date_key ] );
			}
		}

		$mode    = (string) ( $data['attendanceMode'] ?? '' );
		$place   = array_filter(
			array(
				'name'    => (string) ( $data['locationName'] ?? '' ),
				'address' => (string) ( $data['locationAddress'] ?? '' ),
			),
			static fn( string $v ): bool => '' !== $v
		);
		$place   = array() !== $place ? array( '@type' => 'Place' ) + $place : null;
		$virtual = '' !== (string) ( $data['virtualLocationUrl'] ?? '' )
		? array(
			'@type' => 'VirtualLocation',
			'url'   => (string) $data['virtualLocationUrl'],
		)
		: null;

		if ( in_array( $mode, array( 'Online', 'Mixed', 'Offline' ), true ) ) {
			$schema['eventAttendanceMode'] = 'https://schema.org/' . $mode . 'EventAttendanceMode';
		}

		$locations = match ( $mode ) {
			'Online' => array_filter( array( $virtual ) ),
			'Mixed'  => array_values( array_filter( array( $place, $virtual ) ) ),
			default  => array_filter( array( $place ) ),
		};
		if ( 1 === count( $locations ) ) {
			$schema['location'] = reset( $locations );
		} elseif ( count( $locations ) > 1 ) {
			$schema['location'] = $locations;
		}

		$status = (string) ( $data['eventStatus'] ?? '' );
		if ( in_array( $status, self::EVENT_STATUSES, true ) ) {
			$schema['eventStatus'] = 'https://schema.org/Event' . $status;
		}
	}

	/**
	 * @param array<string, mixed> $schema Schema node.
	 * @param array<string, mixed> $data   Resolved field data.
	 */
	private function extend_recipe( array &$schema, array $data ): void {
		foreach ( array( 'prepTime', 'cookTime', 'totalTime' ) as $time_key ) {
			$minutes = (int) ( $data[ $time_key ] ?? 0 );
			if ( $minutes > 0 ) {
				$schema[ $time_key ] = 'PT' . $minutes . 'M';
			}
		}

		foreach ( array( 'ingredients', 'instructions' ) as $field_key ) {
			if ( empty( $data[ $field_key ] ) ) {
				continue;
			}
			$raw_lines = preg_split( '/\r?\n/', (string) $data[ $field_key ] );
			$lines     = array_values( array_filter( array_map( 'trim', is_array( $raw_lines ) ? $raw_lines : array() ) ) );
			if ( 'ingredients' === $field_key ) {
				$schema['recipeIngredient'] = $lines;
			} else {
				$schema['recipeInstructions'] = array_map(
					static fn( string $step ): array => array(
						'@type' => 'HowToStep',
						'text'  => $step,
					),
					$lines
				);
			}
		}

		if ( ! empty( $data['calories'] ) ) {
			$schema['nutrition'] = array(
				'@type'    => 'NutritionInformation',
				'calories' => $data['calories'],
			);
		}
	}

	/**
	 * @param array<string, mixed> $schema Schema node.
	 * @param array<string, mixed> $data   Resolved field data.
	 */
	private function extend_jobposting( array &$schema, array $data ): void {
		if ( ! empty( $data['isRemote'] ) ) {
			$schema['jobLocationType'] = 'TELECOMMUTE';
		}
		if ( ! empty( $data['jobLocation'] ) ) {
			$schema['jobLocation'] = array(
				'@type'   => 'Place',
				'address' => $data['jobLocation'],
			);
		}

		$min      = (string) ( $data['salaryMin'] ?? '' );
		$max      = (string) ( $data['salaryMax'] ?? '' );
		$currency = (string) ( $data['salaryCurrency'] ?? '' );
		$unit     = (string) ( $data['salaryUnit'] ?? '' );

		if ( ( '' !== $min || '' !== $max ) && '' !== $currency ) {
			$bounds = ( '' !== $min && '' !== $max )
			? array(
				'minValue' => $min,
				'maxValue' => $max,
			)
			: array( 'value' => '' !== $min ? $min : $max );
			$value  = array( '@type' => 'QuantitativeValue' ) + $bounds;
			if ( '' !== $unit ) {
				$value['unitText'] = $unit;
			}
			$schema['baseSalary'] = array(
				'@type'    => 'MonetaryAmount',
				'currency' => $currency,
				'value'    => $value,
			);
		}
	}

	/**
	 * @param array<int, array<string, string>> $block_items Details-block FAQ items.
	 * @return array<string, mixed>|null
	 */
	private function build_faq_schema( Singular_Schema_Snapshot $snapshot, array $block_items ): ?array {
		$entities = array();
		$seen     = array();

		foreach ( $block_items as $item ) {
			$question = trim( $item['question'] ?? '' );
			$answer   = trim( $item['answer'] ?? '' );
			$key      = strtolower( $question );
			if ( '' === $question || '' === $answer || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$entities[]   = array(
				'@type'          => 'Question',
				'name'           => $question,
				'acceptedAnswer' => array(
					'@type' => 'Answer',
					'text'  => $answer,
				),
			);
		}

		if ( array() === $entities ) {
			return null;
		}

		$base = $snapshot->get_rich_base_data();

		return array(
			'@type'      => 'FAQPage',
			'name'       => $base['name'],
			'url'        => $base['url'],
			'mainEntity' => $entities,
		);
	}

	/**
	 * @param array<string, mixed>                    $node                    Builder output.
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
		$site_name                = null;

		foreach ( self::LINKABLE_ENTITY_KEYS as $key ) {
			if ( ! isset( $node[ $key ] ) || ! is_array( $node[ $key ] ) ) {
				continue;
			}

			$entity      = $node[ $key ];
			$entity_type = (string) ( $entity['@type'] ?? '' );

			if ( 'Person' === $entity_type && '' !== $author_url && (string) ( $entity['url'] ?? '' ) === $author_url ) {
				$node[ $key ] = Schema_Ids::ref( Schema_Ids::person_author( $author_url ) );
				continue;
			}

			if ( 'Organization' === $entity_type && '' !== (string) ( $entity['name'] ?? '' ) ) {
				if ( null === $site_name ) {
					$website_author = $website_author_resolver();
					$site_name      = is_array( $website_author ) ? (string) ( $website_author['name'] ?? '' ) : '';
				}
				if ( '' !== $site_name && $site_name === (string) $entity['name'] ) {
					$node[ $key ] = Site_Entity::ref( $home );
					continue;
				}
			}

			if ( ! isset( $entity['@id'] ) ) {
				$entity['@id'] = Schema_Ids::node( $page, strtolower( $type ) . '-' . strtolower( $key ) );
				$node[ $key ]  = $entity;
			}
		}

		return $node;
	}

	/** @param array<string, mixed> $type_data */
	private function resolve_location_id( array $type_data ): string {
		$location_id = (string) ( $type_data['_location_id'] ?? '' );

		return ( '' === $location_id && ! array_key_exists( '_location_id', $type_data ) )
		? $this->get_single_saved_location_id()
		: $location_id;
	}

	/**
	 * @param array<string, mixed> $type_data Stored field data.
	 * @return array<string, mixed>|null
	 */
	private function get_schema_location( array $type_data ): ?array {
		$location_id = $this->resolve_location_id( $type_data );

		return '' !== $location_id ? ( Schema_Nodes::get_valid_locations()[ $location_id ] ?? null ) : null;
	}

	/**
	 * @param array<string, mixed> $type_data Raw stored field data.
	 * @return array<string, mixed>
	 */
	private function resolve_type_data( string $type, array $type_data ): array {
		if ( ! isset( self::LOCATION_TYPES[ $type ] ) ) {
			return $type_data;
		}

		$location = $this->get_schema_location( $type_data );
		foreach ( Schema_Type_Catalog::fields( $type ) as $field_key => $field_def ) {
			if ( 'location' !== ( $field_def['source'] ?? '' ) ) {
				continue;
			}

			if ( null === $location ) {
				$type_data[ $field_key ] = '';
			} elseif ( isset( $field_def['locationResolver'] ) ) {
				$type_data[ $field_key ] = match ( (string) $field_def['locationResolver'] ) {
					'locationName'     => Schema_Nodes::resolve_location_field( $location, 'name', 'name_custom', (string) get_bloginfo( 'name' ) ),
					'formattedAddress' => Schema_Nodes::format_location_address( $location ),
					'serviceAreasText' => Schema_Nodes::service_areas_text( $location ),
					default            => '',
				};
			} elseif ( isset( $field_def['locationField'] ) ) {
				$type_data[ $field_key ] = (string) ( $location[ $field_def['locationField'] ] ?? '' );
			}
		}

		return $type_data;
	}

	private function append_timezone_offset( string $datetime ): string {
		if ( str_contains( $datetime, '+' ) || str_ends_with( $datetime, 'Z' ) ) {
			return $datetime;
		}

		$dt = date_create_immutable( $datetime, wp_timezone() );

		return false !== $dt ? $datetime . $dt->format( 'P' ) : $datetime;
	}
}
