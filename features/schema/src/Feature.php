<?php
/**
 * Schema feature.
 *
 * @package PressWOW\SEO\Features\Schema
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\Schema;

use PressWOW\SEO\Contracts\Admin_Feature_Interface;
use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Graph_Node_Provider;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\Settings_UI;
use PressWOW\SEO\Features\SocialProfiles\Feature as Social_Profiles;
use PressWOW\SEO\Options\Settings_Repository;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Schema_Nodes;
use PressWOW\SEO\Schema\Site_Entity;

/**
 * Contributes the site-level Organization/LocalBusiness, logo ImageObject, and WebSite nodes.
 */
class Feature implements Feature_Interface, Admin_Feature_Interface, Settings_Feature_Interface, Graph_Node_Provider {

	/** @var array<string, string> */
	private const ORG_TEXT_MAP = array(
		'legalName'     => 'pwseo_schema_org_legal_name',
		'alternateName' => 'pwseo_schema_org_alternate_name',
		'foundingDate'  => 'pwseo_schema_org_founding_date',
		'vatID'         => 'pwseo_schema_org_vat_id',
		'taxID'         => 'pwseo_schema_org_tax_id',
		'slogan'        => 'pwseo_schema_org_slogan',
	);

	/** @var array<string, string> */
	private const LOCATION_SCALAR_MAP = array(
		'price_range'         => 'priceRange',
		'currencies_accepted' => 'currenciesAccepted',
		'payment_accepted'    => 'paymentAccepted',
		'slogan'              => 'slogan',
	);

	/** @var array<string, true> */
	private const AREA_TYPES = array(
		'City'    => true,
		'State'   => true,
		'Country' => true,
	);

	private ?Graph_Collector $graph_collector = null;

	public function __construct( private Language_Provider_Interface $language_provider ) {}

	public function set_graph_collector( Graph_Collector $c ): void {
		$this->graph_collector = $c;
	}

	public function get_name(): string {
		return __( 'Your Website & Business', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Tell search engines about your website, company, and business location.', 'presswow-seo' );
	}

	public function register_hooks(): void {
		if ( ! is_admin() && null !== $this->graph_collector ) {
			$this->graph_collector->register_provider( $this, 10 );
		}
	}

	public function register_admin_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_media' ) );
	}

	public function enqueue_media( mixed $hook ): void {
		if ( 'settings_page_pwseo-settings' === $hook ) {
			wp_enqueue_media();
		}
	}

	/** @return array<int, array<string, mixed>> */
	public function provide_nodes( Schema_Context $context ): array {
		$logo_node = null;
		$org       = $this->build_organization_node( $context, $logo_node );

		return array_values( array_filter( array( $org, $logo_node, $this->build_website_node( $context ) ) ) );
	}

