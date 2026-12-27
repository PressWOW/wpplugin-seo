<?php
/**
 * JSON-LD Schema Validator.
 *
 * Validates JSON-LD schema items against Google's required and recommended
 * fields for rich-result eligibility.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

/**
 * Validates individual JSON-LD schema items against known type rules.
 */
class Schema_Validator {

	/**
	 * Validation rules per schema @type.
	 *
	 * Each entry maps a Schema.org type to its required and recommended fields
	 * based on Google's structured data documentation.
	 *
	 * @var array<string, array{ required: array<int, string>, recommended: array<int, string> }>
	 */
	private const SCHEMA_RULES = array(
		'Article'             => array(
			'required'    => array(),
			'recommended' => array( 'headline', 'image', 'datePublished', 'author' ),
		),
		'NewsArticle'         => array(
			'required'    => array(),
			'recommended' => array( 'headline', 'image', 'datePublished', 'author' ),
		),
		'BlogPosting'         => array(
			'required'    => array(),
			'recommended' => array( 'headline', 'image', 'datePublished', 'author' ),
		),
		'Organization'        => array(
			'required'    => array(),
			'recommended' => array( 'name', 'url', 'logo', 'description', 'sameAs' ),
		),
		'LocalBusiness'       => array(
			'required'    => array( 'name', 'address' ),
			'recommended' => array( 'telephone', 'url', 'geo', 'openingHoursSpecification', 'image' ),
		),
		'Product'             => array(
			'required'    => array( 'name' ),
			'recommended' => array( 'image', 'description', 'offers', 'aggregateRating', 'brand' ),
		),
		'FAQPage'             => array(
			'required'    => array( 'mainEntity' ),
			'recommended' => array(),
		),
		'Event'               => array(
			'required'    => array( 'name', 'startDate', 'location' ),
			'recommended' => array( 'image', 'description', 'endDate', 'offers', 'performer', 'organizer' ),
		),
		'WebSite'             => array(
			'required'    => array(),
			'recommended' => array( 'name', 'url', 'potentialAction' ),
		),
		'BreadcrumbList'      => array(
			'required'    => array( 'itemListElement' ),
			'recommended' => array(),
		),
		'VideoObject'         => array(
			'required'    => array( 'name', 'uploadDate', 'thumbnailUrl' ),
			'recommended' => array( 'description', 'contentUrl', 'duration', 'embedUrl' ),
		),
		'Recipe'              => array(
			'required'    => array( 'name', 'image' ),
			'recommended' => array( 'author', 'description', 'prepTime', 'cookTime', 'recipeIngredient', 'recipeInstructions' ),
		),
		'JobPosting'          => array(
			'required'    => array( 'title', 'description', 'datePosted', 'hiringOrganization', 'jobLocation' ),
			'recommended' => array( 'baseSalary', 'employmentType', 'validThrough' ),
		),
		'Review'              => array(
			'required'    => array( 'itemReviewed', 'author' ),
			'recommended' => array( 'reviewRating' ),
		),
		'SoftwareApplication' => array(
			'required'    => array( 'name' ),
			'recommended' => array( 'offers', 'aggregateRating', 'applicationCategory' ),
		),
		'ProfilePage'         => array(
			'required'    => array(),
			'recommended' => array( 'mainEntity' ),
		),
	);

