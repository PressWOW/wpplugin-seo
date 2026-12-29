<?php
/**
 * Locations management page (Settings > Locations).
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

use PressWOW\SEO\Options\Settings_Repository;

/**
 * Accordion-based management page for multiple business locations.
 */
class Locations_Page {

	private const MENU_SLUG    = 'pwseo-locations';
	private const OPTION_KEY   = 'pwseo_locations';
	private const NONCE_ACTION = 'pwseo_save_location';
	private const DEFAULT_SLOT = array(
		'open'  => '09:00',
		'close' => '17:00',
	);

	/** @var array<int, string> */
	private const TEXT_KEYS = array( 'internal_name', 'name', 'phone', 'street', 'city', 'postal', 'region', 'country', 'price_range', 'currencies_accepted', 'payment_accepted', 'slogan' );

	/** @var array<int, string> */
	private const BOOL_KEYS = array( 'name_custom', 'url_custom', 'desc_custom', 'logo_custom', 'email_custom', 'is_local' );

	private const COUNTRIES = 'AT:Austria|AU:Australia|BE:Belgium|BR:Brazil|CA:Canada|CH:Switzerland|CN:China|CZ:Czech Republic|DE:Germany|DK:Denmark|ES:Spain|FI:Finland|FR:France|GB:United Kingdom|GR:Greece|HU:Hungary|IE:Ireland|IN:India|IT:Italy|JP:Japan|KR:South Korea|LU:Luxembourg|MX:Mexico|NL:Netherlands|NO:Norway|NZ:New Zealand|PL:Poland|PT:Portugal|RO:Romania|RU:Russia|SE:Sweden|SK:Slovakia|TR:Turkey|US:United States|ZA:South Africa';

	/** @var array<string, string> */
	private const BUSINESS_TYPES = array(
		'General'                => 'LocalBusiness',
		'Food & Drink'           => 'Bakery BarOrPub Brewery CafeOrCoffeeShop Distillery FastFoodRestaurant IceCreamShop Restaurant Winery',
		'Health & Medical'       => 'CommunityHealth Dentist Dermatology DietNutrition Emergency Geriatric Gynecologic MedicalClinic Midwifery Nursing Obstetric Oncologic Optician Optometric Otolaryngologic Pediatric Pharmacy Physician Physiotherapy PlasticSurgery Podiatric PrimaryCare Psychiatric PublicHealth',
		'Beauty & Wellness'      => 'BeautySalon DaySpa HairSalon HealthClub NailSalon TattooParlor',
		'Retail & Shopping'      => 'AutoPartsStore BikeStore BookStore ClothingStore ComputerStore ConvenienceStore DepartmentStore ElectronicsStore Florist FurnitureStore GardenStore GroceryStore HardwareStore HobbyShop HomeGoodsStore JewelryStore LiquorStore MensClothingStore MobilePhoneStore MovieRentalStore MusicStore OfficeEquipmentStore OutletStore PawnShop PetStore ShoeStore SportingGoodsStore TireShop ToyStore WholesaleStore',
		'Automotive'             => 'AutoBodyShop AutoDealer AutoRental AutoRepair AutoWash GasStation MotorcycleDealer MotorcycleRepair',
		'Home & Construction'    => 'Electrician GeneralContractor HVACBusiness HousePainter Locksmith MovingCompany Plumber RoofingContractor',
		'Lodging'                => 'BedAndBreakfast Campground Hostel Hotel Motel Resort',
		'Entertainment'          => 'AmusementPark ArtGallery Casino ComedyClub MovieTheater NightClub',
		'Sports & Recreation'    => 'BowlingAlley ExerciseGym GolfCourse PublicSwimmingPool SkiResort SportsClub StadiumOrArena TennisComplex',
		'Financial & Legal'      => 'AccountingService AutomatedTeller BankOrCreditUnion InsuranceAgency Attorney Notary',
		'Emergency & Government' => 'FireStation Hospital PoliceStation GovernmentOffice PostOffice',
		'Professional Services'  => 'ProfessionalService EmploymentAgency RealEstateAgent TravelAgency',
		'Other'                  => 'AnimalShelter ArchiveOrganization ChildCare DryCleaningOrLaundry InternetCafe Library RadioStation RecyclingCenter SelfStorage ShoppingCenter TelevisionStation TouristInformationCenter',
	);

	/** @var array<string, string> */
	private const TYPE_LABELS = array(
		'LocalBusiness'       => 'Local Business (General)',
		'DietNutrition'       => 'Diet & Nutrition',
		'BedAndBreakfast'     => 'Bed & Breakfast',
		'AutomatedTeller'     => 'ATM',
		'ProfessionalService' => 'Professional Service (General)',
	);

	/** @var array<string, true>|null */
	private static ?array $valid_types = null;

