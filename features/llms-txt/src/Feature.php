<?php
/**
 * LLMs.txt feature.
 *
 * Serves a dynamic /llms.txt file combining user-authored Markdown
 * with auto-appended cornerstone post links.
 *
 * @package PressWOW\SEO\Features\LlmsTxt
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\LlmsTxt;

use PressWOW\SEO\Admin\Admin_UI;
use PressWOW\SEO\Contracts\Admin_Feature_Interface;
use PressWOW\SEO\Contracts\Feature_Interface;
use PressWOW\SEO\Contracts\Language_Provider_Interface;
use PressWOW\SEO\Contracts\Settings_Feature_Interface;
use PressWOW\SEO\Options\Settings_Repository;
use PressWOW\SEO\Services\Public_Route;

/**
 * LLMs.txt feature.
 */
class Feature implements Feature_Interface, Admin_Feature_Interface, Settings_Feature_Interface {

	private const OPTION_ENABLED         = 'pwseo_llms_txt_enabled';
	private const OPTION_CONTENT         = 'pwseo_llms_txt_content';
	private const CORNERSTONE_TAXONOMY   = 'pwseo_cornerstone';
	private const CORNERSTONE_BATCH_SIZE = 100;

	private Public_Route $public_route;

	public function __construct(
		private Language_Provider_Interface $language_provider,
	) {
		$this->public_route = new Public_Route( 'pwseo_llms_txt', array( '1' ) );
	}

	public function get_name(): string {
		return __( 'LLMs.txt', 'presswow-seo' );
	}

	public function get_description(): string {
		return __( 'Serve a dynamic llms.txt file to help AI systems understand your website.', 'presswow-seo' );
	}

	public function is_enabled(): bool {
		return '1' === Settings_Repository::shared()->string( self::OPTION_ENABLED );
	}

	private function get_content(): string {
		return Settings_Repository::shared()->string( self::OPTION_CONTENT );
	}

	public function register_hooks(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		add_action( 'init', array( $this, 'register_rewrite_rules' ) );
		$this->public_route->register_renderer( array( $this, 'render' ) );
		add_filter( 'robots_txt', array( $this, 'add_to_robots_txt' ), 10, 2 );
	}

	public function register_admin_hooks(): void {
		add_action( 'wp_ajax_pwseo_generate_llms_txt', array( $this, 'ajax_generate' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ), 20 );
	}

	public function register_rewrite_rules(): void {
		add_rewrite_tag( '%pwseo_llms_txt%', '([0-9]+)' );
		add_rewrite_rule( '^llms\.txt$', 'index.php?pwseo_llms_txt=1', 'top' );
	}

	public function render(): void {
		if ( 1 !== (int) get_query_var( 'pwseo_llms_txt', 0 ) ) {
			return;
		}

		$body = $this->is_enabled() ? $this->build_output() : '';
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

		// Plain-text Markdown response: HTML-escaping would corrupt leading ">" quotes.
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public function build_output(): string {
		return implode( "\n\n", array_filter( array( trim( $this->get_content() ), $this->build_cornerstone_sections() ), static fn( string $part ): bool => '' !== $part ) );
	}

	/**
	 * @param array<string, mixed> $extra_args Extra get_terms() arguments.
	 * @return array<int, mixed>
	 */
	private function get_cornerstone_terms( array $extra_args = array() ): array {
		if ( ! taxonomy_exists( self::CORNERSTONE_TAXONOMY ) ) {
			return array();
		}

		$terms = get_terms(
			array_merge(
				array(
					'taxonomy'   => self::CORNERSTONE_TAXONOMY,
					'hide_empty' => true,
				),
				$extra_args
			)
		);

		return is_array( $terms ) ? $terms : array();
	}

	private function build_cornerstone_sections(): string {
		$terms = $this->get_cornerstone_terms();
		if ( empty( $terms ) ) {
			return '';
		}

		$is_multilingual  = $this->language_provider->is_multilingual();
		$default_language = $this->language_provider->get_default_language();
		$other_languages  = $is_multilingual ? array_values( array_diff( $this->language_provider->get_active_languages(), array( $default_language ) ) ) : array();

		$term_translations = array();
		if ( ! empty( $other_languages ) ) {
			$ids_to_prime = array();
			foreach ( $terms as $term ) {
				if ( ! $term instanceof \WP_Term ) {
					continue;
				}
				foreach ( $other_languages as $lang ) {
					$translated_id = $this->language_provider->get_term_translation( $term->term_id, self::CORNERSTONE_TAXONOMY, $lang );
					if ( $translated_id && $translated_id !== $term->term_id ) {
						$term_translations[ $term->term_id ][] = $translated_id;
						$ids_to_prime[]                        = $translated_id;
					}
				}
			}
			if ( ! empty( $ids_to_prime ) ) {
				_prime_term_caches( array_values( array_unique( $ids_to_prime ) ), false );
			}
		}

		$sections = array();
		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term ) {
				$section = $this->build_term_section( $term, $is_multilingual, $default_language, $other_languages, $term_translations[ $term->term_id ] ?? array() );
				if ( '' !== $section ) {
					$sections[] = $section;
				}
			}
		}

