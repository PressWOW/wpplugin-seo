<?php
/**
 * LLMs.txt feature.
 *
 * Serves a dynamic /llms.txt file combining user-authored content
 * with auto-appended cornerstone post links, following the llmstxt.org
 * specification to help AI systems understand the website.
 *
 * @package PressWOW\SEO\Features\LlmsTxt
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\LlmsTxt;

use PressWOW\SEO\Contracts\Admin_Feature_Interface;
use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Services\Public_Route;

/**
 * LLMs.txt feature.
 */
class Feature implements Feature_Interface, Admin_Feature_Interface, Settings_Feature_Interface {
	/**
	 * Shared public-route delivery policy.
	 */
	private Public_Route $public_route;

	/**
	 * Option key for the enabled state.
	 */
	private const OPTION_ENABLED = 'pwseo_llms_txt_enabled';

	/**
	 * Option key for the textarea content.
	 */
	private const OPTION_CONTENT = 'pwseo_llms_txt_content';

	/**
	 * Cornerstone taxonomy slug (from the cornerstone feature).
	 */
	private const CORNERSTONE_TAXONOMY = 'pwseo_cornerstone';

	/**
	 * Batch size for paginated cornerstone post queries.
	 */
	private const CORNERSTONE_BATCH_SIZE = 100;

