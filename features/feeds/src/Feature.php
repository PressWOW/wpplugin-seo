<?php
/**
 * Feed settings feature.
 *
 * @package PressWOW\SEO
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\Feeds;

use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Options\Settings_Repository;

/**
 * Controls WordPress feed availability and discovery links.
 */
final class Feature implements Feature_Interface, Settings_Feature_Interface {

	/** @var array<string, string> */
	private const DISCOVERY_FILTERS = array(
		'feed_links_show_posts_feed'                   => 'show_posts_feed_link',
		'feed_links_extra_show_post_type_archive_feed' => 'show_post_type_archive_feed_link',
		'feed_links_extra_show_category_feed'          => 'show_category_feed_link',
		'feed_links_extra_show_tag_feed'               => 'show_tag_feed_link',
		'feed_links_extra_show_tax_feed'               => 'show_tax_feed_link',
		'feed_links_extra_show_author_feed'            => 'show_author_feed_link',
		'feed_links_extra_show_search_feed'            => 'show_search_feed_link',
	);

	private Feed_Family_Registry $registry;

	private Feed_Settings $settings;

	private Feed_Request_Classifier $classifier;

	private bool $disabled_feed_request = false;

	private bool $global_comments_suppressed = false;

	public function __construct(
		?Language_Provider_Interface $language_provider = null,
		?Feed_Family_Registry $registry = null,
		?Feed_Settings $settings = null,
		?Feed_Request_Classifier $classifier = null,
	) {
		unset( $language_provider );
		$this->registry   = $registry ?? new Feed_Family_Registry();
		$this->settings   = $settings ?? new Feed_Settings( Settings_Repository::shared() );
		$this->classifier = $classifier ?? new Feed_Request_Classifier();
	}

