<?php
/**
 * Rich schema type definitions and payload normalization.
 *
 * @package PressWOW\SEO\Features\SchemaPost
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\SchemaPost;

/**
 * Catalog of supported per-post rich schema types and payload sanitization.
 */
final class Schema_Type_Catalog {

	/** @var array<string, string> */
	private const CURRENCIES = array(
		'USD' => 'USD',
		'EUR' => 'EUR',
		'GBP' => 'GBP',
		'CHF' => 'CHF',
		'CAD' => 'CAD',
		'AUD' => 'AUD',
		'JPY' => 'JPY',
	);

	/** @var array<string, array<string, string>> */
	private const OPTION_SETS = array(
		'currency'        => self::CURRENCIES,
		'opt_currency'    => array( '' => '— Select —' ) + self::CURRENCIES,
		'availability'    => array(
			''             => '— Select —',
			'InStock'      => 'In Stock',
			'OutOfStock'   => 'Out of Stock',
			'PreOrder'     => 'Pre-Order',
			'Discontinued' => 'Discontinued',
		),
		'attendance'      => array(
			''        => '— Select —',
			'Offline' => 'Offline',
			'Online'  => 'Online',
			'Mixed'   => 'Mixed',
		),
		'event_status'    => array(
			''            => '— Select —',
			'Scheduled'   => 'Scheduled',
			'Cancelled'   => 'Cancelled',
			'Rescheduled' => 'Rescheduled',
			'Postponed'   => 'Postponed',
		),
		'employment_type' => array(
			''           => '— Select —',
			'FULL_TIME'  => 'Full-time',
			'PART_TIME'  => 'Part-time',
			'CONTRACTOR' => 'Contractor',
			'TEMPORARY'  => 'Temporary',
			'INTERN'     => 'Intern',
		),
		'salary_unit'     => array(
			''      => '— Select —',
			'HOUR'  => 'Per hour',
			'DAY'   => 'Per day',
			'WEEK'  => 'Per week',
			'MONTH' => 'Per month',
			'YEAR'  => 'Per year',
		),
		'app_category'    => array(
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
	);

	/**
	 * Compact schema type definitions.
	 *
	 * Type tuple: [label, description, icon, fields].
	 * Field tuple: [label, type, help?, flag_or_source?, option_set?].
	 * Flags/sources: 'required', 'loc:<resolver>', 'locField:<key>', 'wp:<default>'.
	 *
	 * @var array<string, array{0: string, 1: string, 2: string, 3: array<string, array<int, string>>}>
	 */
	private const TYPE_SPECS = array(
		'Product'             => array(
			'Product',
			'Add price, availability, and reviews for products you sell or review',
			'cart',
			array(
				'price'        => array( 'Price', 'text', 'e.g. 29.99', 'required' ),
				'currency'     => array( 'Currency', 'select', '', 'required', 'currency' ),
				'availability' => array( 'Availability', 'select', '', '', 'availability' ),
				'brand'        => array( 'Brand', 'text', 'e.g. Apple, Nike, Samsung' ),
				'sku'          => array( 'SKU', 'text', 'Your unique product identifier' ),
				'ratingValue'  => array( 'Rating', 'text', 'Average rating, e.g. 4.5' ),
				'reviewCount'  => array( 'Review count', 'text', 'Total number of reviews' ),
			),
		),
		'Event'               => array(
			'Event',
			'Add dates, location, and ticket info for events',
			'calendar-alt',
			array(
				'startDate'          => array( 'Start date/time', 'datetime-local', '', 'required' ),
				'endDate'            => array( 'End date/time', 'datetime-local' ),
				'locationName'       => array( 'Location name', 'text', 'e.g. Madison Square Garden', 'loc:locationName' ),
				'locationAddress'    => array( 'Location address', 'text', 'Full address including city and country', 'loc:formattedAddress' ),
				'attendanceMode'     => array( 'Attendance', 'select', '', '', 'attendance' ),
				'virtualLocationUrl' => array( 'Virtual event URL', 'url', 'URL for online attendance — used when Attendance is Online or Mixed' ),
				'eventStatus'        => array( 'Status', 'select', '', '', 'event_status' ),
				'offerPrice'         => array( 'Ticket price', 'text', 'e.g. 49.00 — use 0 for free events' ),
				'offerCurrency'      => array( 'Ticket currency', 'select', '', '', 'opt_currency' ),
				'offerUrl'           => array( 'Ticket URL', 'url', 'Link to buy tickets' ),
				'performerName'      => array( 'Performer', 'text', 'e.g. Taylor Swift, The Rolling Stones' ),
			),
		),
		'Recipe'              => array(
			'Recipe',
			'Add cooking time, ingredients, and nutrition for recipes',
			'food',
			array(
				'prepTime'       => array( 'Prep time', 'number', 'In minutes' ),
				'cookTime'       => array( 'Cook time', 'number', 'In minutes' ),
				'totalTime'      => array( 'Total time', 'number', 'In minutes — leave empty to auto-calculate' ),
				'recipeYield'    => array( 'Servings', 'text', 'e.g. 4 servings, 12 cookies' ),
				'recipeCategory' => array( 'Category', 'text', 'e.g. Dessert, Main Course, Appetizer' ),
				'recipeCuisine'  => array( 'Cuisine', 'text', 'e.g. Italian, Mexican, Japanese' ),
				'ingredients'    => array( 'Ingredients', 'textarea', 'One ingredient per line, e.g. 200g flour' ),
				'instructions'   => array( 'Instructions', 'textarea', 'One step per line' ),
				'calories'       => array( 'Calories', 'text', 'Per serving, e.g. 250' ),
			),
		),
		'VideoObject'         => array(
			'Video',
			'Add video details like duration and thumbnail for video content',
			'video-alt3',
			array(
				'videoUrl'     => array( 'Video URL', 'url', 'e.g. https://youtube.com/watch?v=...', 'required' ),
				'thumbnailUrl' => array( 'Thumbnail URL', 'url', 'URL to the preview image' ),
				'duration'     => array( 'Duration', 'text', 'e.g. 5:30 or 1:02:15' ),
				'embedUrl'     => array( 'Embed URL', 'url', 'e.g. https://youtube.com/embed/...' ),
			),
		),
		'JobPosting'          => array(
			'Job Listing',
			'Add job details so they appear in Google for Jobs',
			'businessperson',
			array(
				'hiringOrg'      => array( 'Hiring organization', 'text', '', 'required|loc:locationName' ),
				'jobLocation'    => array( 'Location', 'text', 'e.g. Berlin, Germany', 'loc:formattedAddress' ),
				'isRemote'       => array( 'Remote position', 'checkbox' ),
				'employmentType' => array( 'Employment type', 'select', '', '', 'employment_type' ),
				'salaryMin'      => array( 'Salary min', 'text', 'Lowest salary offered, e.g. 50000' ),
				'salaryMax'      => array( 'Salary max', 'text', 'Highest salary offered, e.g. 70000' ),
				'salaryCurrency' => array( 'Salary currency', 'select', '', '', 'opt_currency' ),
				'salaryUnit'     => array( 'Salary unit', 'select', '', '', 'salary_unit' ),
				'validThrough'   => array( 'Valid through', 'date', 'When the listing expires' ),
			),
		),
		'Course'              => array(
			'Course',
			'Add course details for educational or training content',
			'welcome-learn-more',
			array(
				'providerName'   => array( 'Provider name', 'text', 'e.g. Udemy, Coursera, your school name', 'wp:siteName' ),
				'providerUrl'    => array( 'Provider URL', 'url', 'Link to the provider\'s website', 'wp:siteUrl' ),
				'coursePrice'    => array( 'Price', 'text', 'e.g. 49.99 — use 0 for free courses' ),
				'courseCurrency' => array( 'Currency', 'select', '', '', 'opt_currency' ),
			),
		),
		'SoftwareApplication' => array(
			'Software / App',
			'Add app details, ratings, and pricing for software reviews',
			'laptop',
			array(
				'applicationCategory' => array( 'Category', 'select', '', '', 'app_category' ),
				'operatingSystem'     => array( 'Operating system', 'text', 'e.g. Windows 10, macOS, Android, iOS' ),
				'appPrice'            => array( 'Price', 'text', 'e.g. 9.99 — use 0 for free apps' ),
				'appCurrency'         => array( 'Currency', 'select', '', '', 'opt_currency' ),
				'appRatingValue'      => array( 'Rating', 'text', 'Average rating out of 5, e.g. 4.2' ),
				'appReviewCount'      => array( 'Review count', 'text', 'Total number of reviews' ),
			),
		),
		'LocalBusiness'       => array(
			'Local Business',
			'Add business address and contact info for multiple locations',
			'store',
			array(
				'businessName'  => array( 'Business name', 'text', '', 'required|loc:locationName' ),
				'streetAddress' => array( 'Street address', 'text', '', 'locField:street' ),
				'city'          => array( 'City', 'text', '', 'locField:city' ),
				'postalCode'    => array( 'Postal code', 'text', '', 'locField:postal' ),
				'country'       => array( 'Country', 'text', 'Two-letter code, e.g. US, DE, GB', 'locField:country' ),
				'phone'         => array( 'Phone', 'text', 'Include country code, e.g. +1-555-123-4567', 'locField:phone' ),
				'priceRange'    => array( 'Price range', 'text', 'e.g. $, $$, $$$, or 10-50 EUR', 'locField:price_range' ),
			),
		),
		'Movie'               => array(
			'Movie',
			'Add movie details like director, rating, and duration',
			'format-video',
			array(
				'director'         => array( 'Director', 'text', 'Full name of the director' ),
				'dateCreated'      => array( 'Release date', 'date' ),
				'movieDuration'    => array( 'Duration', 'text', 'e.g. 2h 30min' ),
				'movieRatingValue' => array( 'Rating', 'text', 'Average rating, e.g. 8.5' ),
				'movieReviewCount' => array( 'Review count', 'text', 'Total number of reviews' ),
				'contentRating'    => array( 'Content rating', 'text', 'e.g. PG-13, R, FSK 12' ),
			),
		),
		'Service'             => array(
			'Service',
			'Add service details for professional or business services',
			'admin-tools',
			array(
				'serviceType'  => array( 'Service type', 'text', 'e.g. Plumbing, Web Design, Tax Consulting', 'wp:postTitle' ),
				'providerName' => array( 'Provider name', 'text', 'Your company or business name', 'wp:siteName' ),
				'areaServed'   => array( 'Area served', 'text', 'e.g. Berlin, Germany or Worldwide', 'loc:serviceAreasText' ),
				'priceRange'   => array( 'Price range', 'text', 'e.g. $, $$, $$$, or 50-200 EUR/hr', 'locField:price_range' ),
			),
		),
	);

	/** @var array<string, array<string, mixed>>|null */
	private static ?array $catalog = null;

	/** @return array<string, array<string, mixed>> */
	public static function all(): array {
		if ( null !== self::$catalog ) {
			return self::$catalog;
		}

		$catalog = array();
		foreach ( self::TYPE_SPECS as $slug => $spec ) {
			$fields = array();
			foreach ( $spec[3] as $key => $tuple ) {
				$def = array(
					'label' => $tuple[0],
					'type'  => $tuple[1],
				);
				if ( '' !== ( $tuple[2] ?? '' ) ) {
					$def['help'] = $tuple[2];
				}
				foreach ( array_filter( explode( '|', $tuple[3] ?? '' ) ) as $flag ) {
					if ( 'required' === $flag ) {
						$def['required'] = true;
					} elseif ( str_starts_with( $flag, 'loc:' ) ) {
						$def['source']           = 'location';
						$def['locationResolver'] = substr( $flag, 4 );
					} elseif ( str_starts_with( $flag, 'locField:' ) ) {
						$def['source']        = 'location';
						$def['locationField'] = substr( $flag, 9 );
					} elseif ( str_starts_with( $flag, 'wp:' ) ) {
						$def['wpDefault'] = substr( $flag, 3 );
					}
				}
				if ( isset( $tuple[4] ) ) {
					$def['options'] = self::OPTION_SETS[ $tuple[4] ];
				}
				$fields[ $key ] = $def;
			}

			$catalog[ $slug ] = array(
				'label'       => $spec[0],
				'description' => $spec[1],
				'icon'        => $spec[2],
				'fields'      => $fields,
			);
		}

		self::$catalog = $catalog;

		return $catalog;
	}

	public static function has( string $type ): bool {
		return isset( self::TYPE_SPECS[ $type ] );
	}

	/** @return array<int, string> */
	public static function keys(): array {
		return array_keys( self::TYPE_SPECS );
	}

	/** @return array<string, array<string, mixed>> */
	public static function fields( string $type ): array {
		return self::all()[ $type ]['fields'] ?? array();
	}

	/**
	 * Sanitize schema data against canonical catalog types and field keys.
	 *
	 * @param array<array-key, mixed> $value Raw schema data.
	 * @return array<string, mixed>
	 */
	public static function normalize_schema_data( array $value ): array {
		$sanitized = array();

		foreach ( $value as $type_key => $type_data ) {
			if ( ! is_string( $type_key ) || ! isset( self::TYPE_SPECS[ $type_key ] ) || ! is_array( $type_data ) ) {
				continue;
			}

			$fields         = self::TYPE_SPECS[ $type_key ][3];
			$sanitized_type = array();

			foreach ( $type_data as $field_key => $field_val ) {
				if ( ! is_string( $field_key ) || ( '_location_id' !== $field_key && ! isset( $fields[ $field_key ] ) ) ) {
					continue;
				}

				if ( is_bool( $field_val ) ) {
					$sanitized_type[ $field_key ] = $field_val;
				} elseif ( is_scalar( $field_val ) || null === $field_val ) {
					$sanitized_type[ $field_key ] = sanitize_textarea_field( (string) $field_val );
				}
			}

			$sanitized[ $type_key ] = $sanitized_type;
		}

		return $sanitized;
	}
}
