<?php
/**
 * Sitemap feature.
 *
 * Configures the WordPress core XML sitemap: controls which post types
 * are included, excludes noindex posts, and provides settings for
 * image, news, and video sitemaps.
 *
 * @package PressWOW\SEO\Features\Sitemap
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\Sitemap;

use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Features\Settings_UI;
use PressWOW\SEO\Options\Settings_Repository;
use PressWOW\SEO\Services\Indexability_Policy;
use PressWOW\SEO\Services\Sitemap_Image;
use PressWOW\SEO\Services\Sitemap_News;
use PressWOW\SEO\Services\Sitemap_Renderer;

/**
 * Sitemap feature implementation.
 */
class Feature implements Feature_Interface, Settings_Feature_Interface {

	private ?Sitemap_Image $sitemap_image = null;

	private ?Indexability_Policy $indexability_policy = null;

	private ?bool $images_enabled = null;

	public function set_indexability_policy( Indexability_Policy $policy ): void {
		$this->indexability_policy = $policy;
	}

	public function set_sitemap_image( Sitemap_Image $service ): void {
		$this->sitemap_image = $service;
	}

	public function get_name(): string {
		return __( 'XML Sitemaps', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Help search engines discover your content by managing XML sitemaps.', 'presswow-seo' );
	}

	public function register_hooks(): void {
		add_filter( 'wp_sitemaps_post_types', array( $this, 'filter_sitemap_post_types' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'exclude_noindex_posts' ), 10, 2 );
		add_action( 'wp_sitemaps_init', array( $this, 'replace_renderer' ) );
		add_filter( 'wp_sitemaps_posts_entry', array( $this, 'add_images_to_entry' ), 10, 3 );

		foreach ( array( 'add_option_pwseo_sitemap_images', 'update_option_pwseo_sitemap_images', 'delete_option_pwseo_sitemap_images', 'switch_blog' ) as $hook ) {
			add_action( $hook, array( $this, 'reset_images_cache' ), 10, 0 );
		}
	}

	public function reset_images_cache(): void {
		$this->images_enabled = null;
	}

	/**
	 * Remove excluded post types from the core XML sitemap.
	 *
	 * @param mixed $post_types Registered post types.
	 * @return array<string, \WP_Post_Type>
	 */
	public function filter_sitemap_post_types( mixed $post_types ): array {
		$post_types = is_array( $post_types ) ? $post_types : array();
		foreach ( Settings_Repository::shared()->array( 'pwseo_sitemap_excluded_types' ) as $type ) {
			if ( is_string( $type ) ) {
				unset( $post_types[ $type ] );
			}
		}

		return $post_types;
	}

	/**
	 * Exclude noindex posts and prime post meta cache when sitemap images are enabled.
	 *
	 * @param mixed $args      WP_Query arguments.
	 * @param mixed $post_type Post type being queried.
	 * @return array<string, mixed>
	 */
	public function exclude_noindex_posts( mixed $args, mixed $post_type ): array {
		if ( null === $this->indexability_policy ) {
			throw new \LogicException( 'Indexability policy must be injected before Sitemap is used.' );
		}

		$args = is_array( $args ) ? $args : array();
		if ( ! is_string( $post_type ) || '' === $post_type ) {
			return $args;
		}

		$meta_query         = is_array( $args['meta_query'] ?? null ) ? $args['meta_query'] : array();
		$meta_query[]       = $this->indexability_policy->get_sitemap_meta_query( $post_type );
		$args['meta_query'] = $meta_query;

		if ( $this->are_images_enabled() ) {
			$args['update_post_meta_cache'] = true;
		}

		return $args;
	}

	public function replace_renderer(): void {
		wp_sitemaps_get_server()->renderer = new Sitemap_Renderer();
	}

	/**
	 * Attach image URLs to a post sitemap entry.
	 *
	 * @param mixed $sitemap_entry The sitemap entry for the post.
	 * @param mixed $post          The post object.
	 * @param mixed $post_type     The post type slug.
	 * @return array<string, mixed>
	 */
	public function add_images_to_entry( mixed $sitemap_entry, mixed $post, mixed $post_type ): array {
		unset( $post_type );

		$sitemap_entry = is_array( $sitemap_entry ) ? $sitemap_entry : array();
		if ( null === $this->sitemap_image || ! $post instanceof \WP_Post || ! $this->are_images_enabled() ) {
			return $sitemap_entry;
		}

		$images = $this->sitemap_image->get_images( $post );
		if ( ! empty( $images ) ) {
			$sitemap_entry['images'] = $images;
		}

		return $sitemap_entry;
	}

	private function are_images_enabled(): bool {
		if ( ! has_action( 'switch_blog', array( $this, 'reset_images_cache' ) ) ) {
			foreach ( array( 'add_option_pwseo_sitemap_images', 'update_option_pwseo_sitemap_images', 'delete_option_pwseo_sitemap_images', 'switch_blog' ) as $hook ) {
				add_action( $hook, array( $this, 'reset_images_cache' ), 10, 0 );
			}
		}

		$this->images_enabled ??= Settings_Repository::shared()->bool( 'pwseo_sitemap_images', true );

		return $this->images_enabled;
	}

	public function render_settings(): void {
		$settings         = Settings_Repository::shared();
		$excluded_types   = $settings->array( 'pwseo_sitemap_excluded_types' );
		$images_enabled   = $settings->bool( 'pwseo_sitemap_images', true );
		$news_name_custom = $settings->bool( 'pwseo_sitemap_news_name_custom' );
		$news_name        = $settings->string( 'pwseo_sitemap_news_name' );
		/** @var array<string, \WP_Post_Type> $post_types */
		$post_types = Settings_UI::public_content_post_types( 'objects' );

		$this->render_post_types_section( $post_types, $excluded_types );
		$this->render_images_section( $images_enabled );
		$this->render_news_section( $post_types, $news_name_custom, $news_name );
		$this->render_video_section();
	}

	/**
	 * @param array<string, \WP_Post_Type> $post_types     Public post types.
	 * @param array<mixed>                 $excluded_types Excluded post type slugs.
	 */
	private function render_post_types_section( array $post_types, array $excluded_types ): void {
		?>
		<div class="pwseo-section-heading"><?php esc_html_e( 'Post Types', 'presswow-seo' ); ?></div>

		<div class="pwseo-field">
			<span class="pwseo-field__label"><?php esc_html_e( 'Include in Sitemap', 'presswow-seo' ); ?></span>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Deselect any content types you want to exclude from the XML sitemap.', 'presswow-seo' ); ?>
			</p>
		<?php foreach ( $post_types as $pt ) : ?>
				<div class="pwseo-field__checkbox-group">
					<label>
						<input
							type="checkbox"
							name="pwseo_sitemap_included_types[]"
							value="<?php echo esc_attr( $pt->name ); ?>"
			<?php checked( ! in_array( $pt->name, $excluded_types, true ) ); ?>
						>
			<?php echo esc_html( $pt->labels->name ); ?>
					</label>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private function render_images_section( bool $images_enabled ): void {
		?>
		<hr class="pwseo-divider">
		<div class="pwseo-section-heading"><?php esc_html_e( 'Images', 'presswow-seo' ); ?></div>

		<div class="pwseo-field">
			<div class="pwseo-field__checkbox-group">
				<label>
					<input type="checkbox" name="pwseo_sitemap_images" value="1" <?php checked( $images_enabled ); ?>>
		<?php esc_html_e( 'Include images in sitemaps', 'presswow-seo' ); ?>
				</label>
			</div>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'When enabled, featured images and in-content images are added to sitemap entries using the image sitemap extension.', 'presswow-seo' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * @param array<string, \WP_Post_Type> $post_types       Public post types.
	 * @param bool                         $news_name_custom Whether a custom name is set.
	 * @param string                       $news_name        Custom publication name.
	 */
	private function render_news_section( array $post_types, bool $news_name_custom, string $news_name ): void {
		$news_post_types = array();
		foreach ( Sitemap_News::get_news_post_types() as $slug ) {
			if ( isset( $post_types[ $slug ] ) ) {
				$news_post_types[] = $post_types[ $slug ]->labels->name;
			}
		}
		?>
		<hr class="pwseo-divider">
		<div class="pwseo-section-heading"><?php esc_html_e( 'News Sitemap', 'presswow-seo' ); ?></div>

		<div class="pwseo-field">
			<label class="pwseo-field__label"><?php esc_html_e( 'Publication Name', 'presswow-seo' ); ?></label>
			<p class="pwseo-wp-default">
		<?php printf( '%s: <strong>%s</strong>', esc_html__( 'Using', 'presswow-seo' ), esc_html( get_bloginfo( 'name' ) ) ); ?>
			</p>
			<div class="pwseo-field__checkbox-group">
				<label>
					<input
						type="checkbox"
						name="pwseo_sitemap_news_name_custom"
						value="1"
		<?php checked( $news_name_custom ); ?>
						class="pwseo-override-toggle"
					>
		<?php esc_html_e( 'Use a custom value instead', 'presswow-seo' ); ?>
				</label>
			</div>
			<div class="pwseo-override-field" <?php echo $news_name_custom ? '' : 'style="display:none;"'; ?>>
				<input
					type="text"
					id="pwseo-sitemap-news-name"
					name="pwseo_sitemap_news_name"
					class="pwseo-field__input regular-text"
					value="<?php echo esc_attr( $news_name ); ?>"
				>
			</div>
		</div>

		<div class="pwseo-field">
			<span class="pwseo-field__label"><?php esc_html_e( 'Included Content Types', 'presswow-seo' ); ?></span>
		<?php if ( ! empty( $news_post_types ) ) : ?>
				<p class="pwseo-field__description">
			<?php
			echo wp_kses(
				sprintf(
							/* translators: %s: Comma-separated list of post type names */
					__( 'The following content types use the NewsArticle schema and will be included in the news sitemap: %s', 'presswow-seo' ),
					'<strong>' . esc_html( implode( ', ', $news_post_types ) ) . '</strong>'
				),
				array( 'strong' => array() )
			);
			?>
				</p>
			<?php else : ?>
				<p class="pwseo-field__description">
				<?php esc_html_e( 'No content types are currently set to NewsArticle. Assign the NewsArticle schema type in the Schema Types section to enable the news sitemap.', 'presswow-seo' ); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	private function render_video_section(): void {
		?>
		<hr class="pwseo-divider">
		<div class="pwseo-section-heading"><?php esc_html_e( 'Video Sitemap', 'presswow-seo' ); ?></div>

		<div class="pwseo-field">
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Posts with Video schema data (configured in the post editor) are automatically included in the video sitemap.', 'presswow-seo' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * @param array<string, mixed> $post_data POST data.
	 */
	public function save_settings( array $post_data ): void {
		$settings = Settings_Repository::shared();
		$included = array_map( 'sanitize_text_field', (array) ( $post_data['pwseo_sitemap_included_types'] ?? array() ) );
		$excluded = array();

		foreach ( Settings_UI::public_content_post_types( 'names' ) as $type ) {
			$type = (string) $type;
			if ( ! in_array( $type, $included, true ) ) {
				$excluded[] = $type;
			}
		}

		$settings->update( 'pwseo_sitemap_excluded_types', $excluded );
		$settings->update( 'pwseo_sitemap_images', ! empty( $post_data['pwseo_sitemap_images'] ) ? '1' : '0' );
		$settings->update( 'pwseo_sitemap_news_name_custom', ! empty( $post_data['pwseo_sitemap_news_name_custom'] ) ? '1' : '0' );

		$news_name = is_string( $post_data['pwseo_sitemap_news_name'] ?? null ) ? sanitize_text_field( $post_data['pwseo_sitemap_news_name'] ) : '';
		$settings->update( 'pwseo_sitemap_news_name', $news_name );
	}
}
