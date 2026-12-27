<?php
/**
 * Combined Google preview check (Search + Knowledge Panel).
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Meta_Extractor;
use PressWOW\SEO\Audit\Url_Fetcher;
use PressWOW\SEO\Contracts\Audit_Check_Interface;

/**
 * Shows how the page would appear in Google Search results and Knowledge Panel.
 */
class Google_Preview implements Audit_Check_Interface {

	public function get_id(): string {
		return 'preview-google';
	}

	public function get_category(): string {
		return 'preview';
	}

	public function get_name(): string {
		return __( 'Google', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Preview of how this page appears in Google Search results and Knowledge Panel.', 'presswow-seo' );
	}

	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result {
		$body = $fetcher->get_body( $url );

		if ( '' === $body ) {
			return new Audit_Result(
				Audit_Result::STATUS_RED,
				'<p>' . esc_html__( 'Could not fetch the page.', 'presswow-seo' ) . '</p>'
			);
		}

		$meta   = new Meta_Extractor( $body, $url );
		$issues = array();

		$search_html    = $this->render_search( $meta, $url, $issues );
		$knowledge_html = $this->render_knowledge( $meta, $url, $issues );

		$html  = '<div class="pwseo-preview__grid">';
		$html .= $search_html;
		if ( '' !== $knowledge_html ) {
			$html .= $knowledge_html;
		}
		$html .= '</div>';

		// Validator links.
		$html .= '<div class="pwseo-preview__validators">';
		$html .= '<a href="' . esc_url( 'https://search.google.com/test/rich-results?url=' . rawurlencode( $url ) ) . '" target="_blank" rel="noopener">';
		$html .= esc_html__( 'Rich Results Test →', 'presswow-seo' ) . '</a>';
		$html .= '</div>';

		if ( ! empty( $issues ) ) {
			$unique = array_unique( $issues );
			$html  .= '<p class="pwseo-preview__issues">⚠ ' . esc_html( implode( ', ', $unique ) ) . '</p>';
		}

		$status = Audit_Result::STATUS_GREEN;
		if ( count( array_unique( $issues ) ) >= 3 ) {
			$status = Audit_Result::STATUS_RED;
		} elseif ( ! empty( $issues ) ) {
			$status = Audit_Result::STATUS_YELLOW;
		}

		return new Audit_Result( $status, $html );
	}

	/**
	 * Render Google Search (SERP) preview card.
	 *
	 * @param Meta_Extractor     $meta   Meta extractor.
	 * @param string             $url    Audited URL.
	 * @param array<int, string> $issues Collected issues (by reference).
	 * @return string HTML.
	 */
	private function render_search( Meta_Extractor $meta, string $url, array &$issues ): string {
		$title       = $meta->get_title();
		$description = $meta->get_description();
		$breadcrumb  = $meta->get_breadcrumb();
		$favicon     = $meta->get_favicon();
		$site_name   = $meta->get_site_name();

		if ( '' === $title ) {
			$issues[] = __( 'Missing title tag', 'presswow-seo' );
		}
		if ( '' === $description ) {
			$issues[] = __( 'Missing meta description', 'presswow-seo' );
		}

		// Favicon inside circular container (Google's current style).
		$favicon_html = '<div class="pwseo-serp__favicon-circle">';
		if ( '' !== $favicon ) {
			$favicon_html .= '<img class="pwseo-serp__favicon" src="' . esc_url( $favicon ) . '" alt="" width="18" height="18" />';
		} else {
			$favicon_html .= '<span class="pwseo-serp__favicon-placeholder"></span>';
		}
		$favicon_html .= '</div>';

		$display_title = '' !== $title ? $title : __( '(No title)', 'presswow-seo' );
		$display_desc  = '' !== $description ? $description : __( '(No meta description)', 'presswow-seo' );

		// Truncate like Google does.
		if ( mb_strlen( $display_title ) > 60 ) {
			$display_title = mb_substr( $display_title, 0, 57 ) . '...';
		}
		if ( mb_strlen( $display_desc ) > 160 ) {
			$display_desc = mb_substr( $display_desc, 0, 157 ) . '...';
		}

		$html  = '<div class="pwseo-preview__card">';
		$html .= '<div class="pwseo-preview__card-label">' . esc_html__( 'Search Result', 'presswow-seo' ) . '</div>';
		$html .= '<div class="pwseo-serp">';
		$html .= '<div class="pwseo-serp__url-row">';
		$html .= $favicon_html;
		$html .= '<div class="pwseo-serp__url-info">';
		$html .= '<span class="pwseo-serp__site-name">' . esc_html( $site_name ) . '</span>';
		$html .= '<cite class="pwseo-serp__breadcrumb">' . esc_html( $breadcrumb ) . '</cite>';
		$html .= '</div>';
		$html .= '</div>';
		$html .= '<h3 class="pwseo-serp__title">' . esc_html( $display_title ) . '</h3>';
		$html .= '<div class="pwseo-serp__description">' . esc_html( $display_desc ) . '</div>';
		$html .= '</div></div>';

		return $html;
	}

	/**
	 * Schema types considered for the Knowledge Panel (including subtypes).
	 *
	 * @var array<int, string>
	 */
	private const KNOWLEDGE_TYPES = array(
		'Organization',
		'LocalBusiness',
		'ProfessionalService',
		'Restaurant',
		'Store',
		'MedicalBusiness',
		'LegalService',
		'FinancialService',
		'RealEstateAgent',
		'TravelAgency',
		'AutoRepair',
		'Corporation',
		'NGO',
		'EducationalOrganization',
		'GovernmentOrganization',
		'WebSite',
	);

	/**
	 * Render Google Knowledge Panel preview card.
	 *
	 * Returns empty string if no organization-like schema found.
	 *
	 * @param Meta_Extractor     $meta   Meta extractor.
	 * @param string             $url    Audited URL.
	 * @param array<int, string> $issues Collected issues (by reference).
	 * @return string HTML or empty string.
	 */
	private function render_knowledge( Meta_Extractor $meta, string $url, array &$issues ): string {
		$org = null;
		foreach ( self::KNOWLEDGE_TYPES as $schema_type ) {
			$org = $meta->get_json_ld_by_type( $schema_type );
			if ( null !== $org ) {
				break;
			}
		}

		if ( null === $org ) {
			return '';
		}

		$name        = $org['name'] ?? '';
		$description = $org['description'] ?? $meta->get_best_description();
		$logo_data   = $org['logo'] ?? '';
		$logo_url    = '';
		$site_url    = $org['url'] ?? $url;
		$same_as     = $org['sameAs'] ?? array();
		$type        = $org['@type'] ?? '';

		if ( is_array( $logo_data ) ) {
			$logo_url = $logo_data['url'] ?? ( $logo_data['contentUrl'] ?? '' );
		} elseif ( is_string( $logo_data ) ) {
			$logo_url = $logo_data;
		}

		if ( '' === $name ) {
			$name = $meta->get_site_name();
		}

		if ( '' === $name ) {
			$issues[] = __( 'Missing organization name', 'presswow-seo' );
		}
		if ( '' === $logo_url ) {
			$issues[] = __( 'Missing logo', 'presswow-seo' );
		}

		$display_desc = $description;
		if ( mb_strlen( $display_desc ) > 200 ) {
			$display_desc = mb_substr( $display_desc, 0, 197 ) . '...';
		}

		// Extract structured attributes from schema.
		$attributes = array();

		$founding_date = $org['foundingDate'] ?? '';
		if ( '' !== $founding_date ) {
			$attributes[ __( 'Founded', 'presswow-seo' ) ] = $founding_date;
		}

		$founder = $org['founder'] ?? '';
		if ( is_array( $founder ) ) {
			$founder = $founder['name'] ?? '';
		}
		if ( '' !== $founder ) {
			$attributes[ __( 'Founder', 'presswow-seo' ) ] = $founder;
		}

		$address = $org['address'] ?? '';
		if ( is_array( $address ) ) {
			$parts   = array_filter(
				array(
					$address['streetAddress'] ?? '',
					$address['postalCode'] ?? '',
					$address['addressLocality'] ?? '',
					$address['addressCountry'] ?? '',
				)
			);
			$address = implode( ', ', $parts );
		}
		if ( '' !== $address ) {
			$attributes[ __( 'Address', 'presswow-seo' ) ] = $address;
		}

		$phone = $org['telephone'] ?? '';
		if ( '' !== $phone ) {
			$attributes[ __( 'Phone', 'presswow-seo' ) ] = $phone;
		}

		$email = $org['email'] ?? '';
		if ( '' !== $email ) {
			$attributes[ __( 'Email', 'presswow-seo' ) ] = $email;
		}

		// Human-readable type label.
		$type_label = '';
		if ( is_string( $type ) && '' !== $type && 'WebSite' !== $type ) {
			$type_label = preg_replace( '/([a-z])([A-Z])/', '$1 $2', $type ) ?? $type;
		}

		$html  = '<div class="pwseo-preview__card">';
		$html .= '<div class="pwseo-preview__card-label">' . esc_html__( 'Knowledge Panel', 'presswow-seo' ) . '</div>';
		$html .= '<div class="pwseo-knowledge">';

		// Header: title + logo on the right (Google's actual layout).
		$html .= '<div class="pwseo-knowledge__header">';
		$html .= '<div class="pwseo-knowledge__header-text">';
		$html .= '<div class="pwseo-knowledge__title">' . esc_html( '' !== $name ? $name : __( '(No name)', 'presswow-seo' ) ) . '</div>';
		if ( '' !== $type_label ) {
			$html .= '<div class="pwseo-knowledge__type">' . esc_html( $type_label ) . '</div>';
		}
		$html .= '</div>';
		if ( '' !== $logo_url ) {
			$html .= '<img class="pwseo-knowledge__logo" src="' . esc_url( $logo_url ) . '" alt="" />';
		}
		$html .= '</div>';

		// Description.
		if ( '' !== $display_desc ) {
			$html .= '<div class="pwseo-knowledge__description">' . esc_html( $display_desc ) . '</div>';
		}

		// Structured attributes (Founded, Headquarters, etc.).
		if ( ! empty( $attributes ) ) {
			$html .= '<div class="pwseo-knowledge__attrs">';
			foreach ( $attributes as $label => $value ) {
				$html .= '<div class="pwseo-knowledge__attr">';
				$html .= '<span class="pwseo-knowledge__attr-label">' . esc_html( $label ) . ':</span> ';
				$html .= '<span class="pwseo-knowledge__attr-value">' . esc_html( $value ) . '</span>';
				$html .= '</div>';
			}
			$html .= '</div>';
		}

		// Website URL.
		$html .= '<div class="pwseo-knowledge__url">' . esc_html( $site_url ) . '</div>';

		// Social profiles.
		if ( ! empty( $same_as ) && is_array( $same_as ) ) {
			$html .= '<div class="pwseo-knowledge__profiles">';
			$html .= '<span class="pwseo-knowledge__profiles-label">' . esc_html__( 'Profiles', 'presswow-seo' ) . '</span>';
			foreach ( (array) $same_as as $profile_url ) {
				$parsed_domain = wp_parse_url( (string) $profile_url, PHP_URL_HOST );
				$domain        = is_string( $parsed_domain ) ? $parsed_domain : $profile_url;
				$domain        = str_replace( 'www.', '', (string) $domain );
				$html         .= '<a class="pwseo-knowledge__profile-link" href="' . esc_url( (string) $profile_url ) . '" target="_blank" rel="noopener">' . esc_html( $domain ) . '</a>';
			}
			$html .= '</div>';
		}

		$html .= '</div></div>';

		return $html;
	}
}
