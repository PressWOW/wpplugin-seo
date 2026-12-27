<?php
/**
 * Locations management page.
 *
 * Renders the Settings > Locations page with an accordion-based
 * interface for managing multiple business locations.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

/**
 * Locations management page.
 */
class Locations_Page {

	/**
	 * Menu slug for the locations page.
	 */
	private const MENU_SLUG = 'pwseo-locations';

	/**
	 * Option key for locations data.
	 */
	private const OPTION_KEY = 'pwseo_locations';

	/**
	 * Nonce action for saving locations.
	 */
	private const NONCE_ACTION = 'pwseo_save_location';

	/**
	 * Days of the week.
	 */
	private const DAYS = array(
		'monday',
		'tuesday',
		'wednesday',
		'thursday',
		'friday',
		'saturday',
		'sunday',
	);

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'admin_init', array( $this, 'handle_save' ) );
		add_action( 'admin_init', array( $this, 'handle_delete' ) );
		add_action( 'admin_init', array( $this, 'handle_set_default' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Register the locations page under the Settings menu.
	 *
	 * @return void
	 */
	public function register_menu_page(): void {
		add_options_page(
			__( 'Locations', 'presswow-seo' ),
			__( 'Locations', 'presswow-seo' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue admin assets on our locations page only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	/**
	 * Enqueue admin assets on our locations page only.
	 *
	 * @param mixed $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( mixed $hook ): void {
		if ( 'settings_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}

		wp_enqueue_media();

		wp_enqueue_style(
			'pwseo-locations-page',
			PWSEO_URL . 'assets/css/locations-page.css',
			array( 'wp-theme' ),
			PWSEO_VERSION
		);

		wp_enqueue_script(
			'pwseo-locations-page',
			PWSEO_URL . 'assets/js/locations-page.js',
			array(),
			PWSEO_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Get all locations.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function get_locations(): array {
		$locations = \PressWOW\SEO\Options\Settings_Repository::shared()->array( self::OPTION_KEY );

		return array_filter( $locations, 'is_array' );
	}

	/**
	 * Save all locations.
	 *
	 * @param array<string, array<string, mixed>> $locations Locations data.
	 * @return void
	 */
	private function save_locations( array $locations ): void {
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( self::OPTION_KEY, $locations );
	}

	/**
	 * Handle location save.
	 *
	 * @return void
	 */
	public function handle_save(): void {
		if ( 'save' !== ( $_POST['pwseo_location_action'] ?? null ) ) {
			return;
		}

		$raw_nonce = $_POST['_wpnonce'] ?? null;
		$nonce     = is_string( $raw_nonce ) ? sanitize_text_field( wp_unslash( $raw_nonce ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$raw_location_id = $_POST['pwseo_location_id'] ?? null;
		$location_id     = is_string( $raw_location_id ) ? sanitize_text_field( wp_unslash( $raw_location_id ) ) : '';
		$locations       = $this->get_locations();

		// Validate existing ID format.
		if ( '' !== $location_id && ! preg_match( '/^loc_[a-f0-9.]+$/', $location_id ) ) {
			return;
		}

		$location = $this->sanitize_location( wp_unslash( $_POST ) );
		if ( '' === $location['internal_name'] ) {
			$redirect_url = add_query_arg(
				array(
					'page'        => self::MENU_SLUG,
					'pwseo_error' => 'missing_internal_name',
				),
				admin_url( 'options-general.php' )
			);

			if ( '' !== $location_id ) {
				$redirect_url .= '#loc-' . $location_id;
			}

			wp_safe_redirect( $redirect_url );
			exit;
		}

		if ( '' === $location_id ) {
			$location_id = uniqid( 'loc_', true );
		}

		// Preserve is_default from stored data — never trust POST for this.
		if ( isset( $locations[ $location_id ] ) ) {
			$location['is_default'] = ! empty( $locations[ $location_id ]['is_default'] );
		} else {
			$location['is_default'] = false;
		}

		// Auto-set first location as default.
		if ( empty( $locations ) ) {
			$location['is_default'] = true;
		}

		$locations[ $location_id ] = $location;
		$this->save_locations( $locations );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG,
					'pwseo_saved' => '1',
				),
				admin_url( 'options-general.php' )
			) . '#loc-' . $location_id
		);
		exit;
	}

	/**
	 * Handle location deletion.
	 *
	 * @return void
	 */
	public function handle_delete(): void {
		$raw_delete_id = $_GET['pwseo_delete_location'] ?? null;
		if ( ! is_string( $raw_delete_id ) ) {
			return;
		}

		$raw_nonce = $_GET['_wpnonce'] ?? null;
		$nonce     = is_string( $raw_nonce ) ? sanitize_text_field( wp_unslash( $raw_nonce ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'pwseo_delete_location' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$location_id = sanitize_text_field( wp_unslash( $raw_delete_id ) );

		if ( ! preg_match( '/^loc_[a-f0-9.]+$/', $location_id ) ) {
			return;
		}

		$locations = $this->get_locations();

		if ( ! isset( $locations[ $location_id ] ) ) {
			return;
		}

		$was_default = ! empty( $locations[ $location_id ]['is_default'] );
		unset( $locations[ $location_id ] );

		// If deleted location was default, set first remaining as default.
		if ( $was_default && ! empty( $locations ) ) {
			$first_key                             = array_key_first( $locations );
			$locations[ $first_key ]['is_default'] = true;
		}

		$this->save_locations( $locations );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'          => self::MENU_SLUG,
					'pwseo_deleted' => '1',
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Handle setting a location as default.
	 *
	 * @return void
	 */
	public function handle_set_default(): void {
		$raw_default_id = $_GET['pwseo_set_default'] ?? null;
		if ( ! is_string( $raw_default_id ) ) {
			return;
		}

		$raw_nonce = $_GET['_wpnonce'] ?? null;
		$nonce     = is_string( $raw_nonce ) ? sanitize_text_field( wp_unslash( $raw_nonce ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'pwseo_set_default' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$location_id = sanitize_text_field( wp_unslash( $raw_default_id ) );

		if ( ! preg_match( '/^loc_[a-f0-9.]+$/', $location_id ) ) {
			return;
		}

		$locations = $this->get_locations();

		if ( ! isset( $locations[ $location_id ] ) ) {
			return;
		}

		// Unset all defaults, then set the new one.
		foreach ( $locations as &$loc ) {
			$loc['is_default'] = false;
		}
		unset( $loc );

		$locations[ $location_id ]['is_default'] = true;
		$this->save_locations( $locations );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::MENU_SLUG,
					'pwseo_saved' => '1',
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Sanitize location data from POST.
	 *
	 * @param array<string, mixed> $post_data POST data.
	 * @return array<string, mixed>
	 */
	private function sanitize_location( array $post_data ): array {
		$loc = $post_data['pwseo_loc'] ?? array();
		if ( ! is_array( $loc ) ) {
			$loc = array();
		}

		$location = array(
			// Identity.
			'internal_name'       => is_string( $loc['internal_name'] ?? null ) ? sanitize_text_field( $loc['internal_name'] ) : '',
			'name'                => is_string( $loc['name'] ?? null ) ? sanitize_text_field( $loc['name'] ) : '',
			'name_custom'         => ! empty( $loc['name_custom'] ),
			'url'                 => is_string( $loc['url'] ?? null ) ? esc_url_raw( $loc['url'] ) : '',
			'url_custom'          => ! empty( $loc['url_custom'] ),
			'description'         => is_string( $loc['description'] ?? null ) ? sanitize_textarea_field( $loc['description'] ) : '',
			'desc_custom'         => ! empty( $loc['desc_custom'] ),
			'logo'                => is_scalar( $loc['logo'] ?? null ) ? absint( (string) $loc['logo'] ) : 0,
			'logo_custom'         => ! empty( $loc['logo_custom'] ),
			'email'               => is_string( $loc['email'] ?? null ) ? sanitize_email( $loc['email'] ) : '',
			'email_custom'        => ! empty( $loc['email_custom'] ),
			'phone'               => is_string( $loc['phone'] ?? null ) ? sanitize_text_field( $loc['phone'] ) : '',

			// Business type.
			'is_local'            => ! empty( $loc['is_local'] ),
			'business_type'       => $this->sanitize_business_type( is_string( $loc['business_type'] ?? null ) ? $loc['business_type'] : 'LocalBusiness' ),

			// Address.
			'street'              => is_string( $loc['street'] ?? null ) ? sanitize_text_field( $loc['street'] ) : '',
			'city'                => is_string( $loc['city'] ?? null ) ? sanitize_text_field( $loc['city'] ) : '',
			'postal'              => is_string( $loc['postal'] ?? null ) ? sanitize_text_field( $loc['postal'] ) : '',
			'region'              => is_string( $loc['region'] ?? null ) ? sanitize_text_field( $loc['region'] ) : '',
			'country'             => is_string( $loc['country'] ?? null ) ? sanitize_text_field( $loc['country'] ) : '',

			// Geo.
			'lat'                 => $this->sanitize_coordinate( is_scalar( $loc['lat'] ?? null ) ? (string) $loc['lat'] : '', -90.0, 90.0 ),
			'lng'                 => $this->sanitize_coordinate( is_scalar( $loc['lng'] ?? null ) ? (string) $loc['lng'] : '', -180.0, 180.0 ),

			// Price range.
			'price_range'         => is_string( $loc['price_range'] ?? null ) ? sanitize_text_field( $loc['price_range'] ) : '',

			// Additional LocalBusiness details.
			'currencies_accepted' => is_string( $loc['currencies_accepted'] ?? null ) ? sanitize_text_field( $loc['currencies_accepted'] ) : '',
			'payment_accepted'    => is_string( $loc['payment_accepted'] ?? null ) ? sanitize_text_field( $loc['payment_accepted'] ) : '',
			'slogan'              => is_string( $loc['slogan'] ?? null ) ? sanitize_text_field( $loc['slogan'] ) : '',

			// Meta — is_default is managed by handle_save/handle_set_default, not POST.
			'is_default'          => false,
		);

		// Opening hours.
		$location['hours'] = $this->sanitize_hours( $loc['hours'] ?? array() );

		// Service areas.
		$location['service_areas'] = $this->sanitize_service_areas( $loc['service_areas'] ?? array() );

		return $location;
	}

	/**
	 * Sanitize opening hours data.
	 *
	 * @param mixed $hours_data Raw hours data.
	 * @return array<int, array<string, mixed>>
	 */
	private function sanitize_hours( mixed $hours_data ): array {
		if ( ! is_array( $hours_data ) ) {
			return $this->get_default_hours();
		}

		$hours = array();
		foreach ( self::DAYS as $index => $day ) {
			$day_data = $hours_data[ $index ] ?? array();
			$closed   = ! empty( $day_data['closed'] );
			$slots    = array();

			if ( isset( $day_data['slots'] ) && is_array( $day_data['slots'] ) ) {
				foreach ( $day_data['slots'] as $slot ) {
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
			}

			if ( empty( $slots ) ) {
				$slots[] = array(
					'open'  => '09:00',
					'close' => '17:00',
				);
			}

			$hours[] = array(
				'closed' => $closed,
				'slots'  => $slots,
			);
		}

		return $hours;
	}

	/**
	 * Get default opening hours.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_default_hours(): array {
		$hours = array();
		foreach ( self::DAYS as $index => $day ) {
			$hours[] = array(
				'closed' => $index >= 5, // Saturday and Sunday closed by default.
				'slots'  => array(
					array(
						'open'  => '09:00',
						'close' => '17:00',
					),
				),
			);
		}
		return $hours;
	}

	/**
	 * Sanitize service areas data.
	 *
	 * @param mixed $areas_data Raw service areas data.
	 * @return array<int, array<string, string>>
	 */
	private function sanitize_service_areas( mixed $areas_data ): array {
		if ( ! is_array( $areas_data ) ) {
			return array();
		}

		$areas = array();
		foreach ( $areas_data as $area ) {
			if ( ! is_array( $area ) ) {
				continue;
			}
			$type = is_string( $area['type'] ?? null ) ? sanitize_text_field( $area['type'] ) : '';
			$name = is_string( $area['name'] ?? null ) ? sanitize_text_field( $area['name'] ) : '';
			if ( '' !== $name ) {
				$areas[] = array(
					'type' => in_array( $type, array( 'City', 'State', 'Country' ), true ) ? $type : 'City',
					'name' => $name,
				);
			}
		}

		return $areas;
	}

	/**
	 * Sanitize a business type against the allowed Schema.org types.
	 *
	 * @param string $type Raw business type value.
	 * @return string Validated type, defaults to 'LocalBusiness'.
	 */
	private function sanitize_business_type( string $type ): string {
		$type = sanitize_text_field( $type );

		$groups = $this->get_business_type_groups();
		foreach ( $groups as $types ) {
			if ( isset( $types[ $type ] ) ) {
				return $type;
			}
		}

		return 'LocalBusiness';
	}

	/**
	 * Sanitize a geographic coordinate value.
	 *
	 * @param string $value Raw coordinate value.
	 * @param float  $min   Minimum allowed value.
	 * @param float  $max   Maximum allowed value.
	 * @return string Sanitized coordinate or empty string.
	 */
	private function sanitize_coordinate( string $value, float $min, float $max ): string {
		$value = trim( $value );

		if ( '' === $value ) {
			return '';
		}

		if ( ! is_numeric( $value ) ) {
			return '';
		}

		$float = (float) $value;

		if ( $float < $min || $float > $max ) {
			return '';
		}

		return (string) $float;
	}

	/**
	 * Sanitize a time value to HH:MM format.
	 *
	 * @param string $value Raw time value.
	 * @return string Validated HH:MM time or empty string.
	 */
	private function sanitize_time( string $value ): string {
		$value = sanitize_text_field( $value );

		if ( preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $value ) ) {
			return $value;
		}

		return '';
	}

	/**
	 * Get business type groups for the select dropdown.
	 *
	 * Uses the Schema.org LocalBusiness hierarchy.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function get_business_type_groups(): array {
		return array(
			__( 'General', 'presswow-seo' )                => array(
				'LocalBusiness' => __( 'Local Business (General)', 'presswow-seo' ),
			),
			__( 'Food & Drink', 'presswow-seo' )           => array(
				'Bakery'             => 'Bakery',
				'BarOrPub'           => 'Bar / Pub',
				'Brewery'            => 'Brewery',
				'CafeOrCoffeeShop'   => 'Cafe / Coffee Shop',
				'Distillery'         => 'Distillery',
				'FastFoodRestaurant' => 'Fast Food Restaurant',
				'IceCreamShop'       => 'Ice Cream Shop',
				'Restaurant'         => 'Restaurant',
				'Winery'             => 'Winery',
			),
			__( 'Health & Medical', 'presswow-seo' )       => array(
				'CommunityHealth' => 'Community Health',
				'Dentist'         => 'Dentist',
				'Dermatology'     => 'Dermatology',
				'DietNutrition'   => 'Diet & Nutrition',
				'Emergency'       => 'Emergency',
				'Geriatric'       => 'Geriatric',
				'Gynecologic'     => 'Gynecologic',
				'MedicalClinic'   => 'Medical Clinic',
				'Midwifery'       => 'Midwifery',
				'Nursing'         => 'Nursing',
				'Obstetric'       => 'Obstetric',
				'Oncologic'       => 'Oncologic',
				'Optician'        => 'Optician',
				'Optometric'      => 'Optometric',
				'Otolaryngologic' => 'Otolaryngologic',
				'Pediatric'       => 'Pediatric',
				'Pharmacy'        => 'Pharmacy',
				'Physician'       => 'Physician',
				'Physiotherapy'   => 'Physiotherapy',
				'PlasticSurgery'  => 'Plastic Surgery',
				'Podiatric'       => 'Podiatric',
				'PrimaryCare'     => 'Primary Care',
				'Psychiatric'     => 'Psychiatric',
				'PublicHealth'    => 'Public Health',
			),
			__( 'Beauty & Wellness', 'presswow-seo' )      => array(
				'BeautySalon'  => 'Beauty Salon',
				'DaySpa'       => 'Day Spa',
				'HairSalon'    => 'Hair Salon',
				'HealthClub'   => 'Health Club',
				'NailSalon'    => 'Nail Salon',
				'TattooParlor' => 'Tattoo Parlor',
			),
			__( 'Retail & Shopping', 'presswow-seo' )      => array(
				'AutoPartsStore'       => 'Auto Parts Store',
				'BikeStore'            => 'Bike Store',
				'BookStore'            => 'Book Store',
				'ClothingStore'        => 'Clothing Store',
				'ComputerStore'        => 'Computer Store',
				'ConvenienceStore'     => 'Convenience Store',
				'DepartmentStore'      => 'Department Store',
				'ElectronicsStore'     => 'Electronics Store',
				'Florist'              => 'Florist',
				'FurnitureStore'       => 'Furniture Store',
				'GardenStore'          => 'Garden Store',
				'GroceryStore'         => 'Grocery Store',
				'HardwareStore'        => 'Hardware Store',
				'HobbyShop'            => 'Hobby Shop',
				'HomeGoodsStore'       => 'Home Goods Store',
				'JewelryStore'         => 'Jewelry Store',
				'LiquorStore'          => 'Liquor Store',
				'MensClothingStore'    => 'Mens Clothing Store',
				'MobilePhoneStore'     => 'Mobile Phone Store',
				'MovieRentalStore'     => 'Movie Rental Store',
				'MusicStore'           => 'Music Store',
				'OfficeEquipmentStore' => 'Office Equipment Store',
				'OutletStore'          => 'Outlet Store',
				'PawnShop'             => 'Pawn Shop',
				'PetStore'             => 'Pet Store',
				'ShoeStore'            => 'Shoe Store',
				'SportingGoodsStore'   => 'Sporting Goods Store',
				'TireShop'             => 'Tire Shop',
				'ToyStore'             => 'Toy Store',
				'WholesaleStore'       => 'Wholesale Store',
			),
			__( 'Automotive', 'presswow-seo' )             => array(
				'AutoBodyShop'     => 'Auto Body Shop',
				'AutoDealer'       => 'Auto Dealer',
				'AutoRental'       => 'Auto Rental',
				'AutoRepair'       => 'Auto Repair',
				'AutoWash'         => 'Auto Wash',
				'GasStation'       => 'Gas Station',
				'MotorcycleDealer' => 'Motorcycle Dealer',
				'MotorcycleRepair' => 'Motorcycle Repair',
			),
			__( 'Home & Construction', 'presswow-seo' )    => array(
				'Electrician'       => 'Electrician',
				'GeneralContractor' => 'General Contractor',
				'HVACBusiness'      => 'HVAC Business',
				'HousePainter'      => 'House Painter',
				'Locksmith'         => 'Locksmith',
				'MovingCompany'     => 'Moving Company',
				'Plumber'           => 'Plumber',
				'RoofingContractor' => 'Roofing Contractor',
			),
			__( 'Lodging', 'presswow-seo' )                => array(
				'BedAndBreakfast' => 'Bed & Breakfast',
				'Campground'      => 'Campground',
				'Hostel'          => 'Hostel',
				'Hotel'           => 'Hotel',
				'Motel'           => 'Motel',
				'Resort'          => 'Resort',
			),
			__( 'Entertainment', 'presswow-seo' )          => array(
				'AmusementPark' => 'Amusement Park',
				'ArtGallery'    => 'Art Gallery',
				'Casino'        => 'Casino',
				'ComedyClub'    => 'Comedy Club',
				'MovieTheater'  => 'Movie Theater',
				'NightClub'     => 'Night Club',
			),
			__( 'Sports & Recreation', 'presswow-seo' )    => array(
				'BowlingAlley'       => 'Bowling Alley',
				'ExerciseGym'        => 'Exercise Gym',
				'GolfCourse'         => 'Golf Course',
				'PublicSwimmingPool' => 'Public Swimming Pool',
				'SkiResort'          => 'Ski Resort',
				'SportsClub'         => 'Sports Club',
				'StadiumOrArena'     => 'Stadium / Arena',
				'TennisComplex'      => 'Tennis Complex',
			),
			__( 'Financial & Legal', 'presswow-seo' )      => array(
				'AccountingService' => 'Accounting Service',
				'AutomatedTeller'   => 'ATM',
				'BankOrCreditUnion' => 'Bank / Credit Union',
				'InsuranceAgency'   => 'Insurance Agency',
				'Attorney'          => 'Attorney',
				'Notary'            => 'Notary',
			),
			__( 'Emergency & Government', 'presswow-seo' ) => array(
				'FireStation'      => 'Fire Station',
				'Hospital'         => 'Hospital',
				'PoliceStation'    => 'Police Station',
				'GovernmentOffice' => 'Government Office',
				'PostOffice'       => 'Post Office',
			),
			__( 'Professional Services', 'presswow-seo' )  => array(
				'ProfessionalService' => __( 'Professional Service (General)', 'presswow-seo' ),
				'EmploymentAgency'    => 'Employment Agency',
				'RealEstateAgent'     => 'Real Estate Agent',
				'TravelAgency'        => 'Travel Agency',
			),
			__( 'Other', 'presswow-seo' )                  => array(
				'AnimalShelter'            => 'Animal Shelter',
				'ArchiveOrganization'      => 'Archive Organization',
				'ChildCare'                => 'Child Care',
				'DryCleaningOrLaundry'     => 'Dry Cleaning / Laundry',
				'InternetCafe'             => 'Internet Cafe',
				'Library'                  => 'Library',
				'RadioStation'             => 'Radio Station',
				'RecyclingCenter'          => 'Recycling Center',
				'SelfStorage'              => 'Self Storage',
				'ShoppingCenter'           => 'Shopping Center',
				'TelevisionStation'        => 'Television Station',
				'TouristInformationCenter' => 'Tourist Information Center',
			),
		);
	}

	/**
	 * Get ISO 3166-1 alpha-2 country codes.
	 *
	 * @return array<string, string>
	 */
	private function get_countries(): array {
		return array(
			''   => __( '— Select —', 'presswow-seo' ),
			'AT' => 'Austria',
			'AU' => 'Australia',
			'BE' => 'Belgium',
			'BR' => 'Brazil',
			'CA' => 'Canada',
			'CH' => 'Switzerland',
			'CN' => 'China',
			'CZ' => 'Czech Republic',
			'DE' => 'Germany',
			'DK' => 'Denmark',
			'ES' => 'Spain',
			'FI' => 'Finland',
			'FR' => 'France',
			'GB' => 'United Kingdom',
			'GR' => 'Greece',
			'HU' => 'Hungary',
			'IE' => 'Ireland',
			'IN' => 'India',
			'IT' => 'Italy',
			'JP' => 'Japan',
			'KR' => 'South Korea',
			'LU' => 'Luxembourg',
			'MX' => 'Mexico',
			'NL' => 'Netherlands',
			'NO' => 'Norway',
			'NZ' => 'New Zealand',
			'PL' => 'Poland',
			'PT' => 'Portugal',
			'RO' => 'Romania',
			'RU' => 'Russia',
			'SE' => 'Sweden',
			'SK' => 'Slovakia',
			'TR' => 'Turkey',
			'US' => 'United States',
			'ZA' => 'South Africa',
		);
	}

	/**
	 * Render the locations page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		$locations = $this->get_locations();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only admin notice flags.
		$saved     = ! empty( $_GET['pwseo_saved'] );
		$deleted   = ! empty( $_GET['pwseo_deleted'] );
		$raw_error = $_GET['pwseo_error'] ?? null;
		$error     = is_string( $raw_error ) ? sanitize_key( wp_unslash( $raw_error ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		?>
		<div class="wrap">
			<div class="pwseo-locations-header">
				<h1><?php esc_html_e( 'Locations', 'presswow-seo' ); ?></h1>
				<a href="#pwseo-new-location" class="page-title-action pwseo-locations-add" id="pwseo-add-location">
		<?php esc_html_e( 'Add Location', 'presswow-seo' ); ?>
				</a>
			</div>

		<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Location saved.', 'presswow-seo' ); ?></p>
				</div>
			<?php endif; ?>

		<?php if ( $deleted ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Location deleted.', 'presswow-seo' ); ?></p>
				</div>
			<?php endif; ?>

		<?php if ( 'missing_internal_name' === $error ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php esc_html_e( 'Internal name is required.', 'presswow-seo' ); ?></p>
				</div>
			<?php endif; ?>

		<?php if ( empty( $locations ) ) : ?>
				<div class="pwseo-locations-empty">
					<p><?php esc_html_e( 'No locations yet. Add your first business location to get started.', 'presswow-seo' ); ?></p>
				</div>
			<?php else : ?>
				<div class="pwseo-locations-list">
				<?php foreach ( $locations as $id => $location ) : ?>
					<?php $this->render_location_card( $id, $location ); ?>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<!-- New location template (hidden, cloned by JS) -->
			<template id="pwseo-location-template">
		<?php $this->render_location_card( '', $this->get_empty_location() ); ?>
			</template>
		</div>
		<?php
	}

	/**
	 * Get an empty location with default values.
	 *
	 * @return array<string, mixed>
	 */
	private function get_empty_location(): array {
		return array(
			'internal_name'       => '',
			'name'                => '',
			'name_custom'         => false,
			'url'                 => '',
			'url_custom'          => false,
			'description'         => '',
			'desc_custom'         => false,
			'logo'                => 0,
			'logo_custom'         => false,
			'email'               => '',
			'email_custom'        => false,
			'phone'               => '',
			'is_local'            => false,
			'business_type'       => 'LocalBusiness',
			'street'              => '',
			'city'                => '',
			'postal'              => '',
			'region'              => '',
			'country'             => '',
			'lat'                 => '',
			'lng'                 => '',
			'price_range'         => '',
			'currencies_accepted' => '',
			'payment_accepted'    => '',
			'slogan'              => '',
			'is_default'          => false,
			'hours'               => $this->get_default_hours(),
			'service_areas'       => array(),
		);
	}

	/**
	 * Render a single location card.
	 *
	 * @param string               $id       Location ID (empty for new).
	 * @param array<string, mixed> $location Location data.
	 * @return void
	 */
	private function render_location_card( string $id, array $location ): void {
		$is_new        = '' === $id;
		$is_default    = ! empty( $location['is_default'] );
		$internal_name = trim( (string) ( $location['internal_name'] ?? '' ) );
		$city          = $location['city'] ?? '';
		$biz_type      = $location['business_type'] ?? 'LocalBusiness';
		$is_local      = ! empty( $location['is_local'] );
		$display_name  = $internal_name;

		if ( '' === $display_name ) {
			$display_name = $is_new ? __( 'New Location', 'presswow-seo' ) : __( 'Unnamed Location', 'presswow-seo' );
		}

		?>
		<div class="pwseo-location" id="loc-<?php echo esc_attr( $id ); ?>" data-pwseo-location="<?php echo esc_attr( $id ); ?>">
			<button type="button" class="pwseo-location__header" aria-expanded="<?php echo esc_attr( $is_new ? 'true' : 'false' ); ?>">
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

				<div class="pwseo-location__panel"
		<?php
		if ( ! $is_new ) :
			?>
				hidden<?php endif; ?>>
				<form method="post" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
					<input type="hidden" name="pwseo_location_action" value="save">
					<input type="hidden" name="pwseo_location_id" value="<?php echo esc_attr( $id ); ?>">
		<?php wp_nonce_field( self::NONCE_ACTION ); ?>

					<div class="pwseo-location__content">
		<?php
		$this->render_identity_section( $location );
		$this->render_business_type_section( $location );
		$this->render_address_section( $location );
		$this->render_geo_section( $location );
		$this->render_hours_section( $location );
		$this->render_service_areas_section( $location );
		$this->render_price_range_section( $location );
		$this->render_business_details_section( $location );
		?>
					</div>

					<div class="pwseo-location__footer">
		<?php
		submit_button(
			__( 'Save Location', 'presswow-seo' ),
			'primary',
			'submit',
			false
		);
		?>

		<?php if ( ! $is_new ) : ?>
							<span class="pwseo-location__actions">
			<?php if ( ! $is_default ) : ?>
									<a href="
				<?php
				echo esc_url(
					wp_nonce_url(
						add_query_arg(
							array(
								'page'              => self::MENU_SLUG,
								'pwseo_set_default' => $id,
							),
							admin_url( 'options-general.php' )
						),
						'pwseo_set_default'
					)
				);
				?>
												" class="button">
				<?php esc_html_e( 'Set as Default', 'presswow-seo' ); ?>
									</a>
								<?php endif; ?>
								<a href="
			<?php
			echo esc_url(
				wp_nonce_url(
					add_query_arg(
						array(
							'page'                  => self::MENU_SLUG,
							'pwseo_delete_location' => $id,
						),
						admin_url( 'options-general.php' )
					),
					'pwseo_delete_location'
				)
			);
			?>
											" class="button pwseo-location__delete" data-confirm="<?php esc_attr_e( 'Are you sure you want to delete this location?', 'presswow-seo' ); ?>">
			<?php esc_html_e( 'Delete', 'presswow-seo' ); ?>
								</a>
							</span>
						<?php endif; ?>
					</div>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the identity section.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return void
	 */
	private function render_identity_section( array $location ): void {
		?>
		<div class="pwseo-loc-section" data-pwseo-loc-section="identity">
			<button type="button" class="pwseo-loc-section__header" aria-expanded="true">
				<span><?php esc_html_e( 'Identity', 'presswow-seo' ); ?></span>
				<span class="pwseo-loc-section__icon dashicons dashicons-arrow-down-alt2"></span>
			</button>
			<div class="pwseo-loc-section__panel">
		<?php
		$this->render_internal_name_field( $location );

		// Name.
		$this->render_override_field(
			'name',
			__( 'Name', 'presswow-seo' ),
			get_bloginfo( 'name' ),
			$location,
			'text'
		);

		// URL.
		$this->render_override_field(
			'url',
			__( 'URL', 'presswow-seo' ),
			home_url(),
			$location,
			'url'
		);

		// Description.
		$this->render_override_field(
			'description',
			__( 'Description', 'presswow-seo' ),
			get_bloginfo( 'description' ),
			$location,
			'textarea',
			'desc_custom'
		);

		// Logo.
		$this->render_logo_field( $location );

		// Email.
		$this->render_override_field(
			'email',
			__( 'Email', 'presswow-seo' ),
			get_option( 'admin_email' ),
			$location,
			'email'
		);

		// Phone (no WP default).
		?>
				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-loc-phone">
		<?php esc_html_e( 'Phone', 'presswow-seo' ); ?>
					</label>
					<input
						type="tel"
						id="pwseo-loc-phone"
						name="pwseo_loc[phone]"
						value="<?php echo esc_attr( $location['phone'] ?? '' ); ?>"
						class="regular-text pwseo-field__input"
					>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the internal admin-only location name field.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return void
	 */
	private function render_internal_name_field( array $location ): void {
		$value = trim( (string) ( $location['internal_name'] ?? '' ) );
		?>
		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-loc-internal-name">
		<?php esc_html_e( 'Internal name *', 'presswow-seo' ); ?>
			</label>
			<input
				type="text"
				id="pwseo-loc-internal-name"
				name="pwseo_loc[internal_name]"
				value="<?php echo esc_attr( $value ); ?>"
				class="regular-text pwseo-field__input"
				required
			>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Used only in WordPress admin to identify this location. It is not shown publicly or in schema output.', 'presswow-seo' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Render a field with WP default override pattern.
	 *
	 * @param string               $key          Field key.
	 * @param string               $label        Field label.
	 * @param string               $wp_default   WordPress default value.
	 * @param array<string, mixed> $location     Location data.
	 * @param string               $type         Input type (text, url, email, textarea).
	 * @param string               $custom_key   Custom override key (defaults to {key}_custom).
	 * @return void
	 */
	private function render_override_field(
		string $key,
		string $label,
		string $wp_default,
		array $location,
		string $type = 'text',
		string $custom_key = ''
	): void {
		if ( '' === $custom_key ) {
			$custom_key = $key . '_custom';
		}
		$is_custom = ! empty( $location[ $custom_key ] );
		$value     = $location[ $key ] ?? '';
		$field_id  = 'pwseo-loc-' . $key;

		?>
		<div class="pwseo-field">
			<label class="pwseo-field__label"><?php echo esc_html( $label ); ?></label>

				<p class="pwseo-wp-default"
		<?php
		if ( $is_custom ) :
			?>
				style="display:none"<?php endif; ?>>
				<strong><?php esc_html_e( 'WordPress default:', 'presswow-seo' ); ?></strong>
		<?php echo esc_html( $wp_default ); ?>
			</p>

			<div class="pwseo-field__checkbox-group">
				<label>
					<input
						type="checkbox"
						name="pwseo_loc[<?php echo esc_attr( $custom_key ); ?>]"
						value="1"
						class="pwseo-override-toggle"
		<?php checked( $is_custom ); ?>
					>
		<?php esc_html_e( 'Use custom value', 'presswow-seo' ); ?>
				</label>
			</div>

				<div class="pwseo-override-field"
		<?php
		if ( ! $is_custom ) :
			?>
				style="display:none"<?php endif; ?>>
		<?php if ( 'textarea' === $type ) : ?>
					<textarea
						id="<?php echo esc_attr( $field_id ); ?>"
						name="pwseo_loc[<?php echo esc_attr( $key ); ?>]"
						class="large-text pwseo-field__input"
						rows="3"
					><?php echo esc_textarea( $value ); ?></textarea>
				<?php else : ?>
					<input
						type="<?php echo esc_attr( $type ); ?>"
						id="<?php echo esc_attr( $field_id ); ?>"
						name="pwseo_loc[<?php echo esc_attr( $key ); ?>]"
						value="<?php echo esc_attr( $value ); ?>"
						class="regular-text pwseo-field__input"
					>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the logo field with media picker.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return void
	 */
	private function render_logo_field( array $location ): void {
		$is_custom   = ! empty( $location['logo_custom'] );
		$logo_id     = absint( $location['logo'] ?? 0 );
		$logo_url    = '';
		$wp_logo_id  = get_theme_mod( 'custom_logo' );
		$wp_logo_url = '';

		if ( $logo_id > 0 ) {
			$attachment_url = wp_get_attachment_image_url( $logo_id, 'medium' );
			$logo_url       = false !== $attachment_url ? $attachment_url : '';
		}

		if ( $wp_logo_id ) {
			$wp_attachment_url = wp_get_attachment_image_url( (int) $wp_logo_id, 'medium' );
			$wp_logo_url       = false !== $wp_attachment_url ? $wp_attachment_url : '';
		}

		?>
		<div class="pwseo-field">
			<label class="pwseo-field__label"><?php esc_html_e( 'Logo', 'presswow-seo' ); ?></label>

				<p class="pwseo-wp-default"
		<?php
		if ( $is_custom ) :
			?>
				style="display:none"<?php endif; ?>>
				<strong><?php esc_html_e( 'WordPress default:', 'presswow-seo' ); ?></strong>
		<?php echo $wp_logo_url ? esc_html__( 'Theme custom logo', 'presswow-seo' ) : esc_html__( 'No logo set', 'presswow-seo' ); ?>
			</p>
		<?php if ( $wp_logo_url && ! $is_custom ) : ?>
				<img src="<?php echo esc_url( $wp_logo_url ); ?>" alt="" style="max-width:200px;max-height:100px;border:1px solid var(--wpds-color-stroke-surface-neutral);border-radius:var(--wpds-border-radius-sm);margin-bottom:8px;">
			<?php endif; ?>

			<div class="pwseo-field__checkbox-group">
				<label>
					<input
						type="checkbox"
						name="pwseo_loc[logo_custom]"
						value="1"
						class="pwseo-override-toggle"
		<?php checked( $is_custom ); ?>
					>
		<?php esc_html_e( 'Use custom logo', 'presswow-seo' ); ?>
				</label>
			</div>

				<div class="pwseo-override-field"
		<?php
		if ( ! $is_custom ) :
			?>
				style="display:none"<?php endif; ?>>
				<div class="pwseo-media-picker" data-target="pwseo-loc-logo">
					<input type="hidden" name="pwseo_loc[logo]" id="pwseo-loc-logo" value="<?php echo esc_attr( (string) $logo_id ); ?>">

		<?php if ( $logo_url ) : ?>
						<div class="pwseo-media-picker__preview">
							<img src="<?php echo esc_url( $logo_url ); ?>" alt="" class="pwseo-media-picker__image">
							<button type="button" class="button pwseo-media-picker__remove"><?php esc_html_e( 'Remove', 'presswow-seo' ); ?></button>
						</div>
						<button type="button" class="button pwseo-media-picker__select" style="display:none"><?php esc_html_e( 'Select Logo', 'presswow-seo' ); ?></button>
					<?php else : ?>
						<div class="pwseo-media-picker__preview" style="display:none">
							<img src="" alt="" class="pwseo-media-picker__image">
							<button type="button" class="button pwseo-media-picker__remove"><?php esc_html_e( 'Remove', 'presswow-seo' ); ?></button>
						</div>
						<button type="button" class="button pwseo-media-picker__select"><?php esc_html_e( 'Select Logo', 'presswow-seo' ); ?></button>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the business type section.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return void
	 */
	private function render_business_type_section( array $location ): void {
		$is_local = ! empty( $location['is_local'] );
		$biz_type = $location['business_type'] ?? 'LocalBusiness';
		$groups   = $this->get_business_type_groups();

		?>
		<div class="pwseo-loc-section" data-pwseo-loc-section="business-type">
			<button type="button" class="pwseo-loc-section__header" aria-expanded="false">
				<span><?php esc_html_e( 'Business Type', 'presswow-seo' ); ?></span>
				<span class="pwseo-loc-section__icon dashicons dashicons-arrow-down-alt2"></span>
			</button>
			<div class="pwseo-loc-section__panel" hidden>
				<div class="pwseo-field">
					<div class="pwseo-field__checkbox-group">
						<label>
							<input
								type="checkbox"
								name="pwseo_loc[is_local]"
								value="1"
								class="pwseo-local-toggle"
		<?php checked( $is_local ); ?>
							>
		<?php esc_html_e( 'This business has a physical location or serves a local area', 'presswow-seo' ); ?>
						</label>
					</div>
					<p class="pwseo-field__description">
		<?php esc_html_e( 'Enable this for shops, restaurants, offices, clinics, or any business that customers can visit or that serves a specific area. This helps Google show your business in local search results and Maps.', 'presswow-seo' ); ?>
					</p>
				</div>

					<div class="pwseo-local-fields"
		<?php
		if ( ! $is_local ) :
			?>
					style="display:none"<?php endif; ?>>
					<div class="pwseo-field">
						<label class="pwseo-field__label" for="pwseo-loc-business-type">
		<?php esc_html_e( 'Business Type', 'presswow-seo' ); ?>
						</label>
						<p class="pwseo-field__description" style="margin-bottom:8px">
		<?php esc_html_e( 'Pick the most specific type that matches your business. For example, choose "Bakery" instead of "Local Business (General)". If nothing fits, use "Local Business (General)" or "Professional Service (General)".', 'presswow-seo' ); ?>
						</p>
						<select
							id="pwseo-loc-business-type"
							name="pwseo_loc[business_type]"
							class="pwseo-field__input"
						>
		<?php foreach ( $groups as $group_label => $types ) : ?>
								<optgroup label="<?php echo esc_attr( $group_label ); ?>">
			<?php foreach ( $types as $value => $type_label ) : ?>
										<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $biz_type, $value ); ?>>
				<?php echo esc_html( $type_label ); ?>
										</option>
									<?php endforeach; ?>
								</optgroup>
							<?php endforeach; ?>
						</select>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the address section.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return void
	 */
	private function render_address_section( array $location ): void {
		$countries = $this->get_countries();
		?>
		<div class="pwseo-loc-section" data-pwseo-loc-section="address">
			<button type="button" class="pwseo-loc-section__header" aria-expanded="false">
				<span><?php esc_html_e( 'Address', 'presswow-seo' ); ?></span>
				<span class="pwseo-loc-section__icon dashicons dashicons-arrow-down-alt2"></span>
			</button>
			<div class="pwseo-loc-section__panel" hidden>
				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-loc-street">
		<?php esc_html_e( 'Street', 'presswow-seo' ); ?>
					</label>
					<input type="text" id="pwseo-loc-street" name="pwseo_loc[street]"
						value="<?php echo esc_attr( $location['street'] ?? '' ); ?>"
						class="regular-text pwseo-field__input">
				</div>

				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-loc-city">
		<?php esc_html_e( 'City', 'presswow-seo' ); ?>
					</label>
					<input type="text" id="pwseo-loc-city" name="pwseo_loc[city]"
						value="<?php echo esc_attr( $location['city'] ?? '' ); ?>"
						class="regular-text pwseo-field__input">
				</div>

				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-loc-postal">
		<?php esc_html_e( 'Postal Code', 'presswow-seo' ); ?>
					</label>
					<input type="text" id="pwseo-loc-postal" name="pwseo_loc[postal]"
						value="<?php echo esc_attr( $location['postal'] ?? '' ); ?>"
						class="regular-text pwseo-field__input" style="max-width:200px">
				</div>

				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-loc-region">
		<?php esc_html_e( 'Region / State', 'presswow-seo' ); ?>
					</label>
					<input type="text" id="pwseo-loc-region" name="pwseo_loc[region]"
						value="<?php echo esc_attr( $location['region'] ?? '' ); ?>"
						class="regular-text pwseo-field__input">
				</div>

				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-loc-country">
		<?php esc_html_e( 'Country', 'presswow-seo' ); ?>
					</label>
					<select id="pwseo-loc-country" name="pwseo_loc[country]" class="pwseo-field__input">
		<?php foreach ( $countries as $code => $country_name ) : ?>
							<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $location['country'] ?? '', $code ); ?>>
			<?php echo esc_html( $country_name ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the geo coordinates section.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return void
	 */
	private function render_geo_section( array $location ): void {
		?>
		<div class="pwseo-loc-section" data-pwseo-loc-section="geo">
			<button type="button" class="pwseo-loc-section__header" aria-expanded="false">
				<span><?php esc_html_e( 'Geo Coordinates', 'presswow-seo' ); ?></span>
				<span class="pwseo-loc-section__icon dashicons dashicons-arrow-down-alt2"></span>
			</button>
			<div class="pwseo-loc-section__panel" hidden>
				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-loc-lat">
		<?php esc_html_e( 'Latitude', 'presswow-seo' ); ?>
					</label>
					<input type="text" id="pwseo-loc-lat" name="pwseo_loc[lat]"
						value="<?php echo esc_attr( $location['lat'] ?? '' ); ?>"
						class="regular-text pwseo-field__input" style="max-width:200px"
						placeholder="48.1351">
				</div>

				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-loc-lng">
		<?php esc_html_e( 'Longitude', 'presswow-seo' ); ?>
					</label>
					<input type="text" id="pwseo-loc-lng" name="pwseo_loc[lng]"
						value="<?php echo esc_attr( $location['lng'] ?? '' ); ?>"
						class="regular-text pwseo-field__input" style="max-width:200px"
						placeholder="11.5820">
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the opening hours section.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return void
	 */
	private function render_hours_section( array $location ): void {
		$hours      = $location['hours'] ?? $this->get_default_hours();
		$day_labels = array(
			__( 'Monday', 'presswow-seo' ),
			__( 'Tuesday', 'presswow-seo' ),
			__( 'Wednesday', 'presswow-seo' ),
			__( 'Thursday', 'presswow-seo' ),
			__( 'Friday', 'presswow-seo' ),
			__( 'Saturday', 'presswow-seo' ),
			__( 'Sunday', 'presswow-seo' ),
		);

		?>
		<div class="pwseo-loc-section" data-pwseo-loc-section="hours">
			<button type="button" class="pwseo-loc-section__header" aria-expanded="false">
				<span><?php esc_html_e( 'Opening Hours', 'presswow-seo' ); ?></span>
				<span class="pwseo-loc-section__icon dashicons dashicons-arrow-down-alt2"></span>
			</button>
			<div class="pwseo-loc-section__panel" hidden>
				<table class="pwseo-hours-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Day', 'presswow-seo' ); ?></th>
							<th><?php esc_html_e( 'Hours', 'presswow-seo' ); ?></th>
							<th><?php esc_html_e( 'Closed', 'presswow-seo' ); ?></th>
						</tr>
					</thead>
					<tbody>
		<?php foreach ( $day_labels as $index => $day_label ) : ?>
			<?php
			$day_data = $hours[ $index ] ?? array(
				'closed' => false,
				'slots'  => array(
					array(
						'open'  => '09:00',
						'close' => '17:00',
					),
				),
			);
			$closed   = ! empty( $day_data['closed'] );
			$slots    = $day_data['slots'] ?? array(
				array(
					'open'  => '09:00',
					'close' => '17:00',
				),
			);
			?>
							<tr class="pwseo-hours-table__row" data-day="<?php echo esc_attr( (string) $index ); ?>">
								<td class="pwseo-hours-table__day"><?php echo esc_html( $day_label ); ?></td>
								<td class="pwseo-hours-table__slots">
										<div class="pwseo-hours-slots"
			<?php
			if ( $closed ) :
				?>
										style="display:none"<?php endif; ?>>
			<?php foreach ( $slots as $slot_index => $slot ) : ?>
											<div class="pwseo-hours-slot">
												<input type="time" name="pwseo_loc[hours][<?php echo esc_attr( (string) $index ); ?>][slots][<?php echo esc_attr( (string) $slot_index ); ?>][open]"
													value="<?php echo esc_attr( $slot['open'] ?? '09:00' ); ?>"
													class="pwseo-hours-slot__time">
												<span class="pwseo-hours-slot__sep">&ndash;</span>
												<input type="time" name="pwseo_loc[hours][<?php echo esc_attr( (string) $index ); ?>][slots][<?php echo esc_attr( (string) $slot_index ); ?>][close]"
													value="<?php echo esc_attr( $slot['close'] ?? '17:00' ); ?>"
													class="pwseo-hours-slot__time">
				<?php if ( $slot_index > 0 ) : ?>
													<button type="button" class="button-link pwseo-hours-slot__remove" aria-label="<?php esc_attr_e( 'Remove time slot', 'presswow-seo' ); ?>">
														<span class="dashicons dashicons-no-alt"></span>
													</button>
												<?php endif; ?>
											</div>
										<?php endforeach; ?>
										<button type="button" class="button-link pwseo-hours-slot__add">
											+ <?php esc_html_e( 'Add time slot', 'presswow-seo' ); ?>
										</button>
									</div>
								</td>
								<td class="pwseo-hours-table__closed">
									<input type="checkbox" name="pwseo_loc[hours][<?php echo esc_attr( (string) $index ); ?>][closed]" value="1"
										class="pwseo-hours-closed-toggle" <?php checked( $closed ); ?>>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the service areas section.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return void
	 */
	private function render_service_areas_section( array $location ): void {
		$areas = $location['service_areas'] ?? array();

		?>
		<div class="pwseo-loc-section" data-pwseo-loc-section="service-areas">
			<button type="button" class="pwseo-loc-section__header" aria-expanded="false">
				<span><?php esc_html_e( 'Service Area', 'presswow-seo' ); ?></span>
				<span class="pwseo-loc-section__icon dashicons dashicons-arrow-down-alt2"></span>
			</button>
			<div class="pwseo-loc-section__panel" hidden>
				<div class="pwseo-service-areas">
					<div class="pwseo-service-areas__list">
		<?php foreach ( $areas as $area_index => $area ) : ?>
							<div class="pwseo-service-areas__item">
								<select name="pwseo_loc[service_areas][<?php echo esc_attr( (string) $area_index ); ?>][type]" class="pwseo-service-areas__type">
									<option value="City" <?php selected( $area['type'] ?? 'City', 'City' ); ?>><?php esc_html_e( 'City', 'presswow-seo' ); ?></option>
									<option value="State" <?php selected( $area['type'] ?? '', 'State' ); ?>><?php esc_html_e( 'State', 'presswow-seo' ); ?></option>
									<option value="Country" <?php selected( $area['type'] ?? '', 'Country' ); ?>><?php esc_html_e( 'Country', 'presswow-seo' ); ?></option>
								</select>
								<input type="text" name="pwseo_loc[service_areas][<?php echo esc_attr( (string) $area_index ); ?>][name]"
									value="<?php echo esc_attr( $area['name'] ?? '' ); ?>"
									class="regular-text pwseo-service-areas__name"
									placeholder="<?php esc_attr_e( 'Area name', 'presswow-seo' ); ?>">
								<button type="button" class="button-link pwseo-service-areas__remove" aria-label="<?php esc_attr_e( 'Remove area', 'presswow-seo' ); ?>">
									<span class="dashicons dashicons-no-alt"></span>
								</button>
							</div>
						<?php endforeach; ?>
					</div>
					<button type="button" class="button pwseo-service-areas__add">
						+ <?php esc_html_e( 'Add Service Area', 'presswow-seo' ); ?>
					</button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the price range section.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return void
	 */
	private function render_price_range_section( array $location ): void {
		?>
		<div class="pwseo-loc-section" data-pwseo-loc-section="price-range">
			<button type="button" class="pwseo-loc-section__header" aria-expanded="false">
				<span><?php esc_html_e( 'Price Range', 'presswow-seo' ); ?></span>
				<span class="pwseo-loc-section__icon dashicons dashicons-arrow-down-alt2"></span>
			</button>
			<div class="pwseo-loc-section__panel" hidden>
				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-loc-price-range">
		<?php esc_html_e( 'Price Range', 'presswow-seo' ); ?>
					</label>
					<input type="text" id="pwseo-loc-price-range" name="pwseo_loc[price_range]"
						value="<?php echo esc_attr( $location['price_range'] ?? '' ); ?>"
						class="regular-text pwseo-field__input" style="max-width:200px"
						placeholder="$$">
					<p class="pwseo-field__description">
		<?php esc_html_e( 'Use $ signs (e.g., $, $$, $$$) or a text range.', 'presswow-seo' ); ?>
					</p>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the additional business details section.
	 *
	 * Optional LocalBusiness fields: currencies accepted, payment accepted, slogan.
	 *
	 * @param array<string, mixed> $location Location data.
	 * @return void
	 */
	private function render_business_details_section( array $location ): void {
		?>
		<div class="pwseo-loc-section" data-pwseo-loc-section="business-details">
			<button type="button" class="pwseo-loc-section__header" aria-expanded="false">
				<span><?php esc_html_e( 'Business Details', 'presswow-seo' ); ?></span>
				<span class="pwseo-loc-section__icon dashicons dashicons-arrow-down-alt2"></span>
			</button>
			<div class="pwseo-loc-section__panel" hidden>
				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-loc-currencies-accepted">
		<?php esc_html_e( 'Currencies Accepted', 'presswow-seo' ); ?>
					</label>
					<input type="text" id="pwseo-loc-currencies-accepted" name="pwseo_loc[currencies_accepted]"
						value="<?php echo esc_attr( $location['currencies_accepted'] ?? '' ); ?>"
						class="regular-text pwseo-field__input"
						placeholder="USD, EUR">
					<p class="pwseo-field__description">
		<?php esc_html_e( 'Comma-separated ISO 4217 currency codes (e.g., USD, EUR).', 'presswow-seo' ); ?>
					</p>
				</div>

				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-loc-payment-accepted">
		<?php esc_html_e( 'Payment Accepted', 'presswow-seo' ); ?>
					</label>
					<input type="text" id="pwseo-loc-payment-accepted" name="pwseo_loc[payment_accepted]"
						value="<?php echo esc_attr( $location['payment_accepted'] ?? '' ); ?>"
						class="regular-text pwseo-field__input"
						placeholder="Cash, Credit Card">
					<p class="pwseo-field__description">
		<?php esc_html_e( 'Comma-separated payment methods (e.g., Cash, Credit Card).', 'presswow-seo' ); ?>
					</p>
				</div>

				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-loc-slogan">
		<?php esc_html_e( 'Slogan', 'presswow-seo' ); ?>
					</label>
					<input type="text" id="pwseo-loc-slogan" name="pwseo_loc[slogan]"
						value="<?php echo esc_attr( $location['slogan'] ?? '' ); ?>"
						class="regular-text pwseo-field__input">
				</div>
			</div>
		</div>
		<?php
	}
}
