<?php
/**
 * Shared post-meta registration and PressWOW Bulk Editor field helpers.
 *
 * @package PressWOW\SEO\Features
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Features;

/**
 * Eliminates duplicated post-meta auth callbacks and Bulk Editor multi-select validators.
 */
final class Post_Meta_Support {

	/** @var (callable(bool, string, int): bool)|null */
	private static $edit_post_auth = null;

	/** @return callable(bool, string, int): bool */
	public static function edit_post_auth_callback(): callable {
		self::$edit_post_auth ??= static fn ( bool $allowed, string $meta_key, int $object_id ): bool => $object_id > 0
			? current_user_can( 'edit_post', $object_id )
			: current_user_can( 'edit_posts' );

		return self::$edit_post_auth;
	}

	/**
	 * Register one or more single-value post meta keys with per-post edit_post auth.
	 *
	 * @param array<string, array<string, mixed>> $specs Meta key => register_post_meta args overrides.
	 */
	public static function register_post_meta_map( array $specs ): void {
		$auth = self::edit_post_auth_callback();
		foreach ( $specs as $key => $args ) {
			register_post_meta(
				'',
				$key,
				array_merge(
					array(
						'single'        => true,
						'type'          => 'string',
						'show_in_rest'  => true,
						'auth_callback' => $auth,
					),
					$args
				)
			);
		}
	}

	/**
	 * Validate a Bulk Editor `multi_select` value against an allowed key list.
	 *
	 * @param array<int, string> $allowed Allowed option keys.
	 * @return true|\WP_Error
	 */
	public static function validate_bulk_multi_select(
		mixed $value,
		array $allowed,
		string $code_prefix,
		string $label,
		bool $strict_key = false,
	): true|\WP_Error {
		if ( ! is_array( $value ) ) {
			return new \WP_Error(
				"{$code_prefix}_invalid_type",
				/* translators: %s: Field label */
				sprintf( __( '%s must be submitted as a list.', 'presswow-seo' ), $label )
			);
		}

		foreach ( $value as $item ) {
			$normalized = is_string( $item ) ? ( $strict_key ? sanitize_text_field( $item ) : sanitize_key( $item ) ) : '';
			if ( '' === $normalized || ! in_array( $normalized, $allowed, true ) ) {
				return new \WP_Error(
					"{$code_prefix}_invalid",
					/* translators: %s: Field label */
					sprintf( __( 'One or more selected %s values are invalid.', 'presswow-seo' ), strtolower( $label ) )
				);
			}
		}

		return true;
	}
}
