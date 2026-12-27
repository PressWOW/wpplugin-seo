<?php
/**
 * Schema feature.
 *
 * Contributes the site-level Organization (or LocalBusiness), its logo
 * ImageObject, and the WebSite node to the unified JSON-LD `@graph`. These
 * site-wide nodes are emitted on every page (Yoast-style), not just the
 * homepage.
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
use PressWOW\SEO\Features\SocialProfiles\Feature as Social_Profiles;
use PressWOW\SEO\Schema\Graph_Collector;
use PressWOW\SEO\Schema\Schema_Context;
use PressWOW\SEO\Schema\Schema_Ids;
use PressWOW\SEO\Schema\Site_Entity;

/**
 * Schema feature implementation.
 */
class Feature implements Feature_Interface, Admin_Feature_Interface, Settings_Feature_Interface, Graph_Node_Provider {

	/**
	 * Setting defaults.
	 *
	 * @var array<string, mixed>
	 */
	private const DEFAULTS = array(
		'pwseo_schema_org_logo'               => 0,
		'pwseo_schema_org_email'              => '',
		'pwseo_schema_org_phone'              => '',
		'pwseo_schema_location'               => '',
		'pwseo_schema_website_enabled'        => true,
		'pwseo_schema_website_searchbox'      => false,
		'pwseo_schema_org_name_custom'        => false,
		'pwseo_schema_org_url_custom'         => false,
		'pwseo_schema_org_desc_custom'        => false,
		'pwseo_schema_org_logo_custom'        => false,
		// Site representation.
		'pwseo_schema_site_represents'        => 'organization',
		'pwseo_schema_site_person_user'       => 0,
		// Maximal Organization coverage (optional, global).
		'pwseo_schema_org_legal_name'         => '',
		'pwseo_schema_org_alternate_name'     => '',
		'pwseo_schema_org_founding_date'      => '',
		'pwseo_schema_org_employees'          => '',
		'pwseo_schema_org_vat_id'             => '',
		'pwseo_schema_org_tax_id'             => '',
		'pwseo_schema_org_slogan'             => '',
		'pwseo_schema_org_image'              => 0,
		// Website alternate name.
		'pwseo_schema_website_alternate_name' => '',
	);

	/**
	 * Unified JSON-LD graph collector (injected by the feature loader).
	 *
	 * @var Graph_Collector|null
	 */
	private ?Graph_Collector $graph_collector = null;

	/**
	 * Constructor.
	 *
	 * @param Language_Provider_Interface $language_provider Language provider.
	 */
	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {}

	/**
	 * Inject the unified graph collector.
	 *
	 * @param Graph_Collector $c Graph collector.
	 * @return void
	 */
	public function set_graph_collector( Graph_Collector $c ): void {
		$this->graph_collector = $c;
	}

