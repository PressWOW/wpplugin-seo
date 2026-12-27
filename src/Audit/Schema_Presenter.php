<?php
/**
 * Schema Presenter — renders JSON-LD items as beginner-friendly HTML cards.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

/**
 * Renders JSON-LD schema items as human-readable HTML cards with
 * validation badges, field labels, and a collapsed raw data view.
 */
class Schema_Presenter {

	/**
	 * Maximum recursion depth for tree rendering.
	 */
	private const MAX_DEPTH = 10;

	/**
	 * Maps @type to human-readable names.
	 *
	 * @var array<string, string>
	 */
	private const TYPE_LABELS = array(
		'Organization'        => 'Business / Organization',
		'LocalBusiness'       => 'Local Business',
		'WebSite'             => 'Website Info',
		'WebPage'             => 'Page Info',
		'BreadcrumbList'      => 'Navigation Path',
		'Article'             => 'Article',
		'NewsArticle'         => 'News Article',
		'BlogPosting'         => 'Blog Post',
		'FAQPage'             => 'FAQ',
		'Product'             => 'Product',
		'Event'               => 'Event',
		'Person'              => 'Person',
		'VideoObject'         => 'Video',
		'ImageObject'         => 'Image',
		'SearchAction'        => 'Site Search',
		'AggregateRating'     => 'Rating Summary',
		'Review'              => 'Review',
		'ItemList'            => 'List',
		'CollectionPage'      => 'Collection Page',
		'ProfilePage'         => 'Profile Page',
		'SoftwareApplication' => 'App / Software',
		'Recipe'              => 'Recipe',
		'JobPosting'          => 'Job Posting',
		'HowTo'               => 'How-To Guide',
	);

	/**
	 * Maps JSON-LD keys to human-readable labels.
	 *
	 * @var array<string, string>
	 */
	private const FIELD_LABELS = array(
		'name'                      => 'Name',
		'url'                       => 'Website',
		'logo'                      => 'Logo',
		'image'                     => 'Image',
		'description'               => 'Description',
		'sameAs'                    => 'Social Profiles',
		'address'                   => 'Address',
		'telephone'                 => 'Phone',
		'email'                     => 'Email',
		'openingHoursSpecification' => 'Opening Hours',
		'geo'                       => 'Location',
		'author'                    => 'Author',
		'datePublished'             => 'Published',
		'dateModified'              => 'Last Updated',
		'headline'                  => 'Headline',
		'mainEntity'                => 'Main Content',
		'publisher'                 => 'Publisher',
		'offers'                    => 'Pricing',
		'aggregateRating'           => 'Rating',
		'reviewRating'              => 'Rating',
		'itemListElement'           => 'Items',
		'startDate'                 => 'Start Date',
		'endDate'                   => 'End Date',
		'location'                  => 'Location',
		'performer'                 => 'Performer',
		'organizer'                 => 'Organizer',
		'uploadDate'                => 'Upload Date',
		'thumbnailUrl'              => 'Thumbnail',
		'contentUrl'                => 'Video URL',
		'duration'                  => 'Duration',
		'prepTime'                  => 'Prep Time',
		'cookTime'                  => 'Cook Time',
		'recipeIngredient'          => 'Ingredients',
		'recipeInstructions'        => 'Steps',
		'title'                     => 'Title',
		'hiringOrganization'        => 'Company',
		'jobLocation'               => 'Location',
		'baseSalary'                => 'Salary',
		'employmentType'            => 'Type',
		'validThrough'              => 'Valid Until',
		'brand'                     => 'Brand',
		'itemReviewed'              => 'Reviewed Item',
		'applicationCategory'       => 'Category',
	);

	/**
	 * Fields hidden from card view (only shown in raw tree).
	 *
	 * @var array<int, string>
	 */
	private const HIDDEN_FIELDS = array(
		'@context',
		'@id',
		'@graph',
		'potentialAction',
		'inLanguage',
		'isPartOf',
		'mainEntityOfPage',
		'breadcrumb',
		'speakable',
		'significantLink',
	);

	/**
	 * Preferred field order in card view.
	 *
	 * @var array<int, string>
	 */
	private const CARD_FIELD_ORDER = array(
		'name',
		'headline',
		'title',
		'description',
		'image',
		'logo',
		'thumbnailUrl',
		'url',
		'author',
		'publisher',
		'datePublished',
		'dateModified',
		'address',
		'telephone',
		'email',
		'location',
		'geo',
		'sameAs',
		'offers',
		'aggregateRating',
		'brand',
	);

