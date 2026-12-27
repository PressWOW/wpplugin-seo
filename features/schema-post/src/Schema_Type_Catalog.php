<?php
/**
 * Rich schema type definitions and payload normalization.
 *
 * @package PressWOW\SEO\Features\SchemaPost
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\SchemaPost;

/**
 * Catalog of supported per-post rich schema types and key normalization.
 */
final class Schema_Type_Catalog {

	/**
	 * Schema types with their labels, descriptions, icons, and field definitions.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public const TYPES = array(
		'Product'             => array(
			'label'       => 'Product',
			'description' => 'Add price, availability, and reviews for products you sell or review',
			'icon'        => 'cart',
			'fields'      => array(
				'price'        => array(
					'label'    => 'Price',
					'type'     => 'text',
					'required' => true,
					'help'     => 'e.g. 29.99',
				),
				'currency'     => array(
					'label'    => 'Currency',
					'type'     => 'select',
					'required' => true,
					'options'  => array(
						'USD' => 'USD',
						'EUR' => 'EUR',
						'GBP' => 'GBP',
						'CHF' => 'CHF',
						'CAD' => 'CAD',
						'AUD' => 'AUD',
						'JPY' => 'JPY',
					),
				),
				'availability' => array(
					'label'   => 'Availability',
					'type'    => 'select',
					'options' => array(
						''             => '— Select —',
						'InStock'      => 'In Stock',
						'OutOfStock'   => 'Out of Stock',
						'PreOrder'     => 'Pre-Order',
						'Discontinued' => 'Discontinued',
					),
				),
				'brand'        => array(
					'label' => 'Brand',
					'type'  => 'text',
					'help'  => 'e.g. Apple, Nike, Samsung',
				),
				'sku'          => array(
					'label' => 'SKU',
					'type'  => 'text',
					'help'  => 'Your unique product identifier',
				),
				'ratingValue'  => array(
					'label' => 'Rating',
					'type'  => 'text',
					'help'  => 'Average rating, e.g. 4.5',
				),
				'reviewCount'  => array(
					'label' => 'Review count',
					'type'  => 'text',
					'help'  => 'Total number of reviews',
				),
			),
		),
		'Event'               => array(
			'label'       => 'Event',
			'description' => 'Add dates, location, and ticket info for events',
			'icon'        => 'calendar-alt',
			'fields'      => array(
				'startDate'          => array(
					'label'    => 'Start date/time',
					'type'     => 'datetime-local',
					'required' => true,
				),
				'endDate'            => array(
					'label' => 'End date/time',
					'type'  => 'datetime-local',
				),
				'locationName'       => array(
					'label'            => 'Location name',
					'type'             => 'text',
					'help'             => 'e.g. Madison Square Garden',
					'source'           => 'location',
					'locationResolver' => 'locationName',
				),
				'locationAddress'    => array(
					'label'            => 'Location address',
					'type'             => 'text',
					'help'             => 'Full address including city and country',
					'source'           => 'location',
					'locationResolver' => 'formattedAddress',
				),
				'attendanceMode'     => array(
					'label'   => 'Attendance',
					'type'    => 'select',
					'options' => array(
						''        => '— Select —',
						'Offline' => 'Offline',
						'Online'  => 'Online',
						'Mixed'   => 'Mixed',
					),
				),
				'virtualLocationUrl' => array(
					'label' => 'Virtual event URL',
					'type'  => 'url',
					'help'  => 'URL for online attendance — used when Attendance is Online or Mixed',
				),
				'eventStatus'        => array(
					'label'   => 'Status',
					'type'    => 'select',
					'options' => array(
						''            => '— Select —',
						'Scheduled'   => 'Scheduled',
						'Cancelled'   => 'Cancelled',
						'Rescheduled' => 'Rescheduled',
						'Postponed'   => 'Postponed',
					),
				),
				'offerPrice'         => array(
					'label' => 'Ticket price',
					'type'  => 'text',
					'help'  => 'e.g. 49.00 — use 0 for free events',
				),
				'offerCurrency'      => array(
					'label'   => 'Ticket currency',
					'type'    => 'select',
					'options' => array(
						''    => '— Select —',
						'USD' => 'USD',
						'EUR' => 'EUR',
						'GBP' => 'GBP',
						'CHF' => 'CHF',
						'CAD' => 'CAD',
						'AUD' => 'AUD',
						'JPY' => 'JPY',
					),
				),
				'offerUrl'           => array(
					'label' => 'Ticket URL',
					'type'  => 'url',
					'help'  => 'Link to buy tickets',
				),
				'performerName'      => array(
					'label' => 'Performer',
					'type'  => 'text',
					'help'  => 'e.g. Taylor Swift, The Rolling Stones',
				),
			),
		),
		'Recipe'              => array(
			'label'       => 'Recipe',
			'description' => 'Add cooking time, ingredients, and nutrition for recipes',
			'icon'        => 'food',
			'fields'      => array(
				'prepTime'       => array(
					'label' => 'Prep time',
					'type'  => 'number',
					'help'  => 'In minutes',
				),
				'cookTime'       => array(
					'label' => 'Cook time',
					'type'  => 'number',
					'help'  => 'In minutes',
				),
				'totalTime'      => array(
					'label' => 'Total time',
					'type'  => 'number',
					'help'  => 'In minutes — leave empty to auto-calculate',
				),
				'recipeYield'    => array(
					'label' => 'Servings',
					'type'  => 'text',
					'help'  => 'e.g. 4 servings, 12 cookies',
				),
				'recipeCategory' => array(
					'label' => 'Category',
					'type'  => 'text',
					'help'  => 'e.g. Dessert, Main Course, Appetizer',
				),
				'recipeCuisine'  => array(
					'label' => 'Cuisine',
					'type'  => 'text',
					'help'  => 'e.g. Italian, Mexican, Japanese',
				),
				'ingredients'    => array(
					'label' => 'Ingredients',
					'type'  => 'textarea',
					'help'  => 'One ingredient per line, e.g. 200g flour',
				),
				'instructions'   => array(
					'label' => 'Instructions',
					'type'  => 'textarea',
					'help'  => 'One step per line',
				),
				'calories'       => array(
					'label' => 'Calories',
					'type'  => 'text',
					'help'  => 'Per serving, e.g. 250',
				),
			),
		),
		'VideoObject'         => array(
			'label'       => 'Video',
			'description' => 'Add video details like duration and thumbnail for video content',
			'icon'        => 'video-alt3',
			'fields'      => array(
				'videoUrl'     => array(
					'label'    => 'Video URL',
					'type'     => 'url',
					'required' => true,
					'help'     => 'e.g. https://youtube.com/watch?v=...',
				),
				'thumbnailUrl' => array(
					'label' => 'Thumbnail URL',
					'type'  => 'url',
					'help'  => 'URL to the preview image',
				),
				'duration'     => array(
					'label' => 'Duration',
					'type'  => 'text',
					'help'  => 'e.g. 5:30 or 1:02:15',
				),
				'embedUrl'     => array(
					'label' => 'Embed URL',
					'type'  => 'url',
					'help'  => 'e.g. https://youtube.com/embed/...',
				),
			),
		),
		'JobPosting'          => array(
			'label'       => 'Job Listing',
			'description' => 'Add job details so they appear in Google for Jobs',
			'icon'        => 'businessperson',
			'fields'      => array(
				'hiringOrg'      => array(
					'label'            => 'Hiring organization',
					'type'             => 'text',
					'required'         => true,
					'source'           => 'location',
					'locationResolver' => 'locationName',
				),
				'jobLocation'    => array(
					'label'            => 'Location',
					'type'             => 'text',
					'help'             => 'e.g. Berlin, Germany',
					'source'           => 'location',
					'locationResolver' => 'formattedAddress',
				),
				'isRemote'       => array(
					'label' => 'Remote position',
					'type'  => 'checkbox',
				),
				'employmentType' => array(
					'label'   => 'Employment type',
					'type'    => 'select',
					'options' => array(
						''           => '— Select —',
						'FULL_TIME'  => 'Full-time',
						'PART_TIME'  => 'Part-time',
						'CONTRACTOR' => 'Contractor',
						'TEMPORARY'  => 'Temporary',
						'INTERN'     => 'Intern',
					),
				),
				'salaryMin'      => array(
					'label' => 'Salary min',
					'type'  => 'text',
					'help'  => 'Lowest salary offered, e.g. 50000',
				),
				'salaryMax'      => array(
					'label' => 'Salary max',
					'type'  => 'text',
					'help'  => 'Highest salary offered, e.g. 70000',
				),
				'salaryCurrency' => array(
					'label'   => 'Salary currency',
					'type'    => 'select',
					'options' => array(
						''    => '— Select —',
						'USD' => 'USD',
						'EUR' => 'EUR',
						'GBP' => 'GBP',
						'CHF' => 'CHF',
						'CAD' => 'CAD',
						'AUD' => 'AUD',
						'JPY' => 'JPY',
					),
				),
				'salaryUnit'     => array(
					'label'   => 'Salary unit',
					'type'    => 'select',
					'options' => array(
						''      => '— Select —',
						'HOUR'  => 'Per hour',
						'DAY'   => 'Per day',
						'WEEK'  => 'Per week',
						'MONTH' => 'Per month',
						'YEAR'  => 'Per year',
					),
				),
				'validThrough'   => array(
					'label' => 'Valid through',
					'type'  => 'date',
					'help'  => 'When the listing expires',
				),
			),
		),
		'Course'              => array(
			'label'       => 'Course',
			'description' => 'Add course details for educational or training content',
			'icon'        => 'welcome-learn-more',
			'fields'      => array(
				'providerName'   => array(
					'label'     => 'Provider name',
					'type'      => 'text',
					'help'      => 'e.g. Udemy, Coursera, your school name',
					'wpDefault' => 'siteName',
				),
				'providerUrl'    => array(
					'label'     => 'Provider URL',
					'type'      => 'url',
					'help'      => 'Link to the provider\'s website',
					'wpDefault' => 'siteUrl',
				),
				'coursePrice'    => array(
					'label' => 'Price',
					'type'  => 'text',
					'help'  => 'e.g. 49.99 — use 0 for free courses',
				),
				'courseCurrency' => array(
					'label'   => 'Currency',
					'type'    => 'select',
					'options' => array(
						''    => '— Select —',
						'USD' => 'USD',
						'EUR' => 'EUR',
						'GBP' => 'GBP',
						'CHF' => 'CHF',
						'CAD' => 'CAD',
						'AUD' => 'AUD',
						'JPY' => 'JPY',
					),
				),
			),
		),
		'SoftwareApplication' => array(
			'label'       => 'Software / App',
			'description' => 'Add app details, ratings, and pricing for software reviews',
			'icon'        => 'laptop',
			'fields'      => array(
				'applicationCategory' => array(
					'label'   => 'Category',
					'type'    => 'select',
					'options' => array(
						''                            => '— Select —',
						'GameApplication'             => 'Game',
						'BusinessApplication'         => 'Business',
						'EducationApplication'        => 'Education',
						'LifestyleApplication'        => 'Lifestyle',
						'MultimediaApplication'       => 'Multimedia',
						'UtilitiesApplication'        => 'Utilities',
						'SocialNetworkingApplication' => 'Social Networking',
						'TravelApplication'           => 'Travel',
						'HealthApplication'           => 'Health',
						'FinanceApplication'          => 'Finance',
					),
				),
				'operatingSystem'     => array(
					'label' => 'Operating system',
					'type'  => 'text',
					'help'  => 'e.g. Windows 10, macOS, Android, iOS',
				),
				'appPrice'            => array(
					'label' => 'Price',
					'type'  => 'text',
					'help'  => 'e.g. 9.99 — use 0 for free apps',
				),
				'appCurrency'         => array(
					'label'   => 'Currency',
					'type'    => 'select',
					'options' => array(
						''    => '— Select —',
						'USD' => 'USD',
						'EUR' => 'EUR',
						'GBP' => 'GBP',
						'CHF' => 'CHF',
						'CAD' => 'CAD',
						'AUD' => 'AUD',
						'JPY' => 'JPY',
					),
				),
				'appRatingValue'      => array(
					'label' => 'Rating',
					'type'  => 'text',
					'help'  => 'Average rating out of 5, e.g. 4.2',
				),
				'appReviewCount'      => array(
					'label' => 'Review count',
					'type'  => 'text',
					'help'  => 'Total number of reviews',
				),
			),
		),
		'LocalBusiness'       => array(
			'label'       => 'Local Business',
			'description' => 'Add business address and contact info for multiple locations',
			'icon'        => 'store',
			'fields'      => array(
				'businessName'  => array(
					'label'            => 'Business name',
					'type'             => 'text',
					'required'         => true,
					'source'           => 'location',
					'locationResolver' => 'locationName',
				),
				'streetAddress' => array(
					'label'         => 'Street address',
					'type'          => 'text',
					'source'        => 'location',
					'locationField' => 'street',
				),
				'city'          => array(
					'label'         => 'City',
					'type'          => 'text',
					'source'        => 'location',
					'locationField' => 'city',
				),
				'postalCode'    => array(
					'label'         => 'Postal code',
					'type'          => 'text',
					'source'        => 'location',
					'locationField' => 'postal',
				),
				'country'       => array(
					'label'         => 'Country',
					'type'          => 'text',
					'help'          => 'Two-letter code, e.g. US, DE, GB',
					'source'        => 'location',
					'locationField' => 'country',
				),
				'phone'         => array(
					'label'         => 'Phone',
					'type'          => 'text',
					'help'          => 'Include country code, e.g. +1-555-123-4567',
					'source'        => 'location',
					'locationField' => 'phone',
				),
				'priceRange'    => array(
					'label'         => 'Price range',
					'type'          => 'text',
					'help'          => 'e.g. $, $$, $$$, or 10-50 EUR',
					'source'        => 'location',
					'locationField' => 'price_range',
				),
			),
		),
		'Movie'               => array(
			'label'       => 'Movie',
			'description' => 'Add movie details like director, rating, and duration',
			'icon'        => 'format-video',
			'fields'      => array(
				'director'         => array(
					'label' => 'Director',
					'type'  => 'text',
					'help'  => 'Full name of the director',
				),
				'dateCreated'      => array(
					'label' => 'Release date',
					'type'  => 'date',
				),
				'movieDuration'    => array(
					'label' => 'Duration',
					'type'  => 'text',
					'help'  => 'e.g. 2h 30min',
				),
				'movieRatingValue' => array(
					'label' => 'Rating',
					'type'  => 'text',
					'help'  => 'Average rating, e.g. 8.5',
				),
				'movieReviewCount' => array(
					'label' => 'Review count',
					'type'  => 'text',
					'help'  => 'Total number of reviews',
				),
				'contentRating'    => array(
					'label' => 'Content rating',
					'type'  => 'text',
					'help'  => 'e.g. PG-13, R, FSK 12',
				),
			),
		),
		'Service'             => array(
			'label'       => 'Service',
			'description' => 'Add service details for professional or business services',
			'icon'        => 'admin-tools',
			'fields'      => array(
				'serviceType'  => array(
					'label'     => 'Service type',
					'type'      => 'text',
					'help'      => 'e.g. Plumbing, Web Design, Tax Consulting',
					'wpDefault' => 'postTitle',
				),
				'providerName' => array(
					'label'     => 'Provider name',
					'type'      => 'text',
					'help'      => 'Your company or business name',
					'wpDefault' => 'siteName',
				),
				'areaServed'   => array(
					'label'            => 'Area served',
					'type'             => 'text',
					'help'             => 'e.g. Berlin, Germany or Worldwide',
					'source'           => 'location',
					'locationResolver' => 'serviceAreasText',
				),
				'priceRange'   => array(
					'label'         => 'Price range',
					'type'          => 'text',
					'help'          => 'e.g. $, $$, $$$, or 50-200 EUR/hr',
					'source'        => 'location',
					'locationField' => 'price_range',
				),
			),
		),
	);

	/**
	 * Whether a schema type slug exists in the catalog.
	 *
	 * @param string $type Schema type slug.
	 * @return bool
	 */
	public static function has( string $type ): bool {
		return isset( self::TYPES[ $type ] );
	}