	/**
	 * @param array<string, mixed>|null $logo_node Logo ImageObject node, set by reference.
	 * @return array<string, mixed>|null
	 */
	private function build_organization_node( Schema_Context $context, ?array &$logo_node ): ?array {
		$repo        = Settings_Repository::shared();
		$location_id = $repo->string( 'pwseo_schema_location' );
		$location    = '' !== $location_id ? ( Schema_Nodes::get_valid_locations()[ $location_id ] ?? null ) : null;
		if ( Site_Entity::is_person() && null === $location ) {
			return null;
		}

		$home = $context->get_home_url();
		if ( null !== $location ) {
			$type        = ! empty( $location['is_local'] ) ? (string) ( $location['business_type'] ?? 'LocalBusiness' ) : 'Organization';
			$name        = Schema_Nodes::resolve_location_field( $location, 'name', 'name_custom', (string) get_bloginfo( 'name' ) );
			$url         = Schema_Nodes::resolve_location_field( $location, 'url', 'url_custom', $home );
			$logo_id     = ! empty( $location['logo_custom'] ) ? absint( $location['logo'] ?? 0 ) : (int) get_theme_mod( 'custom_logo', 0 );
			$raw_logo    = $logo_id > 0 ? wp_get_attachment_url( $logo_id ) : false;
			$logo_url    = is_string( $raw_logo ) ? $raw_logo : '';
			$description = Schema_Nodes::resolve_location_field( $location, 'description', 'desc_custom', (string) get_bloginfo( 'description' ) );
			$email       = Schema_Nodes::resolve_location_field( $location, 'email', 'email_custom', (string) get_option( 'admin_email' ) );
			$phone       = (string) ( $location['phone'] ?? '' );
		} else {
			$identity    = Site_Entity::org_identity( $this->language_provider );
			$type        = 'Organization';
			$name        = $identity['name'];
			$url         = $identity['url'];
			$logo_id     = $identity['logo_id'];
			$logo_url    = $identity['logo_url'];
			$description = $this->resolve_site_description( $context->get_language() );
			$email       = $repo->string( 'pwseo_schema_org_email' );
			$phone       = $repo->string( 'pwseo_schema_org_phone' );
		}

		$data = array(
			'@type' => $type,
			'@id'   => Schema_Ids::organization( $home ),
			'name'  => $name,
			'url'   => $url,
		);
		if ( $logo_id > 0 && '' !== $logo_url ) {
			$logo_ref      = Schema_Ids::ref( Schema_Ids::logo( $home ) );
			$logo_node     = Schema_Nodes::image_object_from_attachment( Schema_Ids::logo( $home ), $logo_id, $logo_url );
			$data['logo']  = $logo_ref;
			$data['image'] = $logo_ref;
		}
		foreach (
			array(
				'inLanguage'  => $context->get_locale(),
				'description' => $description,
				'email'       => $email,
				'telephone'   => $phone,
			) as $prop => $value
		) {
			if ( '' !== $value ) {
				$data[ $prop ] = $value;
			}
		}

		$profiles = Social_Profiles::get_profiles();
		if ( array() !== $profiles ) {
			$data['sameAs'] = array_values( $profiles );
		}
		if ( null !== $location ) {
			$this->add_location_extensions( $data, $location );
		}

		foreach ( self::ORG_TEXT_MAP as $prop => $option_key ) {
			$value = ! isset( $data[ $prop ] ) ? $repo->string( $option_key ) : '';
			if ( '' !== $value ) {
				$data[ $prop ] = $value;
			}
		}
		$employees = $repo->string( 'pwseo_schema_org_employees' );
		if ( '' !== $employees ) {
			$data['numberOfEmployees'] = array(
				'@type' => 'QuantitativeValue',
				'value' => $employees,
			);
		}
		$image_id  = $repo->int( 'pwseo_schema_org_image' );
		$image_url = $image_id > 0 ? wp_get_attachment_url( $image_id ) : false;
		if ( is_string( $image_url ) && '' !== $image_url ) {
			$data['image'] = isset( $data['image'] ) ? array( $data['image'], $image_url ) : $image_url;
		}

		return $data;
	}

	/**
	 * @param array<string, mixed> $data     Organization node.
	 * @param array<string, mixed> $location Location data.
	 */
	private function add_location_extensions( array &$data, array $location ): void {
		$address = Schema_Nodes::postal_address( $location );
		if ( null !== $address ) {
			$data['address'] = $address;
		}
		if ( '' !== ( $location['lat'] ?? '' ) && '' !== ( $location['lng'] ?? '' ) ) {
			$data['geo'] = array(
				'@type'     => 'GeoCoordinates',
				'latitude'  => (float) $location['lat'],
				'longitude' => (float) $location['lng'],
			);
		}
		$hours = is_array( $location['hours'] ?? null ) ? Schema_Nodes::opening_hours( $location['hours'] ) : array();
		if ( array() !== $hours ) {
			$data['openingHoursSpecification'] = $hours;
		}
		$areas = is_array( $location['service_areas'] ?? null ) ? Schema_Nodes::service_areas( $location['service_areas'] ) : array();
		if ( array() !== $areas ) {
			$data['areaServed'] = array_map(
				static fn( array $area ): array => array(
					'@type' => isset( self::AREA_TYPES[ $area['@type'] ] ) ? $area['@type'] : 'City',
					'name'  => $area['name'],
				),
				$areas
			);
		}
		foreach ( self::LOCATION_SCALAR_MAP as $loc_key => $schema_prop ) {
			if ( '' !== (string) ( $location[ $loc_key ] ?? '' ) ) {
				$data[ $schema_prop ] = (string) $location[ $loc_key ];
			}
		}
	}

