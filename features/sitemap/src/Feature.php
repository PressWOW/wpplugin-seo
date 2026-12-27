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
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Services\Sitemap_Image;
use PressWOW\SEO\Services\Indexability_Policy;
use PressWOW\SEO\Services\Sitemap_News;
use PressWOW\SEO\Services\Sitemap_Renderer;
use PressWOW\SEO\Services\Sitemap_Video;

/**
 * Sitemap feature implementation.
 */
class Feature implements Feature_Interface, Settings_Feature_Interface {

	/**
	 * Image extraction service for sitemap image extensions.
	 *
	 * @var Sitemap_Image|null
	 */
	private ?Sitemap_Image $sitemap_image = null;

	/** @var Indexability_Policy|null */
	private ?Indexability_Policy $indexability_policy = null;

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
	 * Set the Sitemap_Image service for image extraction.
	 *
	 * @param Sitemap_Image $service Image extraction service.
	 * @return void
	 */
	public function set_sitemap_image( Sitemap_Image $service ): void {
		$this->sitemap_image = $service;
	}

	/**
	 * Set the Sitemap_News service for the news sitemap endpoint.
	 *
	 * @param Sitemap_News $service News sitemap service.
	 * @return void
	 */
	public function set_sitemap_news( Sitemap_News $service ): void {
	}

	/**
	 * Set the Sitemap_Video service for the video sitemap endpoint.
	 *
	 * @param Sitemap_Video $service Video sitemap service.
	 * @return void
	 */
	public function set_sitemap_video( Sitemap_Video $service ): void {
	}

	/**
	 * Get feature name.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return __( 'XML Sitemaps', 'presswow-seo' );
	}

	/**
	 * Get a beginner-friendly description for the settings page.
	 *
	 * @return string
	 */
	public function get_description(): string {
		return __( 'Help search engines discover your content by managing XML sitemaps.', 'presswow-seo' );
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_filter( 'wp_sitemaps_post_types', array( $this, 'filter_sitemap_post_types' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'exclude_noindex_posts' ), 10, 2 );

		// Replace renderer with image-aware version.
		add_action( 'wp_sitemaps_init', array( $this, 'replace_renderer' ) );

		// Attach images to post sitemap entries.
		add_filter( 'wp_sitemaps_posts_entry', array( $this, 'add_images_to_entry' ), 10, 3 );
	}

	// -------------------------------------------------------------------------
	// Sitemap Filters
	// -------------------------------------------------------------------------

	/**
	 * Remove excluded post types from the core XML sitemap.
	 *
	 * @param mixed $post_types Registered post types.
	 * @return array<string, \WP_Post_Type> Filtered post types.
	 */
	public function filter_sitemap_post_types( mixed $post_types ): array {
		$post_types = is_array( $post_types ) ? $post_types : array();
		$excluded   = \PressWOW\SEO\Options\Settings_Repository::shared()->array( 'pwseo_sitemap_excluded_types' );

		foreach ( $excluded as $type ) {
			if ( is_string( $type ) ) {
				unset( $post_types[ $type ] );
			}
		}

		return $post_types;
	}

	/**
	 * Exclude posts marked as noindex from the sitemap.
	 *
	 * @param mixed $args      WP_Query arguments.
	 * @param mixed $post_type Post type being queried.
	 * @return array<string, mixed> Modified query arguments.
	 */
	public function exclude_noindex_posts( mixed $args, mixed $post_type ): array {
		if ( null === $this->indexability_policy ) {
			throw new \LogicException( 'Indexability policy must be injected before Sitemap is used.' );
		}

		$args = is_array( $args ) ? $args : array();
		if ( ! is_string( $post_type ) || '' === $post_type ) {
			return $args;
		}

		$meta_query   = is_array( $args['meta_query'] ?? null ) ? $args['meta_query'] : array();
		$meta_query[] = $this->indexability_policy->get_sitemap_meta_query( $post_type );

		$args['meta_query'] = $meta_query;

		return $args;
	}

	// -------------------------------------------------------------------------
	// Renderer
	// -------------------------------------------------------------------------

	/**
	 * Replace the core sitemap renderer with our image-aware version.
	 *
	 * @return void
	 */
	public function replace_renderer(): void {
		$sitemaps = wp_sitemaps_get_server();

		$sitemaps->renderer = new Sitemap_Renderer();
	}

