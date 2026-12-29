<?php
/**
 * JSON-LD Schema Validator.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

class Schema_Validator {

	/**
	 * Per-type rules as [ required_fields, recommended_fields ].
	 *
	 * @var array<string, array{0: array<int, string>, 1: array<int, string>}>
	 */
	private const SCHEMA_RULES = array(
		'Article'             => array( array(), array( 'headline', 'image', 'datePublished', 'author' ) ),
		'NewsArticle'         => array( array(), array( 'headline', 'image', 'datePublished', 'author' ) ),
		'BlogPosting'         => array( array(), array( 'headline', 'image', 'datePublished', 'author' ) ),
		'Organization'        => array( array(), array( 'name', 'url', 'logo', 'description', 'sameAs' ) ),
		'LocalBusiness'       => array( array( 'name', 'address' ), array( 'telephone', 'url', 'geo', 'openingHoursSpecification', 'image' ) ),
		'Product'             => array( array( 'name' ), array( 'image', 'description', 'offers', 'aggregateRating', 'brand' ) ),
		'FAQPage'             => array( array( 'mainEntity' ), array() ),
		'Event'               => array( array( 'name', 'startDate', 'location' ), array( 'image', 'description', 'endDate', 'offers', 'performer', 'organizer' ) ),
		'WebSite'             => array( array(), array( 'name', 'url', 'potentialAction' ) ),
		'BreadcrumbList'      => array( array( 'itemListElement' ), array() ),
		'VideoObject'         => array( array( 'name', 'uploadDate', 'thumbnailUrl' ), array( 'description', 'contentUrl', 'duration', 'embedUrl' ) ),
		'Recipe'              => array( array( 'name', 'image' ), array( 'author', 'description', 'prepTime', 'cookTime', 'recipeIngredient', 'recipeInstructions' ) ),
		'JobPosting'          => array( array( 'title', 'description', 'datePosted', 'hiringOrganization', 'jobLocation' ), array( 'baseSalary', 'employmentType', 'validThrough' ) ),
		'Review'              => array( array( 'itemReviewed', 'author' ), array( 'reviewRating' ) ),
		'SoftwareApplication' => array( array( 'name' ), array( 'offers', 'aggregateRating', 'applicationCategory' ) ),
		'ProfilePage'         => array( array(), array( 'mainEntity' ) ),
	);

	/**
	 * @param array<string, mixed> $item
	 * @return array{type: string, type_display: string, known: bool, status: string, missing_required: array<int, string>, missing_recommended: array<int, string>, present_required: array<int, string>, present_recommended: array<int, string>}
	 */
	public function validate( array $item ): array {
		$raw_type = $item['@type'] ?? '';
		$type     = $this->resolve_type( $raw_type );
		$rules    = self::SCHEMA_RULES[ $type ] ?? null;
		$known    = null !== $rules;

		list( $present_req, $missing_req ) = $known ? $this->partition_fields( $item, $rules[0] ) : array( array(), array() );
		list( $present_rec, $missing_rec ) = $known ? $this->partition_fields( $item, $rules[1] ) : array( array(), array() );

		return array(
			'type'                => $type,
			'type_display'        => Schema_Graph_Resolver::flatten_type( $raw_type ),
			'known'               => $known,
			'status'              => $known ? Audit_Result::from_counts( count( $missing_req ), count( $missing_rec ) ) : Audit_Result::STATUS_GREEN,
			'missing_required'    => $missing_req,
			'missing_recommended' => $missing_rec,
			'present_required'    => $present_req,
			'present_recommended' => $present_rec,
		);
	}

	/**
	 * @return array{required: array<int, string>, recommended: array<int, string>}|null
	 */
	public static function get_rules( string $type ): ?array {
		if ( ! isset( self::SCHEMA_RULES[ $type ] ) ) {
			return null;
		}
		return array(
			'required'    => self::SCHEMA_RULES[ $type ][0],
			'recommended' => self::SCHEMA_RULES[ $type ][1],
		);
	}

	private function resolve_type( mixed $raw_type ): string {
		if ( ! is_array( $raw_type ) ) {
			return (string) $raw_type;
		}

		$fallback = '';
		foreach ( $raw_type as $candidate ) {
			if ( is_string( $candidate ) && isset( self::SCHEMA_RULES[ $candidate ] ) ) {
				return $candidate;
			}
			if ( '' === $fallback && is_scalar( $candidate ) ) {
				$fallback = (string) $candidate;
			}
		}

		return $fallback;
	}

	/**
	 * @param array<string, mixed> $item
	 * @param array<int, string>   $fields
	 * @return array{0: array<int, string>, 1: array<int, string>}
	 */
	private function partition_fields( array $item, array $fields ): array {
		$present = array();
		$missing = array();

		foreach ( $fields as $field ) {
			$value = $item[ $field ] ?? null;
			if ( null !== $value && '' !== $value && array() !== $value ) {
				$present[] = $field;
			} else {
				$missing[] = $field;
			}
		}

		return array( $present, $missing );
	}
}