	/**
	 * All registered rich schema type slugs.
	 *
	 * @return array<int, string>
	 */
	public static function keys(): array {
		return array_keys( self::TYPES );
	}

	/**
	 * Field definitions for a rich schema type.
	 *
	 * @param string $type Schema type slug.
	 * @return array<string, array<string, mixed>>
	 */
	public static function fields( string $type ): array {
		return self::TYPES[ $type ]['fields'] ?? array();
	}

	/**
	 * Normalize schema data to canonical type and field keys.
	 *
	 * Preserves the configured schema.org casing (for example `FAQPage`,
	 * `startDate`, `ratingValue`) while still accepting older lowercased keys
	 * written by previous buggy saves.
	 *
	 * @param array<array-key, mixed> $value Raw schema data (keys may be non-string when meta is malformed).
	 * @return array<string, mixed> Normalized schema data.
	 */
	public static function normalize_schema_data( array $value ): array {
		$sanitized = array();

		foreach ( $value as $raw_type_key => $type_data ) {
			// Guard against non-string keys, e.g. when meta is an empty string
			// that PHP casts to array( 0 => '' ).
			if ( ! is_string( $raw_type_key ) ) {
				continue;
			}

			$type_key = self::resolve_schema_type_key( $raw_type_key );
			if ( null === $type_key ) {
				continue;
			}

			if ( ! is_array( $type_data ) ) {
				continue;
			}

			$sanitized_type = array();
			foreach ( $type_data as $raw_field_key => $field_val ) {
				if ( ! is_string( $raw_field_key ) ) {
					continue;
				}

				$field_key = self::resolve_schema_field_key( $type_key, $raw_field_key );
				if ( null === $field_key ) {
					continue;
				}

				if ( is_bool( $field_val ) ) {
					$sanitized_type[ $field_key ] = $field_val;
				} elseif ( is_array( $field_val ) ) {
					// Repeater fields (FAQ items).
					$sanitized_type[ $field_key ] = array_map(
						static function ( mixed $item ): array {
							if ( ! is_array( $item ) ) {
								return array();
							}
							return array_map( 'sanitize_text_field', $item );
						},
						$field_val
					);
				} else {
					// Use the textarea sanitizer so multi-line fields (e.g. Recipe
					// ingredients/instructions, one item per line) keep their
					// newlines; it is harmless for single-line values.
					$sanitized_type[ $field_key ] = sanitize_textarea_field( (string) $field_val );
				}
			}

			$sanitized[ $type_key ] = $sanitized_type;
		}

		return $sanitized;
	}

