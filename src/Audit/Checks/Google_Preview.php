<?php
/**
 * Combined Google preview check (Search + Knowledge Panel).
 *
 * @package PressWOW\SEO\Audit\Checks
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Audit\Checks;

use PressWOW\SEO\Audit\Meta_Extractor;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Shows how the page would appear in Google Search results and Knowledge Panel.
 */
class Google_Preview extends Abstract_Preview_Check {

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

	public function get_id(): string {
		return 'preview-google';
	}

	public function get_name(): string {
		return __( 'Google', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Preview of how this page appears in Google Search results and Knowledge Panel.', 'presswow-seo' );
	}

	protected function get_validators( string $url ): array {
		return array(
			array(
				'url'   => 'https://search.google.com/test/rich-results?url=' . rawurlencode( $url ),
				'label' => __( 'Rich Results Test →', 'presswow-seo' ),
			),
		);
	}

	protected function render_preview_body( Url_Fetcher $fetcher, Meta_Extractor $meta, string $url, string $body, array &$issues ): string {
		return '<div class="pwseo-preview__grid">'
		. $this->render_search( $meta, $issues )
		. $this->render_knowledge( $meta, $url, $issues )
		. '</div>';
	}

	/**
	 * @param array<int, string> $issues Collected issues (by reference).
	 */
	private function render_search( Meta_Extractor $meta, array &$issues ): string {
		$title       = $meta->get_title();
		$description = $meta->get_description();
		$favicon     = $meta->get_favicon();

		if ( '' === $title ) {
			$issues[] = __( 'Missing title tag', 'presswow-seo' );
		}
		if ( '' === $description ) {
			$issues[] = __( 'Missing meta description', 'presswow-seo' );
		}

		$favicon_html = '<div class="pwseo-serp__favicon-circle">'
		. ( '' !== $favicon
			? '<img class="pwseo-serp__favicon" src="' . esc_url( $favicon ) . '" alt="" width="18" height="18" />'
			: '<span class="pwseo-serp__favicon-placeholder"></span>' )
		. '</div>';

		return '<div class="pwseo-preview__card"><div class="pwseo-preview__card-label">' . esc_html__( 'Search Result', 'presswow-seo' ) . '</div>'
		. '<div class="pwseo-serp"><div class="pwseo-serp__url-row">' . $favicon_html
		. '<div class="pwseo-serp__url-info"><span class="pwseo-serp__site-name">' . esc_html( $meta->get_site_name() ) . '</span>'
		. '<cite class="pwseo-serp__breadcrumb">' . esc_html( $meta->get_breadcrumb() ) . '</cite></div></div>'
		. '<h3 class="pwseo-serp__title">' . esc_html( $this->truncate( '' !== $title ? $title : __( '(No title)', 'presswow-seo' ), 60, '...' ) ) . '</h3>'
		. '<div class="pwseo-serp__description">' . esc_html( $this->truncate( '' !== $description ? $description : __( '(No meta description)', 'presswow-seo' ), 160, '...' ) ) . '</div>'
		. '</div></div>';
	}

	/**
	 * @param array<int, string> $issues Collected issues (by reference).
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

		$name        = (string) ( $org['name'] ?? '' );
		$name        = '' !== $name ? $name : $meta->get_site_name();
		$description = (string) ( $org['description'] ?? $meta->get_best_description() );
		$logo_data   = $org['logo'] ?? '';
		$logo_url    = is_array( $logo_data ) ? (string) ( $logo_data['url'] ?? ( $logo_data['contentUrl'] ?? '' ) ) : ( is_string( $logo_data ) ? $logo_data : '' );
		$site_url    = (string) ( $org['url'] ?? $url );
		$same_as     = $org['sameAs'] ?? array();
		$type        = $org['@type'] ?? '';

		if ( '' === $name ) {
			$issues[] = __( 'Missing organization name', 'presswow-seo' );
		}
		if ( '' === $logo_url ) {
			$issues[] = __( 'Missing logo', 'presswow-seo' );
		}

		$founder    = is_array( $org['founder'] ?? null ) ? (string) ( $org['founder']['name'] ?? '' ) : (string) ( $org['founder'] ?? '' );
		$address    = is_array( $org['address'] ?? null )
		? implode( ', ', array_filter( array( (string) ( $org['address']['streetAddress'] ?? '' ), (string) ( $org['address']['postalCode'] ?? '' ), (string) ( $org['address']['addressLocality'] ?? '' ), (string) ( $org['address']['addressCountry'] ?? '' ) ) ) )
		: (string) ( $org['address'] ?? '' );
		$attributes = array_filter(
			array(
				__( 'Founded', 'presswow-seo' ) => (string) ( $org['foundingDate'] ?? '' ),
				__( 'Founder', 'presswow-seo' ) => $founder,
				__( 'Address', 'presswow-seo' ) => $address,
				__( 'Phone', 'presswow-seo' )   => (string) ( $org['telephone'] ?? '' ),
				__( 'Email', 'presswow-seo' )   => (string) ( $org['email'] ?? '' ),
			),
			static fn( string $val ): bool => '' !== $val
		);
		$type_label = ( is_string( $type ) && '' !== $type && 'WebSite' !== $type )
		? ( preg_replace( '/([a-z])([A-Z])/', '$1 $2', $type ) ?? $type )
		: '';

		$html = '<div class="pwseo-preview__card"><div class="pwseo-preview__card-label">' . esc_html__( 'Knowledge Panel', 'presswow-seo' ) . '</div>'
		. '<div class="pwseo-knowledge"><div class="pwseo-knowledge__header"><div class="pwseo-knowledge__header-text">'
		. '<div class="pwseo-knowledge__title">' . esc_html( '' !== $name ? $name : __( '(No name)', 'presswow-seo' ) ) . '</div>'
		. ( '' !== $type_label ? '<div class="pwseo-knowledge__type">' . esc_html( $type_label ) . '</div>' : '' )
		. '</div>' . ( '' !== $logo_url ? '<img class="pwseo-knowledge__logo" src="' . esc_url( $logo_url ) . '" alt="" />' : '' ) . '</div>';

		if ( '' !== $description ) {
			$html .= '<div class="pwseo-knowledge__description">' . esc_html( $this->truncate( $description, 200, '...' ) ) . '</div>';
		}
		if ( array() !== $attributes ) {
			$html .= '<div class="pwseo-knowledge__attrs">';
			foreach ( $attributes as $label => $value ) {
				$html .= '<div class="pwseo-knowledge__attr"><span class="pwseo-knowledge__attr-label">' . esc_html( $label ) . ':</span> <span class="pwseo-knowledge__attr-value">' . esc_html( $value ) . '</span></div>';
			}
			$html .= '</div>';
		}

		$html .= '<div class="pwseo-knowledge__url">' . esc_html( $site_url ) . '</div>';

		if ( is_array( $same_as ) && array() !== $same_as ) {
			$html .= '<div class="pwseo-knowledge__profiles"><span class="pwseo-knowledge__profiles-label">' . esc_html__( 'Profiles', 'presswow-seo' ) . '</span>';
			foreach ( $same_as as $profile_url ) {
				$profile_str = (string) $profile_url;
				$host        = wp_parse_url( $profile_str, PHP_URL_HOST );
				$domain      = str_replace( 'www.', '', is_string( $host ) ? $host : $profile_str );
				$html       .= '<a class="pwseo-knowledge__profile-link" href="' . esc_url( $profile_str ) . '" target="_blank" rel="noopener">' . esc_html( $domain ) . '</a>';
			}
			$html .= '</div>';
		}

		return $html . '</div></div>';
	}
}