	/** @return array<string, mixed>|null */
	private function build_website_node( Schema_Context $context ): ?array {
		$repo = Settings_Repository::shared();
		if ( ! $repo->bool( 'pwseo_schema_website_enabled', true ) ) {
			return null;
		}

		$home = $context->get_home_url();
		$data = array(
			'@type'     => 'WebSite',
			'@id'       => Schema_Ids::website( $home ),
			'url'       => $home,
			'name'      => (string) get_bloginfo( 'name' ),
			'publisher' => Site_Entity::ref( $home ),
		);
		foreach (
			array(
				'inLanguage'    => $context->get_locale(),
				'description'   => $this->resolve_site_description( $context->get_language() ),
				'alternateName' => $repo->string( 'pwseo_schema_website_alternate_name' ),
			) as $prop => $value
		) {
			if ( '' !== $value ) {
				$data[ $prop ] = $value;
			}
		}
		if ( $repo->bool( 'pwseo_schema_website_searchbox' ) ) {
			$data['potentialAction'] = array(
				'@type'       => 'SearchAction',
				'target'      => trailingslashit( $home ) . '?s={search_term_string}',
				'query-input' => 'required name=search_term_string',
			);
		}

		return $data;
	}

	private function resolve_site_description( string $lang ): string {
		$repo        = Settings_Repository::shared();
		$description = $repo->bool( 'pwseo_schema_org_desc_custom' ) ? $repo->string( "pwseo_schema_org_description_{$lang}" ) : '';

		return '' !== $description ? $description : (string) get_bloginfo( 'description' );
	}

