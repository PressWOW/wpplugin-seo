<?php
/**
 * Cornerstone Content feature.
 *
 * Allows editors to mark posts as cornerstone content via a row action
 * in admin list tables, with a taxonomy for categorisation.
 *
 * @package PressWOW\SEO\Features\Cornerstone
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\Cornerstone;

use PressWOW\SEO\Contracts\Admin_Feature_Interface;
use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Features\Cornerstone\Taxonomies\Cornerstone_Taxonomy;

/**
 * Cornerstone Content feature.
 */
class Feature implements Feature_Interface, Admin_Feature_Interface, Settings_Feature_Interface {

	private Language_Provider_Interface $language_provider;

	public function __construct(
		?Language_Provider_Interface $language_provider = null,
	) {
		$this->language_provider = $language_provider ?? new \PressWOW\SEO\Language\Null_Provider();
	}

	/**
	 * Taxonomy slug.
	 */
	public const TAXONOMY = 'pwseo_cornerstone';

	/**
	 * Option key for the enabled state.
	 */
	private const OPTION_ENABLED = 'pwseo_cornerstone_enabled';

	/**
	 * Default cornerstone category names created on first enable.
	 *
	 * @var array<int, string>
	 */
	private const DEFAULT_TERMS = array(
		'Products',
		'About Us',
		'Articles',
	);

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return __( 'Cornerstone Content', 'presswow-seo' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description(): string {
		return __( 'Mark important posts as cornerstone content and categorise them for internal linking strategies.', 'presswow-seo' );
	}

	/**
	 * Whether the feature is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return '1' === \PressWOW\SEO\Options\Settings_Repository::shared()->string( self::OPTION_ENABLED );
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		( new Cornerstone_Taxonomy() )->register_hooks();
		add_filter( 'pll_get_taxonomies', array( $this, 'add_taxonomy_to_polylang' ), 10, 2 );
		add_filter( 'pwmlang_post_taxonomy_assignments', array( $this, 'register_multilanguage_taxonomy_assignment' ), 10, 2 );
	}

	/**
	 * Register admin-only hooks.
	 *
	 * @return void
	 */
	public function register_admin_hooks(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		add_filter( 'post_class', array( $this, 'add_cornerstone_post_class' ), 10, 3 );
		add_action( 'admin_init', array( $this, 'attach_row_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'wp_ajax_pwseo_save_cornerstone', array( $this, 'ajax_save_cornerstone' ) );
	}

	/**
	 * Add a CSS class to cornerstone post rows in the admin list table.
	 *
	 * @param mixed $classes   Post CSS classes.
	 * @param mixed $css_class Additional CSS classes.
	 * @param mixed $post_id   Post ID.
	 * @return array<int, string>
	 */
	public function add_cornerstone_post_class( mixed $classes, mixed $css_class, mixed $post_id ): array {
		unset( $css_class );

		$classes = is_array( $classes ) ? $classes : array();
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;

		if ( $post_id > 0 && has_term( '', self::TAXONOMY, $post_id ) ) {
			$classes[] = 'pwseo-is-cornerstone';
		}

		return $classes;
	}

	/**
	 * Attach row action filters for every public post type.
	 *
	 * @return void
	 */
	public function attach_row_actions(): void {
		$post_types = get_post_types( array( 'public' => true ), 'names' );

		foreach ( $post_types as $post_type ) {
			$filter = 'page' === $post_type ? 'page_row_actions' : 'post_row_actions';
			add_filter( $filter, array( $this, 'add_cornerstone_action' ), 20, 2 );
		}
	}

	/**
	 * Add the "Cornerstone" row action link.
	 *
	 * @param mixed $actions Existing row actions.
	 * @param mixed $post    Current post object.
	 * @return array<string, string>
	 */
	public function add_cornerstone_action( mixed $actions, mixed $post ): array {
		$actions = is_array( $actions ) ? $actions : array();

		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}

		$terms    = get_the_terms( $post->ID, self::TAXONOMY );
		$term_ids = ( ! is_wp_error( $terms ) && is_array( $terms ) && ! empty( $terms ) )
		? implode( ',', wp_list_pluck( $terms, 'term_id' ) )
		: '';

		$actions['pwseo_cornerstone'] = sprintf(
			'<a href="#" class="pwseo-cornerstone-toggle" data-post-id="%d" data-terms="%s">%s</a>',
			$post->ID,
			esc_attr( $term_ids ),
			esc_html__( 'Cornerstone', 'presswow-seo' )
		);

		return $actions;
	}

	/**
	 * Enqueue admin assets on list table screens.
	 *
	 * @param mixed $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_admin_assets( mixed $hook_suffix ): void {
		if ( 'edit.php' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'pwseo-cornerstone-admin',
			PWSEO_URL . 'assets/css/cornerstone-admin.css',
			array( 'wp-theme' ),
			PWSEO_VERSION
		);

		wp_enqueue_script(
			'pwseo-cornerstone-admin',
			PWSEO_URL . 'assets/js/cornerstone-admin.js',
			array(),
			PWSEO_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		$all_terms  = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
			)
		);
		$terms_data = array();

		if ( ! is_wp_error( $all_terms ) ) {
			foreach ( $all_terms as $term ) {
				$terms_data[] = array(
					'id'   => $term->term_id,
					'name' => $term->name,
					'slug' => $term->slug,
				);
			}
		}

		wp_localize_script(
			'pwseo-cornerstone-admin',
			'pwseoCornerstone',
			array(
				'nonce'   => wp_create_nonce( 'pwseo_cornerstone' ),
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'terms'   => $terms_data,
				'i18n'    => array(
					'title'  => __( 'Cornerstone Category', 'presswow-seo' ),
					'save'   => __( 'Save', 'presswow-seo' ),
					'remove' => __( 'Remove', 'presswow-seo' ),
				),
			)
		);
	}

	/**
	 * Handle the AJAX request to save cornerstone terms.
	 *
	 * @return void
	 */
	public function ajax_save_cornerstone(): void {
		check_ajax_referer( 'pwseo_cornerstone', 'nonce' );

		$raw_post_id  = $_POST['post_id'] ?? null;
		$post_id      = is_scalar( $raw_post_id ) ? absint( wp_unslash( (string) $raw_post_id ) ) : 0;
		$raw_term_ids = is_array( $_POST['term_ids'] ?? null ) ? wp_unslash( $_POST['term_ids'] ) : array();
		$term_ids     = array_filter(
			array_map(
				static fn( mixed $item ): int => is_scalar( $item ) ? absint( (string) $item ) : 0,
				$raw_term_ids
			)
		);

		if ( 0 === $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( __( 'Permission denied.', 'presswow-seo' ), 403 );
		}

		$post_type = get_post_type( $post_id );

		if ( ! $post_type || ! is_post_type_viewable( $post_type ) ) {
			wp_send_json_error( __( 'Invalid post type.', 'presswow-seo' ), 400 );
		}

		$result = wp_set_object_terms( $post_id, $term_ids, self::TAXONOMY );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message(), 500 );
		}

		$this->language_provider->sync_post_taxonomy_assignments( $post_id, self::TAXONOMY, $term_ids );

		$updated_terms = get_the_terms( $post_id, self::TAXONOMY );
		$response      = array(
			'post_id'    => $post_id,
			'term_ids'   => array(),
			'term_names' => array(),
		);

		if ( ! is_wp_error( $updated_terms ) && is_array( $updated_terms ) ) {
			foreach ( $updated_terms as $term ) {
				$response['term_ids'][]   = $term->term_id;
				$response['term_names'][] = $term->name;
			}
		}

		wp_send_json_success( $response );
	}