	/**
	 * Known social domains mapped to display names.
	 *
	 * @var array<string, string>
	 */
	private const SOCIAL_DOMAINS = array(
		'facebook.com'  => 'Facebook',
		'twitter.com'   => 'X',
		'x.com'         => 'X',
		'instagram.com' => 'Instagram',
		'linkedin.com'  => 'LinkedIn',
		'youtube.com'   => 'YouTube',
		'tiktok.com'    => 'TikTok',
		'pinterest.com' => 'Pinterest',
		'github.com'    => 'GitHub',
		'substack.com'  => 'Substack',
	);

	/**
	 * Image-type field keys that should render as thumbnails.
	 *
	 * @var array<int, string>
	 */
	private const IMAGE_FIELDS = array(
		'image',
		'logo',
		'thumbnailUrl',
	);

	/**
	 * Render a JSON-LD item as a beginner-friendly HTML card.
	 *
	 * @param array<string, mixed> $item       A single JSON-LD item.
	 * @param array{
	 *     type: string,
	 *     known: bool,
	 *     status: string,
	 *     missing_required: array<int, string>,
	 *     missing_recommended: array<int, string>,
	 *     present_required: array<int, string>,
	 *     present_recommended: array<int, string>,
	 * }                          $validation Validation result from Schema_Validator.
	 *
	 * @return string Rendered HTML.
	 */
	public function render_card( array $item, array $validation ): string {
		$resolved_type = $validation['type'];
		$type_display  = $this->flatten_type( $item['@type'] ?? '' );
		$type_label    = self::TYPE_LABELS[ $resolved_type ] ?? $type_display;

		$html = '<div class="pwseo-schema-card">';

		// --- Header ---
		$html .= '<div class="pwseo-schema-card__header">';
		$html .= '<span class="pwseo-schema-card__type">' . esc_html( $type_label ) . '</span>';

		if ( true === $validation['known'] ) {
			$status = $validation['status'];
			$html  .= $this->render_badge( $status );
		}

		$html .= '</div>';

		// --- Fields ---
		$html .= '<div class="pwseo-schema-card__fields">';

		$rendered_keys = array();

		// Render ordered fields first.
		foreach ( self::CARD_FIELD_ORDER as $key ) {
			if ( ! array_key_exists( $key, $item ) ) {
				continue;
			}
			$rendered_keys[ $key ] = true;
			$html                 .= $this->render_field_row( $key, $item[ $key ] );
		}

		// Render remaining non-hidden fields.
		foreach ( $item as $key => $value ) {
			if ( isset( $rendered_keys[ $key ] ) ) {
				continue;
			}
			if ( in_array( $key, self::HIDDEN_FIELDS, true ) ) {
				continue;
			}
			if ( '@type' === $key ) {
				continue;
			}
			$html .= $this->render_field_row( (string) $key, $value );
		}

		$html .= '</div>';

		// --- Validation warnings ---
		$missing_required    = $validation['missing_required'];
		$missing_recommended = $validation['missing_recommended'];

		if ( ! empty( $missing_required ) || ! empty( $missing_recommended ) ) {
			$label_fn = fn( string $key ): string => $this->get_field_label( $key );
			$html    .= '<div class="pwseo-schema-card__warnings">';

			if ( ! empty( $missing_required ) ) {
				$labels = array_map( $label_fn, $missing_required );
				$html  .= '<p>' . esc_html( "\u{274C} Missing required: " . implode( ', ', $labels ) ) . '</p>';
			}

			if ( ! empty( $missing_recommended ) ) {
				$labels = array_map( $label_fn, $missing_recommended );
				$html  .= '<p>' . esc_html( "\u{26A0} Missing recommended: " . implode( ', ', $labels ) ) . '</p>';
			}

			$html .= '</div>';
		}

		// --- Collapsed raw tree ---
		$html .= '<details class="pwseo-schema-card__raw">';
		$html .= '<summary>' . esc_html__( 'Show all data', 'presswow-seo' ) . '</summary>';
		$html .= '<div class="pwseo-schema-card__raw-content">';
		$html .= $this->render_tree( $item );
		$html .= '</div>';
		$html .= '</details>';

		$html .= '</div>';

		return $html;
	}

