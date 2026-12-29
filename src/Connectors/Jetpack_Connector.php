<?php
/**
 * Jetpack SEO connector.
 *
 * Bidirectional sync between PressWOW SEO and Jetpack SEO fields.
 *
 * @package PressWOW\SEO\Connectors
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Connectors;

/**
 * Syncs SEO meta with Jetpack SEO fields.
 */
class Jetpack_Connector {

	/** @var array<string, string> */
	private const KEY_MAP = array(
		'_pwseo_title'       => 'jetpack_seo_html_title',
		'_pwseo_description' => 'advanced_seo_description',
		'_pwseo_noindex'     => 'jetpack_seo_noindex',
	);

	/** @var array<string, string> */
	private const REVERSE_KEY_MAP = array(
		'jetpack_seo_html_title'   => '_pwseo_title',
		'advanced_seo_description' => '_pwseo_description',
		'jetpack_seo_noindex'      => '_pwseo_noindex',
	);

	private static bool $syncing = false;

	public function is_active(): bool {
		return class_exists( 'Jetpack' )
		&& is_callable( array( 'Jetpack', 'is_module_active' ) )
		&& \Jetpack::is_module_active( 'seo-tools' );
	}

	/** @return array<string, mixed> */
	public function read_meta( int $post_id ): array {
		$data = array();
		foreach ( self::KEY_MAP as $our_key => $jetpack_key ) {
			$value            = get_post_meta( $post_id, $jetpack_key, true );
			$data[ $our_key ] = '_pwseo_noindex' === $our_key ? ! empty( $value ) : (string) $value;
		}

		return $data;
	}

	/** @param array<string, mixed> $data Our meta values. */
	public function write_meta( int $post_id, array $data ): void {
		if ( self::$syncing ) {
			return;
		}

		self::$syncing = true;
		try {
			foreach ( self::KEY_MAP as $our_key => $jetpack_key ) {
				if ( ! array_key_exists( $our_key, $data ) ) {
					continue;
				}
				$value = '_pwseo_noindex' === $our_key ? ( $data[ $our_key ] ? '1' : '0' ) : $data[ $our_key ];
				update_post_meta( $post_id, $jetpack_key, is_string( $value ) || is_array( $value ) ? wp_slash( $value ) : $value );
			}
		} finally {
			self::$syncing = false;
		}
	}

	public function register_hooks(): void {
		add_action( 'updated_post_meta', array( $this, 'on_meta_update' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'on_meta_update' ), 10, 4 );
	}

	public function on_meta_update( mixed $meta_id, mixed $post_id, mixed $meta_key, mixed $meta_value ): void {
		unset( $meta_id );

		if ( self::$syncing || ! is_string( $meta_key ) || ! isset( self::REVERSE_KEY_MAP[ $meta_key ] ) ) {
			return;
		}

		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $post_id <= 0 || ! $this->is_active() ) {
			return;
		}

		self::$syncing = true;
		try {
			$our_key = self::REVERSE_KEY_MAP[ $meta_key ];
			if ( '_pwseo_noindex' === $our_key ) {
				$meta_value = ! empty( $meta_value );
			}
			update_post_meta( $post_id, $our_key, is_string( $meta_value ) || is_array( $meta_value ) ? wp_slash( $meta_value ) : $meta_value );
		} finally {
			self::$syncing = false;
		}
	}
}
