<?php
/**
 * SEO Meta feature.
 *
 * @package PressWOW\SEO\Features\SeoMeta
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\SeoMeta;

use PressWOW\SEO\Connectors\Jetpack_Connector;
use PressWOW\SEO\Contracts\Admin_Feature_Interface;
use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\Post_Meta_Support;
use PressWOW\SEO\Features\SchemaPost\Feature as Schema_Post_Feature;
use PressWOW\SEO\Features\Settings_UI;
use PressWOW\SEO\Features\SocialProfiles\Feature as Social_Profiles_Feature;
use PressWOW\SEO\Options\Settings_Repository;
use PressWOW\SEO\Schema\Site_Entity;
use PressWOW\SEO\Services\Indexability_Policy;
use PressWOW\SEO\Services\Title_Resolver;

/**
 * Per-post SEO editor, meta/Open Graph/Twitter tags, robots directives, and oEmbed overrides.
 */
class Feature implements Feature_Interface, Admin_Feature_Interface, Settings_Feature_Interface {

	/** @var array<int, string> */
	private const META_KEYS = array( '_pwseo_title', '_pwseo_description', '_pwseo_noindex', '_pwseo_nofollow' );

	/** @var array<string, true> */
	private const AUDIENCE_AWARENESS_LEVELS = array(
		'problem-unaware' => true,
		'problem-aware'   => true,
		'solution-aware'  => true,
		'product-aware'   => true,
	);

	private ?Jetpack_Connector $jetpack_connector     = null;
	private ?Admin_Bar_Dashboard $admin_bar_dashboard = null;
	private ?Title_Resolver $title_resolver           = null;
	private ?Indexability_Policy $indexability_policy = null;
	private ?Schema_Post_Feature $schema_post         = null;

	public function __construct( private Language_Provider_Interface $language_provider ) {}

	public function set_title_resolver( Title_Resolver $title_resolver ): void {
		$this->title_resolver = $title_resolver;
	}

	public function set_indexability_policy( Indexability_Policy $policy ): void {
		$this->indexability_policy = $policy;
	}

	public function set_schema_post_feature( Schema_Post_Feature $feature ): void {
		$this->schema_post = $feature;
	}