	/**
	 * Register the cornerstone taxonomy with Polylang so that terms
	 * receive language assignments and can be translated.
	 *
	 * @param mixed $taxonomies  Polylang-managed taxonomies.
	 * @param mixed $is_settings Whether the call is for the settings page.
	 * @return array<string, string>
	 */
	public function add_taxonomy_to_polylang( mixed $taxonomies, mixed $is_settings ): array {
		unset( $is_settings );

		$taxonomies                   = is_array( $taxonomies ) ? $taxonomies : array();
		$taxonomies[ self::TAXONOMY ] = self::TAXONOMY;

		return $taxonomies;
	}

	/**
	 * Register cornerstone assignments for Multi-Language copy/link behavior.
	 *
	 * @param mixed $registrations Existing registrations.
	 * @param mixed $post_type     Requested post type.
	 * @return array<string, array{copy: bool, link: bool}>
	 */
	public function register_multilanguage_taxonomy_assignment( mixed $registrations, mixed $post_type ): array {
		$registrations = is_array( $registrations ) ? $registrations : array();

		if ( is_string( $post_type ) && '' !== $post_type && is_object_in_taxonomy( $post_type, self::TAXONOMY ) ) {
			$registrations[ self::TAXONOMY ] = array(
				'copy' => true,
				'link' => true,
			);
		}

		return $registrations;
	}

	/**
	 * {@inheritDoc}
	 */
	public function render_settings(): void {
		$enabled = $this->is_enabled();
		?>
		<fieldset>
			<label>
				<input
					type="checkbox"
					name="pwseo_cornerstone_enabled"
					value="1"
		<?php checked( $enabled ); ?>
				/>
		<?php esc_html_e( 'Enable cornerstone content feature', 'presswow-seo' ); ?>
			</label>
			<p class="description">
		<?php esc_html_e( 'Adds a quick action to mark posts as cornerstone content in post list tables.', 'presswow-seo' ); ?>
			</p>
		</fieldset>
		<?php if ( $enabled ) : ?>
			<p style="margin-top: 12px;">
				<a
					href="<?php echo esc_url( admin_url( 'edit-tags.php?taxonomy=' . self::TAXONOMY ) ); ?>"
					class="button button-secondary"
				>
			<?php esc_html_e( 'Manage Cornerstone Categories', 'presswow-seo' ); ?>
				</a>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * {@inheritDoc}
	 */
	public function save_settings( array $post_data ): void {
		$was_enabled = $this->is_enabled();
		$enabled     = isset( $post_data['pwseo_cornerstone_enabled'] ) ? '1' : '';

		\PressWOW\SEO\Options\Settings_Repository::shared()->update( self::OPTION_ENABLED, $enabled );

		if ( '1' === $enabled && ! $was_enabled ) {
			$this->create_default_terms();
		}
	}

	/**
	 * Create the default cornerstone category terms.
	 *
	 * @return void
	 */
	private function create_default_terms(): void {
		if ( ! taxonomy_exists( self::TAXONOMY ) ) {
			( new Cornerstone_Taxonomy() )->register();
		}

		foreach ( self::DEFAULT_TERMS as $name ) {
			if ( ! term_exists( $name, self::TAXONOMY ) ) {
				wp_insert_term( $name, self::TAXONOMY );
			}
		}
	}
}
