<?php
/**
 * SEO Meta feature.
 *
 * Per-post SEO editor with title, description, and robots directives.
 * Outputs meta description, robots, and Open Graph tags on the frontend.
 * Includes connector architecture for bidirectional sync with Jetpack SEO.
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
use PressWOW\SEO\Features\SchemaPost\Feature as Schema_Post_Feature;
use PressWOW\SEO\Features\SocialProfiles\Feature as Social_Profiles_Feature;
use PressWOW\SEO\Services\Title_Resolver;
use PressWOW\SEO\Services\Indexability_Policy;

/**
 * SEO Meta feature implementation.
 */
class Feature implements Feature_Interface, Admin_Feature_Interface, Settings_Feature_Interface {

	/**
	 * Our meta keys.
	 *
	 * @var array<int, string>
	 */
	private const META_KEYS = array(
		'_pwseo_title',
		'_pwseo_description',
		'_pwseo_noindex',
		'_pwseo_nofollow',
	);

	/**
	 * Allowed audience awareness levels for editorial SEO metadata.
	 *
	 * @var array<int, string>
	 */
	private const AUDIENCE_AWARENESS_LEVELS = array(
		'problem-unaware',
		'problem-aware',
		'solution-aware',
		'product-aware',
	);

	/**
	 * Jetpack SEO connector.
	 *
	 * @var Jetpack_Connector
	 */
	private Jetpack_Connector $jetpack_connector;

	/**
	 * Frontend admin-bar SEO dashboard.
	 *
	 * @var Admin_Bar_Dashboard
	 */
	private Admin_Bar_Dashboard $admin_bar_dashboard;

	/**
	 * Title resolver service.
	 *
	 * @var Title_Resolver|null
	 */
	private ?Title_Resolver $title_resolver = null;

	/**
	 * Shared indexability policy.
	 *
	 * @var Indexability_Policy|null
	 */
	private ?Indexability_Policy $indexability_policy = null;

	/**
	 * Schema-post feature bridge for author settings reuse.
	 *
	 * @var Schema_Post_Feature|null
	 */
	private ?Schema_Post_Feature $schema_post = null;

	/**
	 * Constructor.
	 *
	 * @param Language_Provider_Interface $language_provider Language provider.
	 */
	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {
		$this->jetpack_connector   = new Jetpack_Connector();
		$this->admin_bar_dashboard = new Admin_Bar_Dashboard(
			fn( int $post_id ): bool => $this->resolve_noindex( $post_id ),
			fn( int $post_id ): bool => $this->resolve_nofollow( $post_id ),
		);
	}

	/**
	 * Set the title resolver service.
	 *
	 * @param Title_Resolver $title_resolver Title resolver.
	 * @return void
	 */
	public function set_title_resolver( Title_Resolver $title_resolver ): void {
		$this->title_resolver = $title_resolver;
	}

	/**
	 * Set the shared indexability policy.
	 *
	 * @param Indexability_Policy $policy Indexability policy.
	 * @return void
	 */
	public function set_indexability_policy( Indexability_Policy $policy ): void {
		$this->indexability_policy = $policy;
	}

	/**
	 * Set the schema-post feature bridge.
	 *
	 * @param Schema_Post_Feature $feature Schema-post feature.
	 * @return void
	 */
	public function set_schema_post_feature( Schema_Post_Feature $feature ): void {
		$this->schema_post = $feature;
	}

	/**
	 * Get feature name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return __( 'Search Visibility', 'presswow-seo' );
	}

	/**
	 * Get a beginner-friendly description for the settings page.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Choose which content search engines can see and follow.', 'presswow-seo' );
	}

	/**
	 * Register hooks (runs on all requests including REST).
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_meta' ), 20 );
		add_action( 'save_post', array( $this, 'handle_save_post' ), 20, 2 );

		// Bulk editor integration.
		add_filter( 'pwbulk_register_fields', array( $this, 'register_bulk_fields' ), 10, 2 );

		// Frontend output.
		if ( ! is_admin() ) {
			add_filter( 'wp_robots', array( $this, 'filter_robots_directives' ) );
			add_action( 'wp_head', array( $this, 'output_meta_tags' ), 2 );
			$this->admin_bar_dashboard->register_hooks();
		}

		// oEmbed title override.
		add_filter( 'oembed_response_data', array( $this, 'filter_oembed_response' ), 20, 4 );

		// Connector reverse sync hooks.
		$this->jetpack_connector->register_hooks();
	}

	/**
	 * Register admin-only hooks (sidebar, import).
	 *
	 * @return void
	 */
	public function register_admin_hooks(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_sidebar' ) );
		add_action( 'load-post.php', array( $this, 'maybe_import_connector_data' ) );
	}

	// -------------------------------------------------------------------------
	// Post Meta Registration
	// -------------------------------------------------------------------------