	/** @var array{name: string, url: string, description: string, email: string, wp_logo_url: string, day_labels: array<int, string>, type_options: string, country_options: string}|null */
	private ?array $render_ctx = null;

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'admin_init', array( $this, 'handle_save' ) );
		add_action( 'admin_init', array( $this, 'handle_delete' ) );
		add_action( 'admin_init', array( $this, 'handle_set_default' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function register_menu_page(): void {
		add_options_page( __( 'Locations', 'presswow-seo' ), __( 'Locations', 'presswow-seo' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_page' ) );
	}

	public function enqueue_assets( mixed $hook ): void {
		if ( 'settings_page_' . self::MENU_SLUG === $hook ) {
			Admin_UI::enqueue_settings_assets( 'pwseo-locations-page', 'assets/js/locations-page.js', true );
		}
	}

	public function handle_save(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified via Admin_UI::verify_request().
		if ( 'save' !== ( $_POST['pwseo_location_action'] ?? null ) || ! Admin_UI::verify_request( $_POST, self::NONCE_ACTION ) ) {
			return;
		}

		$raw_id      = is_string( $_POST['pwseo_location_id'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['pwseo_location_id'] ) ) : '';
		$location_id = '' === $raw_id ? '' : Admin_UI::verify_prefixed_id( $_POST, 'pwseo_location_id', 'loc_' );
		if ( null === $location_id ) {
			return;
		}

		$location = $this->sanitize_location( wp_unslash( $_POST ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( '' === $location['internal_name'] ) {
			wp_safe_redirect( Admin_UI::options_url( self::MENU_SLUG, array( 'pwseo_error' => 'missing_internal_name' ), '' !== $location_id ? 'loc-' . $location_id : '' ) );
			exit;
		}

		$locations                 = $this->get_locations();
		$location_id               = '' !== $location_id ? $location_id : uniqid( 'loc_', true );
		$location['is_default']    = isset( $locations[ $location_id ] ) ? ! empty( $locations[ $location_id ]['is_default'] ) : empty( $locations );
		$locations[ $location_id ] = $location;

		$this->save_locations( $locations );
		wp_safe_redirect( Admin_UI::options_url( self::MENU_SLUG, array( 'pwseo_saved' => '1' ), 'loc-' . $location_id ) );
		exit;
	}

	public function handle_delete(): void {
		$this->handle_get_action(
			'pwseo_delete_location',
			'pwseo_deleted',
			static function ( array &$locations, string $id ): void {
				$was_default = ! empty( $locations[ $id ]['is_default'] );
				unset( $locations[ $id ] );
				if ( $was_default && ! empty( $locations ) ) {
					$locations[ array_key_first( $locations ) ]['is_default'] = true;
				}
			}
		);
	}

	public function handle_set_default(): void {
		$this->handle_get_action(
			'pwseo_set_default',
			'pwseo_saved',
			static function ( array &$locations, string $id ): void {
				foreach ( array_keys( $locations ) as $key ) {
					$locations[ $key ]['is_default'] = ( $key === $id );
				}
			}
		);
	}

	public function render_page(): void {
		$locations = $this->get_locations();
		$this->prepare_render_context( $locations );

		Admin_UI::render_entity_list_page(
			array(
				'title'      => __( 'Locations', 'presswow-seo' ),
				'plural'     => 'locations',
				'singular'   => 'location',
				'add_label'  => __( 'Add Location', 'presswow-seo' ),
				'empty_text' => __( 'No locations yet. Add your first business location to get started.', 'presswow-seo' ),
				'notices'    => static function (): void {
					Admin_UI::render_query_notices(
						array(
							'pwseo_saved'   => array( __( 'Location saved.', 'presswow-seo' ) ),
							'pwseo_deleted' => array( __( 'Location deleted.', 'presswow-seo' ) ),
						)
					);
					// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect error flag.
					if ( 'missing_internal_name' === ( is_string( $_GET['pwseo_error'] ?? null ) ? sanitize_key( wp_unslash( $_GET['pwseo_error'] ) ) : '' ) ) {
						Admin_UI::notice( __( 'Internal name is required.', 'presswow-seo' ), 'error' );
					}
				},
			),
			$locations,
			array( $this, 'render_location_card' ),
			$this->sanitize_location( array() )
		);
		$this->render_ctx = null;
	}

	/** @param callable(array<string, array<string, mixed>>&, string): void $mutate Mutator callback. */
	private function handle_get_action( string $action, string $notice_flag, callable $mutate ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified via Admin_UI::verify_request().
		$location_id = Admin_UI::verify_request( $_GET, $action ) ? Admin_UI::verify_prefixed_id( $_GET, $action, 'loc_' ) : null;
		$locations   = null !== $location_id ? $this->get_locations() : array();
		if ( null === $location_id || ! isset( $locations[ $location_id ] ) ) {
			return;
		}

		$mutate( $locations, $location_id );
		$this->save_locations( $locations );
		wp_safe_redirect( Admin_UI::options_url( self::MENU_SLUG, array( $notice_flag => '1' ) ) );
		exit;
	}

	/** @return array<string, array<string, mixed>> */
	private function get_locations(): array {
		return array_filter( Settings_Repository::shared()->array( self::OPTION_KEY ), 'is_array' );
	}

	/** @param array<string, array<string, mixed>> $locations Locations data. */
	private function save_locations( array $locations ): void {
		Settings_Repository::shared()->update( self::OPTION_KEY, $locations );
	}

	/**
	 * @param array<string, mixed> $post_data POST data.
	 * @return array<string, mixed>
	 */
	private function sanitize_location( array $post_data ): array {
		$loc = is_array( $post_data['pwseo_loc'] ?? null ) ? $post_data['pwseo_loc'] : array();
		$out = array();
		foreach ( self::TEXT_KEYS as $key ) {
			$out[ $key ] = is_string( $loc[ $key ] ?? null ) ? sanitize_text_field( $loc[ $key ] ) : '';
		}
		foreach ( self::BOOL_KEYS as $key ) {
			$out[ $key ] = ! empty( $loc[ $key ] );
		}

		return array_merge(
			$out,
			array(
				'url'           => is_string( $loc['url'] ?? null ) ? esc_url_raw( $loc['url'] ) : '',
				'description'   => is_string( $loc['description'] ?? null ) ? sanitize_textarea_field( $loc['description'] ) : '',
				'logo'          => is_scalar( $loc['logo'] ?? null ) ? absint( (string) $loc['logo'] ) : 0,
				'email'         => is_string( $loc['email'] ?? null ) ? sanitize_email( $loc['email'] ) : '',
				'business_type' => $this->sanitize_business_type( is_string( $loc['business_type'] ?? null ) ? sanitize_text_field( $loc['business_type'] ) : '' ),
				'lat'           => $this->sanitize_coordinate( is_scalar( $loc['lat'] ?? null ) ? (string) $loc['lat'] : '', -90.0, 90.0 ),
				'lng'           => $this->sanitize_coordinate( is_scalar( $loc['lng'] ?? null ) ? (string) $loc['lng'] : '', -180.0, 180.0 ),
				'is_default'    => false,
				'hours'         => $this->sanitize_hours( $loc['hours'] ?? null ),
				'service_areas' => $this->sanitize_service_areas( $loc['service_areas'] ?? array() ),
			)
		);
	}

	/** @return array<int, array<string, mixed>> */
	private function sanitize_hours( mixed $hours_data ): array {
		if ( ! is_array( $hours_data ) ) {
			return $this->get_default_hours();
		}

		$hours = array();
		for ( $index = 0; $index < 7; $index++ ) {
			$day_data = is_array( $hours_data[ $index ] ?? null ) ? $hours_data[ $index ] : array();
			$slots    = array();
			foreach ( is_array( $day_data['slots'] ?? null ) ? $day_data['slots'] : array() as $slot ) {
				if ( ! is_array( $slot ) ) {
					continue;
				}
				$open  = $this->sanitize_time( is_string( $slot['open'] ?? null ) ? $slot['open'] : '' );
				$close = $this->sanitize_time( is_string( $slot['close'] ?? null ) ? $slot['close'] : '' );
				if ( '' !== $open && '' !== $close ) {
					$slots[] = array(
						'open'  => $open,
						'close' => $close,
					);
				}
			}
			$hours[] = array(
				'closed' => ! empty( $day_data['closed'] ),
				'slots'  => empty( $slots ) ? array( self::DEFAULT_SLOT ) : $slots,
			);
		}

		return $hours;
	}

	/** @return array<int, array<string, mixed>> */
	private function get_default_hours(): array {
		return array_map(
			static fn( int $index ): array => array(
				'closed' => $index >= 5,
				'slots'  => array( self::DEFAULT_SLOT ),
			),
			range( 0, 6 )
		);
	}

	/** @return array<int, array<string, string>> */
	private function sanitize_service_areas( mixed $areas_data ): array {
		if ( ! is_array( $areas_data ) ) {
			return array();
		}

		$areas = array();
		foreach ( $areas_data as $area ) {
			$name = is_array( $area ) && is_string( $area['name'] ?? null ) ? sanitize_text_field( $area['name'] ) : '';
			if ( '' !== $name ) {
				$type    = is_string( $area['type'] ?? null ) ? sanitize_text_field( $area['type'] ) : '';
				$areas[] = array(
					'type' => in_array( $type, array( 'City', 'State', 'Country' ), true ) ? $type : 'City',
					'name' => $name,
				);
			}
		}

		return $areas;
	}

	private function sanitize_business_type( string $type ): string {
		self::$valid_types ??= array_fill_keys( explode( ' ', implode( ' ', self::BUSINESS_TYPES ) ), true );

		return isset( self::$valid_types[ $type ] ) ? $type : 'LocalBusiness';
	}

	private function sanitize_coordinate( string $value, float $min, float $max ): string {
		$value = trim( $value );
		if ( '' === $value || ! is_numeric( $value ) ) {
			return '';
		}
		$float = (float) $value;

		return ( $float >= $min && $float <= $max ) ? (string) $float : '';
	}

	private function sanitize_time( string $value ): string {
		$value = sanitize_text_field( $value );

		return 1 === preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $value ) ? $value : '';
	}

	/** @param array<string, array<string, mixed>> $locations Saved locations. */
	private function prepare_render_context( array $locations ): void {
		$wp_logo_id = (int) get_theme_mod( 'custom_logo' );
		$logo_ids   = array_values( array_unique( array_filter( array_merge( array( $wp_logo_id ), array_map( static fn( array $loc ): int => absint( $loc['logo'] ?? 0 ), $locations ) ) ) ) );
		if ( ! empty( $logo_ids ) ) {
			_prime_post_caches( $logo_ids, false, true );
		}

		$type_html = '';
		foreach ( self::BUSINESS_TYPES as $group => $slugs ) {
			$type_html .= '<optgroup label="' . esc_attr( $group ) . '">';
			foreach ( explode( ' ', $slugs ) as $slug ) {
				$label      = self::TYPE_LABELS[ $slug ] ?? str_replace( ' Or ', ' / ', (string) preg_replace( '/(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', ' ', $slug ) );
				$type_html .= '<option value="' . esc_attr( $slug ) . '">' . esc_html( $label ) . '</option>';
			}
			$type_html .= '</optgroup>';
		}

		$country_html = '<option value="">' . esc_html__( '— Select —', 'presswow-seo' ) . '</option>';
		foreach ( explode( '|', self::COUNTRIES ) as $pair ) {
			list( $code, $name ) = explode( ':', $pair, 2 );
			$country_html       .= '<option value="' . esc_attr( $code ) . '">' . esc_html( $name ) . '</option>';
		}

		$wp_logo_raw      = $wp_logo_id > 0 ? wp_get_attachment_image_url( $wp_logo_id, 'medium' ) : false;
		$this->render_ctx = array(
			'name'            => get_bloginfo( 'name' ),
			'url'             => home_url(),
			'description'     => get_bloginfo( 'description' ),
			'email'           => (string) get_option( 'admin_email' ),
			'wp_logo_url'     => is_string( $wp_logo_raw ) ? $wp_logo_raw : '',
			'day_labels'      => array( __( 'Monday', 'presswow-seo' ), __( 'Tuesday', 'presswow-seo' ), __( 'Wednesday', 'presswow-seo' ), __( 'Thursday', 'presswow-seo' ), __( 'Friday', 'presswow-seo' ), __( 'Saturday', 'presswow-seo' ), __( 'Sunday', 'presswow-seo' ) ),
			'type_options'    => $type_html,
			'country_options' => $country_html,
		);
	}

	private function render_loc_section( string $slug, string $title, callable $body, bool $expanded = false ): void {
		?>
		<div class="pwseo-loc-section" data-pwseo-loc-section="<?php echo esc_attr( $slug ); ?>">
			<button type="button" class="pwseo-loc-section__header" aria-expanded="<?php echo $expanded ? 'true' : 'false'; ?>">
				<span><?php echo esc_html( $title ); ?></span><span class="pwseo-loc-section__icon dashicons dashicons-arrow-down-alt2"></span>
			</button>
			<div class="pwseo-loc-section__panel"<?php echo $expanded ? '' : ' hidden'; ?>><?php $body(); ?></div>
		</div>
		<?php
	}

	/** @param array<string, mixed> $location Location data. */
	private function render_input_field( string $uid, string $key, string $label, array $location, string $type = 'text', string $placeholder = '', string $description = '', bool $short = false, bool $required = false ): void {
		$field_id = 'pwseo-loc-' . $uid . '-' . str_replace( '_', '-', $key );
		$value    = is_scalar( $location[ $key ] ?? null ) ? (string) $location[ $key ] : '';
		$classes  = 'regular-text pwseo-field__input' . ( $short ? ' pwseo-field__input--short' : '' );
		?>
		<div class="pwseo-field">
			<label class="pwseo-field__label" for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $label ); ?></label>
			<input type="<?php echo esc_attr( $type ); ?>" id="<?php echo esc_attr( $field_id ); ?>" name="pwseo_loc[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $value ); ?>" class="<?php echo esc_attr( $classes ); ?>"<?php echo '' !== $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : ''; ?><?php echo $required ? ' required' : ''; ?>>
		<?php if ( '' !== $description ) : ?>
				<p class="pwseo-field__description"><?php echo esc_html( $description ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_select_field( string $uid, string $key, string $label, string $options_html, string $selected, string $description = '' ): void {
		$select_id = 'pwseo-loc-' . $uid . '-' . str_replace( '_', '-', $key );
		if ( '' !== $selected ) {
			$needle       = 'value="' . esc_attr( $selected ) . '"';
			$options_html = str_replace( $needle, $needle . ' selected', $options_html );
		}
		?>
		<div class="pwseo-field">
			<label class="pwseo-field__label" for="<?php echo esc_attr( $select_id ); ?>"><?php echo esc_html( $label ); ?></label>
		<?php if ( '' !== $description ) : ?>
				<p class="pwseo-field__description" style="margin-bottom:8px"><?php echo esc_html( $description ); ?></p>
			<?php endif; ?>
			<select id="<?php echo esc_attr( $select_id ); ?>" name="pwseo_loc[<?php echo esc_attr( $key ); ?>]" class="pwseo-field__input"><?php echo $options_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Pre-escaped option markup. ?></select>
		</div>
		<?php
	}

	/** @param array<string, mixed> $location Location data. */
	public function render_location_card( string $id, array $location ): void {
		$is_new        = '' === $id;
		$uid           = $is_new ? 'new' : $id;
		$is_default    = ! empty( $location['is_default'] );
		$internal_name = trim( (string) ( $location['internal_name'] ?? '' ) );
		$city          = (string) ( $location['city'] ?? '' );
		$biz_type      = (string) ( $location['business_type'] ?? 'LocalBusiness' );
		$is_local      = ! empty( $location['is_local'] );
		$display_name  = '' !== $internal_name ? $internal_name : ( $is_new ? __( 'New Location', 'presswow-seo' ) : __( 'Unnamed Location', 'presswow-seo' ) );
		?>
		<div class="pwseo-location" id="loc-<?php echo esc_attr( $id ); ?>" data-pwseo-location="<?php echo esc_attr( $id ); ?>">
			<button type="button" class="pwseo-location__header" aria-expanded="<?php echo $is_new ? 'true' : 'false'; ?>">
				<span class="pwseo-location__header-text">
					<span class="pwseo-location__name"><?php echo esc_html( $display_name ); ?></span>
					<span class="pwseo-location__meta">
		<?php if ( '' !== $city ) : ?>
							<span class="pwseo-location__city"><?php echo esc_html( $city ); ?></span>
						<?php endif; ?>
		<?php if ( $is_local ) : ?>
							<span class="pwseo-location__badge"><?php echo esc_html( $biz_type ); ?></span>
						<?php endif; ?>
		<?php if ( $is_default ) : ?>
							<span class="pwseo-location__badge pwseo-location__badge--default"><?php esc_html_e( 'Default', 'presswow-seo' ); ?></span>
						<?php endif; ?>
					</span>
				</span>
				<span class="pwseo-location__icon dashicons dashicons-arrow-down-alt2"></span>
			</button>
			<div class="pwseo-location__panel"<?php echo $is_new ? '' : ' hidden'; ?>>
				<form method="post" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
					<input type="hidden" name="pwseo_location_action" value="save">
					<input type="hidden" name="pwseo_location_id" value="<?php echo esc_attr( $id ); ?>">
		<?php wp_nonce_field( self::NONCE_ACTION ); ?>
					<div class="pwseo-location__content">
		<?php
		$this->render_loc_section( 'identity', __( 'Identity', 'presswow-seo' ), fn() => $this->render_identity_fields( $uid, $location ), true );
		$this->render_loc_section( 'business-type', __( 'Business Type', 'presswow-seo' ), fn() => $this->render_business_type_fields( $uid, $location ) );
		$this->render_loc_section( 'address', __( 'Address', 'presswow-seo' ), fn() => $this->render_address_fields( $uid, $location ) );
		$this->render_loc_section(
			'geo',
			__( 'Geo Coordinates', 'presswow-seo' ),
			function () use ( $uid, $location ): void {
				$this->render_input_field( $uid, 'lat', __( 'Latitude', 'presswow-seo' ), $location, 'text', '48.1351', '', true );
				$this->render_input_field( $uid, 'lng', __( 'Longitude', 'presswow-seo' ), $location, 'text', '11.5820', '', true );
			}
		);
		$this->render_loc_section( 'hours', __( 'Opening Hours', 'presswow-seo' ), fn() => $this->render_hours_fields( $location ) );
		$this->render_loc_section( 'service-areas', __( 'Service Area', 'presswow-seo' ), fn() => $this->render_service_areas_fields( $location ) );
		$this->render_loc_section( 'price-range', __( 'Price Range', 'presswow-seo' ), fn() => $this->render_input_field( $uid, 'price_range', __( 'Price Range', 'presswow-seo' ), $location, 'text', '$$', __( 'Use $ signs (e.g., $, $$, $$$) or a text range.', 'presswow-seo' ), true ) );
		$this->render_loc_section(
			'business-details',
			__( 'Business Details', 'presswow-seo' ),
			function () use ( $uid, $location ): void {
				$this->render_input_field( $uid, 'currencies_accepted', __( 'Currencies accepted', 'presswow-seo' ), $location, 'text', 'EUR, CHF', __( 'ISO 4217 currency codes (e.g. EUR, USD, CHF).', 'presswow-seo' ) );
				$this->render_input_field( $uid, 'payment_accepted', __( 'Payment accepted', 'presswow-seo' ), $location, 'text', 'Cash, Credit Card, Invoice', __( 'Payment methods accepted (e.g. Cash, Credit Card, Bank Transfer).', 'presswow-seo' ) );
				$this->render_input_field( $uid, 'slogan', __( 'Slogan', 'presswow-seo' ), $location );
			}
		);
		?>
					</div>
					<div class="pwseo-location__footer">
		<?php submit_button( __( 'Save Location', 'presswow-seo' ), 'primary', 'submit', false ); ?>
		<?php if ( ! $is_new ) : ?>
							<span class="pwseo-location__actions">
			<?php if ( ! $is_default ) : ?>
									<a href="<?php echo esc_url( wp_nonce_url( Admin_UI::options_url( self::MENU_SLUG, array( 'pwseo_set_default' => $id ) ), 'pwseo_set_default' ) ); ?>" class="button"><?php esc_html_e( 'Set as Default', 'presswow-seo' ); ?></a>
								<?php endif; ?>
								<a href="<?php echo esc_url( wp_nonce_url( Admin_UI::options_url( self::MENU_SLUG, array( 'pwseo_delete_location' => $id ) ), 'pwseo_delete_location' ) ); ?>" class="button pwseo-location__delete" data-confirm="<?php esc_attr_e( 'Are you sure you want to delete this location?', 'presswow-seo' ); ?>"><?php esc_html_e( 'Delete', 'presswow-seo' ); ?></a>
							</span>
						<?php endif; ?>
					</div>
				</form>
			</div>
		</div>
		<?php
	}

	/** @param array<string, mixed> $location Location data. */
	private function render_identity_fields( string $uid, array $location ): void {
		$ctx = $this->render_ctx;
		$this->render_input_field( $uid, 'internal_name', __( 'Internal name *', 'presswow-seo' ), $location, 'text', '', __( 'Used only in WordPress admin to identify this location. It is not shown publicly or in schema output.', 'presswow-seo' ), false, true );
		$this->render_override_field( $uid, 'name', __( 'Name', 'presswow-seo' ), $ctx['name'] ?? get_bloginfo( 'name' ), $location );
		$this->render_override_field( $uid, 'url', __( 'URL', 'presswow-seo' ), $ctx['url'] ?? home_url(), $location, 'url' );
		$this->render_override_field( $uid, 'description', __( 'Description', 'presswow-seo' ), $ctx['description'] ?? get_bloginfo( 'description' ), $location, 'textarea', 'desc_custom' );
		$this->render_logo_field( $uid, $location );
		$this->render_override_field( $uid, 'email', __( 'Email', 'presswow-seo' ), $ctx['email'] ?? (string) get_option( 'admin_email' ), $location, 'email' );
		$this->render_input_field( $uid, 'phone', __( 'Phone', 'presswow-seo' ), $location, 'tel' );
	}

	/** @param array<string, mixed> $location Location data. */
	private function render_override_field( string $uid, string $key, string $label, string $wp_default, array $location, string $type = 'text', string $custom_key = '' ): void {
		$custom_key = '' !== $custom_key ? $custom_key : $key . '_custom';
		$is_custom  = ! empty( $location[ $custom_key ] );
		$value      = (string) ( $location[ $key ] ?? '' );
		$field_id   = 'pwseo-loc-' . $uid . '-' . $key;
		?>
		<div class="pwseo-field">
			<label class="pwseo-field__label"><?php echo esc_html( $label ); ?></label>
			<p class="pwseo-wp-default"<?php echo $is_custom ? ' style="display:none"' : ''; ?>><strong><?php esc_html_e( 'WordPress default:', 'presswow-seo' ); ?></strong> <?php echo esc_html( $wp_default ); ?></p>
			<div class="pwseo-field__checkbox-group"><label><input type="checkbox" name="pwseo_loc[<?php echo esc_attr( $custom_key ); ?>]" value="1" class="pwseo-override-toggle" <?php checked( $is_custom ); ?>> <?php esc_html_e( 'Use custom value', 'presswow-seo' ); ?></label></div>
			<div class="pwseo-override-field"<?php echo $is_custom ? '' : ' style="display:none"'; ?>>
		<?php if ( 'textarea' === $type ) : ?>
					<textarea id="<?php echo esc_attr( $field_id ); ?>" name="pwseo_loc[<?php echo esc_attr( $key ); ?>]" class="large-text pwseo-field__input" rows="3"><?php echo esc_textarea( $value ); ?></textarea>
				<?php else : ?>
					<input type="<?php echo esc_attr( $type ); ?>" id="<?php echo esc_attr( $field_id ); ?>" name="pwseo_loc[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $value ); ?>" class="regular-text pwseo-field__input">
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/** @param array<string, mixed> $location Location data. */
	private function render_logo_field( string $uid, array $location ): void {
		$is_custom   = ! empty( $location['logo_custom'] );
		$logo_id     = absint( $location['logo'] ?? 0 );
		$logo_raw    = $logo_id > 0 ? wp_get_attachment_image_url( $logo_id, 'medium' ) : false;
		$wp_logo_url = $this->render_ctx['wp_logo_url'] ?? '';
		?>
		<div class="pwseo-field">
			<label class="pwseo-field__label"><?php esc_html_e( 'Logo', 'presswow-seo' ); ?></label>
			<p class="pwseo-wp-default"<?php echo $is_custom ? ' style="display:none"' : ''; ?>><strong><?php esc_html_e( 'WordPress default:', 'presswow-seo' ); ?></strong> <?php echo '' !== $wp_logo_url ? esc_html__( 'Theme custom logo', 'presswow-seo' ) : esc_html__( 'No logo set', 'presswow-seo' ); ?></p>
		<?php if ( '' !== $wp_logo_url && ! $is_custom ) : ?>
				<img src="<?php echo esc_url( $wp_logo_url ); ?>" alt="" class="pwseo-media-picker__image" style="margin-bottom:8px;">
			<?php endif; ?>
			<div class="pwseo-field__checkbox-group"><label><input type="checkbox" name="pwseo_loc[logo_custom]" value="1" class="pwseo-override-toggle" <?php checked( $is_custom ); ?>> <?php esc_html_e( 'Use custom logo', 'presswow-seo' ); ?></label></div>
			<div class="pwseo-override-field"<?php echo $is_custom ? '' : ' style="display:none"'; ?>>
		<?php Admin_UI::media_picker( 'pwseo_loc[logo]', 'pwseo-loc-' . $uid . '-logo', $logo_id, is_string( $logo_raw ) ? $logo_raw : '', __( 'Select Logo', 'presswow-seo' ) ); ?>
			</div>
		</div>
		<?php
	}

	/** @param array<string, mixed> $location Location data. */
	private function render_business_type_fields( string $uid, array $location ): void {
		$is_local = ! empty( $location['is_local'] );
		?>
		<div class="pwseo-field">
			<div class="pwseo-field__checkbox-group"><label><input type="checkbox" name="pwseo_loc[is_local]" value="1" class="pwseo-local-toggle" <?php checked( $is_local ); ?>> <?php esc_html_e( 'This business has a physical location or serves a local area', 'presswow-seo' ); ?></label></div>
			<p class="pwseo-field__description"><?php esc_html_e( 'Enable this for shops, restaurants, offices, clinics, or any business that customers can visit or that serves a specific area. This helps Google show your business in local search results and Maps.', 'presswow-seo' ); ?></p>
		</div>
		<div class="pwseo-local-fields"<?php echo $is_local ? '' : ' style="display:none"'; ?>>
		<?php $this->render_select_field( $uid, 'business_type', __( 'Business Type', 'presswow-seo' ), $this->render_ctx['type_options'] ?? '', (string) ( $location['business_type'] ?? 'LocalBusiness' ), __( 'Pick the most specific type that matches your business. For example, choose "Bakery" instead of "Local Business (General)". If nothing fits, use "Local Business (General)" or "Professional Service (General)".', 'presswow-seo' ) ); ?>
		</div>
		<?php
	}

	/** @param array<string, mixed> $location Location data. */
	private function render_address_fields( string $uid, array $location ): void {
		$this->render_input_field( $uid, 'street', __( 'Street', 'presswow-seo' ), $location );
		$this->render_input_field( $uid, 'city', __( 'City', 'presswow-seo' ), $location );
		$this->render_input_field( $uid, 'postal', __( 'Postal Code', 'presswow-seo' ), $location, 'text', '', '', true );
		$this->render_input_field( $uid, 'region', __( 'Region / State', 'presswow-seo' ), $location );
		$this->render_select_field( $uid, 'country', __( 'Country', 'presswow-seo' ), $this->render_ctx['country_options'] ?? '', (string) ( $location['country'] ?? '' ) );
	}

	/** @param array<string, mixed> $location Location data. */
	private function render_hours_fields( array $location ): void {
		$hours      = is_array( $location['hours'] ?? null ) ? $location['hours'] : $this->get_default_hours();
		$day_labels = $this->render_ctx['day_labels'] ?? array();
		?>
		<table class="pwseo-hours-table">
			<thead><tr><th><?php esc_html_e( 'Day', 'presswow-seo' ); ?></th><th><?php esc_html_e( 'Hours', 'presswow-seo' ); ?></th><th><?php esc_html_e( 'Closed', 'presswow-seo' ); ?></th></tr></thead>
			<tbody>
		<?php
		foreach ( $day_labels as $index => $day_label ) :
			$day_data = is_array( $hours[ $index ] ?? null ) ? $hours[ $index ] : array();
			$closed   = ! empty( $day_data['closed'] );
			$slots    = is_array( $day_data['slots'] ?? null ) ? $day_data['slots'] : array( self::DEFAULT_SLOT );
			?>
					<tr class="pwseo-hours-table__row" data-day="<?php echo esc_attr( (string) $index ); ?>">
						<td class="pwseo-hours-table__day"><?php echo esc_html( $day_label ); ?></td>
						<td class="pwseo-hours-table__slots">
							<div class="pwseo-hours-slots"<?php echo $closed ? ' style="display:none"' : ''; ?>>
			<?php foreach ( $slots as $slot_index => $slot ) : ?>
									<div class="pwseo-hours-slot">
										<input type="time" name="pwseo_loc[hours][<?php echo esc_attr( (string) $index ); ?>][slots][<?php echo esc_attr( (string) $slot_index ); ?>][open]" value="<?php echo esc_attr( (string) ( $slot['open'] ?? '09:00' ) ); ?>" class="pwseo-hours-slot__time">
										<span class="pwseo-hours-slot__sep">&ndash;</span>
										<input type="time" name="pwseo_loc[hours][<?php echo esc_attr( (string) $index ); ?>][slots][<?php echo esc_attr( (string) $slot_index ); ?>][close]" value="<?php echo esc_attr( (string) ( $slot['close'] ?? '17:00' ) ); ?>" class="pwseo-hours-slot__time">
				<?php if ( $slot_index > 0 ) : ?>
											<button type="button" class="button-link pwseo-hours-slot__remove" aria-label="<?php esc_attr_e( 'Remove time slot', 'presswow-seo' ); ?>"><span class="dashicons dashicons-no-alt"></span></button>
										<?php endif; ?>
									</div>
								<?php endforeach; ?>
								<button type="button" class="button-link pwseo-hours-slot__add">+ <?php esc_html_e( 'Add time slot', 'presswow-seo' ); ?></button>
							</div>
						</td>
						<td class="pwseo-hours-table__closed"><input type="checkbox" name="pwseo_loc[hours][<?php echo esc_attr( (string) $index ); ?>][closed]" value="1" class="pwseo-hours-closed-toggle" <?php checked( $closed ); ?>></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/** @param array<string, mixed> $location Location data. */
	private function render_service_areas_fields( array $location ): void {
		$areas = is_array( $location['service_areas'] ?? null ) ? $location['service_areas'] : array();
		?>
		<div class="pwseo-service-areas">
			<div class="pwseo-service-areas__list">
		<?php foreach ( $areas as $area_index => $area ) : ?>
					<div class="pwseo-service-areas__item">
						<select name="pwseo_loc[service_areas][<?php echo esc_attr( (string) $area_index ); ?>][type]" class="pwseo-service-areas__type">
							<option value="City" <?php selected( $area['type'] ?? 'City', 'City' ); ?>><?php esc_html_e( 'City', 'presswow-seo' ); ?></option>
							<option value="State" <?php selected( $area['type'] ?? '', 'State' ); ?>><?php esc_html_e( 'State', 'presswow-seo' ); ?></option>
							<option value="Country" <?php selected( $area['type'] ?? '', 'Country' ); ?>><?php esc_html_e( 'Country', 'presswow-seo' ); ?></option>
						</select>
						<input type="text" name="pwseo_loc[service_areas][<?php echo esc_attr( (string) $area_index ); ?>][name]" value="<?php echo esc_attr( (string) ( $area['name'] ?? '' ) ); ?>" class="regular-text pwseo-service-areas__name" placeholder="<?php esc_attr_e( 'Area name', 'presswow-seo' ); ?>">
						<button type="button" class="button-link pwseo-service-areas__remove" aria-label="<?php esc_attr_e( 'Remove area', 'presswow-seo' ); ?>"><span class="dashicons dashicons-no-alt"></span></button>
					</div>
				<?php endforeach; ?>
			</div>
			<button type="button" class="button pwseo-service-areas__add">+ <?php esc_html_e( 'Add Service Area', 'presswow-seo' ); ?></button>
		</div>
		<?php
	}
}