	public function get_name(): string {
		return __( 'Search Visibility', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Choose which content search engines can see and follow.', 'presswow-seo' );
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_meta' ), 99 );
		add_filter( 'pwbulk_register_fields', array( $this, 'register_bulk_fields' ), 10, 2 );
		add_filter( 'oembed_response_data', array( $this, 'filter_oembed_response' ), 20, 4 );

		if ( ! is_admin() ) {
			add_filter( 'wp_robots', array( $this, 'filter_robots_directives' ) );
			add_action( 'wp_head', array( $this, 'output_meta_tags' ), 2 );
			add_action( 'wp', array( $this, 'maybe_register_admin_bar' ) );
		}

		if ( class_exists( 'Jetpack' ) ) {
			add_action( 'save_post', array( $this, 'handle_save_post' ), 20, 2 );
			$this->get_jetpack_connector()?->register_hooks();
		}
	}

	public function register_admin_hooks(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_sidebar' ) );
		if ( class_exists( 'Jetpack' ) ) {
			add_action( 'load-post.php', array( $this, 'maybe_import_connector_data' ) );
		}
	}

	public function maybe_register_admin_bar(): void {
		if ( null !== $this->admin_bar_dashboard || ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$this->admin_bar_dashboard = new Admin_Bar_Dashboard(
			fn( int $post_id ): bool => ! $this->get_indexability_policy()->is_indexable( $post_id ),
			fn( int $post_id ): bool => $this->get_indexability_policy()->is_nofollow( $post_id ),
		);
		$this->admin_bar_dashboard->register_hooks();
	}

	public function register_meta(): void {
		foreach ( Settings_UI::public_content_post_types( 'objects' ) as $pt ) {
			if ( $pt instanceof \WP_Post_Type && $pt->show_in_rest && ! post_type_supports( $pt->name, 'custom-fields' ) ) {
				add_post_type_support( $pt->name, 'custom-fields' );
			}
		}

		$list_rest = array(
			'schema' => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
		);
		$specs     = array(
			'_pwseo_audience_awareness' => array(
				'type'              => 'array',
				'show_in_rest'      => $list_rest,
				'sanitize_callback' => array( $this, 'sanitize_audience_awareness' ),
				'default'           => array(),
			),
			'_pwseo_audiences'          => array(
				'type'              => 'array',
				'show_in_rest'      => $list_rest,
				'sanitize_callback' => array( $this, 'sanitize_audience_assignments' ),
				'default'           => array(),
			),
		);
		$scalars   = array(
			'_pwseo_title'       => array( 'string', 'sanitize_text_field', '' ),
			'_pwseo_keywords'    => array( 'string', 'sanitize_textarea_field', '' ),
			'_pwseo_description' => array( 'string', 'sanitize_textarea_field', '' ),
			'_pwseo_noindex'     => array( 'boolean', 'rest_sanitize_boolean', false ),
			'_pwseo_nofollow'    => array( 'boolean', 'rest_sanitize_boolean', false ),
		);
		foreach ( $scalars as $key => list( $type, $sanitizer, $default ) ) {
			$specs[ $key ] = array(
				'type'              => $type,
				'sanitize_callback' => $sanitizer,
				'default'           => $default,
			);
		}

		Post_Meta_Support::register_post_meta_map( $specs );
	}

	/** @return array<int, string> */
	public function sanitize_audience_awareness( mixed $value ): array {
		return $this->sanitize_allowed_list( $value, self::AUDIENCE_AWARENESS_LEVELS );
	}

	/** @return array<int, string> */
	public function sanitize_audience_assignments( mixed $value ): array {
		return $this->sanitize_allowed_list( $value, array_fill_keys( array_column( $this->get_sidebar_audiences(), 'id' ), true ) );
	}

	/**
	 * @param array<string, true> $allowed Allowed value map.
	 * @return array<int, string>
	 */
	private function sanitize_allowed_list( mixed $value, array $allowed ): array {
		if ( ! is_array( $value ) || array() === $allowed ) {
			return array();
		}

		$sanitized = array();
		foreach ( $value as $item ) {
			$normalized = is_scalar( $item ) ? sanitize_text_field( (string) $item ) : '';
			if ( '' !== $normalized && isset( $allowed[ $normalized ] ) ) {
				$sanitized[ $normalized ] = $normalized;
			}
		}

		return array_values( $sanitized );
	}

	public function output_meta_tags(): void {
		if ( is_singular() ) {
			$post_id     = get_queried_object_id();
			$description = (string) get_post_meta( $post_id, '_pwseo_description', true );
			$author      = ( null !== $this->schema_post && $post_id > 0 )
			? ( $this->schema_post->get_resolved_author( $post_id, '', false )['author'] ?? null )
			: null;
			$author_name = ( is_array( $author ) && is_string( $author['name'] ?? null ) ) ? $author['name'] : '';
			$author_url  = ( is_array( $author ) && is_string( $author['url'] ?? null ) ) ? $author['url'] : '';

			$this->emit_meta_tags(
				array(
					array( 'name', 'description', $description, false ),
					array( 'name', 'author', $author_name, false ),
				)
			);
			$this->output_open_graph( $post_id, $description, $author_url );
			return;
		}

		$org           = Site_Entity::org_identity( $this->language_provider );
		$custom_author = Settings_Repository::shared()->string( 'pwseo_schema_author_custom_name' );
		$this->emit_meta_tags( array( array( 'name', 'author', '' !== $custom_author ? $custom_author : $org['name'], false ) ) );

		if ( is_front_page() ) {
			$this->output_open_graph( null, (string) get_bloginfo( 'description' ), '', $org );
		}
	}

	/**
	 * @param mixed $robots Existing WordPress directives.
	 * @return array<string, bool|string>
	 */
	public function filter_robots_directives( mixed $robots ): array {
		$robots   = is_array( $robots ) ? $robots : array();
		$policy   = $this->get_indexability_policy();
		$noindex  = ! $policy->is_current_request_indexable();
		$nofollow = is_singular() && $policy->is_nofollow( get_queried_object_id() );

		if ( ! $noindex && ! $nofollow ) {
			return $robots;
		}

		foreach (
			array(
				array( 'noindex', 'index', $noindex ),
				array( 'nofollow', 'follow', $nofollow ),
			) as list( $neg, $pos, $is_neg )
		) {
			if ( ! empty( $robots[ $neg ] ) ) {
				unset( $robots[ $pos ] );
			}
			if ( $is_neg ) {
				unset( $robots[ $pos ] );
				$robots[ $neg ] = true;
			} elseif ( empty( $robots[ $pos ] ) && empty( $robots[ $neg ] ) ) {
				$robots[ $pos ] = true;
			}
		}

		return $robots;
	}

	private function get_indexability_policy(): Indexability_Policy {
		if ( null === $this->indexability_policy ) {
			throw new \LogicException( 'Indexability policy must be injected before SEO Meta is used.' );
		}

		return $this->indexability_policy;
	}

	/**
	 * @param array{name: string, url: string, logo_id: int, logo_url: string}|null $org Pre-resolved org identity.
	 */
	private function output_open_graph( ?int $post_id, string $description, string $author_url = '', ?array $org = null ): void {
		$org ??= Site_Entity::org_identity( $this->language_provider );
		$title = null !== $this->title_resolver
		? $this->title_resolver->resolve( null, 'social' )
		: ( null !== $post_id ? get_the_title( $post_id ) : $org['name'] );

		if ( null !== $post_id && '' === $description ) {
			$description = get_the_excerpt( $post_id );
		}

		$type      = ( null === $post_id || is_front_page() ) ? 'website' : 'article';
		$url       = null !== $post_id ? (string) get_permalink( $post_id ) : home_url( '/' );
		$site_name = $org['name'];
		$x_handle  = $this->get_x_handle();

		$tags = array(
			array( 'property', 'og:title', $title, false, true ),
			array( 'property', 'og:description', $description, false ),
			array( 'property', 'og:url', $url, true, true ),
			array( 'property', 'og:type', $type, false, true ),
			array( 'property', 'og:site_name', $site_name, false, true ),
			array( 'property', 'og:logo', $org['logo_url'], true ),
			array( 'property', 'og:locale', $this->get_open_graph_locale(), false ),
		);

		if ( 'article' === $type && null !== $post_id ) {
			$published = get_post_time( DATE_W3C, false, $post_id );
			$modified  = get_post_modified_time( DATE_W3C, false, $post_id );
			$tags[]    = array( 'property', 'article:published_time', is_string( $published ) ? $published : '', false );
			$tags[]    = array( 'property', 'article:modified_time', is_string( $modified ) ? $modified : '', false );
			$tags[]    = array( 'property', 'article:publisher', $site_name, false );
			$tags[]    = array( 'property', 'article:author', $author_url, true );
		}

		$tags[] = array( 'name', 'twitter:title', $title, false, true );
		$tags[] = array( 'name', 'twitter:description', $description, false );
		$tags[] = array( 'name', 'twitter:url', $url, true, true );
		$tags[] = array( 'name', 'twitter:site', $x_handle, false );
		$tags[] = array( 'name', 'twitter:creator', $x_handle, false );

		$this->emit_meta_tags( $tags );
	}

	/** @param array<int, array{0: string, 1: string, 2: string, 3: bool, 4?: bool}> $tags Tag tuples. */
	private function emit_meta_tags( array $tags ): void {
		foreach ( $tags as $tag ) {
			if ( '' !== $tag[2] || ! empty( $tag[4] ) ) {
				printf( '<meta %s="%s" content="%s">' . "\n", esc_attr( $tag[0] ), esc_attr( $tag[1] ), $tag[3] ? esc_url( $tag[2] ) : esc_attr( $tag[2] ) );
			}
		}
	}

	private function get_open_graph_locale(): string {
		$locale = $this->language_provider->get_language_locale( $this->language_provider->get_current_language() );
		$parts  = '' !== $locale ? array_values( array_filter( explode( '_', str_replace( '-', '_', $locale ) ) ) ) : array();

		return count( $parts ) >= 2 ? strtolower( $parts[0] ) . '_' . strtoupper( $parts[1] ) : '';
	}

	private function get_x_handle(): string {
		$x_url = Social_Profiles_Feature::get_profiles()['x'] ?? '';
		$host  = '' !== $x_url ? wp_parse_url( $x_url, PHP_URL_HOST ) : null;
		if ( ! is_string( $host ) || ( ! str_ends_with( strtolower( $host ), 'x.com' ) && ! str_ends_with( strtolower( $host ), 'twitter.com' ) ) ) {
			return '';
		}

		$path     = wp_parse_url( $x_url, PHP_URL_PATH );
		$segments = is_string( $path ) ? array_values( array_filter( explode( '/', trim( $path, '/' ) ) ) ) : array();
		$handle   = array() !== $segments ? ltrim( $segments[0], '@' ) : '';

		return 1 === preg_match( '/^[A-Za-z0-9_]{1,15}$/', $handle ) ? '@' . $handle : '';
	}

	/** @return array<string, string> */
	private function get_oembed_author_overrides( int $post_id ): array {
		$resolved = $this->schema_post?->get_resolved_author( $post_id, '', false );
		$author   = is_array( $resolved['author'] ?? null ) ? $resolved['author'] : null;
		if ( null === $author ) {
			return array();
		}

		if ( 'website' === $resolved['source'] ) {
			$org = Site_Entity::org_identity( $this->language_provider );
			return array(
				'author_name' => $org['name'],
				'author_url'  => $org['url'],
			);
		}

		$name = is_string( $author['name'] ?? null ) ? $author['name'] : '';
		if ( '' === $name ) {
			return array();
		}

		$overrides = array( 'author_name' => $name );
		if ( is_string( $author['url'] ?? null ) && '' !== $author['url'] ) {
			$overrides['author_url'] = $author['url'];
		}

		return $overrides;
	}

	/** @return array<string, mixed> */
	public function filter_oembed_response( mixed $data, mixed $post, mixed $width = 0, mixed $height = 0 ): array {
		unset( $width, $height );

		$data = is_array( $data ) ? $data : array();
		if ( ! $post instanceof \WP_Post ) {
			return $data;
		}

		$title = $this->title_resolver?->resolve( $post->ID, 'social' ) ?? '';
		if ( '' !== $title ) {
			$data['title'] = $title;
		}

		$data         = array_merge( $data, $this->get_oembed_author_overrides( $post->ID ) );
		$data['type'] = 'link';
		unset( $data['html'], $data['width'], $data['height'] );

		return $data;
	}

	private function get_jetpack_connector(): ?Jetpack_Connector {
		if ( ! class_exists( 'Jetpack' ) ) {
			return null;
		}

		$this->jetpack_connector ??= new Jetpack_Connector();

		return $this->jetpack_connector;
	}

	public function handle_save_post( mixed $post_id, mixed $post ): void {
		$connector = $this->get_jetpack_connector();
		$post_id   = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( null === $connector
			|| ! $connector->is_active()
			|| $post_id <= 0
			|| ! $post instanceof \WP_Post
			|| wp_is_post_autosave( $post_id )
			|| wp_is_post_revision( $post_id )
			|| ! isset( Settings_UI::public_content_post_types( 'names' )[ $post->post_type ] )
		) {
			return;
		}

		$data = array();
		foreach ( self::META_KEYS as $key ) {
			$data[ $key ] = get_post_meta( $post_id, $key, true );
		}
		$connector->write_meta( $post_id, $data );
	}

	public function maybe_import_connector_data(): void {
		$connector = $this->get_jetpack_connector();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw_post_id = $_GET['post'] ?? null;
		$post_id     = is_scalar( $raw_post_id ) ? absint( wp_unslash( (string) $raw_post_id ) ) : 0;
		if ( null === $connector || ! $connector->is_active() || 0 === $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( '' !== get_post_meta( $post_id, '_pwseo_title', true )
			|| '' !== get_post_meta( $post_id, '_pwseo_description', true )
			|| metadata_exists( 'post', $post_id, '_pwseo_noindex' )
			|| metadata_exists( 'post', $post_id, '_pwseo_nofollow' )
		) {
			return;
		}

		foreach ( $connector->read_meta( $post_id ) as $key => $val ) {
			if ( '' !== $val && false !== $val ) {
				update_post_meta( $post_id, $key, is_string( $val ) || is_array( $val ) ? wp_slash( $val ) : $val );
			}
		}
	}

	/** @return array<int, array{id: string, name: string}> */
	public function get_sidebar_audiences(): array {
		$items = array();
		foreach ( Settings_Repository::shared()->array( 'pwseo_audiences' ) as $id => $audience ) {
			$name = ( is_string( $id ) && '' !== $id && is_array( $audience ) && is_string( $audience['name'] ?? null ) )
			? sanitize_text_field( $audience['name'] )
			: '';
			if ( '' !== $name ) {
				$items[] = array(
					'id'   => $id,
					'name' => $name,
				);
			}
		}

		return $items;
	}

	public function enqueue_sidebar(): void {
		$asset_file = PWSEO_PATH . 'build/seo-sidebar/index.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset        = require $asset_file;
		$has_ai       = wp_script_is( 'pwai-gutenberg', 'registered' ) || wp_script_is( 'pwai-gutenberg', 'enqueued' );
		$dependencies = $has_ai ? array_merge( $asset['dependencies'], array( 'pwai-gutenberg' ) ) : $asset['dependencies'];

		wp_enqueue_script(
			'pwseo-seo-sidebar',
			PWSEO_URL . 'build/seo-sidebar/index.js',
			$dependencies,
			$asset['version'],
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		$separator = ( $this->title_resolver ?? new Title_Resolver( $this->language_provider ) )->get_title_separator( 'title' );
		$suffix    = ' ' . $separator . ' ' . Site_Entity::org_identity( $this->language_provider )['name'];
		$config    = array(
			'titleSuffixLength'    => mb_strlen( $suffix ),
			'titleSuffix'          => $suffix,
			'audiences'            => $this->get_sidebar_audiences(),
			'audiencesSettingsUrl' => admin_url( 'options-general.php?page=pwseo-audiences' ),
		);
		if ( $has_ai ) {
			$config['aiTemplatePaths'] = array(
				'title'       => '/plugins/presswow-seo/prompt-templates/field-seo-title',
				'keywords'    => '/plugins/presswow-seo/prompt-templates/field-seo-keywords',
				'description' => '/plugins/presswow-seo/prompt-templates/field-seo-description',
			);
		}

		wp_add_inline_script( 'pwseo-seo-sidebar', 'var pwseoSeoMeta = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE ) . ';', 'before' );
	}

	/** @return array<int, array<string, mixed>> */
	public function register_bulk_fields( mixed $fields, mixed $post_type ): array {
		$fields = is_array( $fields ) ? $fields : array();
		if ( ! is_string( $post_type ) || ! isset( Settings_UI::public_content_post_types( 'names' )[ $post_type ] ) ) {
			return $fields;
		}

		$audience_options  = array_column( $this->get_sidebar_audiences(), 'name', 'id' );
		$awareness_options = array(
			'problem-unaware' => __( 'Problem unaware', 'presswow-seo' ),
			'problem-aware'   => __( 'Problem aware', 'presswow-seo' ),
			'solution-aware'  => __( 'Solution aware', 'presswow-seo' ),
			'product-aware'   => __( 'Product aware', 'presswow-seo' ),
		);
		$sync_validator    = fn( string $key ): \Closure =>
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Bulk editor validators share a common callback signature.
			fn( mixed $value, int $post_id, array $field_def ): true => $this->validate_and_sync_connector( $key, $value, $post_id );

		$multi_select = static fn( string $name, string $key, array $options, string $empty_label, string $code_prefix ): array => array(
			'name'        => $name,
			'key'         => $key,
			'type'        => 'multi_select',
			'options'     => $options,
			'operations'  => array( 'set', 'add', 'remove' ),
			'empty_label' => $empty_label,
			'default'     => true,
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Bulk editor validators share a common callback signature.
			'validate'    => static fn( mixed $value, int $post_id, array $field_def ): true|\WP_Error => Post_Meta_Support::validate_bulk_multi_select( $value, array_keys( $options ), $code_prefix, $name, true ),
		);

		// Tuple: [name, key, type, default, ai, sync, char_range].
		$scalar_specs = array(
			array( __( 'SEO Title', 'presswow-seo' ), '_pwseo_title', 'text', true, true, true, array( 50, 60 ) ),
			array( __( 'SEO Keywords', 'presswow-seo' ), '_pwseo_keywords', 'textarea', true, true, false, null ),
			array( __( 'SEO Description', 'presswow-seo' ), '_pwseo_description', 'textarea', true, true, true, array( 120, 160 ) ),
			array( __( 'SEO Noindex', 'presswow-seo' ), '_pwseo_noindex', 'checkbox', false, false, true, null ),
			array( __( 'SEO Nofollow', 'presswow-seo' ), '_pwseo_nofollow', 'checkbox', false, false, true, null ),
		);

		$defs = array();
		foreach ( $scalar_specs as list( $name, $key, $type, $default, $ai, $sync, $range ) ) {
			$def = array(
				'name'    => $name,
				'key'     => $key,
				'type'    => $type,
				'default' => $default,
			);
			if ( $ai ) {
				$def['ai'] = true;
			}
			if ( is_array( $range ) ) {
				$def['character_recommendations'] = $this->build_char_recommendations( $range[0], $range[1] );
			}
			if ( $sync ) {
				$def['validate'] = $sync_validator( $key );
			}
			$defs[] = $def;
		}
		array_splice(
			$defs,
			3,
			0,
			array(
				$multi_select( __( 'Audience selection', 'presswow-seo' ), '_pwseo_audiences', $audience_options, __( 'No audiences', 'presswow-seo' ), 'pwseo_bulk_audience' ),
				$multi_select( __( 'Audience awareness', 'presswow-seo' ), '_pwseo_audience_awareness', $awareness_options, __( 'No awareness levels', 'presswow-seo' ), 'pwseo_bulk_awareness' ),
			)
		);

		foreach ( $defs as $def ) {
			$def['field_type'] = 'meta';
			$fields[]          = $def;
		}

		return $fields;
	}

	/** @return array<string, mixed> */
	private function build_char_recommendations( int $min, int $max ): array {
		$between = static fn( int $lo, int $hi ): array => array(
			array(
				'operator' => 'between',
				'min'      => $lo,
				'max'      => $hi,
			),
		);

		return array(
			'optimal' => array( 'label' => "{$min}-{$max}" ),
			'buckets' => array(
				'red'    => array(
					array(
						'operator' => 'lte',
						'value'    => 0,
					),
					array(
						'operator' => 'gt',
						'value'    => $max,
					),
				),
				'yellow' => $between( 1, $min - 1 ),
				'green'  => $between( $min, $max ),
			),
		);
	}

	private function validate_and_sync_connector( string $meta_key, mixed $value, int $post_id ): true {
		$connector = $this->get_jetpack_connector();
		if ( null !== $connector && $connector->is_active() ) {
			$connector->write_meta( $post_id, array( $meta_key => $value ) );
		}

		return true;
	}

	public function render_settings(): void {
		$settings = Settings_Repository::shared();
		Settings_UI::section( __( 'Search Engine Defaults', 'presswow-seo' ), false );

		echo '<div class="pwseo-field"><span class="pwseo-field__label">' . esc_html__( 'Global Defaults', 'presswow-seo' ) . '</span>';
		foreach (
			array(
				'pwseo_robots_global_noindex'  => __( 'Hide all content from search engines by default', 'presswow-seo' ),
				'pwseo_robots_global_nofollow' => __( 'Tell search engines not to follow links by default', 'presswow-seo' ),
			) as $key => $label
		) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- checked() outputs safe attribute.
			echo '<div class="pwseo-field__checkbox-group"><label><input type="checkbox" name="' . esc_attr( $key ) . '" value="1" ' . checked( $settings->bool( $key ), true, false ) . '> ' . esc_html( $label ) . '</label></div>';
		}
		echo '</div>';

		$option_sets = array(
			'index'  => array(
				'global'  => __( 'Use default', 'presswow-seo' ),
				'index'   => __( 'Show in search', 'presswow-seo' ),
				'noindex' => __( 'Hide from search', 'presswow-seo' ),
			),
			'follow' => array(
				'global'   => __( 'Use default', 'presswow-seo' ),
				'follow'   => __( 'Follow links', 'presswow-seo' ),
				'nofollow' => __( 'Don\'t follow links', 'presswow-seo' ),
			),
		);

		echo '<div class="pwseo-field"><span class="pwseo-field__label">' . esc_html__( 'Exceptions by Content Type', 'presswow-seo' ) . '</span>';
		echo '<p class="pwseo-field__description">' . esc_html__( 'Set different rules for specific content types.', 'presswow-seo' ) . '</p>';
		echo '<table class="pwseo-robots-overrides"><thead><tr><th>' . esc_html__( 'Post Type', 'presswow-seo' ) . '</th><th>' . esc_html__( 'Index', 'presswow-seo' ) . '</th><th>' . esc_html__( 'Follow', 'presswow-seo' ) . '</th></tr></thead><tbody>';

		foreach ( Settings_UI::public_content_post_types( 'objects' ) as $pt ) {
			if ( ! $pt instanceof \WP_Post_Type ) {
				continue;
			}
			echo '<tr><td>' . esc_html( (string) $pt->labels->singular_name ) . '</td>';
			foreach ( $option_sets as $suffix => $opts ) {
				$key = "pwseo_robots_{$pt->name}_{$suffix}";
				$val = $settings->string( $key, 'global' );
				echo '<td><select name="' . esc_attr( $key ) . '">';
				foreach ( $opts as $opt_val => $opt_label ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() outputs safe attribute.
					echo '<option value="' . esc_attr( $opt_val ) . '" ' . selected( $val, $opt_val, false ) . '>' . esc_html( $opt_label ) . '</option>';
				}
				echo '</select></td>';
			}
			echo '</tr>';
		}

		echo '</tbody></table></div>';
	}

	/** @param array<string, mixed> $post_data POST data. */
	public function save_settings( array $post_data ): void {
		$settings = Settings_Repository::shared();
		$settings->update( 'pwseo_robots_global_noindex', ! empty( $post_data['pwseo_robots_global_noindex'] ) ? '1' : '0' );
		$settings->update( 'pwseo_robots_global_nofollow', ! empty( $post_data['pwseo_robots_global_nofollow'] ) ? '1' : '0' );

		$allowed = array(
			'index'  => array( 'global', 'index', 'noindex' ),
			'follow' => array( 'global', 'follow', 'nofollow' ),
		);
		foreach ( array_keys( Settings_UI::public_content_post_types( 'names' ) ) as $pt ) {
			foreach ( $allowed as $suffix => $valid ) {
				$key = "pwseo_robots_{$pt}_{$suffix}";
				$val = is_string( $post_data[ $key ] ?? null ) ? sanitize_text_field( $post_data[ $key ] ) : 'global';
				if ( in_array( $val, $valid, true ) ) {
					$settings->update( $key, $val );
				}
			}
		}
	}
}