	/**
	 * Render a JSON-LD data structure as a collapsible HTML tree.
	 *
	 * @param mixed $data  The data to render.
	 * @param int   $depth Current recursion depth.
	 *
	 * @return string The rendered HTML.
	 */
	public function render_tree( mixed $data, int $depth = 0 ): string {
		if ( $depth >= self::MAX_DEPTH ) {
			return '<p class="pwseo-schema__max-depth">'
			. esc_html__( '(max depth reached)', 'presswow-seo' )
			. '</p>';
		}

		if ( ! is_array( $data ) ) {
			return '<span class="pwseo-schema__value">' . $this->render_scalar( $data ) . '</span>';
		}

		$is_sequential = array_is_list( $data );
		$html          = '<div class="pwseo-schema__tree">';

		foreach ( $data as $key => $value ) {
			if ( $is_sequential ) {
				// Sequential array items.
				if ( is_array( $value ) ) {
					$item_label = $this->get_array_item_label( $value, $key );
					$html      .= '<details class="pwseo-schema__node">';
					$html      .= '<summary class="pwseo-schema__summary">' . esc_html( $item_label ) . '</summary>';
					$html      .= $this->render_tree( $value, $depth + 1 );
					$html      .= '</details>';
				} else {
					$html .= '<div class="pwseo-schema__leaf">'
					. $this->render_scalar( $value )
					. '</div>';
				}
			} else {
				// Associative object keys.
				$key_str = (string) $key;

				if ( '@type' === $key_str || '@context' === $key_str ) {
					// Plain key-value, not expandable.
					$display_value = is_array( $value ) ? $this->flatten_type( $value ) : $value;
					$html         .= '<div class="pwseo-schema__leaf">'
					. '<code class="pwseo-schema__key">' . esc_html( $key_str ) . '</code>: '
					. $this->render_scalar( $display_value )
					. '</div>';
				} elseif ( is_array( $value ) ) {
					if ( array_is_list( $value ) ) {
						$item_count = count( $value );
						$summary    = esc_html( $key_str ) . ' <span class="pwseo-schema__count">('
						. sprintf(
								/* translators: %d: number of items */
							esc_html__( '%d items', 'presswow-seo' ),
							$item_count
						)
						. ')</span>';
					} else {
						$summary = esc_html( $key_str );
					}

					$html .= '<details class="pwseo-schema__node">';
					$html .= '<summary class="pwseo-schema__summary">' . $summary . '</summary>';
					$html .= $this->render_tree( $value, $depth + 1 );
					$html .= '</details>';
				} else {
					// Scalar value.
					$html .= '<div class="pwseo-schema__leaf">'
					. '<code class="pwseo-schema__key">' . esc_html( $key_str ) . '</code>: '
					. $this->render_scalar( $value )
					. '</div>';
				}
			}
		}

		$html .= '</div>';

		return $html;
	}

	/**
	 * Render a scalar value with appropriate formatting.
	 *
	 * URLs become clickable links, other values are escaped text.
	 *
	 * @param mixed $value The scalar value.
	 *
	 * @return string The rendered HTML.
	 */
	public function render_scalar( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return '<code class="pwseo-schema__bool">' . ( $value ? 'true' : 'false' ) . '</code>';
		}

		if ( null === $value ) {
			return '<code class="pwseo-schema__null">null</code>';
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return '<code class="pwseo-schema__number">' . esc_html( (string) $value ) . '</code>';
		}

		$str = (string) $value;

		// URLs: render as clickable links.
		if ( str_starts_with( $str, 'http://' ) || str_starts_with( $str, 'https://' ) ) {
			return '<a href="' . esc_url( $str ) . '" class="pwseo-schema__link" target="_blank" rel="noopener noreferrer">'
			. esc_html( $str )
			. '</a>';
		}

