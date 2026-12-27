<?php
/**
 * Search provider file verification.
 *
 * @package PressWOW\SEO\Features\IndexNow
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\IndexNow;

use PressWOW\SEO\Services\Public_Route;
use PressWOW\SEO\Services\Route_Manifest;

/**
 * Validates and serves search-provider verification files.
 */
final class File_Verification {
	/**
	 * Shared public-route delivery policy.
	 */
	private Public_Route $public_route;
	/**
	 * WordPress option storing the Google verification filename.
	 */
	private const OPTION_GOOGLE_FILENAME = 'pwseo_google_verification_filename';

	/**
	 * WordPress option storing the Google verification body.
	 */
	private const OPTION_GOOGLE_CONTENT = 'pwseo_google_verification_content';

	/**
	 * WordPress option storing the Bing verification body.
	 */
	private const OPTION_BING_CONTENT = 'pwseo_bing_verification_content';

	/**
	 * Browser-generated input preserving the Google textarea bytes.
	 */
	private const INPUT_GOOGLE_CONTENT_BASE64 = 'pwseo_google_verification_content_base64';

	/**
	 * Browser-generated input preserving the Bing textarea bytes.
	 */
	private const INPUT_BING_CONTENT_BASE64 = 'pwseo_bing_verification_content_base64';

	/**
	 * Query variable used by both public verification routes.
	 */
	private const QUERY_VAR = 'pwseo_verification_file';

	/**
	 * Fixed Bing verification filename.
	 */
	private const BING_FILENAME = 'BingSiteAuth.xml';

	/**
	 * Settings API error group.
	 */
	public const SETTINGS_ERROR_GROUP = 'pwseo_file_verification';

