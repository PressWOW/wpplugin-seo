<?php
/**
 * Search provider file verification.
 *
 * @package PressWOW\SEO\Features\IndexNow
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features\IndexNow;

use PressWOW\SEO\Features\Settings_UI;
use PressWOW\SEO\Options\Settings_Repository;
use PressWOW\SEO\Services\Public_Route;
use PressWOW\SEO\Services\Route_Manifest;

/**
 * Validates and serves search-provider verification files.
 */
final class File_Verification {

	private Public_Route $public_route;

	private const OPTION_GOOGLE_FILENAME      = 'pwseo_google_verification_filename';
	private const OPTION_GOOGLE_CONTENT       = 'pwseo_google_verification_content';
	private const OPTION_BING_CONTENT         = 'pwseo_bing_verification_content';
	private const INPUT_GOOGLE_CONTENT_BASE64 = 'pwseo_google_verification_content_base64';
	private const INPUT_BING_CONTENT_BASE64   = 'pwseo_bing_verification_content_base64';
	private const QUERY_VAR                   = 'pwseo_verification_file';
	private const BING_FILENAME               = 'BingSiteAuth.xml';

	public const SETTINGS_ERROR_GROUP = 'pwseo_file_verification';
	public const MAX_FILE_BYTES       = 65536;

	public function __construct() {
		$this->public_route = new Public_Route( self::QUERY_VAR, array( 'google', 'bing' ) );
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_rewrite_rules' ) );
		$this->public_route->register_renderer( array( $this, 'serve_file' ) );
	}

	/**
	 * @param array<string, mixed> $post_data Submitted settings values.
	 * @return array<string, string> Validation errors keyed by stable code.
	 */
	public function save_settings( array $post_data ): array {
		$before         = Route_Manifest::get();
		$after_google   = $before['google_filename'];
		$after_bing     = $before['bing_active'];
		$errors         = array();
		$google_name    = is_string( $post_data[ self::OPTION_GOOGLE_FILENAME ] ?? null ) ? $post_data[ self::OPTION_GOOGLE_FILENAME ] : '';
		$google_content = $this->submitted_content( $post_data, self::OPTION_GOOGLE_CONTENT, self::INPUT_GOOGLE_CONTENT_BASE64 );
		$bing_content   = $this->submitted_content( $post_data, self::OPTION_BING_CONTENT, self::INPUT_BING_CONTENT_BASE64 );

		Route_Manifest::without_auto_sync(
			static function () use ( $google_name, $google_content, $bing_content, &$after_google, &$after_bing, &$errors ): void {
				$settings = Settings_Repository::shared();

				if ( false === $google_content ) {
					$errors['google_encoding_invalid'] = __( 'The Google verification contents could not be read. Select the file again or paste its contents.', 'presswow-seo' );
				} elseif ( '' === trim( $google_name ) && '' === trim( $google_content ) ) {
					$settings->delete( self::OPTION_GOOGLE_FILENAME );
					$settings->delete( self::OPTION_GOOGLE_CONTENT );
					$after_google = '';
				} elseif ( '' === trim( $google_name ) || '' === trim( $google_content ) ) {
					$errors['google_incomplete'] = __( 'Enter both the Google filename and file contents, or clear both fields.', 'presswow-seo' );
				} else {
					$google_error = self::validate_google( $google_name, $google_content );
					if ( '' === $google_error ) {
						$settings->update( self::OPTION_GOOGLE_FILENAME, $google_name );
						$settings->update( self::OPTION_GOOGLE_CONTENT, $google_content );
						$after_google = $google_name;
					} else {
						$errors['google_invalid'] = $google_error;
					}
				}

				if ( false === $bing_content ) {
					$errors['bing_encoding_invalid'] = __( 'The Bing verification contents could not be read. Select the file again or paste its contents.', 'presswow-seo' );
				} elseif ( '' === trim( $bing_content ) ) {
					$settings->delete( self::OPTION_BING_CONTENT );
					$after_bing = false;
				} else {
					$bing_error = self::validate_bing( $bing_content );
					if ( '' === $bing_error ) {
						$settings->update( self::OPTION_BING_CONTENT, $bing_content );
						$after_bing = true;
					} else {
						$errors['bing_invalid'] = $bing_error;
					}
				}
			}
		);

		if ( $before['google_filename'] !== $after_google || $before['bing_active'] !== $after_bing ) {
			Public_Route::schedule_rewrite_flush();
		}

		return $errors;
	}