	/**
	 * Register post meta fields for REST API / Gutenberg access.
	 *
	 * @return void
	 */
	public function register_meta(): void {
		$this->ensure_rest_meta_support();

		$auth_callback = static function ( mixed $allowed, mixed $meta_key, mixed $object_id ): bool {
			unset( $allowed, $meta_key );

			if ( is_numeric( $object_id ) && (int) $object_id > 0 ) {
				return current_user_can( 'edit_post', (int) $object_id );
			}

			return current_user_can( 'edit_posts' );
		};

		$string_args = array(
			'type'              => 'string',
			'single'            => true,
			'show_in_rest'      => true,
			'sanitize_callback' => 'sanitize_text_field',
			'auth_callback'     => $auth_callback,
			'default'           => '',
		);

		register_post_meta( '', '_pwseo_title', $string_args );

		register_post_meta(
			'',
			'_pwseo_keywords',
			array_merge(
				$string_args,
				array(
					'sanitize_callback' => 'sanitize_textarea_field',
				)
			)
		);

		register_post_meta(
			'',
			'_pwseo_description',
			array_merge(
				$string_args,
				array(
					'sanitize_callback' => 'sanitize_textarea_field',
				)
			)
		);

		register_post_meta(
			'',
			'_pwseo_audience_awareness',
			array(
				'type'              => 'array',
				'single'            => true,
				'show_in_rest'      => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
				'sanitize_callback' => array( $this, 'sanitize_audience_awareness' ),
				'auth_callback'     => $auth_callback,
				'default'           => array(),
			)
		);

		$bool_args = array(
			'type'              => 'boolean',
			'single'            => true,
			'show_in_rest'      => true,
			'sanitize_callback' => 'rest_sanitize_boolean',
			'auth_callback'     => $auth_callback,
			'default'           => false,
		);

		register_post_meta( '', '_pwseo_noindex', $bool_args );
		register_post_meta( '', '_pwseo_nofollow', $bool_args );

		register_post_meta(
			'',
			'_pwseo_audiences',
			array(
				'type'              => 'array',
				'single'            => true,
				'show_in_rest'      => array(
					'schema' => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'string' ),
						'default' => array(),
					),
				),
				'sanitize_callback' => array( $this, 'sanitize_audience_assignments' ),
				'auth_callback'     => $auth_callback,
				'default'           => array(),
			)
		);
	}

	/**
	 * Ensure Gutenberg can read and save the registered meta fields.
	 *
	 * WordPress only exposes the REST `meta` property for post types that
	 * support custom fields, so public REST post types need this support before
	 * the editor schema is built.
	 *
	 * @return void
	 */
	private function ensure_rest_meta_support(): void {
		foreach ( $this->get_public_post_types() as $post_type ) {
			$post_type_object = get_post_type_object( $post_type );

			if ( ! $post_type_object instanceof \WP_Post_Type || ! $post_type_object->show_in_rest ) {
				continue;
			}

			if ( post_type_supports( $post_type, 'custom-fields' ) ) {
				continue;
			}

			add_post_type_support( $post_type, 'custom-fields' );
		}
	}

	/**
	 * Sanitize stored audience awareness values.
	 *
	 * @param mixed $value Raw awareness values.
	 * @return array<int, string>
	 */
	public function sanitize_audience_awareness( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$sanitized = array();

		foreach ( $value as $level ) {
			if ( ! is_scalar( $level ) && null !== $level ) {
				continue;
			}

			$normalized = sanitize_text_field( (string) $level );

			if ( in_array( $normalized, self::AUDIENCE_AWARENESS_LEVELS, true ) && ! in_array( $normalized, $sanitized, true ) ) {
				$sanitized[] = $normalized;
			}
		}

		return $sanitized;
	}

	// -------------------------------------------------------------------------
	// Frontend Output
	// -------------------------------------------------------------------------

	/**
	 * Output meta tags in wp_head.
	 *
	 * @return void
	 */
	public function output_meta_tags(): void {
		if ( is_singular() ) {
			$post_id = get_queried_object_id();
			$this->output_meta_description( $post_id );
			$this->output_meta_author();
			$this->output_open_graph( $post_id );
			return;
		}

		// Non-singular pages: output author tag if global/website author resolves.
		$this->output_meta_author();

		if ( is_front_page() ) {
			$this->output_open_graph_front_page();
		}
	}

	/**
	 * Output meta description tag.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function output_meta_description( int $post_id ): void {
		$description = get_post_meta( $post_id, '_pwseo_description', true );

		if ( '' === $description ) {
			return;
		}

		printf(
			'<meta name="description" content="%s">' . "\n",
			esc_attr( $description )
		);
	}

	/**
	 * Output meta author tag.
	 *
	 * @return void
	 */
	private function output_meta_author(): void {
		$author_name = $this->get_resolved_author_name();

		if ( '' === $author_name ) {
			return;
		}

		printf(
			'<meta name="author" content="%s">' . "\n",
			esc_attr( $author_name )
		);
	}

	/**
	 * Add resolved PressWOW directives to WordPress’s native robots array.
	 *
	 * Indexability comes from the shared policy. Nofollow keeps its existing
	 * per-post, post-type, and global precedence on singular requests. Incoming
	 * negative directives remain authoritative, and unrelated directives pass
	 * through unchanged.
	 *
	 * @param mixed $robots Existing WordPress directives.
	 * @return array<string, bool|string> Filtered WordPress directives.
	 */
	public function filter_robots_directives( mixed $robots ): array {
		$robots   = is_array( $robots ) ? $robots : array();
		$noindex  = ! $this->get_indexability_policy()->is_current_request_indexable();
		$nofollow = is_singular() && $this->resolve_nofollow( get_queried_object_id() );

		if ( ! $noindex && ! $nofollow ) {
			return $robots;
		}

		if ( ! empty( $robots['noindex'] ) ) {
			unset( $robots['index'] );
		}

		if ( ! empty( $robots['nofollow'] ) ) {
			unset( $robots['follow'] );
		}

		if ( $noindex ) {
			unset( $robots['index'] );
			$robots['noindex'] = true;
		} elseif ( empty( $robots['index'] ) && empty( $robots['noindex'] ) ) {
			$robots['index'] = true;
		}

		if ( $nofollow ) {
			unset( $robots['follow'] );
			$robots['nofollow'] = true;
		} elseif ( empty( $robots['follow'] ) && empty( $robots['nofollow'] ) ) {
			$robots['follow'] = true;
		}

		return $robots;
	}

	/**
	 * Resolve noindex for a post through the shared policy.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function resolve_noindex( int $post_id ): bool {
		return ! $this->get_indexability_policy()->is_indexable( $post_id );
	}

	/**
	 * Resolve nofollow for a post through the shared policy.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function resolve_nofollow( int $post_id ): bool {
		return $this->get_indexability_policy()->is_nofollow( $post_id );
	}

	/**
	 * Return the policy injected by the feature loader.
	 *
	 * @return Indexability_Policy Indexability policy.
	 */
	private function get_indexability_policy(): Indexability_Policy {
		if ( null === $this->indexability_policy ) {
			throw new \LogicException( 'Indexability policy must be injected before SEO Meta is used.' );
		}

		return $this->indexability_policy;
	}

	/**
	 * Output Open Graph tags for a singular post.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function output_open_graph( int $post_id ): void {
		$title = null !== $this->title_resolver
		? $this->title_resolver->resolve( null, 'social' )
		: get_the_title( $post_id );

		$description = get_post_meta( $post_id, '_pwseo_description', true );
		if ( '' === $description ) {
			$description = get_the_excerpt( $post_id );
		}

		$type      = is_front_page() ? 'website' : 'article';
		$url       = get_permalink( $post_id );
		$site_name = $this->get_public_site_name();
		$logo_url  = $this->get_public_logo_url();
		$locale    = $this->get_open_graph_locale();

		printf( '<meta property="og:title" content="%s">' . "\n", esc_attr( $title ) );

		if ( '' !== $description ) {
			printf( '<meta property="og:description" content="%s">' . "\n", esc_attr( $description ) );
		}

		printf( '<meta property="og:url" content="%s">' . "\n", esc_url( $url ) );
		printf( '<meta property="og:type" content="%s">' . "\n", esc_attr( $type ) );
		printf( '<meta property="og:site_name" content="%s">' . "\n", esc_attr( $site_name ) );

		if ( '' !== $logo_url ) {
			printf( '<meta property="og:logo" content="%s">' . "\n", esc_url( $logo_url ) );
		}

		if ( '' !== $locale ) {
			printf( '<meta property="og:locale" content="%s">' . "\n", esc_attr( $locale ) );
		}

		if ( 'article' === $type ) {
			$this->output_open_graph_article_tags( $post_id, $site_name );
		}

		$this->output_twitter_tags( $title, $description, $url );
	}

	/**
	 * Output Open Graph tags for the blog listing front page.
	 *
	 * @return void
	 */
	private function output_open_graph_front_page(): void {
		$title = null !== $this->title_resolver
		? $this->title_resolver->resolve( null, 'social' )
		: $this->get_public_site_name();

		$description = get_bloginfo( 'description' );
		$site_name   = $this->get_public_site_name();
		$logo_url    = $this->get_public_logo_url();
		$locale      = $this->get_open_graph_locale();
		$url         = home_url( '/' );

		printf( '<meta property="og:title" content="%s">' . "\n", esc_attr( $title ) );

		if ( '' !== $description ) {
			printf( '<meta property="og:description" content="%s">' . "\n", esc_attr( $description ) );
		}

		printf( '<meta property="og:url" content="%s">' . "\n", esc_url( $url ) );
		printf( '<meta property="og:type" content="website">' . "\n" );
		printf( '<meta property="og:site_name" content="%s">' . "\n", esc_attr( $site_name ) );

		if ( '' !== $logo_url ) {
			printf( '<meta property="og:logo" content="%s">' . "\n", esc_url( $logo_url ) );
		}

		if ( '' !== $locale ) {
			printf( '<meta property="og:locale" content="%s">' . "\n", esc_attr( $locale ) );
		}

		$this->output_twitter_tags( $title, $description, $url );
	}

	/**
	 * Output article-specific Open Graph tags.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function output_open_graph_article_tags( int $post_id, string $site_name ): void {
		$published_time = get_post_time( DATE_W3C, false, $post_id );
		if ( '' !== $published_time ) {
			printf( '<meta property="article:published_time" content="%s">' . "\n", esc_attr( $published_time ) );
		}

		$modified_time = get_post_modified_time( DATE_W3C, false, $post_id );
		if ( '' !== $modified_time ) {
			printf( '<meta property="article:modified_time" content="%s">' . "\n", esc_attr( $modified_time ) );
		}

		if ( '' !== $site_name ) {
			printf( '<meta property="article:publisher" content="%s">' . "\n", esc_attr( $site_name ) );
		}

		$author_url = $this->get_open_graph_author_url( $post_id );
		if ( '' !== $author_url ) {
			printf( '<meta property="article:author" content="%s">' . "\n", esc_url( $author_url ) );
		}
	}

	/**
	 * Output Twitter tags.
	 *
	 * @param string $title       Social title.
	 * @param string $description Social description.
	 * @param string $url         Canonical URL.
	 * @return void
	 */
	private function output_twitter_tags( string $title, string $description, string $url ): void {
		printf( '<meta name="twitter:title" content="%s">' . "\n", esc_attr( $title ) );

		if ( '' !== $description ) {
			printf( '<meta name="twitter:description" content="%s">' . "\n", esc_attr( $description ) );
		}

		printf( '<meta name="twitter:url" content="%s">' . "\n", esc_url( $url ) );

		$x_handle = $this->get_x_handle();
		if ( '' !== $x_handle ) {
			printf( '<meta name="twitter:site" content="%s">' . "\n", esc_attr( $x_handle ) );
			printf( '<meta name="twitter:creator" content="%s">' . "\n", esc_attr( $x_handle ) );
		}
	}

	/**
	 * Get the Open Graph locale from the active language provider.
	 *
	 * @return string
	 */
	private function get_open_graph_locale(): string {
		$locale = $this->language_provider->get_language_locale( $this->language_provider->get_current_language() );
		if ( '' === $locale ) {
			return '';
		}

		$locale = str_replace( '-', '_', $locale );
		$parts  = array_values( array_filter( explode( '_', $locale ) ) );

		if ( count( $parts ) < 2 ) {
			return '';
		}

		return strtolower( $parts[0] ) . '_' . strtoupper( $parts[1] );
	}

	/**
	 * Get the public organization/site name from SEO settings.
	 *
	 * @return string
	 */
	private function get_public_site_name(): string {
		$name = '';

		if ( \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_name_custom' ) ) {
			$lang = $this->language_provider->get_current_language();
			$name = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_org_name_{$lang}" );
		}

		if ( '' === $name ) {
			$name = get_bloginfo( 'name' );
		}

		return $name;
	}

	/**
	 * Get the public organization/site URL from SEO settings.
	 *
	 * @return string
	 */
	private function get_public_site_url(): string {
		$url = '';

		if ( \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_url_custom' ) ) {
			$lang = $this->language_provider->get_current_language();
			$url  = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_org_url_{$lang}" );
		}

		if ( '' === $url ) {
			$url = home_url( '/' );
		}

		return $url;
	}

	/**
	 * Get the public organization logo URL from SEO settings.
	 *
	 * @return string
	 */
	private function get_public_logo_url(): string {
		$logo_id = 0;

		if ( \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_schema_org_logo_custom' ) ) {
			$logo_id = \PressWOW\SEO\Options\Settings_Repository::shared()->int( 'pwseo_schema_org_logo' );
		}

		if ( $logo_id <= 0 ) {
			$logo_id = (int) get_theme_mod( 'custom_logo', 0 );
		}

		if ( $logo_id <= 0 ) {
			return '';
		}

		$logo_url = wp_get_attachment_url( $logo_id );

		return is_string( $logo_url ) ? $logo_url : '';
	}

	/**
	 * Get the configured X handle from social profiles.
	 *
	 * @return string
	 */
	private function get_x_handle(): string {
		$profiles = Social_Profiles_Feature::get_profiles();
		$x_url    = $profiles['x'] ?? '';

		if ( '' === $x_url ) {
			return '';
		}

		$host = wp_parse_url( $x_url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return '';
		}

		$host = strtolower( $host );
		if ( ! str_ends_with( $host, 'x.com' ) && ! str_ends_with( $host, 'twitter.com' ) ) {
			return '';
		}

		$path = wp_parse_url( $x_url, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			return '';
		}

		$segments = array_values( array_filter( explode( '/', trim( $path, '/' ) ) ) );
		if ( empty( $segments ) ) {
			return '';
		}

		$handle = ltrim( $segments[0], '@' );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_]{1,15}$/', $handle ) ) {
			return '';
		}

		return '@' . $handle;
	}

	/**
	 * Get a schema-backed author URL for Open Graph output.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function get_open_graph_author_url( int $post_id ): string {
		if ( null === $this->schema_post ) {
			return '';
		}

		$author = $this->schema_post->get_open_graph_author( $post_id );
		if ( ! is_array( $author ) ) {
			return '';
		}

		$url = $author['url'] ?? '';

		return is_string( $url ) ? $url : '';
	}

	/**
	 * Get oEmbed author field overrides from resolved schema author settings.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, string>
	 */
	private function get_oembed_author_overrides( int $post_id ): array {
		if ( null === $this->schema_post ) {
			return array();
		}

		$resolved_author = $this->schema_post->get_resolved_author( $post_id );
		$author          = $resolved_author['author'] ?? null;
		if ( ! is_array( $author ) ) {
			return array();
		}

		if ( 'website' === $resolved_author['source'] ) {
			return array(
				'author_name' => $this->get_public_site_name(),
				'author_url'  => $this->get_public_site_url(),
			);
		}

		$name = $author['name'] ?? '';
		if ( ! is_string( $name ) || '' === $name ) {
			return array();
		}

		$overrides = array(
			'author_name' => $name,
		);
		$url       = $author['url'] ?? '';
		if ( is_string( $url ) && '' !== $url ) {
			$overrides['author_url'] = $url;
		}

		return $overrides;
	}

	/**
	 * Filter oEmbed response data to use the resolved SEO title and author.
	 *
	 * @param mixed $data   Response data.
	 * @param mixed $post   The post object.
	 * @param mixed $width  Requested embed width.
	 * @param mixed $height Requested embed height.
	 * @return array<string, mixed> Modified response data.
	 */
	public function filter_oembed_response( mixed $data, mixed $post, mixed $width = 0, mixed $height = 0 ): array {
		unset( $width, $height );

		$data = is_array( $data ) ? $data : array();
		if ( ! $post instanceof \WP_Post ) {
			return $data;
		}
		if ( null !== $this->title_resolver ) {
			$title = $this->title_resolver->resolve( $post->ID, 'social' );
			if ( '' !== $title ) {
				$data['title'] = $title;
			}
		}

		$author_overrides = $this->get_oembed_author_overrides( $post->ID );
		if ( array() !== $author_overrides ) {
			$data = array_merge( $data, $author_overrides );
		}

		$data['type'] = 'link';
		unset( $data['html'], $data['width'], $data['height'] );

		return $data;
	}

	/**
	 * Get resolved author name for meta tag output.
	 *
	 * Returns the author name resolved through the schema-post feature's
	 * author resolution chain for singular requests, or a site-level name
	 * (website/custom only) for non-singular requests.
	 *
	 * @return string Author name or empty string if unavailable.
	 */
	private function get_resolved_author_name(): string {
		// Singular requests: use schema-post's author resolution.
		if ( is_singular() ) {
			if ( null === $this->schema_post ) {
				return '';
			}

			$post_id = get_queried_object_id();
			if ( ! $post_id ) {
				return '';
			}

			$resolved_author = $this->schema_post->get_resolved_author( $post_id );
			$author          = $resolved_author['author'] ?? null;
			if ( ! is_array( $author ) ) {
				return '';
			}

			$name = $author['name'] ?? '';

			return is_string( $name ) ? $name : '';
		}

		// Non-singular frontend: resolve site-level name only.
		// Check if global custom author name is set.
		$custom_name = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_schema_author_custom_name' );
		if ( '' !== $custom_name ) {
			return $custom_name;
		}

		// Fall back to website/organization name.
		return $this->get_public_site_name();
	}

	// -------------------------------------------------------------------------
	// Save Post
	// -------------------------------------------------------------------------

	/**
	 * Handle post save — connector sync.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Post object.
	 * @return void
	 */
	public function handle_save_post( mixed $post_id, mixed $post ): void {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $post_id <= 0 || ! $post instanceof \WP_Post || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( ! in_array( $post->post_type, $this->get_public_post_types(), true ) ) {
			return;
		}

		// Push to Jetpack connector.
		$data = array();
		foreach ( self::META_KEYS as $key ) {
			$data[ $key ] = get_post_meta( $post_id, $key, true );
		}

		if ( $this->jetpack_connector->is_active() ) {
			$this->jetpack_connector->write_meta( $post_id, $data );
		}
	}

	// -------------------------------------------------------------------------
	// Connector Import
	// -------------------------------------------------------------------------

	/**
	 * Import data from connectors when editing a post for the first time.
	 *
	 * Runs on load-post.php (admin page load for both classic and Gutenberg).
	 *
	 * @return void
	 */
	public function maybe_import_connector_data(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$raw_post_id = $_GET['post'] ?? null;
		$post_id     = is_scalar( $raw_post_id ) ? absint( wp_unslash( (string) $raw_post_id ) ) : 0;

		if ( 0 === $post_id ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// If we already have any data, skip import.
		$title    = get_post_meta( $post_id, '_pwseo_title', true );
		$desc     = get_post_meta( $post_id, '_pwseo_description', true );
		$noindex  = metadata_exists( 'post', $post_id, '_pwseo_noindex' );
		$nofollow = metadata_exists( 'post', $post_id, '_pwseo_nofollow' );

		if ( '' !== $title || '' !== $desc || $noindex || $nofollow ) {
			return;
		}

		if ( ! $this->jetpack_connector->is_active() ) {
			return;
		}

		$data     = $this->jetpack_connector->read_meta( $post_id );
		$filtered = array_filter(
			$data,
			fn( $v ) => '' !== $v && false !== $v
		);

		foreach ( $filtered as $key => $val ) {
			update_post_meta(
				$post_id,
				$key,
				is_string( $val ) || is_array( $val ) ? wp_slash( $val ) : $val
			);
		}
	}

	// -------------------------------------------------------------------------
	// Gutenberg Sidebar
	// -------------------------------------------------------------------------

	/**
	 * Get audiences for sidebar consumption.
	 *
	 * Reads the saved pwseo_audiences option and returns lightweight items
	 * with only `id` and `name`, filtering out invalid entries.
	 *
	 * @return array<int, array{id: string, name: string}>
	 */
	public function get_sidebar_audiences(): array {
		$raw   = \PressWOW\SEO\Options\Settings_Repository::shared()->array( 'pwseo_audiences' );
		$items = array();
		foreach ( $raw as $id => $audience ) {
			if ( ! is_string( $id ) || '' === $id ) {
				continue;
			}
			if ( ! is_array( $audience ) ) {
				continue;
			}
			$name = is_string( $audience['name'] ?? null ) ? sanitize_text_field( $audience['name'] ) : '';
			if ( '' === $name ) {
				continue;
			}
			$items[] = array(
				'id'   => $id,
				'name' => $name,
			);
		}

		return $items;
	}

	/**
	 * Sanitize audience assignment values saved to post meta.
	 *
	 * Accepts arrays only, sanitizes each scalar ID, drops empties,
	 * filters to known audience IDs, dedupes, and returns array values.
	 *
	 * @param mixed $value Raw value from REST / meta save.
	 * @return array<int, string>
	 */
	public function sanitize_audience_assignments( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$valid_ids = array_column( $this->get_sidebar_audiences(), 'id' );

		$sanitized = array();
		foreach ( $value as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$id = sanitize_text_field( (string) $item );
			if ( '' === $id ) {
				continue;
			}
			if ( ! in_array( $id, $valid_ids, true ) ) {
				continue;
			}
			$sanitized[] = $id;
		}

		return array_values( array_unique( $sanitized ) );
	}

	/**
	 * Get audience options for Bulk Editor multi-select fields.
	 *
	 * @return array<string, string>
	 */
	private function get_bulk_audience_options(): array {
		$options = array();

		foreach ( $this->get_sidebar_audiences() as $audience ) {
			$options[ $audience['id'] ] = $audience['name'];
		}

		return $options;
	}

	/**
	 * Get awareness options for Bulk Editor multi-select fields.
	 *
	 * @return array<string, string>
	 */
	private function get_bulk_audience_awareness_options(): array {
		return array(
			'problem-unaware' => __( 'Problem unaware', 'presswow-seo' ),
			'problem-aware'   => __( 'Problem aware', 'presswow-seo' ),
			'solution-aware'  => __( 'Solution aware', 'presswow-seo' ),
			'product-aware'   => __( 'Product aware', 'presswow-seo' ),
		);
	}

	/**
	 * Validate audience IDs submitted through the Bulk Editor.
	 *
	 * @param mixed $value Raw submitted value.
	 * @return true|\WP_Error
	 */
	private function validate_bulk_audience_values( mixed $value ): true|\WP_Error {
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'invalid_bulk_audience_payload', __( 'Audience selection must be submitted as an array.', 'presswow-seo' ) );
		}

		$allowed = array_keys( $this->get_bulk_audience_options() );

		foreach ( $value as $item ) {
			if ( ! is_scalar( $item ) && null !== $item ) {
				return new \WP_Error( 'invalid_bulk_audience_value', __( 'Audience selection contains an invalid value.', 'presswow-seo' ) );
			}

			$normalized = sanitize_text_field( (string) $item );

			if ( '' === $normalized || ! in_array( $normalized, $allowed, true ) ) {
				return new \WP_Error( 'unknown_bulk_audience_value', __( 'Audience selection contains an unknown audience.', 'presswow-seo' ) );
			}
		}

		return true;
	}

	/**
	 * Validate awareness levels submitted through the Bulk Editor.
	 *
	 * @param mixed $value Raw submitted value.
	 * @return true|\WP_Error
	 */
	private function validate_bulk_awareness_values( mixed $value ): true|\WP_Error {
		if ( ! is_array( $value ) ) {
			return new \WP_Error( 'invalid_bulk_awareness_payload', __( 'Audience awareness must be submitted as an array.', 'presswow-seo' ) );
		}

		$allowed = array_keys( $this->get_bulk_audience_awareness_options() );

		foreach ( $value as $item ) {
			if ( ! is_scalar( $item ) && null !== $item ) {
				return new \WP_Error( 'invalid_bulk_awareness_value', __( 'Audience awareness contains an invalid value.', 'presswow-seo' ) );
			}

			$normalized = sanitize_text_field( (string) $item );

			if ( '' === $normalized || ! in_array( $normalized, $allowed, true ) ) {
				return new \WP_Error( 'unknown_bulk_awareness_value', __( 'Audience awareness contains an unknown level.', 'presswow-seo' ) );
			}
		}

		return true;
	}

	/**
	 * Enqueue the Gutenberg sidebar script.
	 *
	 * @return void
	 */
	public function enqueue_sidebar(): void {
		$asset_file = PWSEO_PATH . 'build/seo-sidebar/index.asset.php';

		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;

		// Add pwai-gutenberg as optional dependency when available.
		$dependencies = $asset['dependencies'];
		if ( wp_script_is( 'pwai-gutenberg', 'registered' ) || wp_script_is( 'pwai-gutenberg', 'enqueued' ) ) {
			$dependencies[] = 'pwai-gutenberg';
		}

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

		// Pass title suffix length for the character counter + AI prompts.
		$sep_key   = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_title_separator', Title_Resolver::DEFAULTS['pwseo_title_separator'] );
		$separator = 'custom' === $sep_key
		? \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_title_separator_custom', '|' )
		: ( Title_Resolver::SEPARATOR_PRESETS[ $sep_key ] ?? '|' );
		$site_name = $this->get_public_site_name();
		$suffix    = ' ' . $separator . ' ' . $site_name;

		$config = array(
			'titleSuffixLength' => mb_strlen( $suffix ),
			'titleSuffix'       => $suffix,
		);

		// Include AI template paths when presswow-ai provides the Gutenberg component.
		if ( wp_script_is( 'pwai-gutenberg', 'registered' ) || wp_script_is( 'pwai-gutenberg', 'enqueued' ) ) {
			$config['aiTemplatePaths'] = array(
				'title'       => '/plugins/presswow-seo/prompt-templates/field-seo-title',
				'keywords'    => '/plugins/presswow-seo/prompt-templates/field-seo-keywords',
				'description' => '/plugins/presswow-seo/prompt-templates/field-seo-description',
			);
		}

		$config['audiences']            = $this->get_sidebar_audiences();
		$config['audiencesSettingsUrl'] = admin_url( 'options-general.php?page=pwseo-audiences' );

		wp_add_inline_script(
			'pwseo-seo-sidebar',
			'var pwseoSeoMeta = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE ) . ';',
			'before'
		);
	}

	// -------------------------------------------------------------------------
	// Bulk Editor Integration
	// -------------------------------------------------------------------------

	/**
	 * Get bulk editor character recommendations for the SEO title field.
	 *
	 * @return array<string, mixed>
	 */
	private function get_bulk_title_character_recommendations(): array {
		return array(
			'optimal' => array(
				'label' => '50-60',
			),
			'buckets' => array(
				'red'    => array(
					array(
						'operator' => 'lte',
						'value'    => 0,
					),
					array(
						'operator' => 'gt',
						'value'    => 60,
					),
				),
				'yellow' => array(
					array(
						'operator' => 'between',
						'min'      => 1,
						'max'      => 49,
					),
				),
				'green'  => array(
					array(
						'operator' => 'between',
						'min'      => 50,
						'max'      => 60,
					),
				),
			),
		);
	}

	/**
	 * Get bulk editor character recommendations for the SEO description field.
	 *
	 * @return array<string, mixed>
	 */
	private function get_bulk_description_character_recommendations(): array {
		return array(
			'optimal' => array(
				'label' => '120-160',
			),
			'buckets' => array(
				'red'    => array(
					array(
						'operator' => 'lte',
						'value'    => 0,
					),
					array(
						'operator' => 'gt',
						'value'    => 160,
					),
				),
				'yellow' => array(
					array(
						'operator' => 'between',
						'min'      => 1,
						'max'      => 119,
					),
				),
				'green'  => array(
					array(
						'operator' => 'between',
						'min'      => 120,
						'max'      => 160,
					),
				),
			),
		);
	}

	/**
	 * Register SEO fields with the PressWOW Bulk Editor.
	 *
	 * @param mixed $fields   Existing field definitions.
	 * @param mixed $post_type Current post type.
	 * @return array<int, array<string, mixed>>
	 */
	public function register_bulk_fields( mixed $fields, mixed $post_type ): array {
		$fields = is_array( $fields ) ? $fields : array();
		if ( ! is_string( $post_type ) || ! in_array( $post_type, $this->get_public_post_types(), true ) ) {
			return $fields;
		}

		$fields[] = array(
			'name'                      => __( 'SEO Title', 'presswow-seo' ),
			'key'                       => '_pwseo_title',
			'type'                      => 'text',
			'field_type'                => 'meta',
			'default'                   => true,
			'ai'                        => true,
			'character_recommendations' => $this->get_bulk_title_character_recommendations(),
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Bulk editor validators share a common callback signature.
			'validate'                  => fn( mixed $value, int $post_id, array $field_def ): true =>
				$this->validate_and_sync_connector( '_pwseo_title', $value, $post_id ),
		);

		$fields[] = array(
			'name'       => __( 'SEO Keywords', 'presswow-seo' ),
			'key'        => '_pwseo_keywords',
			'type'       => 'textarea',
			'field_type' => 'meta',
			'default'    => true,
			'ai'         => true,
		);

		$fields[] = array(
			'name'                      => __( 'SEO Description', 'presswow-seo' ),
			'key'                       => '_pwseo_description',
			'type'                      => 'textarea',
			'field_type'                => 'meta',
			'default'                   => true,
			'ai'                        => true,
			'character_recommendations' => $this->get_bulk_description_character_recommendations(),
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Bulk editor validators share a common callback signature.
			'validate'                  => fn( mixed $value, int $post_id, array $field_def ): true =>
				$this->validate_and_sync_connector( '_pwseo_description', $value, $post_id ),
		);

		$fields[] = array(
			'name'        => __( 'Audience selection', 'presswow-seo' ),
			'key'         => '_pwseo_audiences',
			'type'        => 'multi_select',
			'field_type'  => 'meta',
			'options'     => $this->get_bulk_audience_options(),
			'operations'  => array( 'set', 'add', 'remove' ),
			'empty_label' => __( 'No audiences', 'presswow-seo' ),
			'default'     => true,
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Bulk editor validators share a common callback signature.
			'validate'    => fn( mixed $value, int $post_id, array $field_def ): true|\WP_Error => $this->validate_bulk_audience_values( $value ),
		);

		$fields[] = array(
			'name'        => __( 'Audience awareness', 'presswow-seo' ),
			'key'         => '_pwseo_audience_awareness',
			'type'        => 'multi_select',
			'field_type'  => 'meta',
			'options'     => $this->get_bulk_audience_awareness_options(),
			'operations'  => array( 'set', 'add', 'remove' ),
			'empty_label' => __( 'No awareness levels', 'presswow-seo' ),
			'default'     => true,
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Bulk editor validators share a common callback signature.
			'validate'    => fn( mixed $value, int $post_id, array $field_def ): true|\WP_Error => $this->validate_bulk_awareness_values( $value ),
		);

		$fields[] = array(
			'name'       => __( 'SEO Noindex', 'presswow-seo' ),
			'key'        => '_pwseo_noindex',
			'type'       => 'checkbox',
			'field_type' => 'meta',
			'default'    => false,
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Bulk editor validators share a common callback signature.
			'validate'   => fn( mixed $value, int $post_id, array $field_def ): true =>
				$this->validate_and_sync_connector( '_pwseo_noindex', $value, $post_id ),
		);

		$fields[] = array(
			'name'       => __( 'SEO Nofollow', 'presswow-seo' ),
			'key'        => '_pwseo_nofollow',
			'type'       => 'checkbox',
			'field_type' => 'meta',
			'default'    => false,
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Bulk editor validators share a common callback signature.
			'validate'   => fn( mixed $value, int $post_id, array $field_def ): true =>
				$this->validate_and_sync_connector( '_pwseo_nofollow', $value, $post_id ),
		);

		return $fields;
	}

	/**
	 * Validate a bulk editor value and sync to connectors.
	 *
	 * The bulk editor REST endpoint does not fire save_post, so the normal
	 * connector push in handle_save_post() is skipped. This callback keeps
	 * Jetpack (and future connectors) in sync during bulk edits.
	 *
	 * @param string $meta_key Meta key being saved.
	 * @param mixed  $value    New value.
	 * @param int    $post_id  Post ID.
	 * @return true
	 */
	private function validate_and_sync_connector( string $meta_key, mixed $value, int $post_id ): true {
		if ( $this->jetpack_connector->is_active() ) {
			$this->jetpack_connector->write_meta( $post_id, array( $meta_key => $value ) );
		}

		return true;
	}

	// -------------------------------------------------------------------------
	// Settings (Default Robots)
	// -------------------------------------------------------------------------

	/**
	 * Render the settings form content.
	 *
	 * @return void
	 */
	public function render_settings(): void {
		$global_noindex  = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_robots_global_noindex' );
		$global_nofollow = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_robots_global_nofollow' );
		$post_types      = get_post_types( array( 'public' => true ), 'objects' );

		?>
		<div class="pwseo-section-heading">
		<?php esc_html_e( 'Search Engine Defaults', 'presswow-seo' ); ?>
		</div>

		<!-- Global defaults -->
		<div class="pwseo-field">
			<span class="pwseo-field__label"><?php esc_html_e( 'Global Defaults', 'presswow-seo' ); ?></span>

			<div class="pwseo-field__checkbox-group">
				<label>
					<input
						type="checkbox"
						name="pwseo_robots_global_noindex"
						value="1"
		<?php checked( $global_noindex ); ?>
					>
		<?php esc_html_e( 'Hide all content from search engines by default', 'presswow-seo' ); ?>
				</label>
			</div>

			<div class="pwseo-field__checkbox-group">
				<label>
					<input
						type="checkbox"
						name="pwseo_robots_global_nofollow"
						value="1"
		<?php checked( $global_nofollow ); ?>
					>
		<?php esc_html_e( 'Tell search engines not to follow links by default', 'presswow-seo' ); ?>
				</label>
			</div>
		</div>

		<!-- Per post type overrides -->
		<div class="pwseo-field">
			<span class="pwseo-field__label"><?php esc_html_e( 'Exceptions by Content Type', 'presswow-seo' ); ?></span>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Set different rules for specific content types.', 'presswow-seo' ); ?>
			</p>
			<table class="pwseo-robots-overrides">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Post Type', 'presswow-seo' ); ?></th>
						<th><?php esc_html_e( 'Index', 'presswow-seo' ); ?></th>
						<th><?php esc_html_e( 'Follow', 'presswow-seo' ); ?></th>
					</tr>
				</thead>
				<tbody>
		<?php
		foreach ( $post_types as $pt ) :
			if ( 'attachment' === $pt->name ) {
				continue;
			}
			$index_val  = \PressWOW\SEO\Options\Settings_Repository::shared()->get( "pwseo_robots_{$pt->name}_index", 'global' );
			$follow_val = \PressWOW\SEO\Options\Settings_Repository::shared()->get( "pwseo_robots_{$pt->name}_follow", 'global' );
			?>
						<tr>
							<td><?php echo esc_html( $pt->labels->singular_name ); ?></td>
							<td>
								<select name="pwseo_robots_<?php echo esc_attr( $pt->name ); ?>_index">
									<option value="global" <?php selected( $index_val, 'global' ); ?>>
			<?php esc_html_e( 'Use default', 'presswow-seo' ); ?>
									</option>
									<option value="index" <?php selected( $index_val, 'index' ); ?>>
			<?php esc_html_e( 'Show in search', 'presswow-seo' ); ?>
									</option>
									<option value="noindex" <?php selected( $index_val, 'noindex' ); ?>>
			<?php esc_html_e( 'Hide from search', 'presswow-seo' ); ?>
									</option>
								</select>
							</td>
							<td>
								<select name="pwseo_robots_<?php echo esc_attr( $pt->name ); ?>_follow">
									<option value="global" <?php selected( $follow_val, 'global' ); ?>>
			<?php esc_html_e( 'Use default', 'presswow-seo' ); ?>
									</option>
									<option value="follow" <?php selected( $follow_val, 'follow' ); ?>>
			<?php esc_html_e( 'Follow links', 'presswow-seo' ); ?>
									</option>
									<option value="nofollow" <?php selected( $follow_val, 'nofollow' ); ?>>
			<?php esc_html_e( 'Don\'t follow links', 'presswow-seo' ); ?>
									</option>
								</select>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Save settings.
	 *
	 * @param array<string, mixed> $post_data POST data.
	 * @return void
	 */
	public function save_settings( array $post_data ): void {
		// Global defaults.
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_robots_global_noindex', ! empty( $post_data['pwseo_robots_global_noindex'] ) );
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_robots_global_nofollow', ! empty( $post_data['pwseo_robots_global_nofollow'] ) );

		// Per post type overrides.
		$valid_index  = array( 'global', 'index', 'noindex' );
		$valid_follow = array( 'global', 'follow', 'nofollow' );
		$post_types   = get_post_types( array( 'public' => true ), 'names' );

		foreach ( $post_types as $pt ) {
			if ( 'attachment' === $pt ) {
				continue;
			}

			$index_key  = "pwseo_robots_{$pt}_index";
			$follow_key = "pwseo_robots_{$pt}_follow";

			$index_val  = is_string( $post_data[ $index_key ] ?? null ) ? sanitize_text_field( $post_data[ $index_key ] ) : 'global';
			$follow_val = is_string( $post_data[ $follow_key ] ?? null ) ? sanitize_text_field( $post_data[ $follow_key ] ) : 'global';

			if ( in_array( $index_val, $valid_index, true ) ) {
				\PressWOW\SEO\Options\Settings_Repository::shared()->update( $index_key, $index_val );
			}

			if ( in_array( $follow_val, $valid_follow, true ) ) {
				\PressWOW\SEO\Options\Settings_Repository::shared()->update( $follow_key, $follow_val );
			}
		}
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Get public post type names (excluding attachment).
	 *
	 * @return array<int, string>
	 */
	private function get_public_post_types(): array {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );

		return array_values( $types );
	}
}