		return implode( "\n\n", $sections );
	}

	/**
	 * @param array<int, string> $other_languages Non-default active language slugs.
	 * @param array<int, int>    $translated_ids  Translated term IDs for this term.
	 */
	private function build_term_section( \WP_Term $term, bool $is_multilingual, string $default_language, array $other_languages, array $translated_ids ): string {
		$args = array(
			'post_type'              => 'any',
			'post_status'            => 'publish',
			'posts_per_page'         => self::CORNERSTONE_BATCH_SIZE,
			'orderby'                => array(
				'title' => 'ASC',
				'ID'    => 'ASC',
			),
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => self::CORNERSTONE_TAXONOMY,
					'terms'    => $term->term_id,
				),
			),
		);
		if ( $is_multilingual ) {
			$args = $this->language_provider->add_language_query_arg( $args, $default_language );
		}

		$lines = array();
		$page  = 1;
		do {
			$args['paged'] = $page;
			$batch         = get_posts( $args );
			$batch_count   = count( $batch );
			foreach ( $batch as $post ) {
				if ( $post instanceof \WP_Post ) {
					$lines[] = $this->format_post_entry( $post, $other_languages );
				}
			}
			++$page;
		} while ( self::CORNERSTONE_BATCH_SIZE === $batch_count );

		if ( empty( $lines ) ) {
			return '';
		}

		$names = array( $term->name );
		foreach ( $translated_ids as $translated_id ) {
			$translated_term = get_term( $translated_id, self::CORNERSTONE_TAXONOMY );
			if ( $translated_term instanceof \WP_Term && $translated_term->name !== $term->name ) {
				$names[] = $translated_term->name;
			}
		}

		return '## ' . implode( ' / ', $names ) . "\n" . implode( "\n", $lines );
	}

	/** @param array<int, string> $other_languages Non-default active language slugs. */
	private function format_post_entry( \WP_Post $post, array $other_languages ): string {
		$entry = sprintf( '- [%s](%s)', get_the_title( $post ), $this->language_provider->get_exact_post_url( $post->ID ) );
		if ( empty( $other_languages ) ) {
			return $entry;
		}

		$translations = $this->language_provider->get_post_translations( $post->ID );
		foreach ( $other_languages as $lang ) {
			$translated_post_id = (int) ( $translations[ $lang ] ?? 0 );
			if ( $translated_post_id > 0 && $translated_post_id !== $post->ID ) {
				$translated_url = $this->language_provider->get_exact_post_url( $translated_post_id );
				if ( '' !== $translated_url ) {
					$entry .= sprintf( ' | [%s](%s)', strtoupper( $lang ), $translated_url );
				}
			}
		}

		return $entry;
	}

	public function add_to_robots_txt( mixed $output, mixed $is_public ): string {
		$output = is_string( $output ) ? $output : '';
		if ( ! filter_var( $is_public, FILTER_VALIDATE_BOOLEAN ) ) {
			return $output;
		}

		$has_cornerstone = ! empty(
			$this->get_cornerstone_terms(
				array(
					'number' => 1,
					'fields' => 'ids',
				)
			)
		);
		if ( '' === trim( $this->get_content() ) && ! $has_cornerstone ) {
			return $output;
		}

		return $output . "\n# LLMs\nLlms-txt: " . esc_url( home_url( '/llms.txt' ) ) . "\n";
	}

	public function render_settings(): void {
		$enabled = $this->is_enabled();
		?>
		<div class="pwseo-field">
			<div class="pwseo-field__checkbox-group"><label><input type="checkbox" name="pwseo_llms_txt_enabled" value="1" <?php checked( $enabled ); ?>> <?php esc_html_e( 'Enable llms.txt', 'presswow-seo' ); ?></label></div>
			<p class="pwseo-field__description"><?php esc_html_e( 'Serve a dynamic llms.txt file at /llms.txt to help AI systems understand your website.', 'presswow-seo' ); ?></p>
		</div>
		<div class="pwseo-field">
			<label class="pwseo-field__label" for="pwseo-llms-txt-content"><?php esc_html_e( 'Content', 'presswow-seo' ); ?></label>
			<p class="pwseo-field__description"><?php esc_html_e( 'Write the static part of your llms.txt file using Markdown. Start with a # heading and > summary. Cornerstone post links are appended automatically below this content.', 'presswow-seo' ); ?></p>
		<?php if ( Admin_UI::is_ai_available() ) : ?>
				<p style="margin-bottom: 8px;">
					<button type="button" class="button button-secondary" id="pwseo-llms-txt-generate"><span class="dashicons dashicons-admin-generic" style="vertical-align: middle; margin-top: -2px;"></span> <?php esc_html_e( 'Generate with AI', 'presswow-seo' ); ?></button>
					<span class="spinner" id="pwseo-llms-txt-spinner" style="float: none; margin-top: 0;"></span>
				</p>
			<?php endif; ?>
			<textarea id="pwseo-llms-txt-content" name="pwseo_llms_txt_content" rows="20" class="large-text code" style="font-family: monospace;"><?php echo esc_textarea( $this->get_content() ); ?></textarea>
		</div>
		<?php if ( $enabled ) : ?>
			<?php $url = home_url( '/llms.txt' ); ?>
			<div class="pwseo-field"><p class="pwseo-field__description"><?php printf( '%s: <a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_html__( 'Your llms.txt file is available at', 'presswow-seo' ), esc_url( $url ), esc_html( $url ) ); ?></p></div>
		<?php endif; ?>
		<?php
	}

	public function save_settings( array $post_data ): void {
		$settings    = Settings_Repository::shared();
		$was_enabled = $this->is_enabled();
		$enabled     = isset( $post_data['pwseo_llms_txt_enabled'] ) ? '1' : '';
		$settings->update( self::OPTION_ENABLED, $enabled );

		if ( ( '1' === $enabled ) !== $was_enabled ) {
			Public_Route::schedule_rewrite_flush();
		}

		$content = is_string( $post_data['pwseo_llms_txt_content'] ?? null ) ? $post_data['pwseo_llms_txt_content'] : '';
		$settings->update( self::OPTION_CONTENT, sanitize_textarea_field( $content ) );
	}

	public function enqueue_admin_assets( mixed $hook_suffix ): void {
		if ( 'settings_page_pwseo-settings' !== $hook_suffix || ! Admin_UI::is_ai_available() ) {
			return;
		}

		wp_localize_script(
			'pwseo-settings-page',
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

	public function ajax_generate(): void {
		check_ajax_referer( 'pwseo_generate_llms_txt', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'presswow-seo' ), 403 );
		}
		if ( ! Admin_UI::is_ai_available() || ! function_exists( 'pwai_generate' ) ) {
			wp_send_json_error( __( 'PressWOW AI plugin is not active.', 'presswow-seo' ), 400 );
		}

		$result = pwai_generate(
			array(
				'template_path' => '/plugins/presswow-seo/prompt-templates/generate-llms-txt',
				'context'       => array( 'active_languages_instruction' => $this->build_language_instruction() ),
			)
		);
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message(), 500 );
		}

		wp_send_json_success( array( 'content' => (string) $result ) );
	}

	private function build_language_instruction(): string {
		if ( ! $this->language_provider->is_multilingual() ) {
			return '';
		}

		$names = array_map( array( $this->language_provider, 'get_language_name' ), $this->language_provider->get_active_languages() );

		return sprintf(
			'This is a multilingual website with content in %s. Write the content in all languages, using clear separation. Start each section with the primary language (%s), then the other language(s). Use H2 headings to separate language versions (e.g., "## English", "## Deutsch").',
			implode( ' and ', $names ),
			$this->language_provider->get_language_name( $this->language_provider->get_default_language() )
		);
	}
}