		return esc_html( $str );
	}

	/**
	 * Get a label for an array item (used in sequential arrays).
	 *
	 * @param array<string, mixed> $item  The array item.
	 * @param int|string           $index The item index.
	 *
	 * @return string The label.
	 */
	public function get_array_item_label( array $item, int|string $index ): string {
		if ( isset( $item['@type'] ) ) {
			return $this->flatten_type( $item['@type'] );
		}

		return sprintf(
			/* translators: %d: item number (1-based) */
			__( 'Item %d', 'presswow-seo' ),
			(int) $index + 1
		);
	}

	/**
	 * Safely flatten a JSON-LD @type or @context value to a string.
	 *
	 * Handles nested arrays that would cause implode() warnings.
	 *
	 * @param mixed $value The @type or @context value.
	 *
	 * @return string
	 */
	public function flatten_type( mixed $value ): string {
		if ( ! is_array( $value ) ) {
			return (string) $value;
		}

		return implode( ', ', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) );
	}

	/**
	 * Render a validation status badge.
	 *
	 * @param string $status One of 'green', 'yellow', 'red'.
	 *
	 * @return string Badge HTML.
	 */
	private function render_badge( string $status ): string {
		return match ( $status ) {
			'green'  => ' <span class="pwseo-schema-card__badge pwseo-schema-card__badge--green">'
			. esc_html( "\u{2713} " . __( 'Valid', 'presswow-seo' ) ) . '</span>',
			'yellow' => ' <span class="pwseo-schema-card__badge pwseo-schema-card__badge--yellow">'
			. esc_html( "\u{26A0} " . __( 'Incomplete', 'presswow-seo' ) ) . '</span>',
			'red'    => ' <span class="pwseo-schema-card__badge pwseo-schema-card__badge--red">'
			. esc_html( "\u{2717} " . __( 'Issues', 'presswow-seo' ) ) . '</span>',
			default  => '',
		};
	}

	/**
	 * Render a single field row for the card view.
	 *
	 * @param string $key   The JSON-LD field key.
	 * @param mixed  $value The field value.
	 *
	 * @return string HTML for the field row.
	 */
	private function render_field_row( string $key, mixed $value ): string {
		$label = $this->get_field_label( $key );

		return '<div class="pwseo-schema-card__field">'
		. '<span class="pwseo-schema-card__label">' . esc_html( $label ) . '</span>'
		. '<span class="pwseo-schema-card__value">' . $this->render_field_value( $key, $value ) . '</span>'
		. '</div>';
	}

	/**
	 * Get a human-readable label for a JSON-LD field key.
	 *
	 * @param string $key The JSON-LD field key.
	 *
	 * @return string The human-readable label.
	 */
	private function get_field_label( string $key ): string {
		return self::FIELD_LABELS[ $key ] ?? ucfirst( $key );
	}

	/**
	 * Render a field value based on its type and the field key.
	 *
	 * @param string $key   The JSON-LD field key.
	 * @param mixed  $value The field value.
	 *
	 * @return string Rendered HTML for the value.
	 */
	private function render_field_value( string $key, mixed $value ): string {
		// sameAs arrays: show domain names with links.
		if ( 'sameAs' === $key && is_array( $value ) ) {
			return $this->render_same_as( $value );
		}

		// Address objects: join into a single line.
		if ( 'address' === $key && is_array( $value ) && ! array_is_list( $value ) ) {
			return $this->render_address( $value );
		}

		// Image fields with URL string: render as thumbnail + link.
		if ( in_array( $key, self::IMAGE_FIELDS, true ) ) {
			return $this->render_image_field( $value );
		}

		// Arrays.
		if ( is_array( $value ) ) {
			return $this->render_array_value( $value );
		}

		// Booleans.
		if ( is_bool( $value ) ) {
			return esc_html( $value ? __( 'Yes', 'presswow-seo' ) : __( 'No', 'presswow-seo' ) );
		}

		// Strings starting with http: render as link.
		if ( is_string( $value ) && ( str_starts_with( $value, 'http://' ) || str_starts_with( $value, 'https://' ) ) ) {
			return $this->render_truncated_link( $value );
		}

		// Other scalars.
		return esc_html( (string) $value );
	}

	/**
	 * Render a sameAs array as domain-name links.
	 *
	 * @param array<int, mixed> $urls The sameAs array values.
	 *
	 * @return string HTML with comma-separated domain links.
	 */
	private function render_same_as( array $urls ): string {
		$parts = array();

		foreach ( $urls as $url ) {
			if ( ! is_string( $url ) ) {
				continue;
			}
			$domain  = $this->extract_domain( $url );
			$parts[] = '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">'
			. esc_html( $domain ) . '</a>';
		}

		if ( empty( $parts ) ) {
			return esc_html__( '(empty)', 'presswow-seo' );
		}

		return implode( ', ', $parts );
	}

	/**
	 * Render an address object as a single line.
	 *
	 * @param array<string, mixed> $address The address object.
	 *
	 * @return string Escaped address string.
	 */
	private function render_address( array $address ): string {
		$parts = array();

		foreach ( array( 'streetAddress', 'addressLocality', 'postalCode', 'addressCountry' ) as $field ) {
			if ( ! empty( $address[ $field ] ) && is_string( $address[ $field ] ) ) {
				$parts[] = $address[ $field ];
			}
		}

		if ( empty( $parts ) ) {
			// Fallback: show the name if present.
			if ( ! empty( $address['name'] ) ) {
				return esc_html( (string) $address['name'] );
			}
			return esc_html__( '(address)', 'presswow-seo' );
		}

		return esc_html( implode( ', ', $parts ) );
	}

	/**
	 * Render an image field value as a thumbnail and/or link.
	 *
	 * @param mixed $value The image field value.
	 *
	 * @return string Rendered HTML.
	 */
	private function render_image_field( mixed $value ): string {
		// Extract URL from different formats.
		$url = null;

		if ( is_string( $value ) && ( str_starts_with( $value, 'http://' ) || str_starts_with( $value, 'https://' ) ) ) {
			$url = $value;
		} elseif ( is_array( $value ) ) {
			if ( isset( $value['url'] ) && is_string( $value['url'] ) ) {
				$url = $value['url'];
			} elseif ( isset( $value['@id'] ) && is_string( $value['@id'] ) ) {
				$url = $value['@id'];
			}
		}

		if ( null === $url ) {
			// Not a recognisable URL — fall back to generic rendering.
			if ( is_array( $value ) ) {
				return $this->render_array_value( $value );
			}
			return esc_html( (string) $value );
		}

		return '<img src="' . esc_url( $url ) . '" alt="" loading="lazy"> '
		. $this->render_truncated_link( $url );
	}

	/**
	 * Render a generic array value for card display.
	 *
	 * @param array<mixed> $value The array value.
	 *
	 * @return string Rendered HTML.
	 */
	private function render_array_value( array $value ): string {
		// Sequential array of strings: join with comma.
		if ( array_is_list( $value ) && ! empty( $value ) && is_string( $value[0] ) ) {
			$all_strings = true;
			foreach ( $value as $item ) {
				if ( ! is_string( $item ) ) {
					$all_strings = false;
					break;
				}
			}
			if ( $all_strings ) {
				return esc_html( implode( ', ', $value ) );
			}
		}

		// Object with name property.
		if ( isset( $value['name'] ) && is_string( $value['name'] ) ) {
			return esc_html( $value['name'] );
		}

		// Object with @type property.
		if ( isset( $value['@type'] ) ) {
			return esc_html( '@type: ' . $this->flatten_type( $value['@type'] ) );
		}

		// Fallback: count items.
		$count = count( $value );
		return esc_html(
			sprintf(
				/* translators: %d: number of items */
				__( '%d items', 'presswow-seo' ),
				$count
			)
		);
	}

	/**
	 * Render a URL as a clickable link with truncated display text.
	 *
	 * @param string $url The full URL.
	 *
	 * @return string HTML anchor tag.
	 */
	private function render_truncated_link( string $url ): string {
		$display = preg_replace( '#^https?://(www\.)?#', '', $url ) ?? $url;
		if ( strlen( $display ) > 60 ) {
			$display = substr( $display, 0, 57 ) . '...';
		}

		return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">'
		. esc_html( $display ) . '</a>';
	}

	/**
	 * Extract a human-readable domain name from a URL.
	 *
	 * @param string $url The URL to extract from.
	 *
	 * @return string The domain display name (e.g. "Facebook", "LinkedIn").
	 */
	private function extract_domain( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		if ( ! is_string( $host ) || '' === $host ) {
			return $url;
		}

		// Strip www. prefix.
		$host = preg_replace( '/^www\./', '', $host );
		if ( ! is_string( $host ) ) {
			return $url;
		}

		// Check known social domains.
		foreach ( self::SOCIAL_DOMAINS as $domain => $label ) {
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return $label;
			}
		}

		// Fallback: capitalize the domain name.
		$parts = explode( '.', $host );
		if ( count( $parts ) >= 2 ) {
			// Use the second-level domain, e.g. "example" from "example.com".
			return ucfirst( $parts[ count( $parts ) - 2 ] );
		}

		return ucfirst( $host );
	}
}
