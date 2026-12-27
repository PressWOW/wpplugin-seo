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

	/**
	 * Meta key mapping: our key => Jetpack key.
	 *
	 * @var array<string, string>
	 */
	private const KEY_MAP = array(
		'_pwseo_title'       => 'jetpack_seo_html_title',
		'_pwseo_description' => 'advanced_seo_description',
		'_pwseo_noindex'     => 'jetpack_seo_noindex',
	);

	/**
	 * Loop prevention flag.
	 *
	 * @var bool
	 */
	private static bool $syncing = false;

	/**
	 * Check if Jetpack is active with SEO tools enabled.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return class_exists( 'Jetpack' )
		&& is_callable( array( 'Jetpack', 'is_module_active' ) )
		&& \Jetpack::is_module_active( 'seo-tools' );
	}

	/**
	 * Read Jetpack SEO meta and return in our format.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed>
	 */
	public function read_meta( int $post_id ): array {
		$data = array();

		foreach ( self::KEY_MAP as $our_key => $jetpack_key ) {
			$value = get_post_meta( $post_id, $jetpack_key, true );

			if ( '_pwseo_noindex' === $our_key ) {
				$data[ $our_key ] = ! empty( $value );
			} else {
				$data[ $our_key ] = (string) $value;
			}
		}

		return $data;
	}

	/**
	 * Write our meta to Jetpack's keys.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $data    Our meta values.
	 * @return void
	 */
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

				$value = $data[ $our_key ];

				if ( '_pwseo_noindex' === $our_key ) {
					$value = $value ? '1' : '0';
				}

				update_post_meta(
					$post_id,
					$jetpack_key,
					is_string( $value ) || is_array( $value ) ? wp_slash( $value ) : $value
				);
			}
		} finally {
			self::$syncing = false;
		}
	}

	/**
	 * Register hooks for reverse sync (Jetpack → our fields).
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		// Always register hooks — is_active() is checked at runtime in on_meta_update()
		// because Jetpack may not be fully loaded when register_hooks() is called.
		add_action( 'updated_post_meta', array( $this, 'on_meta_update' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'on_meta_update' ), 10, 4 );
	}

	/**
	 * Handle external meta update — sync back to our fields.
	 *
	 * @param mixed $meta_id    Meta ID.
	 * @param mixed $post_id    Post ID.
	 * @param mixed $meta_key   Meta key.
	 * @param mixed $meta_value Meta value.
	 * @return void
	 */
	public function on_meta_update( mixed $meta_id, mixed $post_id, mixed $meta_key, mixed $meta_value ): void {
		unset( $meta_id );

		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $post_id <= 0 || ! is_string( $meta_key ) ) {
			return;
		}

		if ( self::$syncing ) {
			return;
		}

		if ( ! $this->is_active() ) {
			return;
		}

		$reverse_map = array_flip( self::KEY_MAP );

		if ( ! isset( $reverse_map[ $meta_key ] ) ) {
			return;
		}

		self::$syncing = true;

		try {
			$our_key = $reverse_map[ $meta_key ];

			if ( '_pwseo_noindex' === $our_key ) {
				$meta_value = ! empty( $meta_value );
			}

			update_post_meta(
				$post_id,
				$our_key,
				is_string( $meta_value ) || is_array( $meta_value ) ? wp_slash( $meta_value ) : $meta_value
			);
		} finally {
			self::$syncing = false;
		}
	}
}