	/** @param array<string, mixed> $post_data Submitted settings values. */
	private function submitted_content( array $post_data, string $plain_key, string $base64_key ): string|false {
		if ( array_key_exists( $base64_key, $post_data ) ) {
			// Browser-generated transport preserves exact textarea bytes; this is not executable code.
			return is_string( $post_data[ $base64_key ] ) ? base64_decode( $post_data[ $base64_key ], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		}

		return ! array_key_exists( $plain_key, $post_data ) ? '' : ( is_string( $post_data[ $plain_key ] ) ? $post_data[ $plain_key ] : false );
	}

	public function render_settings(): void {
		$settings = Settings_Repository::shared();
		$settings->prime( array( self::OPTION_GOOGLE_FILENAME, self::OPTION_GOOGLE_CONTENT, self::OPTION_BING_CONTENT ) );
		$google_filename = $settings->string( self::OPTION_GOOGLE_FILENAME );
		$google_content  = $settings->string( self::OPTION_GOOGLE_CONTENT );
		$bing_content    = $settings->string( self::OPTION_BING_CONTENT );
		$google_url      = '' === self::validate_google( $google_filename, $google_content ) ? home_url( '/' . $google_filename ) : '';
		$bing_url        = '' === self::validate_bing( $bing_content ) ? home_url( '/' . self::BING_FILENAME ) : '';

		Settings_UI::section( __( 'File Verification', 'presswow-seo' ) );
		echo '<div class="pwseo-file-verification"><p class="pwseo-field__description">' . esc_html__( 'Enter the verification filenames and file contents, or choose the files below.', 'presswow-seo' ) . '</p>';
		echo '<div class="pwseo-file-verification__dropzone" data-pwseo-file-dropzone><p class="pwseo-file-verification__dropzone-text">' . esc_html__( 'Drop Google and Bing verification files here', 'presswow-seo' ) . '</p>';
		echo '<button type="button" class="button pwseo-file-verification__choose">' . esc_html__( 'Choose Files', 'presswow-seo' ) . '</button>';
		echo '<input type="file" id="pwseo-file-verification-files" class="pwseo-file-verification__input" accept=".html,.xml,text/html,application/xml,text/xml" multiple>';
		echo '<p id="pwseo-file-verification-status" class="pwseo-file-verification__status" role="status" aria-live="polite"></p></div>';

		echo '<div class="pwseo-file-verification__provider" data-pwseo-provider="google"><h3>' . esc_html__( 'Google Search Console', 'presswow-seo' ) . '</h3>';
		Settings_UI::input(
			self::OPTION_GOOGLE_FILENAME,
			__( 'Verification filename', 'presswow-seo' ),
			$google_filename,
			array(
				'id'    => 'pwseo-google-verification-filename',
				'class' => 'regular-text code',
				'attrs' => array( 'autocomplete' => 'off' ),
			)
		);
		Settings_UI::input(
			self::OPTION_GOOGLE_CONTENT,
			__( 'File contents', 'presswow-seo' ),
			$google_content,
			array(
				'id'    => 'pwseo-google-verification-content',
				'type'  => 'textarea',
				'class' => 'large-text code',
				'attrs' => array( 'rows' => 3 ),
			)
		);
		$this->render_active_file_link( $google_url );

		echo '</div><div class="pwseo-file-verification__provider" data-pwseo-provider="bing"><h3>' . esc_html__( 'Bing Webmaster Tools', 'presswow-seo' ) . '</h3>';
		echo '<p class="pwseo-field__description">' . esc_html__( 'Verification filename:', 'presswow-seo' ) . ' <code>' . esc_html( self::BING_FILENAME ) . '</code></p>';
		Settings_UI::input(
			self::OPTION_BING_CONTENT,
			__( 'File contents', 'presswow-seo' ),
			$bing_content,
			array(
				'id'    => 'pwseo-bing-verification-content',
				'type'  => 'textarea',
				'class' => 'large-text code',
				'attrs' => array( 'rows' => 5 ),
			)
		);
		$this->render_active_file_link( $bing_url );
		echo '</div></div>';
	}

	private function render_active_file_link( string $url ): void {
		if ( '' !== $url ) {
			echo '<p class="pwseo-field__description">' . esc_html__( 'Active file:', 'presswow-seo' ) . ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $url ) . '</a></p>';
		}
	}