	public function render_settings(): void {
		$repo            = Settings_Repository::shared();
		$site_represents = Site_Entity::represents();
		$is_multilingual = $this->language_provider->is_multilingual();
		$default_lang    = $this->language_provider->get_active_languages()[0] ?? 'en';
		$wp_logo_id      = (int) get_theme_mod( 'custom_logo', 0 );
		$logo_custom     = $repo->bool( 'pwseo_schema_org_logo_custom' );
		$locations       = Schema_Nodes::get_valid_locations();
		$override_label  = $is_multilingual ? __( 'Use custom values per language', 'presswow-seo' ) : __( 'Use a custom value instead', 'presswow-seo' );

		Settings_UI::section( __( 'Site Representation', 'presswow-seo' ), false );
		$this->render_select(
			'pwseo-schema-site-represents',
			'pwseo_schema_site_represents',
			__( 'This website represents', 'presswow-seo' ),
			$site_represents,
			array(
				'organization' => __( 'An organization or company', 'presswow-seo' ),
				'person'       => __( 'An individual person', 'presswow-seo' ),
			),
			__( 'Does this website represent an organization/company or an individual person? This sets the main entity search engines associate with your site.', 'presswow-seo' ),
			'pwseo-field__input pwseo-site-represents-toggle'
		);

		$user_options = array( '0' => __( 'First administrator (default)', 'presswow-seo' ) );
		foreach ( get_users( array( 'fields' => array( 'ID', 'display_name' ) ) ) as $user ) {
			$user_options[ (string) $user->ID ] = (string) $user->display_name;
		}
		$this->render_select(
			'pwseo-schema-site-person-user',
			'pwseo_schema_site_person_user',
			__( 'Person', 'presswow-seo' ),
			(string) $repo->int( 'pwseo_schema_site_person_user' ),
			$user_options,
			__( 'Which WordPress user is the person this website represents?', 'presswow-seo' ),
			'pwseo-field__input',
			'pwseo-site-person-field',
			'person' !== $site_represents
		);

		Settings_UI::section( __( 'Your Website', 'presswow-seo' ) );
		$identity_fields = array(
			array( __( 'Name', 'presswow-seo' ), 'pwseo_schema_org_name_custom', 'pwseo_schema_org_name_', 'pwseo-schema-org-name-', 'text', (string) get_bloginfo( 'name' ), '' ),
			array( __( 'URL', 'presswow-seo' ), 'pwseo_schema_org_url_custom', 'pwseo_schema_org_url_', 'pwseo-schema-org-url-', 'url', home_url( '/' ), '' ),
			array( __( 'Description', 'presswow-seo' ), 'pwseo_schema_org_desc_custom', 'pwseo_schema_org_description_', 'pwseo-schema-org-description-', 'textarea', (string) get_bloginfo( 'description' ), __( 'No site tagline set. You can set one in Settings > General.', 'presswow-seo' ) ),
		);
		foreach ( $identity_fields as $field ) {
			$is_custom    = $repo->bool( $field[1] );
			$render_input = static function ( string $lang ) use ( $field, $repo ): void {
				$name  = $field[2] . $lang;
				$id    = $field[3] . $lang;
				$value = $repo->string( $name );
				if ( 'textarea' === $field[4] ) {
					printf( '<textarea id="%s" name="%s" class="pwseo-field__input large-text" rows="3">%s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_textarea( $value ) );
				} else {
					printf( '<input type="%s" id="%s" name="%s" class="pwseo-field__input regular-text" value="%s">', esc_attr( $field[4] ), esc_attr( $id ), esc_attr( $name ), esc_attr( $value ) );
				}
			};
			echo '<div class="pwseo-field"><label class="pwseo-field__label">' . esc_html( $field[0] ) . '</label><p class="pwseo-wp-default">';
			if ( '' !== $field[5] ) {
				printf( '%s: <strong>%s</strong>', esc_html__( 'Using', 'presswow-seo' ), esc_html( $field[5] ) );
			} elseif ( '' !== $field[6] ) {
				echo esc_html( $field[6] );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- checked() outputs safe attribute.
			echo '</p><div class="pwseo-field__checkbox-group"><label><input type="checkbox" name="' . esc_attr( $field[1] ) . '" value="1" ' . checked( $is_custom, true, false ) . ' class="pwseo-override-toggle"> ' . esc_html( $override_label ) . '</label></div><div class="pwseo-override-field"' . ( $is_custom ? '' : ' style="display:none;"' ) . '>';
			if ( $is_multilingual ) {
				Settings_UI::render_lang_tabs( $this->language_provider, $render_input );
			} else {
				$render_input( $default_lang );
			}
			echo '</div></div>';
		}

		echo '<div class="pwseo-field"><label class="pwseo-field__label">' . esc_html__( 'Logo', 'presswow-seo' ) . '</label>';
		if ( $wp_logo_id > 0 ) {
			$wp_logo_url = wp_get_attachment_url( $wp_logo_id );
			echo '<p class="pwseo-wp-default">' . esc_html__( 'Using your site logo:', 'presswow-seo' ) . '</p>';
			if ( is_string( $wp_logo_url ) && '' !== $wp_logo_url ) {
				echo '<img src="' . esc_url( $wp_logo_url ) . '" alt="" class="pwseo-media-picker__image" style="margin-bottom: 8px;">';
			}
		} else {
			echo '<p class="pwseo-wp-default">' . esc_html__( 'No site logo set. You can set one in Appearance > Customize, or use a custom logo below.', 'presswow-seo' ) . '</p>';
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- checked() outputs safe attribute.
		echo '<div class="pwseo-field__checkbox-group"><label><input type="checkbox" name="pwseo_schema_org_logo_custom" value="1" ' . checked( $logo_custom, true, false ) . ' class="pwseo-override-toggle"> ' . esc_html__( 'Use a custom logo instead', 'presswow-seo' ) . '</label></div><div class="pwseo-override-field"' . ( $logo_custom ? '' : ' style="display:none;"' ) . '>';
		Settings_UI::render_media_picker( 'pwseo-schema-org-logo', 'pwseo_schema_org_logo', $repo->int( 'pwseo_schema_org_logo' ), __( 'Select Logo', 'presswow-seo' ) );
		echo '</div></div>';

		$contact_fields = array(
			array( 'pwseo_schema_org_email', 'pwseo-schema-org-email', __( 'Email', 'presswow-seo' ), 'email' ),
			array( 'pwseo_schema_org_phone', 'pwseo-schema-org-phone', __( 'Phone', 'presswow-seo' ), 'tel' ),
		);
		foreach ( $contact_fields as list( $opt_key, $id, $label, $type ) ) {
			Settings_UI::input(
				$opt_key,
				$label,
				$repo->string( $opt_key ),
				array(
					'id'   => $id,
					'type' => $type,
				)
			);
		}

		Settings_UI::section( __( 'Additional Organization Details', 'presswow-seo' ) );
		echo '<p class="pwseo-field__description">' . esc_html__( 'Optional. Filled-in values are added to your structured data for richer search and AI coverage. Leave blank to omit.', 'presswow-seo' ) . '</p>';

		$extra_org_fields = array(
			array( 'pwseo_schema_org_legal_name', 'pwseo-schema-org-legal-name', __( 'Legal name', 'presswow-seo' ), 'text', array() ),
			array( 'pwseo_schema_org_alternate_name', 'pwseo-schema-org-alternate-name', __( 'Alternate name', 'presswow-seo' ), 'text', array() ),
			array( 'pwseo_schema_org_slogan', 'pwseo-schema-org-slogan', __( 'Slogan', 'presswow-seo' ), 'text', array() ),
			array( 'pwseo_schema_org_founding_date', 'pwseo-schema-org-founding-date', __( 'Founding date', 'presswow-seo' ), 'date', array( 'class' => 'pwseo-field__input' ) ),
			array(
				'pwseo_schema_org_employees',
				'pwseo-schema-org-employees',
				__( 'Number of employees', 'presswow-seo' ),
				'number',
				array(
					'class' => 'pwseo-field__input',
					'attrs' => array(
						'min'   => 0,
						'style' => 'max-width:200px',
					),
				),
			),
			array( 'pwseo_schema_org_vat_id', 'pwseo-schema-org-vat-id', __( 'VAT ID', 'presswow-seo' ), 'text', array() ),
			array( 'pwseo_schema_org_tax_id', 'pwseo-schema-org-tax-id', __( 'Tax ID', 'presswow-seo' ), 'text', array() ),
		);
		foreach ( $extra_org_fields as list( $opt_key, $id, $label, $type, $extra ) ) {
			Settings_UI::input(
				$opt_key,
				$label,
				$repo->string( $opt_key ),
				array(
					'id'   => $id,
					'type' => $type,
				) + $extra
			);
		}

		echo '<div class="pwseo-field"><label class="pwseo-field__label">' . esc_html__( 'Additional image', 'presswow-seo' ) . '</label>';
		Settings_UI::render_media_picker( 'pwseo-schema-org-image', 'pwseo_schema_org_image', $repo->int( 'pwseo_schema_org_image' ), __( 'Select Image', 'presswow-seo' ) );
		echo '</div>';

		Settings_UI::section( __( 'Location', 'presswow-seo' ) );
		$locations_url = esc_url( admin_url( 'options-general.php?page=pwseo-locations' ) );
		echo '<div class="pwseo-field"><label class="pwseo-field__label" for="pwseo-schema-location">' . esc_html__( 'Business Location', 'presswow-seo' ) . '</label>';
		if ( array() !== $locations ) {
			$selected_loc = $repo->string( 'pwseo_schema_location' );
			echo '<select id="pwseo-schema-location" name="pwseo_schema_location" class="pwseo-field__input"><option value="">' . esc_html__( 'None (Organization only)', 'presswow-seo' ) . '</option>';
			foreach ( $locations as $loc_id => $loc ) {
				$loc_name  = Schema_Nodes::resolve_location_field( $loc, 'name', 'name_custom', (string) get_bloginfo( 'name' ) );
				$loc_city  = (string) ( $loc['city'] ?? '' );
				$loc_label = '' !== $loc_city ? $loc_name . ' — ' . $loc_city : $loc_name;
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() outputs safe attribute.
				echo '<option value="' . esc_attr( $loc_id ) . '" ' . selected( $selected_loc, $loc_id, false ) . '>' . esc_html( $loc_label ) . '</option>';
			}
			echo '</select><p class="pwseo-field__description">';
			/* translators: %s: URL to locations settings page */
			printf( esc_html__( 'Select a location to output LocalBusiness schema. Manage locations under %s.', 'presswow-seo' ), '<a href="' . $locations_url . '">' . esc_html__( 'Settings > Locations', 'presswow-seo' ) . '</a>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $locations_url escaped above.
			echo '</p>';
		} else {
			echo '<p class="pwseo-field__description">';
			/* translators: %s: URL to locations settings page */
			printf( esc_html__( 'No locations created yet. %s to add your first location.', 'presswow-seo' ), '<a href="' . $locations_url . '">' . esc_html__( 'Go to Settings > Locations', 'presswow-seo' ) . '</a>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $locations_url escaped above.
			echo '</p>';
		}
		echo '</div>';

		Settings_UI::section( __( 'Google Search Appearance', 'presswow-seo' ) );
		Settings_UI::checkbox( 'pwseo_schema_website_enabled', __( 'Show your site name in Google', 'presswow-seo' ), $repo->bool( 'pwseo_schema_website_enabled', true ), __( 'Tells Google your site\'s official name and URL so it displays correctly in search results.', 'presswow-seo' ) );
		Settings_UI::checkbox( 'pwseo_schema_website_searchbox', __( 'Show a search box in Google results', 'presswow-seo' ), $repo->bool( 'pwseo_schema_website_searchbox' ), __( 'When enabled, Google may display a search box for your site directly in search results.', 'presswow-seo' ) );
		Settings_UI::input(
			'pwseo_schema_website_alternate_name',
			__( 'Site alternate name', 'presswow-seo' ),
			$repo->string( 'pwseo_schema_website_alternate_name' ),
			array(
				'id'   => 'pwseo-schema-website-alternate-name',
				'desc' => __( 'Optional. An alternative name for your site (e.g. an abbreviation) that search engines may also recognize.', 'presswow-seo' ),
			)
		);
	}

	/** @param array<string, string> $options Value => label pairs. */
	private function render_select( string $id, string $name, string $label, string $selected, array $options, string $desc, string $select_class = 'pwseo-field__input', string $wrapper_class = '', bool $hidden = false ): void {
		$class = '' !== $wrapper_class ? "pwseo-field {$wrapper_class}" : 'pwseo-field';
		echo '<div class="' . esc_attr( $class ) . '"' . ( $hidden ? ' style="display:none;"' : '' ) . '><label class="pwseo-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="' . esc_attr( $select_class ) . '">';
		foreach ( $options as $val => $opt_label ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() outputs safe attribute.
			echo '<option value="' . esc_attr( $val ) . '" ' . selected( $selected, $val, false ) . '>' . esc_html( $opt_label ) . '</option>';
		}
		echo '</select><p class="pwseo-field__description">' . esc_html( $desc ) . '</p></div>';
	}

	/** @param array<string, mixed> $post_data */
	public function save_settings( array $post_data ): void {
		$repo = Settings_Repository::shared();

		foreach ( $this->language_provider->get_active_languages() as $lang ) {
			foreach (
				array(
					"pwseo_schema_org_name_{$lang}"        => 'sanitize_text_field',
					"pwseo_schema_org_url_{$lang}"         => 'esc_url_raw',
					"pwseo_schema_org_description_{$lang}" => 'sanitize_text_field',
				) as $key => $sanitizer
			) {
				$repo->update( $key, is_string( $post_data[ $key ] ?? null ) ? $sanitizer( $post_data[ $key ] ) : '' );
			}
		}

		foreach ( array_merge( array( 'pwseo_schema_org_email', 'pwseo_schema_org_phone', 'pwseo_schema_org_employees', 'pwseo_schema_website_alternate_name', 'pwseo_schema_location' ), array_values( self::ORG_TEXT_MAP ) ) as $key ) {
			$repo->update( $key, is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : '' );
		}
		foreach ( array( 'pwseo_schema_org_logo', 'pwseo_schema_org_image', 'pwseo_schema_site_person_user' ) as $key ) {
			$repo->update( $key, is_scalar( $post_data[ $key ] ?? null ) ? absint( (string) $post_data[ $key ] ) : 0 );
		}

		$represents = is_string( $post_data['pwseo_schema_site_represents'] ?? null ) ? sanitize_text_field( $post_data['pwseo_schema_site_represents'] ) : 'organization';
		$repo->update( 'pwseo_schema_site_represents', 'person' === $represents ? 'person' : 'organization' );

		foreach ( array( 'pwseo_schema_website_enabled', 'pwseo_schema_website_searchbox', 'pwseo_schema_org_name_custom', 'pwseo_schema_org_url_custom', 'pwseo_schema_org_desc_custom', 'pwseo_schema_org_logo_custom' ) as $key ) {
			$repo->update( $key, isset( $post_data[ $key ] ) ? '1' : '0' );
		}
	}
}