	/**
	 * Constructor.
	 *
	 * @param Language_Provider_Interface $language_provider Language provider for multilingual support.
	 */
	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {
		$this->public_route = new Public_Route( 'pwseo_llms_txt', array( '1' ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_name(): string {
		return __( 'LLMs.txt', 'presswow-seo' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_description(): string {
		return __( 'Serve a dynamic llms.txt file to help AI systems understand your website.', 'presswow-seo' );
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
	 * Get the stored textarea content.
	 *
	 * @return string
	 */
	private function get_content(): string {
		return \PressWOW\SEO\Options\Settings_Repository::shared()->string( self::OPTION_CONTENT );
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		add_action( 'init', array( $this, 'register_rewrite_rules' ) );
		$this->public_route->register_renderer( array( $this, 'render' ) );
		add_filter( 'robots_txt', array( $this, 'add_to_robots_txt' ), 10, 2 );
	}

	/**
	 * Register admin-only hooks.
	 *
	 * AJAX handler and JS enqueue are registered even when the feature is
	 * disabled so users can generate content via AI before enabling the
	 * feature. The AJAX handler itself checks manage_options capability.
	 *
	 * @return void
	 */
	public function register_admin_hooks(): void {
		add_action( 'wp_ajax_pwseo_generate_llms_txt', array( $this, 'ajax_generate' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
	}

	// -------------------------------------------------------------------------
	// Rewrite Rules
	// -------------------------------------------------------------------------

	/**
	 * Register the rewrite tag and rule for /llms.txt.
	 *
	 * @return void
	 */
	public function register_rewrite_rules(): void {
		add_rewrite_tag( '%pwseo_llms_txt%', '([0-9]+)' );
		add_rewrite_rule(
			'^llms\.txt$',
			'index.php?pwseo_llms_txt=1',
			'top'
		);
	}

	// -------------------------------------------------------------------------
	// Rendering
	// -------------------------------------------------------------------------

	/**
	 * Intercept the request and render the llms.txt content.
	 *
	 * @return void
	 */
	public function render(): void {
		$requested = (int) get_query_var( 'pwseo_llms_txt', 0 );

		if ( 1 !== $requested ) {
			return;
		}

		$body = $this->build_output();

		if ( '' === $body ) {
			status_header( 404 );
			nocache_headers();
			echo esc_html__( 'Not Found', 'presswow-seo' );
			exit;
		}

		header( 'Content-Type: text/plain; charset=UTF-8' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Content-Length: ' . strlen( $body ) );
		nocache_headers();

		// Plain-text (text/plain) response: HTML-escaping would corrupt the
		// Markdown body (e.g. the leading "> summary" becomes "&gt; summary").
		// The body is already safe — static content is run through
		// sanitize_textarea_field() on save, and titles/permalinks come from core.
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Build the full llms.txt output.
	 *
	 * Concatenates the user-authored textarea content with
	 * auto-generated cornerstone post sections.
	 *
	 * @return string The complete llms.txt body, or empty string if nothing to show.
	 */
	private function build_output(): string {
		$parts = array();

		$content = trim( $this->get_content() );

		if ( '' !== $content ) {
			$parts[] = $content;
		}

		$cornerstone = $this->build_cornerstone_sections();

		if ( '' !== $cornerstone ) {
			$parts[] = $cornerstone;
		}

		return implode( "\n\n", $parts );
	}

	// -------------------------------------------------------------------------
	// Cornerstone Sections
	// -------------------------------------------------------------------------

	/**
	 * Check whether any cornerstone content exists (lightweight query).
	 *
	 * @return bool
	 */
	private function has_cornerstone_content(): bool {
		if ( ! taxonomy_exists( self::CORNERSTONE_TAXONOMY ) ) {
			return false;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => self::CORNERSTONE_TAXONOMY,
				'hide_empty' => true,
				'number'     => 1,
				'fields'     => 'ids',
			)
		);

		return ! is_wp_error( $terms ) && ! empty( $terms );
	}

	/**
	 * Build the cornerstone post sections for the llms.txt output.
	 *
	 * Queries cornerstone taxonomy terms and their assigned posts,
	 * formatting them as markdown H2 sections with links.
	 *
	 * @return string Markdown sections, or empty string if no cornerstone content.
	 */
	private function build_cornerstone_sections(): string {
		if ( ! taxonomy_exists( self::CORNERSTONE_TAXONOMY ) ) {
			return '';
		}

		$terms = get_terms(
			array(
				'taxonomy'   => self::CORNERSTONE_TAXONOMY,
				'hide_empty' => true,
			)
		);

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return '';
		}

		$is_multilingual  = $this->language_provider->is_multilingual();
		$default_language = $this->language_provider->get_default_language();
		$active_languages = $is_multilingual ? $this->language_provider->get_active_languages() : array();

		$sections = array();

		foreach ( $terms as $term ) {
			$section = $this->build_term_section( $term, $is_multilingual, $default_language, $active_languages );

			if ( '' !== $section ) {
				$sections[] = $section;
			}
		}

		return implode( "\n\n", $sections );
	}

	/**
	 * Build a single cornerstone term section.
	 *
	 * @param \WP_Term           $term             The cornerstone term.
	 * @param bool               $is_multilingual   Whether the site is multilingual.
	 * @param string             $default_language  Default language slug.
	 * @param array<int, string> $active_languages  Active language slugs.
	 * @return string Markdown section, or empty string if no posts.
	 */
	private function build_term_section(
		\WP_Term $term,
		bool $is_multilingual,
		string $default_language,
		array $active_languages,
	): string {
		$heading = $this->build_term_heading( $term, $is_multilingual, $default_language, $active_languages );

		$args = array(
			'post_type'      => 'any',
			'post_status'    => 'publish',
			'posts_per_page' => self::CORNERSTONE_BATCH_SIZE,
			'orderby'        => array(
				'title' => 'ASC',
				'ID'    => 'ASC',
			),
			'no_found_rows'  => true,
			'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => self::CORNERSTONE_TAXONOMY,
					'terms'    => $term->term_id,
				),
			),
		);

		// Query the default language explicitly through the active provider.
		if ( $is_multilingual ) {
			$args = $this->language_provider->add_language_query_arg( $args, $default_language );
		}

		$posts = array();
		$page  = 1;

		do {
			$args['paged'] = $page;
			$batch         = get_posts( $args );

			if ( empty( $batch ) ) {
				break;
			}

			foreach ( $batch as $post ) {
				$posts[] = $post;
			}

			if ( count( $batch ) < self::CORNERSTONE_BATCH_SIZE ) {
				break;
			}

			++$page;
		} while ( true );

		if ( empty( $posts ) ) {
			return '';
		}

		$lines   = array();
		$lines[] = '## ' . $heading;

		foreach ( $posts as $post ) {
			$lines[] = $this->format_post_entry( $post, $is_multilingual, $default_language, $active_languages );
		}

		return implode( "\n", $lines );
	}

	/**
	 * Build the heading for a cornerstone term section.
	 *
	 * For multilingual sites, combines term names from all languages
	 * separated by " / " (e.g., "Articles / Artikel").
	 *
	 * @param \WP_Term           $term             The cornerstone term.
	 * @param bool               $is_multilingual   Whether the site is multilingual.
	 * @param string             $default_language  Default language slug.
	 * @param array<int, string> $active_languages  Active language slugs.
	 * @return string The section heading text (without ## prefix).
	 */
	private function build_term_heading(
		\WP_Term $term,
		bool $is_multilingual,
		string $default_language,
		array $active_languages,
	): string {
		if ( ! $is_multilingual ) {
			return $term->name;
		}

		$names = array( $term->name );

		foreach ( $active_languages as $lang ) {
			if ( $lang === $default_language ) {
				continue;
			}

			$translated_term_id = $this->language_provider->get_term_translation( $term->term_id, self::CORNERSTONE_TAXONOMY, $lang );

			if ( $translated_term_id && $translated_term_id !== $term->term_id ) {
				$translated_term = get_term( $translated_term_id, self::CORNERSTONE_TAXONOMY );

				if ( $translated_term instanceof \WP_Term && $translated_term->name !== $term->name ) {
					$names[] = $translated_term->name;
				}
			}
		}

		return implode( ' / ', $names );
	}

	/**
	 * Format a single post entry as a markdown list item.
	 *
	 * Single language: `- [Post Title](permalink)`
	 * Multilingual: `- [Post Title](default-url) | [LANG](translated-url)`
	 *
	 * @param \WP_Post           $post             The post object.
	 * @param bool               $is_multilingual   Whether the site is multilingual.
	 * @param string             $default_language  Default language slug.
	 * @param array<int, string> $active_languages  Active language slugs.
	 * @return string Markdown list item.
	 */
	private function format_post_entry(
		\WP_Post $post,
		bool $is_multilingual,
		string $default_language,
		array $active_languages,
	): string {
		$title     = get_the_title( $post );
		$permalink = $this->language_provider->get_exact_post_url( $post->ID );
		$entry     = sprintf( '- [%s](%s)', $title, $permalink );

		if ( ! $is_multilingual ) {
			return $entry;
		}

		$translations = $this->language_provider->get_post_translations( $post->ID );

		foreach ( $active_languages as $lang ) {
			if ( $lang === $default_language ) {
				continue;
			}

			$translated_post_id = $translations[ $lang ] ?? 0;

			if ( $translated_post_id && (int) $translated_post_id !== $post->ID ) {
				$translated_url = $this->language_provider->get_exact_post_url( (int) $translated_post_id );

				if ( $translated_url ) {
					$lang_label = strtoupper( $lang );
					$entry     .= sprintf( ' | [%s](%s)', $lang_label, $translated_url );
				}
			}
		}

		return $entry;
	}

	// -------------------------------------------------------------------------
	// robots.txt
	// -------------------------------------------------------------------------

	/**
	 * Append the llms.txt URL to robots.txt output.
	 *
	 * @param mixed $output    The existing robots.txt content.
	 * @param mixed $is_public Whether the site is public.
	 * @return string Modified robots.txt content.
	 */
	public function add_to_robots_txt( mixed $output, mixed $is_public ): string {
		$output = is_string( $output ) ? $output : '';

		if ( ! filter_var( $is_public, FILTER_VALIDATE_BOOLEAN ) ) {
			return $output;
		}

		$content = trim( $this->get_content() );

		if ( '' === $content && ! $this->has_cornerstone_content() ) {
			return $output;
		}

		$llms_url = home_url( '/llms.txt' );
		$output  .= "\n# LLMs\nLlms-txt: " . esc_url( $llms_url ) . "\n";

		return $output;
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	/**
	 * {@inheritDoc}
	 */
	public function render_settings(): void {
		$enabled = $this->is_enabled();
		$content = $this->get_content();
		$has_ai  = defined( 'PWAI_VERSION' ) && function_exists( 'pwai_generate' );
		?>
		<div class="pwseo-field">
			<div class="pwseo-field__checkbox-group">
				<label>
					<input
						type="checkbox"
						name="pwseo_llms_txt_enabled"
						value="1"
		<?php checked( $enabled ); ?>
					>
		<?php esc_html_e( 'Enable llms.txt', 'presswow-seo' ); ?>
				</label>
			</div>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Serve a dynamic llms.txt file at /llms.txt to help AI systems understand your website.', 'presswow-seo' ); ?>
			</p>
		</div>

		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-llms-txt-content">
		<?php esc_html_e( 'Content', 'presswow-seo' ); ?>
			</label>
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Write the static part of your llms.txt file using Markdown. Start with a # heading and > summary. Cornerstone post links are appended automatically below this content.', 'presswow-seo' ); ?>
			</p>

		<?php if ( $has_ai ) : ?>
				<p style="margin-bottom: 8px;">
					<button
						type="button"
						class="button button-secondary"
						id="pwseo-llms-txt-generate"
					>
						<span class="dashicons dashicons-admin-generic" style="vertical-align: middle; margin-top: -2px;"></span>
			<?php esc_html_e( 'Generate with AI', 'presswow-seo' ); ?>
					</button>
					<span class="spinner" id="pwseo-llms-txt-spinner" style="float: none; margin-top: 0;"></span>
				</p>
			<?php endif; ?>

			<textarea
				id="pwseo-llms-txt-content"
				name="pwseo_llms_txt_content"
				rows="20"
				class="large-text code"
				style="font-family: monospace;"
			><?php echo esc_textarea( $content ); ?></textarea>
		</div>

		<?php if ( $enabled ) : ?>
			<div class="pwseo-field">
				<p class="pwseo-field__description">
			<?php
			printf(
				'%s: <a href="%s" target="_blank">%s</a>',
				esc_html__( 'Your llms.txt file is available at', 'presswow-seo' ),
				esc_url( home_url( '/llms.txt' ) ),
				esc_html( home_url( '/llms.txt' ) )
			);
			?>
				</p>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * {@inheritDoc}
	 */
	public function save_settings( array $post_data ): void {
		$was_enabled = $this->is_enabled();
		$enabled     = isset( $post_data['pwseo_llms_txt_enabled'] ) ? '1' : '';
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( self::OPTION_ENABLED, $enabled );

		if ( ( '1' === $enabled ) !== $was_enabled ) {
			Public_Route::schedule_rewrite_flush();
		}

		$content = is_string( $post_data['pwseo_llms_txt_content'] ?? null ) ? $post_data['pwseo_llms_txt_content'] : '';
		\PressWOW\SEO\Options\Settings_Repository::shared()->update( self::OPTION_CONTENT, sanitize_textarea_field( $content ) );
	}

	// -------------------------------------------------------------------------
	// AI Generation (AJAX)
	// -------------------------------------------------------------------------

	/**
	 * Enqueue the admin JS for the AI generate button.
	 *
	 * @param mixed $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_admin_assets( mixed $hook_suffix ): void {
		if ( 'settings_page_pwseo-settings' !== $hook_suffix ) {
			return;
		}

		if ( ! defined( 'PWAI_VERSION' ) || ! function_exists( 'pwai_generate' ) ) {
			return;
		}

		wp_enqueue_script(
			'pwseo-llms-txt-admin',
			PWSEO_URL . 'assets/js/llms-txt-admin.js',
			array(),
			PWSEO_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_localize_script(
			'pwseo-llms-txt-admin',
			'pwseoLlmsTxt',
			array(
				'nonce'   => wp_create_nonce( 'pwseo_generate_llms_txt' ),
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'i18n'    => array(
					'confirm' => __( 'This will replace the current content. Continue?', 'presswow-seo' ),
					'error'   => __( 'Generation failed. Please try again.', 'presswow-seo' ),
				),
			)
		);
	}

	/**
	 * AJAX handler for AI content generation.
	 *
	 * @return void
	 */
	public function ajax_generate(): void {
		check_ajax_referer( 'pwseo_generate_llms_txt', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'presswow-seo' ), 403 );
		}

		if ( ! defined( 'PWAI_VERSION' ) || ! function_exists( 'pwai_generate' ) ) {
			wp_send_json_error( __( 'PressWOW AI plugin is not active.', 'presswow-seo' ), 400 );
		}

		$result = pwai_generate(
			array(
				'template_path' => '/plugins/presswow-seo/prompt-templates/generate-llms-txt',
				'context'       => array(
					'active_languages_instruction' => $this->build_language_instruction(),
				),
			)
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message(), 500 );
		}

		wp_send_json_success( array( 'content' => (string) $result ) );
	}

	/**
	 * Build the language instruction for the AI prompt.
	 *
	 * @return string Language instruction or empty string for single-language sites.
	 */
	private function build_language_instruction(): string {
		if ( ! $this->language_provider->is_multilingual() ) {
			return '';
		}

		$languages = $this->language_provider->get_active_languages();
		$default   = $this->language_provider->get_default_language();

		$language_names = array();

		foreach ( $languages as $lang ) {
			$language_names[] = $this->language_provider->get_language_name( $lang );
		}

		$default_name = $this->language_provider->get_language_name( $default );

		return sprintf(
			'This is a multilingual website with content in %s. Write the content in all languages, using clear separation. Start each section with the primary language (%s), then the other language(s). Use H2 headings to separate language versions (e.g., "## English", "## Deutsch").',
			implode( ' and ', $language_names ),
			$default_name
		);
	}
}