	/**
	 * Attach image URLs to a post sitemap entry.
	 *
	 * @param mixed $sitemap_entry The sitemap entry for the post.
	 * @param mixed $post          The post object.
	 * @param mixed $post_type     The post type slug.
	 * @return array<string, mixed> Modified sitemap entry with optional 'images' key.
	 */
	public function add_images_to_entry( mixed $sitemap_entry, mixed $post, mixed $post_type ): array {
		unset( $post_type );

		$sitemap_entry = is_array( $sitemap_entry ) ? $sitemap_entry : array();
		if ( null === $this->sitemap_image || ! $post instanceof \WP_Post ) {
			return $sitemap_entry;
		}

		if ( ! \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_sitemap_images', true ) ) {
			return $sitemap_entry;
		}

		$images = $this->sitemap_image->get_images( $post );

		if ( ! empty( $images ) ) {
			$sitemap_entry['images'] = $images;
		}

		return $sitemap_entry;
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	/**
	 * Render the settings form content.
	 *
	 * @return void
	 */
	public function render_settings(): void {
		$excluded_types   = \PressWOW\SEO\Options\Settings_Repository::shared()->array( 'pwseo_sitemap_excluded_types' );
		$images_enabled   = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_sitemap_images', true );
		$news_name_custom = \PressWOW\SEO\Options\Settings_Repository::shared()->bool( 'pwseo_sitemap_news_name_custom' );
		$news_name        = \PressWOW\SEO\Options\Settings_Repository::shared()->string( 'pwseo_sitemap_news_name' );
		$post_types       = get_post_types( array( 'public' => true ), 'objects' );

		$this->render_post_types_section( $post_types, $excluded_types );
		$this->render_images_section( $images_enabled );
		$this->render_news_section( $post_types, $news_name_custom, $news_name );
		$this->render_video_section();
	}

	/**
	 * Render the post types inclusion section.
	 *
	 * @param array<string, \WP_Post_Type> $post_types     Public post types.
	 * @param array<int, string>           $excluded_types  Excluded post type slugs.
	 * @return void
	 */
	private function render_post_types_section( array $post_types, array $excluded_types ): void {
		?>
		<div class="pwseo-section-heading">
		<?php esc_html_e( 'Post Types', 'presswow-seo' ); ?>
		</div>

		<div class="pwseo-field">
			<span class="pwseo-field__label"><?php esc_html_e( 'Include in Sitemap', 'presswow-seo' ); ?></span>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Deselect any content types you want to exclude from the XML sitemap.', 'presswow-seo' ); ?>
			</p>

		<?php foreach ( $post_types as $pt ) : ?>
			<?php
			if ( 'attachment' === $pt->name ) {
				continue;
			}
			$is_included = ! in_array( $pt->name, $excluded_types, true );
			?>
				<div class="pwseo-field__checkbox-group">
					<label>
						<input
							type="checkbox"
							name="pwseo_sitemap_included_types[]"
							value="<?php echo esc_attr( $pt->name ); ?>"
			<?php checked( $is_included ); ?>
						>
			<?php echo esc_html( $pt->labels->name ); ?>
					</label>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Render the images toggle section.
	 *
	 * @param bool $images_enabled Whether images are included.
	 * @return void
	 */
	private function render_images_section( bool $images_enabled ): void {
		?>
		<hr class="pwseo-divider">

		<div class="pwseo-section-heading">
		<?php esc_html_e( 'Images', 'presswow-seo' ); ?>
		</div>

		<div class="pwseo-field">
			<div class="pwseo-field__checkbox-group">
				<label>
					<input
						type="checkbox"
						name="pwseo_sitemap_images"
						value="1"
		<?php checked( $images_enabled ); ?>
					>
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
	 * Render the news sitemap section.
	 *
	 * @param array<string, \WP_Post_Type> $post_types      Public post types.
	 * @param bool                         $news_name_custom Whether a custom name is set.
	 * @param string                       $news_name        Custom publication name.
	 * @return void
	 */
	private function render_news_section( array $post_types, bool $news_name_custom, string $news_name ): void {
		// Detect which post types have NewsArticle schema assigned.
		$news_post_types = array();
		foreach ( $post_types as $pt ) {
			if ( 'attachment' === $pt->name ) {
				continue;
			}
			$default      = 'post' === $pt->name ? 'BlogPosting' : 'none';
			$article_type = \PressWOW\SEO\Options\Settings_Repository::shared()->string( "pwseo_schema_article_{$pt->name}", $default );
			if ( 'NewsArticle' === $article_type ) {
				$news_post_types[] = $pt->labels->name;
			}
		}

		?>
		<hr class="pwseo-divider">

		<div class="pwseo-section-heading">
		<?php esc_html_e( 'News Sitemap', 'presswow-seo' ); ?>
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label">
		<?php esc_html_e( 'Publication Name', 'presswow-seo' ); ?>
			</label>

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

	/**
	 * Render the video sitemap information section.
	 *
	 * @return void
	 */
	private function render_video_section(): void {
		?>
		<hr class="pwseo-divider">

		<div class="pwseo-section-heading">
		<?php esc_html_e( 'Video Sitemap', 'presswow-seo' ); ?>
		</div>

		<div class="pwseo-field">
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Posts with Video schema data (configured in the post editor) are automatically included in the video sitemap.', 'presswow-seo' ); ?>
			</p>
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
		// Post types: compute excluded from included checkboxes.
		$all_types    = get_post_types( array( 'public' => true ), 'names' );
		$included_raw = $post_data['pwseo_sitemap_included_types'] ?? array();
		$included     = array_map( 'sanitize_text_field', (array) $included_raw );
		$excluded     = array();

		foreach ( $all_types as $type ) {
			if ( 'attachment' === $type ) {
				continue;
			}
			if ( ! in_array( $type, $included, true ) ) {
				$excluded[] = $type;
			}
		}

		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_sitemap_excluded_types', $excluded );

		// Images toggle — unchecked checkbox means absent from POST data.
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_sitemap_images', ! empty( $post_data['pwseo_sitemap_images'] ) );

		// News publication name — custom override toggle.
		$news_name_custom = ! empty( $post_data['pwseo_sitemap_news_name_custom'] );
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_sitemap_news_name_custom', $news_name_custom );

		$news_name = is_string( $post_data['pwseo_sitemap_news_name'] ?? null ) ? sanitize_text_field( $post_data['pwseo_sitemap_news_name'] ) : '';
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( 'pwseo_sitemap_news_name', $news_name );
	}
}