	public function get_name(): string {
		return __( 'Feeds', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Control which WordPress feeds remain publicly available.', 'presswow-seo' );
	}

	public function register_hooks(): void {
		add_filter( 'pre_handle_404', array( $this, 'maybe_disable_feed' ), 10, 2 );
		add_filter( 'redirect_canonical', array( $this, 'prevent_disabled_feed_redirect' ), 10, 2 );

		add_filter( 'feed_links_show_comments_feed', array( $this, 'show_comments_feed_link' ), PHP_INT_MAX );
		add_filter( 'feed_links_extra_show_post_comments_feed', array( $this, 'show_post_comments_feed_link' ), PHP_INT_MIN );
		add_filter( 'feed_links_extra_show_post_comments_feed', array( $this, 'enforce_post_comments_feed_link' ), PHP_INT_MAX );

		foreach ( self::DISCOVERY_FILTERS as $hook => $callback ) {
			add_filter( $hook, array( $this, $callback ) );
		}
	}

	/**
	 * Replace a disabled feed with a normal WordPress 404 request.
	 */
	public function maybe_disable_feed( mixed $preempt, mixed $wp_query ): mixed {
		if ( ! $wp_query instanceof \WP_Query || ( ! $wp_query->is_feed && ! $this->disabled_feed_request ) || ! $wp_query->is_main_query() ) {
			return $preempt;
		}

		$this->disabled_feed_request = false;

		if ( false !== $preempt || ! $wp_query->is_feed || ! $this->request_is_disabled( $wp_query ) ) {
			return $preempt;
		}

		$wp_query->set_404();
		$wp_query->is_feed         = false;
		$wp_query->is_comment_feed = false;
		$wp_query->set( 'feed', '' );
		$wp_query->set( 'error', '404' );

		$wp = $GLOBALS['wp'] ?? null;
		if ( $wp instanceof \WP ) {
			$wp->query_vars['feed']  = '';
			$wp->query_vars['error'] = '404';
		}

		$this->disabled_feed_request = true;

		return true;
	}

	public function prevent_disabled_feed_redirect( mixed $redirect_url, mixed $requested_url = '' ): mixed {
		unset( $requested_url );

		return $this->disabled_feed_request ? false : $redirect_url;
	}

	public function show_posts_feed_link( mixed $show ): bool {
		return $this->show_family( (bool) $show, 'general' );
	}

	public function show_comments_feed_link( mixed $show ): bool {
		$show                             = (bool) $show;
		$this->global_comments_suppressed = $show && $this->family_is_disabled( 'global_comments' );

		return $show && ! $this->global_comments_suppressed;
	}

	public function show_post_comments_feed_link( mixed $show ): bool {
		if ( $this->family_is_disabled( 'post_comments' ) ) {
			return false;
		}

		return (bool) $show || $this->global_comments_suppressed;
	}

	public function enforce_post_comments_feed_link( mixed $show ): bool {
		return (bool) $show && ! $this->family_is_disabled( 'post_comments' );
	}

	public function show_post_type_archive_feed_link( mixed $show ): bool {
		$show           = (bool) $show;
		$queried_object = get_queried_object();
		$post_type      = $queried_object instanceof \WP_Post_Type ? $queried_object->name : get_query_var( 'post_type' );
		if ( is_array( $post_type ) ) {
			$post_type = reset( $post_type );
		}

		return is_string( $post_type )
		? $this->show_family( $show, Feed_Family_Registry::post_type_identifier( $post_type ) )
		: $show;
	}

	public function show_category_feed_link( mixed $show ): bool {
		return $this->show_family( (bool) $show, Feed_Family_Registry::taxonomy_identifier( 'category' ) );
	}

	public function show_tag_feed_link( mixed $show ): bool {
		return $this->show_family( (bool) $show, Feed_Family_Registry::taxonomy_identifier( 'post_tag' ) );
	}

	public function show_tax_feed_link( mixed $show ): bool {
		$queried_object = get_queried_object();

		return $queried_object instanceof \WP_Term
		? $this->show_family( (bool) $show, Feed_Family_Registry::taxonomy_identifier( $queried_object->taxonomy ) )
		: (bool) $show;
	}

	public function show_author_feed_link( mixed $show ): bool {
		return $this->show_family( (bool) $show, 'author' );
	}

	public function show_search_feed_link( mixed $show ): bool {
		return $this->show_family( (bool) $show, 'search' );
	}

	public function render_settings(): void {
		$families     = $this->registry->get_families();
		$disabled_map = $this->settings->get_disabled_map();

		$this->render_family_group( __( 'General', 'presswow-seo' ), 'general', $families, $disabled_map );
		$this->render_family_group( __( 'Taxonomy Feeds', 'presswow-seo' ), 'taxonomy', $families, $disabled_map );
		$this->render_family_group( __( 'Post Type Feeds', 'presswow-seo' ), 'post_type', $families, $disabled_map );
	}

	public function save_settings( array $post_data ): void {
		$this->settings->save_enabled(
			$this->registry->get_identifiers(),
			$post_data['pwseo_enabled_feed_families'] ?? array()
		);
	}

	private function request_is_disabled( \WP_Query $wp_query ): bool {
		$disabled_map = $this->settings->get_disabled_map();
		if ( array() === $disabled_map ) {
			return false;
		}

		foreach ( $this->classifier->classify( $this->request_context( $wp_query ) ) as $identifier ) {
			if ( isset( $disabled_map[ $identifier ] ) && $this->registry->has( $identifier ) ) {
				return true;
			}
		}

		return false;
	}

	private function request_context( \WP_Query $wp_query ): Feed_Request_Context {
		$queried_object = $wp_query->get_queried_object();
		$taxonomy       = ( ( $wp_query->is_category || $wp_query->is_tag || $wp_query->is_tax ) && $queried_object instanceof \WP_Term )
		? $queried_object->taxonomy
		: null;

		$post_type = null;
		if ( $wp_query->is_post_type_archive ) {
			if ( $queried_object instanceof \WP_Post_Type ) {
				$post_type = $queried_object->name;
			} else {
				$query_post_type = $wp_query->get( 'post_type' );
				if ( is_string( $query_post_type ) && '' !== $query_post_type ) {
					$post_type = $query_post_type;
				}
			}
		}

		return new Feed_Request_Context(
			is_feed: $wp_query->is_feed,
			is_comment_feed: $wp_query->is_comment_feed,
			is_singular: $wp_query->is_singular,
			is_legacy_comments: $this->is_legacy_comments_request( $wp_query ),
			taxonomy: $taxonomy,
			post_type: $post_type,
			is_author: $wp_query->is_author,
			is_search: $wp_query->is_search,
			is_date: $wp_query->is_date
		);
	}

	private function is_legacy_comments_request( \WP_Query $wp_query ): bool {
		if ( 'old' !== $wp_query->get( 'feed' ) ) {
			return false;
		}

		$request_uri = is_string( $_SERVER['REQUEST_URI'] ?? null ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path        = wp_parse_url( $request_uri, PHP_URL_PATH );

		return is_string( $path ) && 'wp-commentsrss2.php' === basename( $path );
	}

	private function show_family( bool $show, string $identifier ): bool {
		return $show && ! $this->family_is_disabled( $identifier );
	}

	private function family_is_disabled( string $identifier ): bool {
		return $this->settings->is_disabled( $identifier ) && $this->registry->has( $identifier );
	}

	/**
	 * @param array<int, array{id: string, label: string, group: string}> $families     Available feed families.
	 * @param array<string, true>                                         $disabled_map Disabled family lookup map.
	 */
	private function render_family_group( string $heading, string $group, array $families, array $disabled_map ): void {
		?>
		<fieldset class="pwseo-feed-family-group">
			<legend class="pwseo-section-heading"><?php echo esc_html( $heading ); ?></legend>
		<?php foreach ( $families as $family ) : ?>
			<?php if ( $group !== $family['group'] ) : ?>
				<?php continue; ?>
				<?php endif; ?>
			<?php $input_id = 'pwseo-enabled-feed-family-' . $family['id']; ?>
				<div class="pwseo-field__checkbox-group">
					<input
						id="<?php echo esc_attr( $input_id ); ?>"
						type="checkbox"
						name="pwseo_enabled_feed_families[]"
						value="<?php echo esc_attr( $family['id'] ); ?>"
			<?php checked( ! isset( $disabled_map[ $family['id'] ] ) ); ?>
					>
					<label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $family['label'] ); ?></label>
				</div>
			<?php endforeach; ?>
		</fieldset>
		<?php
	}
}
