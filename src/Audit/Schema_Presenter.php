<?php
/**
 * Schema Presenter — renders JSON-LD items as beginner-friendly HTML cards.
 *
 * @package PressWOW\SEO\Audit
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit;

class Schema_Presenter {

	private const MAX_DEPTH = 10;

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

	private const FIELD_LABELS = array(
		'url'                       => 'Website',
		'sameAs'                    => 'Social Profiles',
		'telephone'                 => 'Phone',
		'openingHoursSpecification' => 'Opening Hours',
		'geo'                       => 'Location',
		'datePublished'             => 'Published',
		'dateModified'              => 'Last Updated',
		'mainEntity'                => 'Main Content',
		'offers'                    => 'Pricing',
		'aggregateRating'           => 'Rating',
		'reviewRating'              => 'Rating',
		'itemListElement'           => 'Items',
		'startDate'                 => 'Start Date',
		'endDate'                   => 'End Date',
		'uploadDate'                => 'Upload Date',
		'thumbnailUrl'              => 'Thumbnail',
		'contentUrl'                => 'Video URL',
		'prepTime'                  => 'Prep Time',
		'cookTime'                  => 'Cook Time',
		'recipeIngredient'          => 'Ingredients',
		'recipeInstructions'        => 'Steps',
		'hiringOrganization'        => 'Company',
		'jobLocation'               => 'Location',
		'baseSalary'                => 'Salary',
		'employmentType'            => 'Type',
		'validThrough'              => 'Valid Until',
		'itemReviewed'              => 'Reviewed Item',
		'applicationCategory'       => 'Category',
	);

	private const HIDDEN_FIELDS    = array( '@context', '@id', '@graph', 'potentialAction', 'inLanguage', 'isPartOf', 'mainEntityOfPage', 'breadcrumb', 'speakable', 'significantLink', '@type' );
	private const CARD_FIELD_ORDER = array( 'name', 'headline', 'title', 'description', 'image', 'logo', 'thumbnailUrl', 'url', 'author', 'publisher', 'datePublished', 'dateModified', 'address', 'telephone', 'email', 'location', 'geo', 'sameAs', 'offers', 'aggregateRating', 'brand' );
	private const SOCIAL_DOMAINS   = array(
		'twitter.com'  => 'X',
		'linkedin.com' => 'LinkedIn',
		'youtube.com'  => 'YouTube',
		'tiktok.com'   => 'TikTok',
		'github.com'   => 'GitHub',
	);

	/**
	 * @param array<string, mixed> $item
	 * @param array{type: string, known: bool, status: string, missing_required: array<int, string>, missing_recommended: array<int, string>, present_required: array<int, string>, present_recommended: array<int, string>} $validation
	 */
	public function render_card( array $item, array $validation ): string {
		$type_label = self::TYPE_LABELS[ $validation['type'] ] ?? $this->flatten_type( $item['@type'] ?? '' );
		$html       = '<div class="pwseo-schema-card"><div class="pwseo-schema-card__header"><span class="pwseo-schema-card__type">' . esc_html( $type_label ) . '</span>'
		. ( $validation['known'] ? $this->render_badge( $validation['status'] ) : '' ) . '</div><div class="pwseo-schema-card__fields">';

		$keys = array_merge( array_intersect( self::CARD_FIELD_ORDER, array_keys( $item ) ), array_diff( array_keys( $item ), self::CARD_FIELD_ORDER, self::HIDDEN_FIELDS ) );
		foreach ( $keys as $key ) {
			$k     = (string) $key;
			$html .= '<div class="pwseo-schema-card__field"><span class="pwseo-schema-card__label">' . esc_html( self::FIELD_LABELS[ $k ] ?? ucfirst( $k ) ) . '</span><span class="pwseo-schema-card__value">' . $this->render_field_value( $k, $item[ $key ] ) . '</span></div>';
		}

		$warnings = '';
		foreach ( array( array( $validation['missing_required'], "\u{274C} Missing required: " ), array( $validation['missing_recommended'], "\u{26A0} Missing recommended: " ) ) as list( $fields, $prefix ) ) {
			if ( array() !== $fields ) {
				$warnings .= '<p>' . esc_html( $prefix . implode( ', ', array_map( static fn( string $k ): string => self::FIELD_LABELS[ $k ] ?? ucfirst( $k ), $fields ) ) ) . '</p>';
			}
		}

		return $html . '</div>' . ( '' !== $warnings ? '<div class="pwseo-schema-card__warnings">' . $warnings . '</div>' : '' )
		. '<details class="pwseo-schema-card__raw"><summary>' . esc_html__( 'Show all data', 'presswow-seo' ) . '</summary><div class="pwseo-schema-card__raw-content">' . $this->render_tree( $item ) . '</div></details></div>';
	}

	public function render_tree( mixed $data, int $depth = 0 ): string {
		if ( $depth >= self::MAX_DEPTH ) {
			return '<p class="pwseo-schema__max-depth">' . esc_html__( '(max depth reached)', 'presswow-seo' ) . '</p>';
		}
		if ( ! is_array( $data ) ) {
			return '<span class="pwseo-schema__value">' . $this->render_scalar( $data ) . '</span>';
		}

		$is_list = array_is_list( $data );
		$html    = '<div class="pwseo-schema__tree">';
		foreach ( $data as $key => $value ) {
			if ( $is_list ) {
				$html .= is_array( $value )
				? $this->render_tree_node( esc_html( $this->get_array_item_label( $value, $key ) ), $value, $depth + 1 )
				: '<div class="pwseo-schema__leaf">' . $this->render_scalar( $value ) . '</div>';
				continue;
			}
			$k = (string) $key;
			if ( '@type' === $k || '@context' === $k || ! is_array( $value ) ) {
				$html .= '<div class="pwseo-schema__leaf"><code class="pwseo-schema__key">' . esc_html( $k ) . '</code>: ' . $this->render_scalar( is_array( $value ) ? $this->flatten_type( $value ) : $value ) . '</div>';
				continue;
			}
			/* translators: %d: number of items */
			$count = array_is_list( $value ) ? ' <span class="pwseo-schema__count">(' . sprintf( esc_html__( '%d items', 'presswow-seo' ), count( $value ) ) . ')</span>' : '';
			$html .= $this->render_tree_node( esc_html( $k ) . $count, $value, $depth + 1 );
		}
		return $html . '</div>';
	}

	public function render_scalar( mixed $value ): string {
		return match ( true ) {
			is_bool( $value )                       => '<code class="pwseo-schema__bool">' . ( $value ? 'true' : 'false' ) . '</code>',
			null === $value                         => '<code class="pwseo-schema__null">null</code>',
			is_int( $value ) || is_float( $value )  => '<code class="pwseo-schema__number">' . esc_html( (string) $value ) . '</code>',
			$this->is_http_url( (string) $value )   => $this->ext_link( (string) $value, (string) $value, 'pwseo-schema__link' ),
			default                                 => esc_html( (string) $value ),
		};
	}

	/** @param array<string, mixed> $item */
	public function get_array_item_label( array $item, int|string $index ): string {
		/* translators: %d: item number (1-based) */
		return isset( $item['@type'] ) ? $this->flatten_type( $item['@type'] ) : sprintf( __( 'Item %d', 'presswow-seo' ), (int) $index + 1 );
	}

	public function flatten_type( mixed $value ): string {
		return Schema_Graph_Resolver::flatten_type( $value );
	}

	private function ext_link( string $url, string $label, string $class_name = '' ): string {
		return '<a href="' . esc_url( $url ) . '"' . ( '' !== $class_name ? ' class="' . esc_attr( $class_name ) . '"' : '' ) . ' target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a>';
	}

	private function render_tree_node( string $summary_html, mixed $value, int $next_depth ): string {
		return '<details class="pwseo-schema__node"><summary class="pwseo-schema__summary">' . $summary_html . '</summary>' . $this->render_tree( $value, $next_depth ) . '</details>';
	}

	private function render_badge( string $status ): string {
		$label = match ( $status ) {
			'green'  => "\u{2713} " . __( 'Valid', 'presswow-seo' ),
			'yellow' => "\u{26A0} " . __( 'Incomplete', 'presswow-seo' ),
			'red'    => "\u{2717} " . __( 'Issues', 'presswow-seo' ),
			default  => null,
		};
		return null === $label ? '' : ' <span class="pwseo-schema-card__badge pwseo-schema-card__badge--' . $status . '">' . esc_html( $label ) . '</span>';
	}

	private function is_http_url( string $value ): bool {
		return str_starts_with( $value, 'http://' ) || str_starts_with( $value, 'https://' );
	}

	private function render_field_value( string $key, mixed $value ): string {
		if ( 'sameAs' === $key && is_array( $value ) ) {
			$links = array_map( fn( string $u ): string => $this->ext_link( $u, $this->extract_domain( $u ) ), array_filter( $value, 'is_string' ) );
			return array() === $links ? esc_html__( '(empty)', 'presswow-seo' ) : implode( ', ', $links );
		}
		if ( 'address' === $key && is_array( $value ) && ! array_is_list( $value ) ) {
			$parts = array_filter( array_map( static fn( string $f ): string => is_string( $value[ $f ] ?? null ) ? $value[ $f ] : '', array( 'streetAddress', 'addressLocality', 'postalCode', 'addressCountry' ) ) );
			return array() !== $parts ? esc_html( implode( ', ', $parts ) ) : ( ! empty( $value['name'] ) ? esc_html( (string) $value['name'] ) : esc_html__( '(address)', 'presswow-seo' ) );
		}
		if ( in_array( $key, array( 'image', 'logo', 'thumbnailUrl' ), true ) ) {
			$candidate = is_array( $value ) ? ( $value['url'] ?? $value['@id'] ?? null ) : ( is_string( $value ) && $this->is_http_url( $value ) ? $value : null );
			return is_string( $candidate )
			? '<img src="' . esc_url( $candidate ) . '" alt="" loading="lazy"> ' . $this->render_truncated_link( $candidate )
			: ( is_array( $value ) ? $this->render_array_value( $value ) : esc_html( (string) $value ) );
		}
		if ( is_array( $value ) ) {
			return $this->render_array_value( $value );
		}
		if ( is_bool( $value ) ) {
			return esc_html( $value ? __( 'Yes', 'presswow-seo' ) : __( 'No', 'presswow-seo' ) );
		}
		return is_string( $value ) && $this->is_http_url( $value ) ? $this->render_truncated_link( $value ) : esc_html( (string) $value );
	}

	/** @param array<mixed> $value */
	private function render_array_value( array $value ): string {
		if ( array() !== $value && array_is_list( $value ) && count( array_filter( $value, 'is_string' ) ) === count( $value ) ) {
			return esc_html( implode( ', ', $value ) );
		}
		if ( is_string( $value['name'] ?? null ) ) {
			return esc_html( $value['name'] );
		}
		if ( isset( $value['@type'] ) ) {
			return esc_html( '@type: ' . $this->flatten_type( $value['@type'] ) );
		}
		/* translators: %d: number of items */
		return esc_html( sprintf( __( '%d items', 'presswow-seo' ), count( $value ) ) );
	}

	private function render_truncated_link( string $url ): string {
		$display = preg_replace( '#^https?://(www\.)?#', '', $url ) ?? $url;
		return $this->ext_link( $url, strlen( $display ) > 60 ? substr( $display, 0, 57 ) . '...' : $display );
	}

	private function extract_domain( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return $url;
		}
		$host = str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		foreach ( self::SOCIAL_DOMAINS as $domain => $label ) {
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return $label;
			}
		}
		$parts = explode( '.', $host );
		return ucfirst( count( $parts ) >= 2 ? $parts[ count( $parts ) - 2 ] : $host );
	}
}