	/**
	 * Validate a single JSON-LD item against known schema rules.
	 *
	 * @param array<string, mixed> $item A single JSON-LD item (after @graph flattening).
	 *
	 * @return array{
	 *     type: string,
	 *     known: bool,
	 *     status: string,
	 *     missing_required: array<int, string>,
	 *     missing_recommended: array<int, string>,
	 *     present_required: array<int, string>,
	 *     present_recommended: array<int, string>,
	 * }
	 */
	public function validate( array $item ): array {
		$raw_type = $item['@type'] ?? '';
		$type     = $this->resolve_type( $raw_type );
		$rules    = self::SCHEMA_RULES[ $type ] ?? null;

		// Unknown type — return green with known = false.
		if ( null === $rules ) {
			return array(
				'type'                => $type,
				'type_display'        => $this->flatten_type( $raw_type ),
				'known'               => false,
				'status'              => 'green',
				'missing_required'    => array(),
				'missing_recommended' => array(),
				'present_required'    => array(),
				'present_recommended' => array(),
			);
		}

		$missing_required    = array();
		$missing_recommended = array();
		$present_required    = array();
		$present_recommended = array();

		foreach ( $rules['required'] as $field ) {
			if ( $this->field_present( $item, $field ) ) {
				$present_required[] = $field;
			} else {
				$missing_required[] = $field;
			}
		}

		foreach ( $rules['recommended'] as $field ) {
			if ( $this->field_present( $item, $field ) ) {
				$present_recommended[] = $field;
			} else {
				$missing_recommended[] = $field;
			}
		}

		// Determine status.
		if ( ! empty( $missing_required ) ) {
			$status = 'red';
		} elseif ( ! empty( $missing_recommended ) ) {
			$status = 'yellow';
		} else {
			$status = 'green';
		}

		return array(
			'type'                => $type,
			'type_display'        => $this->flatten_type( $raw_type ),
			'known'               => true,
			'status'              => $status,
			'missing_required'    => $missing_required,
			'missing_recommended' => $missing_recommended,
			'present_required'    => $present_required,
			'present_recommended' => $present_recommended,
		);
	}

	/**
	 * Get the validation rules for a given schema type.
	 *
	 * @param string $type Schema.org @type value (e.g. 'Article').
	 *
	 * @return array{ required: array<int, string>, recommended: array<int, string> }|null
	 */
	public static function get_rules( string $type ): ?array {
		return self::SCHEMA_RULES[ $type ] ?? null;
	}

	/**
	 * Resolve a raw @type value to the first known type in the registry.
	 *
	 * If @type is an array (multi-type), returns the first type that exists
	 * in SCHEMA_RULES. Falls back to the first element if none match.
	 *
	 * @param mixed $raw_type The @type value from JSON-LD.
	 *
	 * @return string The resolved type string.
	 */
	private function resolve_type( mixed $raw_type ): string {
		if ( ! is_array( $raw_type ) ) {
			return (string) $raw_type;
		}

		// Multi-type: find the first known type.
		foreach ( $raw_type as $candidate ) {
			if ( is_string( $candidate ) && isset( self::SCHEMA_RULES[ $candidate ] ) ) {
				return $candidate;
			}
		}

		// No known type found — return the first scalar element.
		foreach ( $raw_type as $candidate ) {
			if ( is_scalar( $candidate ) ) {
				return (string) $candidate;
			}
		}

		return '';
	}

	/**
	 * Flatten a @type value to a display string.
	 *
	 * @param mixed $raw_type The @type value from JSON-LD.
	 *
	 * @return string Comma-separated type string.
	 */
	private function flatten_type( mixed $raw_type ): string {
		if ( ! is_array( $raw_type ) ) {
			return (string) $raw_type;
		}

		return implode( ', ', array_map( 'strval', array_filter( $raw_type, 'is_scalar' ) ) );
	}

	/**
	 * Check whether a field is meaningfully present in a JSON-LD item.
	 *
	 * A field is considered present if it exists in the item and its value
	 * is not null, empty string, or empty array.
	 *
	 * @param array<string, mixed> $item  The JSON-LD item.
	 * @param string               $field The field name to check.
	 *
	 * @return bool True if the field is present and non-empty.
	 */
	private function field_present( array $item, string $field ): bool {
		if ( ! isset( $item[ $field ] ) ) {
			return false;
		}

		$value = $item[ $field ];

		if ( '' === $value ) {
			return false;
		}

		if ( is_array( $value ) && 0 === count( $value ) ) {
			return false;
		}

		return true;
	}
}