	/**
	 * Resolve a stored schema type key to the configured canonical key.
	 *
	 * @param string $type_key Raw stored type key.
	 * @return string|null Canonical type key when recognized.
	 */
	private static function resolve_schema_type_key( string $type_key ): ?string {
		if ( isset( self::TYPES[ $type_key ] ) ) {
			return $type_key;
		}

		$normalized_type_key = sanitize_key( $type_key );

		foreach ( self::keys() as $candidate ) {
			if ( sanitize_key( $candidate ) === $normalized_type_key ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * Resolve a stored schema field key to the configured canonical key.
	 *
	 * @param string $type_key  Canonical schema type key.
	 * @param string $field_key Raw stored field key.
	 * @return string|null Canonical field key when recognized.
	 */
	private static function resolve_schema_field_key( string $type_key, string $field_key ): ?string {
		if ( '_location_id' === $field_key ) {
			return $field_key;
		}

		$fields = self::fields( $type_key );

		if ( isset( $fields[ $field_key ] ) ) {
			return $field_key;
		}

		$normalized_field_key = sanitize_key( $field_key );

		foreach ( array_keys( $fields ) as $candidate ) {
			if ( sanitize_key( $candidate ) === $normalized_field_key ) {
				return $candidate;
			}
		}

		return null;
	}
}