	/**
	 * Maximum accepted verification file size in bytes.
	 */
	public const MAX_FILE_BYTES = 65536;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->public_route = new Public_Route( self::QUERY_VAR, array( 'google', 'bing' ) );
	}

	/**
	 * Register public file hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_rewrite_rules' ) );
		$this->public_route->register_renderer( array( $this, 'serve_file' ) );
	}

	/**
	 * Save provider values independently.
	 *
	 * @param array<string, mixed> $post_data Submitted settings values.
	 * @return array<string, string> Validation errors keyed by stable code.
	 */
	public function save_settings( array $post_data ): array {
		$registered_paths = $this->get_registered_paths();
		$errors           = array();
		$google_name      = is_string( $post_data[ self::OPTION_GOOGLE_FILENAME ] ?? null )
		? $post_data[ self::OPTION_GOOGLE_FILENAME ]
		: '';
		$google_content   = $this->submitted_content(
			$post_data,
			self::OPTION_GOOGLE_CONTENT,
			self::INPUT_GOOGLE_CONTENT_BASE64
		);
		$bing_content     = $this->submitted_content(
			$post_data,
			self::OPTION_BING_CONTENT,
			self::INPUT_BING_CONTENT_BASE64
		);

		if ( false === $google_content ) {
			$errors['google_encoding_invalid'] = __( 'The Google verification contents could not be read. Select the file again or paste its contents.', 'presswow-seo' );
		} elseif ( '' === trim( $google_name ) && '' === trim( $google_content ) ) {
			\PressWOW\SEO\Options\Settings_Repository::shared()->delete( self::OPTION_GOOGLE_FILENAME );
			\PressWOW\SEO\Options\Settings_Repository::shared()->delete( self::OPTION_GOOGLE_CONTENT );
		} elseif ( '' === trim( $google_name ) || '' === trim( $google_content ) ) {
			$errors['google_incomplete'] = __( 'Enter both the Google filename and file contents, or clear both fields.', 'presswow-seo' );
		} else {
			$google_error = $this->validate_google( $google_name, $google_content );

			if ( '' === $google_error ) {
				\PressWOW\SEO\Options\Settings_Repository::shared()->update( self::OPTION_GOOGLE_FILENAME, $google_name );
				\PressWOW\SEO\Options\Settings_Repository::shared()->update( self::OPTION_GOOGLE_CONTENT, $google_content );
			} else {
				$errors['google_invalid'] = $google_error;
			}
		}

		if ( false === $bing_content ) {
			$errors['bing_encoding_invalid'] = __( 'The Bing verification contents could not be read. Select the file again or paste its contents.', 'presswow-seo' );
		} elseif ( '' === trim( $bing_content ) ) {
			\PressWOW\SEO\Options\Settings_Repository::shared()->delete( self::OPTION_BING_CONTENT );
		} else {
			$bing_error = $this->validate_bing( $bing_content );

			if ( '' === $bing_error ) {
				\PressWOW\SEO\Options\Settings_Repository::shared()->update( self::OPTION_BING_CONTENT, $bing_content );
			} else {
				$errors['bing_invalid'] = $bing_error;
			}
		}

		if ( $registered_paths !== $this->get_registered_paths() ) {
			Public_Route::schedule_rewrite_flush();
		}

		Route_Manifest::sync();

		return $errors;
	}

	/**
	 * Get the public paths represented by the current valid provider settings.
	 *
	 * @return array<int, string> Sorted active root paths.
	 */
	private function get_registered_paths(): array {
		$paths = array();

		if ( null !== $this->build_response( 'google' ) ) {
			$filename = \PressWOW\SEO\Options\Settings_Repository::shared()->string( self::OPTION_GOOGLE_FILENAME );
			$paths[]  = '/' . $filename;
		}

		if ( null !== $this->build_response( 'bing' ) ) {
			$paths[] = '/' . self::BING_FILENAME;
		}

		sort( $paths );

		return $paths;
	}

	/**
	 * Read a submitted textarea while preserving browser-side line endings.
	 *
	 * Browsers normalize textarea line endings during form encoding. The
	 * JavaScript controller adds a Base64 mirror immediately before submit so
	 * selected provider files can be stored byte for byte. The normal textarea
	 * remains the no-JavaScript fallback.
	 *
	 * @param array<string, mixed> $post_data  Submitted settings values.
	 * @param string               $plain_key  Textarea input key.
	 * @param string               $base64_key Browser-generated Base64 input key.
	 * @return string|false Submitted contents, or false for malformed Base64.
	 */
	private function submitted_content( array $post_data, string $plain_key, string $base64_key ): string|false {
		if ( ! array_key_exists( $base64_key, $post_data ) ) {
			if ( ! array_key_exists( $plain_key, $post_data ) ) {
				return '';
			}

			return is_string( $post_data[ $plain_key ] ) ? $post_data[ $plain_key ] : false;
		}

		if ( ! is_string( $post_data[ $base64_key ] ) ) {
			return false;
		}

		// Browser-generated transport preserves exact textarea bytes; this is not executable code.
		return base64_decode( $post_data[ $base64_key ], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	/**
	 * Render the shared selector and provider fields.
	 *
	 * @return void
	 */
	public function render_settings(): void {
		$settings = \PressWOW\SEO\Options\Settings_Repository::shared();
		$settings->prime( array( self::OPTION_GOOGLE_FILENAME, self::OPTION_GOOGLE_CONTENT, self::OPTION_BING_CONTENT ) );
		$google_filename = $settings->string( self::OPTION_GOOGLE_FILENAME );
		$google_content  = $settings->string( self::OPTION_GOOGLE_CONTENT );
		$bing_content    = $settings->string( self::OPTION_BING_CONTENT );
		$google_active   = '' === $this->validate_google( $google_filename, $google_content );
		$bing_active     = '' === $this->validate_bing( $bing_content );
		$google_url      = $google_active ? home_url( '/' . $google_filename ) : '';
		$bing_url        = $bing_active ? home_url( '/' . self::BING_FILENAME ) : '';
		?>
		<hr class="pwseo-divider">

		<div class="pwseo-section-heading">
		<?php esc_html_e( 'File Verification', 'presswow-seo' ); ?>
		</div>

		<div class="pwseo-file-verification">
			<p class="pwseo-field__description">
		<?php esc_html_e( 'Enter the verification filenames and file contents, or choose the files below.', 'presswow-seo' ); ?>
			</p>

			<div class="pwseo-file-verification__dropzone" data-pwseo-file-dropzone>
				<p class="pwseo-file-verification__dropzone-text">
		<?php esc_html_e( 'Drop Google and Bing verification files here', 'presswow-seo' ); ?>
				</p>
				<button type="button" class="button pwseo-file-verification__choose">
		<?php esc_html_e( 'Choose Files', 'presswow-seo' ); ?>
				</button>
				<input
					type="file"
					id="pwseo-file-verification-files"
					class="pwseo-file-verification__input"
					accept=".html,.xml,text/html,application/xml,text/xml"
					multiple
				>
				<p id="pwseo-file-verification-status" class="pwseo-file-verification__status" role="status" aria-live="polite"></p>
			</div>

			<div class="pwseo-file-verification__provider" data-pwseo-provider="google">
				<h3><?php esc_html_e( 'Google Search Console', 'presswow-seo' ); ?></h3>
				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-google-verification-filename">
		<?php esc_html_e( 'Verification filename', 'presswow-seo' ); ?>
					</label>
					<input
						type="text"
						id="pwseo-google-verification-filename"
						name="<?php echo esc_attr( self::OPTION_GOOGLE_FILENAME ); ?>"
						value="<?php echo esc_attr( $google_filename ); ?>"
						class="regular-text code"
						autocomplete="off"
					>
				</div>

				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-google-verification-content">
		<?php esc_html_e( 'File contents', 'presswow-seo' ); ?>
					</label>
					<textarea
						id="pwseo-google-verification-content"
						name="<?php echo esc_attr( self::OPTION_GOOGLE_CONTENT ); ?>"
						rows="3"
						class="large-text code"
					><?php echo esc_textarea( $google_content ); ?></textarea>
				</div>

		<?php if ( $google_active ) : ?>
					<p class="pwseo-field__description">
			<?php esc_html_e( 'Active file:', 'presswow-seo' ); ?>
						<a href="<?php echo esc_url( $google_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $google_url ); ?></a>
					</p>
				<?php endif; ?>
			</div>

			<div class="pwseo-file-verification__provider" data-pwseo-provider="bing">
				<h3><?php esc_html_e( 'Bing Webmaster Tools', 'presswow-seo' ); ?></h3>
				<p class="pwseo-field__description">
		<?php esc_html_e( 'Verification filename:', 'presswow-seo' ); ?>
					<code><?php echo esc_html( self::BING_FILENAME ); ?></code>
				</p>

				<div class="pwseo-field">
					<label class="pwseo-field__label" for="pwseo-bing-verification-content">
		<?php esc_html_e( 'File contents', 'presswow-seo' ); ?>
					</label>
					<textarea
						id="pwseo-bing-verification-content"
						name="<?php echo esc_attr( self::OPTION_BING_CONTENT ); ?>"
						rows="5"
						class="large-text code"
					><?php echo esc_textarea( $bing_content ); ?></textarea>
				</div>

		<?php if ( $bing_active ) : ?>
					<p class="pwseo-field__description">
			<?php esc_html_e( 'Active file:', 'presswow-seo' ); ?>
						<a href="<?php echo esc_url( $bing_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $bing_url ); ?></a>
					</p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Register exact public routes for currently valid provider values.
	 *
	 * @return void
	 */
	public function register_rewrite_rules(): void {
		$manifest        = Route_Manifest::get();
		$google_filename = $manifest['google_filename'];
		$bing_active     = $manifest['bing_active'];

		if ( '' === $google_filename && ! $bing_active ) {
			return;
		}

		add_rewrite_tag( '%' . self::QUERY_VAR . '%', '(google|bing)' );

		if ( '' !== $google_filename ) {
			add_rewrite_rule(
				'^' . preg_quote( $google_filename, '/' ) . '$',
				'index.php?' . self::QUERY_VAR . '=google',
				'top'
			);
		}

		if ( $bing_active ) {
			add_rewrite_rule(
				'^' . preg_quote( self::BING_FILENAME, '/' ) . '$',
				'index.php?' . self::QUERY_VAR . '=bing',
				'top'
			);
		}
	}

	/**
	 * Build a response from current, revalidated option values.
	 *
	 * @param string $provider Provider identifier.
	 * @return array{content_type: string, body: string}|null Valid response or null.
	 */
	public function build_response( string $provider ): ?array {
		if ( 'google' === $provider ) {
			$filename = \PressWOW\SEO\Options\Settings_Repository::shared()->string( self::OPTION_GOOGLE_FILENAME );
			$content  = \PressWOW\SEO\Options\Settings_Repository::shared()->string( self::OPTION_GOOGLE_CONTENT );

			if ( '' !== $this->validate_google( $filename, $content ) ) {
				return null;
			}

			return array(
				'content_type' => 'text/html; charset=UTF-8',
				'body'         => $content,
			);
		}

		if ( 'bing' === $provider ) {
			$content = \PressWOW\SEO\Options\Settings_Repository::shared()->string( self::OPTION_BING_CONTENT );

			if ( '' !== $this->validate_bing( $content ) ) {
				return null;
			}

			return array(
				'content_type' => 'application/xml; charset=UTF-8',
				'body'         => $content,
			);
		}

		return null;
	}

	/**
	 * Serve a matched provider file and stop template rendering.
	 *
	 * @return void
	 */
	public function serve_file(): void {
		$provider = (string) get_query_var( self::QUERY_VAR, '' );

		if ( ! in_array( $provider, array( 'google', 'bing' ), true ) ) {
			return;
		}

		$response = $this->build_response( $provider );

		if ( null === $response ) {
			status_header( 404 );
			nocache_headers();
			exit;
		}

		$body = $response['body'];
		status_header( 200 );
		header( 'Content-Type: ' . $response['content_type'] );
		header( 'Content-Length: ' . strlen( $body ) );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Content-Type-Options: nosniff' );
		nocache_headers();

		// The body must match the provider-issued file byte for byte and has
		// passed the strict provider validator immediately before output.
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Validate a Google Search Console verification file.
	 *
	 * @param string $filename Provider-issued filename.
	 * @param string $content  Provider-issued file body.
	 * @return string Empty when valid, otherwise a translated error message.
	 */
	public function validate_google( string $filename, string $content ): string {
		if ( self::MAX_FILE_BYTES < strlen( $content ) ) {
			return __( 'The Google verification file is larger than 65,536 bytes.', 'presswow-seo' );
		}

		if ( 200 < strlen( $filename ) || 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]*\.html\z/D', $filename ) ) {
			return __( 'Enter the filename supplied by Google Search Console.', 'presswow-seo' );
		}

		$expected = 'google-site-verification: ' . $filename;

		if ( ! str_starts_with( $content, $expected ) ) {
			return __( 'The Google verification contents do not match the filename.', 'presswow-seo' );
		}

		$trailing = substr( $content, strlen( $expected ) );

		if ( '' !== str_replace( array( "\r", "\n" ), '', $trailing ) ) {
			return __( 'The Google verification contents do not match the filename.', 'presswow-seo' );
		}

		return '';
	}

	/**
	 * Validate a Bing Webmaster Tools verification file.
	 *
	 * @param string $content Provider-issued XML body.
	 * @return string Empty when valid, otherwise a translated error message.
	 */
	public function validate_bing( string $content ): string {
		if ( self::MAX_FILE_BYTES < strlen( $content ) ) {
			return __( 'The Bing verification file is larger than 65,536 bytes.', 'presswow-seo' );
		}

		if ( '' === $content ) {
			return __( 'Enter the BingSiteAuth.xml contents supplied by Bing Webmaster Tools.', 'presswow-seo' );
		}

		if ( false !== stripos( $content, '<!DOCTYPE' ) ) {
			return __( 'The Bing verification file contains an unsupported document type.', 'presswow-seo' );
		}

		$previous_errors = libxml_use_internal_errors( true );
		libxml_clear_errors();

		$document = new \DOMDocument();
		$loaded   = $document->loadXML( $content, LIBXML_NONET | LIBXML_NOBLANKS );

		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );

		if ( ! $loaded || $document->doctype ) {
			return __( 'Enter a valid BingSiteAuth.xml file.', 'presswow-seo' );
		}

		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM extension property names are fixed.
		if ( '1.0' !== $document->xmlVersion ) {
			return __( 'The Bing verification file must use XML 1.0.', 'presswow-seo' );
		}

		if ( '' !== (string) $document->encoding && 'UTF-8' !== strtoupper( (string) $document->encoding ) ) {
			return __( 'The Bing verification file must use UTF-8.', 'presswow-seo' );
		}

		foreach ( $document->childNodes as $node ) {
			if ( XML_ELEMENT_NODE !== $node->nodeType || $node !== $document->documentElement ) {
				return __( 'The Bing verification file has an unexpected structure.', 'presswow-seo' );
			}
		}

		$root = $document->documentElement;

		if ( ! $root || 'users' !== $root->localName || '' !== (string) $root->namespaceURI || $root->hasAttributes() ) {
			return __( 'The Bing verification file has an unexpected structure.', 'presswow-seo' );
		}

		$user = null;

		foreach ( $root->childNodes as $node ) {
			if ( XML_TEXT_NODE === $node->nodeType && '' === trim( (string) $node->nodeValue ) ) {
				continue;
			}

			if ( XML_ELEMENT_NODE !== $node->nodeType || $user instanceof \DOMElement ) {
				return __( 'The Bing verification file has an unexpected structure.', 'presswow-seo' );
			}

			$user = $node;
		}

		if ( ! $user instanceof \DOMElement || 'user' !== $user->localName || '' !== (string) $user->namespaceURI || $user->hasAttributes() ) {
			return __( 'The Bing verification file has an unexpected structure.', 'presswow-seo' );
		}

		foreach ( $user->childNodes as $node ) {
			if ( XML_TEXT_NODE !== $node->nodeType ) {
				return __( 'The Bing verification file has an unexpected structure.', 'presswow-seo' );
			}
		}

		if ( 1 !== preg_match( '/\A[A-Za-z0-9_-]{1,256}\z/D', $user->textContent ) ) {
			return __( 'The Bing verification token is invalid.', 'presswow-seo' );
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return '';
	}
}