	/**
	 * Get feature name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Your Website & Business', 'presswow-seo' );
	}

	/**
	 * Get a beginner-friendly description for the settings page.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Tell search engines about your website, company, and business location.', 'presswow-seo' );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		if ( is_admin() ) {
			return;
		}

		if ( null !== $this->graph_collector ) {
			$this->graph_collector->register_provider( $this, 10 );
		}
	}

	/**
	 * Register admin hooks for media picker.
	 *
	 * @return void
	 */
	public function register_admin_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_media' ) );
	}

	/**
	 * Enqueue WP media picker on the settings page.
	 *
	 * @param mixed $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_media( mixed $hook ): void {
		if ( 'settings_page_pwseo-settings' !== $hook ) {
			return;
		}

		wp_enqueue_media();
	}

	/**
	 * Provide the site-level Organization, logo ImageObject, and WebSite nodes.
	 *
	 * These site-wide nodes are emitted on every page (Yoast-style).
	 *
	 * @param Schema_Context $context Current request context.
	 * @return array<int, array<string, mixed>>
	 */
	public function provide_nodes( Schema_Context $context ): array {
		$nodes     = array();
		$logo_node = null;

		$org = $this->build_organization_node( $context, $logo_node );
		if ( null !== $org ) {
			$nodes[] = $org;
		}

		if ( null !== $logo_node ) {
			$nodes[] = $logo_node;
		}

		$website = $this->build_website_node( $context );
		if ( null !== $website ) {
			$nodes[] = $website;
		}

		return $nodes;
	}

	/**
	 * Build the site Organization (or LocalBusiness) node.
	 *
	 * Populates $logo_node (by reference) with the logo ImageObject node when a
	 * logo can be resolved, so the caller can emit it alongside the org node.
	 *
	 * When the site represents a Person and no LocalBusiness location is
	 * configured, the Organization node is omitted (the Person provider owns the
	 * site entity instead).
	 *
	 * @param Schema_Context             $context   Current request context.
	 * @param array<string, mixed>|null  $logo_node Logo ImageObject node, set by reference.
	 * @return array<string, mixed>|null
	 */
	private function build_organization_node( Schema_Context $context, ?array &$logo_node ): ?array {
		// When the site represents a person, the Organization node is only
		// emitted if a LocalBusiness location is configured (it represents the
		// business). Otherwise the Person provider owns the site entity.
		if ( Site_Entity::is_person() && null === $this->get_selected_location() ) {
			return null;
		}

		return $this->get_schema_data( $context, $logo_node );
	}

	/**
	 * Get the primary schema data (Organization or LocalBusiness).
	 *
	 * @param Schema_Context            $context   Current request context.
	 * @param array<string, mixed>|null $logo_node Logo ImageObject node, set by reference.
	 * @return array<string, mixed>
	 */
	private function get_schema_data( Schema_Context $context, ?array &$logo_node ): array {
		$home     = $context->get_home_url();
		$lang     = $this->language_provider->get_current_language();
		$location = $this->get_selected_location();

		// Determine @type and identity fields.
		if ( null !== $location ) {
			$is_local = ! empty( $location['is_local'] );
			$type     = $is_local ? ( $location['business_type'] ?? 'LocalBusiness' ) : 'Organization';

			$name = $this->resolve_location_field( $location, 'name', get_bloginfo( 'name' ) );
			$url  = $this->resolve_location_field( $location, 'url', home_url( '/' ) );
		} else {
			$type = 'Organization';

			$name_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_name_custom' );
			$name        = $name_custom ? $this->get_setting( "pwseo_schema_org_name_{$lang}" ) : '';
			if ( '' === $name ) {
				$name = get_bloginfo( 'name' );
			}

			$url_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_url_custom' );
			$url        = $url_custom ? $this->get_setting( "pwseo_schema_org_url_{$lang}" ) : '';
			if ( '' === $url ) {
				$url = home_url( '/' );
			}
		}

		$data = array(
			'@type' => $type,
			'@id'   => Schema_Ids::organization( $home ),
			'name'  => $name,
			'url'   => $url,
		);

		$locale = $context->get_locale();
		if ( '' !== $locale ) {
			$data['inLanguage'] = $locale;
		}

		// Logo — emitted as a referenced ImageObject node.
		if ( null !== $location ) {
			$logo_id = $this->resolve_location_logo( $location );
		} else {
			$logo_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_logo_custom' );
			if ( $logo_custom ) {
				$logo_id = \PressWOW\SEO\Options\Settings_Repository::shared()->int( 'pwseo_schema_org_logo' );
			} else {
				$logo_id = (int) get_theme_mod( 'custom_logo', 0 );
			}
		}
		if ( $logo_id > 0 ) {
			$logo_url = wp_get_attachment_url( $logo_id );
			if ( $logo_url ) {
				$logo_node     = $this->build_logo_node( $home, $logo_id, $logo_url );
				$data['logo']  = Schema_Ids::ref( Schema_Ids::logo( $home ) );
				$data['image'] = Schema_Ids::ref( Schema_Ids::logo( $home ) );
			}
		}

		// Description.
		if ( null !== $location ) {
			$description = $this->resolve_location_field( $location, 'description', get_bloginfo( 'description' ), 'desc_custom' );
		} else {
			$desc_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_desc_custom' );
			$description = $desc_custom ? $this->get_setting( "pwseo_schema_org_description_{$lang}" ) : '';
			if ( '' === $description ) {
				$description = get_bloginfo( 'description' );
			}
		}
		if ( '' !== $description ) {
			$data['description'] = $description;
		}

		// Contact.
		if ( null !== $location ) {
			$email = $this->resolve_location_field( $location, 'email', get_option( 'admin_email' ) );
			$phone = $location['phone'] ?? '';
		} else {
			$email = $this->get_setting( 'pwseo_schema_org_email' );
			$phone = $this->get_setting( 'pwseo_schema_org_phone' );
		}
		if ( '' !== $email ) {
			$data['email'] = $email;
		}
		if ( '' !== $phone ) {
			$data['telephone'] = $phone;
		}

		// Social profiles (sameAs).
		$profiles = Social_Profiles::get_profiles();
		if ( ! empty( $profiles ) ) {
			$data['sameAs'] = array_values( $profiles );
		}

		// Location extensions (address, geo, price range, hours, service area).
		if ( null !== $location ) {
			$address = $this->build_address_from_location( $location );
			if ( null !== $address ) {
				$data['address'] = $address;
			}

			$geo = $this->build_geo_from_location( $location );
			if ( null !== $geo ) {
				$data['geo'] = $geo;
			}

			$price_range = $location['price_range'] ?? '';
			if ( '' !== $price_range ) {
				$data['priceRange'] = $price_range;
			}

			$hours = $this->build_opening_hours( $location );
			if ( ! empty( $hours ) ) {
				$data['openingHoursSpecification'] = $hours;
			}

			$areas = $this->build_service_areas( $location );
			if ( ! empty( $areas ) ) {
				$data['areaServed'] = $areas;
			}

			$currencies = (string) ( $location['currencies_accepted'] ?? '' );
			if ( '' !== $currencies ) {
				$data['currenciesAccepted'] = $currencies;
			}

			$payment = (string) ( $location['payment_accepted'] ?? '' );
			if ( '' !== $payment ) {
				$data['paymentAccepted'] = $payment;
			}

			$loc_slogan = (string) ( $location['slogan'] ?? '' );
			if ( '' !== $loc_slogan ) {
				$data['slogan'] = $loc_slogan;
			}
		}

		// Maximal Organization coverage (global optional fields).
		$this->add_org_extensions( $data );

		return $data;
	}

	/**
	 * Add optional global Organization fields when populated.
	 *
	 * @param array<string, mixed> $data Organization node, modified by reference.
	 * @return void
	 */
	private function add_org_extensions( array &$data ): void {
		$text_map = array(
			'legalName'     => 'pwseo_schema_org_legal_name',
			'alternateName' => 'pwseo_schema_org_alternate_name',
			'foundingDate'  => 'pwseo_schema_org_founding_date',
			'vatID'         => 'pwseo_schema_org_vat_id',
			'taxID'         => 'pwseo_schema_org_tax_id',
			'slogan'        => 'pwseo_schema_org_slogan',
		);

		foreach ( $text_map as $prop => $option_key ) {
			if ( isset( $data[ $prop ] ) ) {
				continue;
			}
			$value = $this->get_setting( $option_key );
			if ( '' !== $value ) {
				$data[ $prop ] = $value;
			}
		}

		$employees = $this->get_setting( 'pwseo_schema_org_employees' );
		if ( '' !== $employees ) {
			$data['numberOfEmployees'] = array(
				'@type' => 'QuantitativeValue',
				'value' => $employees,
			);
		}

		// Extra image (beyond the logo). When a logo image reference already
		// exists, combine both so the logo node link is preserved.
		$image_id = \PressWOW\SEO\Options\Settings_Repository::shared()->int( 'pwseo_schema_org_image' );
		if ( $image_id > 0 ) {
			$image_url = wp_get_attachment_url( $image_id );
			if ( $image_url ) {
				if ( isset( $data['image'] ) ) {
					$data['image'] = array( $data['image'], $image_url );
				} else {
					$data['image'] = $image_url;
				}
			}
		}
	}

	/**
	 * Build the logo ImageObject node.
	 *
	 * @param string $home     Site home URL (for the @id).
	 * @param int    $logo_id  Logo attachment ID.
	 * @param string $logo_url Logo URL.
	 * @return array<string, mixed>
	 */
	private function build_logo_node( string $home, int $logo_id, string $logo_url ): array {
		$node = array(
			'@type'      => 'ImageObject',
			'@id'        => Schema_Ids::logo( $home ),
			'url'        => $logo_url,
			'contentUrl' => $logo_url,
		);

		$meta = wp_get_attachment_metadata( $logo_id );
		if ( is_array( $meta ) ) {
			if ( ! empty( $meta['width'] ) ) {
				$node['width'] = (int) $meta['width'];
			}
			if ( ! empty( $meta['height'] ) ) {
				$node['height'] = (int) $meta['height'];
			}
		}

		$caption = wp_get_attachment_caption( $logo_id );
		if ( is_string( $caption ) && '' !== $caption ) {
			$node['caption'] = $caption;
		}

		return $node;
	}

	/**
	 * Build the WebSite node (full, on every page).
	 *
	 * @param Schema_Context $context Current request context.
	 * @return array<string, mixed>|null
	 */
	private function build_website_node( Schema_Context $context ): ?array {
		if ( ! \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_website_enabled', true ) ) {
			return null;
		}

		$home = $context->get_home_url();

		$data = array(
			'@type'     => 'WebSite',
			'@id'       => Schema_Ids::website( $home ),
			'url'       => $home,
			'name'      => get_bloginfo( 'name' ),
			'publisher' => Site_Entity::ref( $home ),
		);

		$locale = $context->get_locale();
		if ( '' !== $locale ) {
			$data['inLanguage'] = $locale;
		}

		// Description: prefer the org/site description override, else site tagline.
		$description = $this->resolve_site_description();
		if ( '' !== $description ) {
			$data['description'] = $description;
		}

		$alternate_name = $this->get_setting( 'pwseo_schema_website_alternate_name' );
		if ( '' !== $alternate_name ) {
			$data['alternateName'] = $alternate_name;
		}

		if ( \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_website_searchbox' ) ) {
			$data['potentialAction'] = array(
				'@type'       => 'SearchAction',
				'target'      => home_url( '/?s={search_term_string}' ),
				'query-input' => 'required name=search_term_string',
			);
		}

		return $data;
	}

	/**
	 * Resolve the site description for the WebSite node.
	 *
	 * Uses the per-language Organization description override when enabled,
	 * otherwise the WordPress site tagline.
	 *
	 * @return string
	 */
	private function resolve_site_description(): string {
		$lang        = $this->language_provider->get_current_language();
		$desc_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_desc_custom' );
		$description = $desc_custom ? $this->get_setting( "pwseo_schema_org_description_{$lang}" ) : '';
		if ( '' === $description ) {
			$description = (string) get_bloginfo( 'description' );
		}

		return $description;
	}

	/**
	 * Get the selected location data.
	 *
	 * @return array<string, mixed>|null Location data or null if none selected.
	 */
	private function get_selected_location(): ?array {
		$location_id = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_schema_location' );
		if ( '' === $location_id ) {
			return null;
		}

		$locations = \PressWOW\SEO\Options\Settings_Repository::shared()->array( 'pwseo_locations' );
		if ( ! isset( $locations[ $location_id ] ) || ! is_array( $locations[ $location_id ] ) ) {
			return null;
		}

		return $locations[ $location_id ];
	}

	/**
	 * Resolve a location field respecting the WP default override pattern.
	 *
	 * @param array<string, mixed> $location   Location data.
	 * @param string               $key        Field key (e.g., 'name').
	 * @param string               $wp_default WordPress default value.
	 * @param string               $custom_key Override key (defaults to {key}_custom).
	 * @return string
	 */
	private function resolve_location_field( array $location, string $key, string $wp_default, string $custom_key = '' ): string {
		if ( '' === $custom_key ) {
			$custom_key = $key . '_custom';
		}

		if ( ! empty( $location[ $custom_key ] ) ) {
			return (string) ( $location[ $key ] ?? '' );
		}

		return $wp_default;
	}

	/**
	 * Resolve the logo from a location, respecting the override pattern.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return int Attachment ID.
	 */
	private function resolve_location_logo( array $location ): int {
		if ( ! empty( $location['logo_custom'] ) ) {
			return absint( $location['logo'] ?? 0 );
		}

		return (int) get_theme_mod( 'custom_logo', 0 );
	}

	/**
	 * Build PostalAddress schema from location data.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return array<string, mixed>|null
	 */
	private function build_address_from_location( array $location ): ?array {
		$street  = $location['street'] ?? '';
		$city    = $location['city'] ?? '';
		$postal  = $location['postal'] ?? '';
		$region  = $location['region'] ?? '';
		$country = $location['country'] ?? '';

		if ( '' === $street && '' === $city ) {
			return null;
		}

		$address = array( '@type' => 'PostalAddress' );

		if ( '' !== $street ) {
			$address['streetAddress'] = $street;
		}
		if ( '' !== $city ) {
			$address['addressLocality'] = $city;
		}
		if ( '' !== $postal ) {
			$address['postalCode'] = $postal;
		}
		if ( '' !== $region ) {
			$address['addressRegion'] = $region;
		}
		if ( '' !== $country ) {
			$address['addressCountry'] = $country;
		}

		return $address;
	}

	/**
	 * Build GeoCoordinates schema from location data.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return array<string, mixed>|null
	 */
	private function build_geo_from_location( array $location ): ?array {
		$lat = $location['lat'] ?? '';
		$lng = $location['lng'] ?? '';

		if ( '' === $lat || '' === $lng ) {
			return null;
		}

		return array(
			'@type'     => 'GeoCoordinates',
			'latitude'  => (float) $lat,
			'longitude' => (float) $lng,
		);
	}

	/**
	 * Build OpeningHoursSpecification from location hours data.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return array<int, array<string, mixed>>
	 */
	private function build_opening_hours( array $location ): array {
		$hours = $location['hours'] ?? array();
		if ( ! is_array( $hours ) || empty( $hours ) ) {
			return array();
		}

		$day_map = array(
			0 => 'Monday',
			1 => 'Tuesday',
			2 => 'Wednesday',
			3 => 'Thursday',
			4 => 'Friday',
			5 => 'Saturday',
			6 => 'Sunday',
		);

		$specs = array();
		foreach ( $hours as $index => $day_data ) {
			if ( ! is_array( $day_data ) || ! empty( $day_data['closed'] ) ) {
				continue;
			}

			$day_name = $day_map[ $index ] ?? null;
			if ( null === $day_name ) {
				continue;
			}

			$slots = $day_data['slots'] ?? array();
			if ( ! is_array( $slots ) ) {
				continue;
			}

			foreach ( $slots as $slot ) {
				if ( ! is_array( $slot ) ) {
					continue;
				}
				$open  = $slot['open'] ?? '';
				$close = $slot['close'] ?? '';
				if ( '' !== $open && '' !== $close ) {
					$specs[] = array(
						'@type'     => 'OpeningHoursSpecification',
						'dayOfWeek' => $day_name,
						'opens'     => $open,
						'closes'    => $close,
					);
				}
			}
		}

		return $specs;
	}

	/**
	 * Build areaServed from location service areas.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return array<int, array<string, string>>
	 */
	private function build_service_areas( array $location ): array {
		$areas = $location['service_areas'] ?? array();
		if ( ! is_array( $areas ) || empty( $areas ) ) {
			return array();
		}

		$type_map = array(
			'City'    => 'City',
			'State'   => 'State',
			'Country' => 'Country',
		);

		$result = array();
		foreach ( $areas as $area ) {
			if ( ! is_array( $area ) ) {
				continue;
			}
			$name = $area['name'] ?? '';
			$type = $type_map[ $area['type'] ?? '' ] ?? 'City';
			if ( '' !== $name ) {
				$result[] = array(
					'@type' => $type,
					'name'  => $name,
				);
			}
		}

		return $result;
	}

	/**
	 * Render the settings form content.
	 *
	 * @return void
	 */
	public function render_settings(): void {
		$org_logo        = \PressWOW\SEO\Options\Settings_Repository::shared()->int( 'pwseo_schema_org_logo' );
		$org_email       = $this->get_setting( 'pwseo_schema_org_email' );
		$org_phone       = $this->get_setting( 'pwseo_schema_org_phone' );
		$selected_loc    = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_schema_location' );
		$locations       = \PressWOW\SEO\Options\Settings_Repository::shared()->array( 'pwseo_locations' );
		$website_enabled = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_website_enabled', true );
		$website_search  = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_website_searchbox' );
		$languages       = $this->language_provider->get_active_languages();
		$is_multilingual = $this->language_provider->is_multilingual();

		$logo_url = '';
		if ( $org_logo > 0 ) {
			$attachment_url = wp_get_attachment_url( $org_logo );
			$logo_url       = false !== $attachment_url ? $attachment_url : '';
		}

		$site_represents = Site_Entity::represents();
		$site_person_id  = \PressWOW\SEO\Options\Settings_Repository::shared()->int( 'pwseo_schema_site_person_user' );
		$users           = get_users( array( 'fields' => array( 'ID', 'display_name' ) ) );

		?>
		<div class="pwseo-section-heading">
		<?php esc_html_e( 'Site Representation', 'presswow-seo' ); ?>
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-schema-site-represents">
		<?php esc_html_e( 'This website represents', 'presswow-seo' ); ?>
			</label>
			<select id="pwseo-schema-site-represents" name="pwseo_schema_site_represents" class="pwseo-field__input pwseo-site-represents-toggle">
				<option value="organization" <?php selected( $site_represents, 'organization' ); ?>><?php esc_html_e( 'An organization or company', 'presswow-seo' ); ?></option>
				<option value="person" <?php selected( $site_represents, 'person' ); ?>><?php esc_html_e( 'An individual person', 'presswow-seo' ); ?></option>
			</select>
			<p class="pwseo-field__description"><?php esc_html_e( 'Does this website represent an organization/company or an individual person? This sets the main entity search engines associate with your site.', 'presswow-seo' ); ?></p>
		</div>

		<div class="pwseo-field pwseo-site-person-field" <?php echo 'person' === $site_represents ? '' : 'style="display:none;"'; ?>>
			<label class="pwseo-field__label" for="pwseo-schema-site-person-user">
		<?php esc_html_e( 'Person', 'presswow-seo' ); ?>
			</label>
			<select id="pwseo-schema-site-person-user" name="pwseo_schema_site_person_user" class="pwseo-field__input">
				<option value="0"><?php esc_html_e( 'First administrator (default)', 'presswow-seo' ); ?></option>
		<?php foreach ( $users as $user ) : ?>
				<option value="<?php echo esc_attr( (string) $user->ID ); ?>" <?php selected( $site_person_id, (int) $user->ID ); ?>>
			<?php echo esc_html( $user->display_name ); ?>
				</option>
			<?php endforeach; ?>
			</select>
			<p class="pwseo-field__description"><?php esc_html_e( 'Which WordPress user is the person this website represents?', 'presswow-seo' ); ?></p>
		</div>

		<hr class="pwseo-divider">

		<div class="pwseo-section-heading">
		<?php esc_html_e( 'Your Website', 'presswow-seo' ); ?>
		</div>

		<?php if ( $is_multilingual ) : ?>
			<?php
			$name_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_name_custom' );
			$url_custom  = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_url_custom' );
			$desc_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_desc_custom' );
			?>
			<div class="pwseo-field">
				<label class="pwseo-field__label"><?php esc_html_e( 'Name', 'presswow-seo' ); ?></label>
				<p class="pwseo-wp-default">
			<?php
			printf(
				'%s: <strong>%s</strong>',
				esc_html__( 'Using', 'presswow-seo' ),
				esc_html( get_bloginfo( 'name' ) )
			);
			?>
				</p>
				<div class="pwseo-field__checkbox-group">
					<label>
						<input type="checkbox" name="pwseo_schema_org_name_custom" value="1" <?php checked( $name_custom ); ?> class="pwseo-override-toggle">
			<?php esc_html_e( 'Use custom values per language', 'presswow-seo' ); ?>
					</label>
				</div>
				<div class="pwseo-override-field" <?php echo $name_custom ? '' : 'style="display:none;"'; ?>>
					<div class="pwseo-lang-tabs">
			<?php foreach ( $languages as $index => $lang ) : ?>
							<button type="button" class="pwseo-lang-tab <?php echo 0 === $index ? 'pwseo-lang-tab--active' : ''; ?>" data-lang="<?php echo esc_attr( $lang ); ?>">
				<?php
				$flag = $this->language_provider->get_language_flag( $lang );
				if ( $flag ) :
					?>
									<img src="<?php echo esc_url( $flag ); ?>" alt="" class="pwseo-lang-tab__flag" width="16" height="11">
								<?php endif; ?>
				<?php echo esc_html( strtoupper( $lang ) ); ?>
							</button>
						<?php endforeach; ?>
					</div>
					<div class="pwseo-lang-panels">
			<?php foreach ( $languages as $index => $lang ) : ?>
							<div class="pwseo-lang-panel <?php echo 0 === $index ? 'pwseo-lang-panel--active' : ''; ?>" data-lang="<?php echo esc_attr( $lang ); ?>">
								<input type="text" id="pwseo-schema-org-name-<?php echo esc_attr( $lang ); ?>" name="pwseo_schema_org_name_<?php echo esc_attr( $lang ); ?>" class="pwseo-field__input regular-text" value="<?php echo esc_attr( $this->get_setting( "pwseo_schema_org_name_{$lang}" ) ); ?>">
							</div>
						<?php endforeach; ?>
					</div>
				</div>
			</div>
			<div class="pwseo-field">
				<label class="pwseo-field__label"><?php esc_html_e( 'URL', 'presswow-seo' ); ?></label>
				<p class="pwseo-wp-default">
			<?php
			printf(
				'%s: <strong>%s</strong>',
				esc_html__( 'Using', 'presswow-seo' ),
				esc_html( home_url( '/' ) )
			);
			?>
				</p>
				<div class="pwseo-field__checkbox-group">
					<label>
						<input type="checkbox" name="pwseo_schema_org_url_custom" value="1" <?php checked( $url_custom ); ?> class="pwseo-override-toggle">
			<?php esc_html_e( 'Use custom values per language', 'presswow-seo' ); ?>
					</label>
				</div>
				<div class="pwseo-override-field" <?php echo $url_custom ? '' : 'style="display:none;"'; ?>>
					<div class="pwseo-lang-tabs">
			<?php foreach ( $languages as $index => $lang ) : ?>
							<button type="button" class="pwseo-lang-tab <?php echo 0 === $index ? 'pwseo-lang-tab--active' : ''; ?>" data-lang="<?php echo esc_attr( $lang ); ?>">
				<?php
				$flag = $this->language_provider->get_language_flag( $lang );
				if ( $flag ) :
					?>
									<img src="<?php echo esc_url( $flag ); ?>" alt="" class="pwseo-lang-tab__flag" width="16" height="11">
								<?php endif; ?>
				<?php echo esc_html( strtoupper( $lang ) ); ?>
							</button>
						<?php endforeach; ?>
					</div>
					<div class="pwseo-lang-panels">
			<?php foreach ( $languages as $index => $lang ) : ?>
							<div class="pwseo-lang-panel <?php echo 0 === $index ? 'pwseo-lang-panel--active' : ''; ?>" data-lang="<?php echo esc_attr( $lang ); ?>">
								<input type="url" id="pwseo-schema-org-url-<?php echo esc_attr( $lang ); ?>" name="pwseo_schema_org_url_<?php echo esc_attr( $lang ); ?>" class="pwseo-field__input regular-text" value="<?php echo esc_attr( $this->get_setting( "pwseo_schema_org_url_{$lang}" ) ); ?>">
							</div>
						<?php endforeach; ?>
					</div>
				</div>
			</div>
			<div class="pwseo-field">
				<label class="pwseo-field__label"><?php esc_html_e( 'Description', 'presswow-seo' ); ?></label>
				<p class="pwseo-wp-default">
			<?php
			$wp_desc = get_bloginfo( 'description' );
			if ( '' !== $wp_desc ) :
				printf(
					'%s: <strong>%s</strong>',
					esc_html__( 'Using', 'presswow-seo' ),
					esc_html( $wp_desc )
				);
					else :
						esc_html_e( 'No site tagline set. You can set one in Settings > General.', 'presswow-seo' );
					endif;
					?>
				</p>
				<div class="pwseo-field__checkbox-group">
					<label>
						<input type="checkbox" name="pwseo_schema_org_desc_custom" value="1" <?php checked( $desc_custom ); ?> class="pwseo-override-toggle">
			<?php esc_html_e( 'Use custom values per language', 'presswow-seo' ); ?>
					</label>
				</div>
				<div class="pwseo-override-field" <?php echo $desc_custom ? '' : 'style="display:none;"'; ?>>
					<div class="pwseo-lang-tabs">
			<?php foreach ( $languages as $index => $lang ) : ?>
							<button type="button" class="pwseo-lang-tab <?php echo 0 === $index ? 'pwseo-lang-tab--active' : ''; ?>" data-lang="<?php echo esc_attr( $lang ); ?>">
				<?php
				$flag = $this->language_provider->get_language_flag( $lang );
				if ( $flag ) :
					?>
									<img src="<?php echo esc_url( $flag ); ?>" alt="" class="pwseo-lang-tab__flag" width="16" height="11">
								<?php endif; ?>
				<?php echo esc_html( strtoupper( $lang ) ); ?>
							</button>
						<?php endforeach; ?>
					</div>
					<div class="pwseo-lang-panels">
			<?php foreach ( $languages as $index => $lang ) : ?>
							<div class="pwseo-lang-panel <?php echo 0 === $index ? 'pwseo-lang-panel--active' : ''; ?>" data-lang="<?php echo esc_attr( $lang ); ?>">
								<textarea id="pwseo-schema-org-description-<?php echo esc_attr( $lang ); ?>" name="pwseo_schema_org_description_<?php echo esc_attr( $lang ); ?>" class="pwseo-field__input large-text" rows="3"><?php echo esc_textarea( $this->get_setting( "pwseo_schema_org_description_{$lang}" ) ); ?></textarea>
							</div>
						<?php endforeach; ?>
					</div>
				</div>
			</div>
		<?php else : ?>
			<?php
			$lang        = $languages[0] ?? 'en';
			$name_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_name_custom' );
			$url_custom  = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_url_custom' );
			$desc_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_desc_custom' );
			?>
			<div class="pwseo-field">
				<label class="pwseo-field__label"><?php esc_html_e( 'Name', 'presswow-seo' ); ?></label>
				<p class="pwseo-wp-default">
			<?php
			printf(
						/* translators: %s: WordPress site name */
				'%s: <strong>%s</strong>',
				esc_html__( 'Using', 'presswow-seo' ),
				esc_html( get_bloginfo( 'name' ) )
			);
			?>
				</p>
				<div class="pwseo-field__checkbox-group">
					<label>
						<input type="checkbox" name="pwseo_schema_org_name_custom" value="1" <?php checked( $name_custom ); ?> class="pwseo-override-toggle">
			<?php esc_html_e( 'Use a custom value instead', 'presswow-seo' ); ?>
					</label>
				</div>
				<div class="pwseo-override-field" <?php echo $name_custom ? '' : 'style="display:none;"'; ?>>
					<input type="text" id="pwseo-schema-org-name-<?php echo esc_attr( $lang ); ?>" name="pwseo_schema_org_name_<?php echo esc_attr( $lang ); ?>" class="pwseo-field__input regular-text" value="<?php echo esc_attr( $this->get_setting( "pwseo_schema_org_name_{$lang}" ) ); ?>">
				</div>
			</div>
			<div class="pwseo-field">
				<label class="pwseo-field__label"><?php esc_html_e( 'URL', 'presswow-seo' ); ?></label>
				<p class="pwseo-wp-default">
			<?php
			printf(
				'%s: <strong>%s</strong>',
				esc_html__( 'Using', 'presswow-seo' ),
				esc_html( home_url( '/' ) )
			);
			?>
				</p>
				<div class="pwseo-field__checkbox-group">
					<label>
						<input type="checkbox" name="pwseo_schema_org_url_custom" value="1" <?php checked( $url_custom ); ?> class="pwseo-override-toggle">
			<?php esc_html_e( 'Use a custom value instead', 'presswow-seo' ); ?>
					</label>
				</div>
				<div class="pwseo-override-field" <?php echo $url_custom ? '' : 'style="display:none;"'; ?>>
					<input type="url" id="pwseo-schema-org-url-<?php echo esc_attr( $lang ); ?>" name="pwseo_schema_org_url_<?php echo esc_attr( $lang ); ?>" class="pwseo-field__input regular-text" value="<?php echo esc_attr( $this->get_setting( "pwseo_schema_org_url_{$lang}" ) ); ?>">
				</div>
			</div>
			<div class="pwseo-field">
				<label class="pwseo-field__label"><?php esc_html_e( 'Description', 'presswow-seo' ); ?></label>
				<p class="pwseo-wp-default">
			<?php
			$wp_desc = get_bloginfo( 'description' );
			if ( '' !== $wp_desc ) :
				printf(
					'%s: <strong>%s</strong>',
					esc_html__( 'Using', 'presswow-seo' ),
					esc_html( $wp_desc )
				);
					else :
						esc_html_e( 'No site tagline set. You can set one in Settings > General.', 'presswow-seo' );
					endif;
					?>
				</p>
				<div class="pwseo-field__checkbox-group">
					<label>
						<input type="checkbox" name="pwseo_schema_org_desc_custom" value="1" <?php checked( $desc_custom ); ?> class="pwseo-override-toggle">
			<?php esc_html_e( 'Use a custom value instead', 'presswow-seo' ); ?>
					</label>
				</div>
				<div class="pwseo-override-field" <?php echo $desc_custom ? '' : 'style="display:none;"'; ?>>
					<textarea id="pwseo-schema-org-description-<?php echo esc_attr( $lang ); ?>" name="pwseo_schema_org_description_<?php echo esc_attr( $lang ); ?>" class="pwseo-field__input large-text" rows="3"><?php echo esc_textarea( $this->get_setting( "pwseo_schema_org_description_{$lang}" ) ); ?></textarea>
				</div>
			</div>
		<?php endif; ?>

		<div class="pwseo-field">
			<label class="pwseo-field__label"><?php esc_html_e( 'Logo', 'presswow-seo' ); ?></label>
		<?php
		$wp_logo_id  = (int) get_theme_mod( 'custom_logo', 0 );
		$logo_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_logo_custom' );
		if ( $wp_logo_id > 0 ) :
			$wp_logo_url = wp_get_attachment_url( $wp_logo_id );
			?>
				<p class="pwseo-wp-default">
			<?php esc_html_e( 'Using your site logo:', 'presswow-seo' ); ?>
				</p>
			<?php if ( $wp_logo_url ) : ?>
					<img src="<?php echo esc_url( $wp_logo_url ); ?>" alt="" class="pwseo-media-picker__image" style="margin-bottom: 8px;">
				<?php endif; ?>
			<?php else : ?>
				<p class="pwseo-wp-default">
				<?php esc_html_e( 'No site logo set. You can set one in Appearance > Customize, or use a custom logo below.', 'presswow-seo' ); ?>
				</p>
			<?php endif; ?>
			<div class="pwseo-field__checkbox-group">
				<label>
					<input type="checkbox" name="pwseo_schema_org_logo_custom" value="1" <?php checked( $logo_custom ); ?> class="pwseo-override-toggle">
		<?php esc_html_e( 'Use a custom logo instead', 'presswow-seo' ); ?>
				</label>
			</div>
			<div class="pwseo-override-field" <?php echo $logo_custom ? '' : 'style="display:none;"'; ?>>
				<div class="pwseo-media-picker" data-target="pwseo-schema-org-logo">
					<input type="hidden" name="pwseo_schema_org_logo" id="pwseo-schema-org-logo" value="<?php echo esc_attr( (string) $org_logo ); ?>">
					<div class="pwseo-media-picker__preview" <?php echo $logo_url ? '' : 'style="display:none;"'; ?>>
						<img src="<?php echo esc_url( $logo_url ); ?>" alt="" class="pwseo-media-picker__image">
						<button type="button" class="button pwseo-media-picker__remove"><?php esc_html_e( 'Remove', 'presswow-seo' ); ?></button>
					</div>
					<button type="button" class="button pwseo-media-picker__select" <?php echo $logo_url ? 'style="display:none;"' : ''; ?>><?php esc_html_e( 'Select Logo', 'presswow-seo' ); ?></button>
				</div>
			</div>
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-schema-org-email"><?php esc_html_e( 'Email', 'presswow-seo' ); ?></label>
			<input type="email" id="pwseo-schema-org-email" name="pwseo_schema_org_email" class="pwseo-field__input regular-text" value="<?php echo esc_attr( $org_email ); ?>">
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-schema-org-phone"><?php esc_html_e( 'Phone', 'presswow-seo' ); ?></label>
			<input type="tel" id="pwseo-schema-org-phone" name="pwseo_schema_org_phone" class="pwseo-field__input regular-text" value="<?php echo esc_attr( $org_phone ); ?>">
		</div>

		<hr class="pwseo-divider">

		<!-- Organization details (optional, advanced) -->
		<div class="pwseo-section-heading"><?php esc_html_e( 'Additional Organization Details', 'presswow-seo' ); ?></div>
		<p class="pwseo-field__description"><?php esc_html_e( 'Optional. Filled-in values are added to your structured data for richer search and AI coverage. Leave blank to omit.', 'presswow-seo' ); ?></p>

		<?php
		$org_legal_name = $this->get_setting( 'pwseo_schema_org_legal_name' );
		$org_alt_name   = $this->get_setting( 'pwseo_schema_org_alternate_name' );
		$org_founding   = $this->get_setting( 'pwseo_schema_org_founding_date' );
		$org_employees  = $this->get_setting( 'pwseo_schema_org_employees' );
		$org_vat        = $this->get_setting( 'pwseo_schema_org_vat_id' );
		$org_tax        = $this->get_setting( 'pwseo_schema_org_tax_id' );
		$org_slogan     = $this->get_setting( 'pwseo_schema_org_slogan' );
		$org_image_id   = \PressWOW\SEO\Options\Settings_Repository::shared()->int( 'pwseo_schema_org_image' );
		$org_image_url  = '';
		if ( $org_image_id > 0 ) {
			$org_image_attachment = wp_get_attachment_url( $org_image_id );
			$org_image_url        = false !== $org_image_attachment ? $org_image_attachment : '';
		}
		?>

		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-schema-org-legal-name"><?php esc_html_e( 'Legal name', 'presswow-seo' ); ?></label>
			<input type="text" id="pwseo-schema-org-legal-name" name="pwseo_schema_org_legal_name" class="pwseo-field__input regular-text" value="<?php echo esc_attr( $org_legal_name ); ?>">
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-schema-org-alternate-name"><?php esc_html_e( 'Alternate name', 'presswow-seo' ); ?></label>
			<input type="text" id="pwseo-schema-org-alternate-name" name="pwseo_schema_org_alternate_name" class="pwseo-field__input regular-text" value="<?php echo esc_attr( $org_alt_name ); ?>">
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-schema-org-slogan"><?php esc_html_e( 'Slogan', 'presswow-seo' ); ?></label>
			<input type="text" id="pwseo-schema-org-slogan" name="pwseo_schema_org_slogan" class="pwseo-field__input regular-text" value="<?php echo esc_attr( $org_slogan ); ?>">
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-schema-org-founding-date"><?php esc_html_e( 'Founding date', 'presswow-seo' ); ?></label>
			<input type="date" id="pwseo-schema-org-founding-date" name="pwseo_schema_org_founding_date" class="pwseo-field__input" value="<?php echo esc_attr( $org_founding ); ?>">
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-schema-org-employees"><?php esc_html_e( 'Number of employees', 'presswow-seo' ); ?></label>
			<input type="number" min="0" id="pwseo-schema-org-employees" name="pwseo_schema_org_employees" class="pwseo-field__input" value="<?php echo esc_attr( $org_employees ); ?>" style="max-width:200px">
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-schema-org-vat-id"><?php esc_html_e( 'VAT ID', 'presswow-seo' ); ?></label>
			<input type="text" id="pwseo-schema-org-vat-id" name="pwseo_schema_org_vat_id" class="pwseo-field__input regular-text" value="<?php echo esc_attr( $org_vat ); ?>">
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-schema-org-tax-id"><?php esc_html_e( 'Tax ID', 'presswow-seo' ); ?></label>
			<input type="text" id="pwseo-schema-org-tax-id" name="pwseo_schema_org_tax_id" class="pwseo-field__input regular-text" value="<?php echo esc_attr( $org_tax ); ?>">
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label"><?php esc_html_e( 'Additional image', 'presswow-seo' ); ?></label>
			<div class="pwseo-media-picker" data-target="pwseo-schema-org-image">
				<input type="hidden" name="pwseo_schema_org_image" id="pwseo-schema-org-image" value="<?php echo esc_attr( (string) $org_image_id ); ?>">
				<div class="pwseo-media-picker__preview" <?php echo $org_image_url ? '' : 'style="display:none;"'; ?>>
					<img src="<?php echo esc_url( $org_image_url ); ?>" alt="" class="pwseo-media-picker__image">
					<button type="button" class="button pwseo-media-picker__remove"><?php esc_html_e( 'Remove', 'presswow-seo' ); ?></button>
				</div>
				<button type="button" class="button pwseo-media-picker__select" <?php echo $org_image_url ? 'style="display:none;"' : ''; ?>><?php esc_html_e( 'Select Image', 'presswow-seo' ); ?></button>
			</div>
		</div>

		<hr class="pwseo-divider">

		<!-- Location -->
		<div class="pwseo-section-heading"><?php esc_html_e( 'Location', 'presswow-seo' ); ?></div>

		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-schema-location">
		<?php esc_html_e( 'Business Location', 'presswow-seo' ); ?>
			</label>
		<?php if ( ! empty( $locations ) ) : ?>
				<select id="pwseo-schema-location" name="pwseo_schema_location" class="pwseo-field__input">
					<option value=""><?php esc_html_e( 'None (Organization only)', 'presswow-seo' ); ?></option>
			<?php foreach ( $locations as $loc_id => $loc ) : ?>
				<?php
				$loc_name = $loc['name'] ?? '';
				if ( '' === $loc_name || empty( $loc['name_custom'] ) ) {
					$loc_name = get_bloginfo( 'name' );
				}
				$loc_city  = $loc['city'] ?? '';
				$loc_label = $loc_name;
				if ( '' !== $loc_city ) {
					$loc_label .= ' — ' . $loc_city;
				}
				?>
						<option value="<?php echo esc_attr( $loc_id ); ?>" <?php selected( $selected_loc, $loc_id ); ?>>
				<?php echo esc_html( $loc_label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<p class="pwseo-field__description">
			<?php
			printf(
						/* translators: %s: URL to locations settings page */
				esc_html__( 'Select a location to output LocalBusiness schema. Manage locations under %s.', 'presswow-seo' ),
				'<a href="' . esc_url( admin_url( 'options-general.php?page=pwseo-locations' ) ) . '">' . esc_html__( 'Settings > Locations', 'presswow-seo' ) . '</a>'
			);
			?>
				</p>
			<?php else : ?>
				<p class="pwseo-field__description">
				<?php
				printf(
						/* translators: %s: URL to locations settings page */
					esc_html__( 'No locations created yet. %s to add your first location.', 'presswow-seo' ),
					'<a href="' . esc_url( admin_url( 'options-general.php?page=pwseo-locations' ) ) . '">' . esc_html__( 'Go to Settings > Locations', 'presswow-seo' ) . '</a>'
				);
				?>
				</p>
			<?php endif; ?>
		</div>

		<hr class="pwseo-divider">

		<!-- WebSite -->
		<div class="pwseo-section-heading"><?php esc_html_e( 'Google Search Appearance', 'presswow-seo' ); ?></div>

		<div class="pwseo-field">
			<label class="pwseo-field__label">
				<input type="checkbox" name="pwseo_schema_website_enabled" value="1" <?php checked( $website_enabled ); ?>>
		<?php esc_html_e( 'Show your site name in Google', 'presswow-seo' ); ?>
			</label>
			<p class="pwseo-field__description"><?php esc_html_e( 'Tells Google your site\'s official name and URL so it displays correctly in search results.', 'presswow-seo' ); ?></p>
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label">
				<input type="checkbox" name="pwseo_schema_website_searchbox" value="1" <?php checked( $website_search ); ?>>
		<?php esc_html_e( 'Show a search box in Google results', 'presswow-seo' ); ?>
			</label>
			<p class="pwseo-field__description"><?php esc_html_e( 'When enabled, Google may display a search box for your site directly in search results.', 'presswow-seo' ); ?></p>
		</div>

		<?php $website_alt_name = $this->get_setting( 'pwseo_schema_website_alternate_name' ); ?>
		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-schema-website-alternate-name"><?php esc_html_e( 'Site alternate name', 'presswow-seo' ); ?></label>
			<input type="text" id="pwseo-schema-website-alternate-name" name="pwseo_schema_website_alternate_name" class="pwseo-field__input regular-text" value="<?php echo esc_attr( $website_alt_name ); ?>">
			<p class="pwseo-field__description"><?php esc_html_e( 'Optional. An alternative name for your site (e.g. an abbreviation) that search engines may also recognize.', 'presswow-seo' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Save settings from POST data.
	 *
	 * @param array<string, mixed> $post_data POST data.
	 * @return void
	 */
	public function save_settings( array $post_data ): void {
		// Translatable fields (per language).
		$languages = $this->language_provider->get_active_languages();

		foreach ( $languages as $lang ) {
			// Name (text).
			$name_key = "pwseo_schema_org_name_{$lang}";
			$name_val = is_string( $post_data[ $name_key ] ?? null ) ? sanitize_text_field( $post_data[ $name_key ] ) : '';
			\PressWOW\SEO\Options\Settings_Repository::shared()->update( $name_key, $name_val );

			// URL (use esc_url_raw for proper URL sanitization).
			$url_key = "pwseo_schema_org_url_{$lang}";
			$url_val = is_string( $post_data[ $url_key ] ?? null ) ? esc_url_raw( $post_data[ $url_key ] ) : '';
			\PressWOW\SEO\Options\Settings_Repository::shared()->update( $url_key, $url_val );

			// Description (text).
			$desc_key = "pwseo_schema_org_description_{$lang}";
			$desc_val = is_string( $post_data[ $desc_key ] ?? null ) ? sanitize_text_field( $post_data[ $desc_key ] ) : '';
			\PressWOW\SEO\Options\Settings_Repository::shared()->update( $desc_key, $desc_val );
		}

		// Non-translatable text fields.
		$text_fields = array(
			'pwseo_schema_org_email',
			'pwseo_schema_org_phone',
			'pwseo_schema_org_legal_name',
			'pwseo_schema_org_alternate_name',
			'pwseo_schema_org_founding_date',
			'pwseo_schema_org_employees',
			'pwseo_schema_org_vat_id',
			'pwseo_schema_org_tax_id',
			'pwseo_schema_org_slogan',
			'pwseo_schema_website_alternate_name',
		);

		foreach ( $text_fields as $key ) {
			$value = is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : '';
			\PressWOW\SEO\Options\Settings_Repository::shared()->update( $key, $value );
		}

		// Logo (attachment ID).
		$logo = is_scalar( $post_data['pwseo_schema_org_logo'] ?? null ) ? absint( (string) $post_data['pwseo_schema_org_logo'] ) : 0;
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_org_logo', $logo );

		// Additional Organization image (attachment ID).
		$org_image = is_scalar( $post_data['pwseo_schema_org_image'] ?? null ) ? absint( (string) $post_data['pwseo_schema_org_image'] ) : 0;
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_org_image', $org_image );

		// Site representation.
		$represents = is_string( $post_data['pwseo_schema_site_represents'] ?? null ) ? sanitize_text_field( $post_data['pwseo_schema_site_represents'] ) : 'organization';
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_site_represents', 'person' === $represents ? 'person' : 'organization' );
		$person_user = is_scalar( $post_data['pwseo_schema_site_person_user'] ?? null ) ? absint( (string) $post_data['pwseo_schema_site_person_user'] ) : 0;
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_site_person_user', $person_user );

		// Location selector.
		$location_id = is_string( $post_data['pwseo_schema_location'] ?? null ) ? sanitize_text_field( $post_data['pwseo_schema_location'] ) : '';
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_location', $location_id );

		// Checkboxes (unchecked = not in POST data).
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_website_enabled', isset( $post_data['pwseo_schema_website_enabled'] ) );
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_website_searchbox', isset( $post_data['pwseo_schema_website_searchbox'] ) );

		// Override flags.
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_org_name_custom', isset( $post_data['pwseo_schema_org_name_custom'] ) );
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_org_url_custom', isset( $post_data['pwseo_schema_org_url_custom'] ) );
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_org_desc_custom', isset( $post_data['pwseo_schema_org_desc_custom'] ) );
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_schema_org_logo_custom', isset( $post_data['pwseo_schema_org_logo_custom'] ) );
	}

	/**
	 * Get a setting value with fallback to defaults.
	 *
	 * @param string $key Option key.
	 * @return string
	 */
	private function get_setting( string $key ): string {
		$default = self::DEFAULTS[ $key ] ?? '';

		return \PressWOW\SEO\Options\Settings_Repository::shared()->string( $key, $default );
	}
}