	public function register_rewrite_rules(): void {
		$manifest = Route_Manifest::get();
		if ( '' === $manifest['google_filename'] && ! $manifest['bing_active'] ) {
			return;
		}

		add_rewrite_tag( '%' . self::QUERY_VAR . '%', '(google|bing)' );
		if ( '' !== $manifest['google_filename'] ) {
			add_rewrite_rule( '^' . preg_quote( $manifest['google_filename'], '/' ) . '$', 'index.php?' . self::QUERY_VAR . '=google', 'top' );
		}
		if ( $manifest['bing_active'] ) {
			add_rewrite_rule( '^' . preg_quote( self::BING_FILENAME, '/' ) . '$', 'index.php?' . self::QUERY_VAR . '=bing', 'top' );
		}
	}

	/** @return array{content_type: string, body: string}|null */
	public function build_response( string $provider ): ?array {
		$settings = Settings_Repository::shared();
		if ( 'google' === $provider ) {
			$content = $settings->string( self::OPTION_GOOGLE_CONTENT );
			$valid   = '' === self::validate_google( $settings->string( self::OPTION_GOOGLE_FILENAME ), $content );
			$ctype   = 'text/html; charset=UTF-8';
		} elseif ( 'bing' === $provider ) {
			$content = $settings->string( self::OPTION_BING_CONTENT );
			$valid   = '' === self::validate_bing( $content );
			$ctype   = 'application/xml; charset=UTF-8';
		} else {
			return null;
		}

		return $valid ? array(
			'content_type' => $ctype,
			'body'         => $content,
		) : null;
	}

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

		status_header( 200 );
		header( 'Content-Type: ' . $response['content_type'] );
		header( 'Content-Length: ' . strlen( $response['body'] ) );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Content-Type-Options: nosniff' );
		nocache_headers();

		// The body must match the provider-issued file byte for byte and passed strict validation above.
		echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public static function validate_google( string $filename, string $content ): string {
		if ( self::MAX_FILE_BYTES < strlen( $content ) ) {
			return __( 'The Google verification file is larger than 65,536 bytes.', 'presswow-seo' );
		}
		if ( 200 < strlen( $filename ) || 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]*\.html\z/D', $filename ) ) {
			return __( 'Enter the filename supplied by Google Search Console.', 'presswow-seo' );
		}

		$expected = 'google-site-verification: ' . $filename;
		if ( ! str_starts_with( $content, $expected ) || '' !== str_replace( array( "\r", "\n" ), '', substr( $content, strlen( $expected ) ) ) ) {
			return __( 'The Google verification contents do not match the filename.', 'presswow-seo' );
		}

		return '';
	}

	public static function validate_bing( string $content ): string {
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

		$unexpected = __( 'The Bing verification file has an unexpected structure.', 'presswow-seo' );
		$root       = $document->documentElement;
		if ( ! self::is_plain_element( $root, 'users' ) || 1 !== $document->childNodes->length ) {
			return $unexpected;
		}

		$user = null;
		foreach ( $root->childNodes as $node ) {
			if ( XML_TEXT_NODE === $node->nodeType && '' === trim( (string) $node->nodeValue ) ) {
				continue;
			}
			if ( XML_ELEMENT_NODE !== $node->nodeType || null !== $user ) {
				return $unexpected;
			}
			$user = $node;
		}
		if ( ! self::is_plain_element( $user, 'user' ) ) {
			return $unexpected;
		}
		foreach ( $user->childNodes as $node ) {
			if ( XML_TEXT_NODE !== $node->nodeType ) {
				return $unexpected;
			}
		}

		return 1 === preg_match( '/\A[A-Za-z0-9_-]{1,256}\z/D', $user->textContent ) ? '' : __( 'The Bing verification token is invalid.', 'presswow-seo' );
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	private static function is_plain_element( ?\DOMNode $node, string $name ): bool {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM extension property names are fixed.
		return $node instanceof \DOMElement && $name === $node->localName && '' === (string) $node->namespaceURI && ! $node->hasAttributes();
	}
}
