<?php
/**
 * Shared admin UI rendering and request helpers.
 *
 * @package PressWOW\SEO\Admin
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Admin;

/**
 * Reusable admin screen helpers for PressWOW SEO.
 */
final class Admin_UI {

	public static function is_ai_available(): bool {
		return defined( 'PWAI_VERSION' ) && function_exists( 'pwai_generate' );
	}

	public static function notice( string $message, string $type = 'success' ): void {
		wp_admin_notice(
			esc_html( $message ),
			array(
				'type'        => $type,
				'dismissible' => true,
			)
		);
	}

	/**
	 * Enqueue shared settings-page CSS, shared admin-ui JS dependency, and page script.
	 */
	public static function enqueue_settings_assets( string $handle, string $script_rel_path, bool $media = false ): void {
		if ( $media ) {
			wp_enqueue_media();
		}

		wp_enqueue_style( $handle, PWSEO_URL . 'assets/css/settings-page.css', array( 'wp-theme' ), PWSEO_VERSION );

		wp_register_script(
			'pwseo-admin-ui',
			PWSEO_URL . 'assets/js/admin-ui.js',
			array(),
			PWSEO_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_enqueue_script(
			$handle,
			PWSEO_URL . $script_rel_path,
			array( 'pwseo-admin-ui' ),
			PWSEO_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/** @param array<string, mixed> $source Superglobal array ($_POST or $_GET). */
	public static function verify_request(
		array $source,
		string $nonce_action,
		string $capability = 'manage_options',
		string $nonce_field = '_wpnonce',
	): bool {
		$nonce = is_string( $source[ $nonce_field ] ?? null ) ? sanitize_text_field( wp_unslash( $source[ $nonce_field ] ) ) : '';

		return '' !== $nonce && false !== wp_verify_nonce( $nonce, $nonce_action ) && current_user_can( $capability );
	}

	/** @param array<string, mixed> $source Superglobal array ($_POST or $_GET). */
	public static function verify_prefixed_id( array $source, string $key, string $prefix ): ?string {
		$id = is_string( $source[ $key ] ?? null ) ? sanitize_text_field( wp_unslash( $source[ $key ] ) ) : '';

		return 1 === preg_match( '/^' . preg_quote( $prefix, '/' ) . '[a-f0-9.]+$/', $id ) ? $id : null;
	}

	/** @param array<string, int|string> $args Additional query arguments. */
	public static function options_url( string $slug, array $args = array(), string $hash = '' ): string {
		$url = add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'options-general.php' ) );

		return '' !== $hash ? $url . '#' . ltrim( $hash, '#' ) : $url;
	}

	/**
	 * Render query-flag driven admin notices from $_GET.
	 *
	 * @param array<string, array{0: string, 1?: string}> $map Query param => [message, optional type].
	 */
	public static function render_query_notices( array $map ): void {
		foreach ( $map as $param => $spec ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag.
			if ( isset( $_GET[ $param ] ) ) {
				self::notice( $spec[0], $spec[1] ?? 'success' );
			}
		}
	}

	/**
	 * Render the shared media picker widget with a scoped unique input ID.
	 */
	public static function media_picker(
		string $input_name,
		string $input_id,
		int $attachment_id,
		?string $image_url,
		string $select_label,
	): void {
		$resolved_url = null !== $image_url
		? $image_url
		: ( $attachment_id > 0 ? (string) wp_get_attachment_url( $attachment_id ) : '' );
		?>
		<div class="pwseo-media-picker" data-target="<?php echo esc_attr( $input_id ); ?>">
			<input type="hidden" name="<?php echo esc_attr( $input_name ); ?>" id="<?php echo esc_attr( $input_id ); ?>" value="<?php echo esc_attr( (string) $attachment_id ); ?>">
			<div class="pwseo-media-picker__preview"<?php echo '' === $resolved_url ? ' style="display:none"' : ''; ?>>
				<img src="<?php echo esc_url( $resolved_url ); ?>" alt="" class="pwseo-media-picker__image">
				<button type="button" class="button pwseo-media-picker__remove"><?php esc_html_e( 'Remove', 'presswow-seo' ); ?></button>
			</div>
			<button type="button" class="button pwseo-media-picker__select"<?php echo '' !== $resolved_url ? ' style="display:none"' : ''; ?>><?php echo esc_html( $select_label ); ?></button>
		</div>
		<?php
	}

	/**
	 * Render the shared entity CRUD list shell (Locations & Audiences).
	 *
	 * @param array{
	 *   title: string,
	 *   plural: string,
	 *   singular: string,
	 *   add_label: string,
	 *   empty_text: string,
	 *   extra_action?: array{url: string, label: string},
	 *   notices?: callable(): void,
	 * }                                                     $config      Page config.
	 * @param array<string, array<string, mixed>>            $items       Saved entities keyed by ID.
	 * @param callable(string, array<string, mixed>): void   $render_card Renders one accordion card.
	 * @param array<string, mixed>                           $empty_item  Blank item for the JS `<template>`.
	 */
	public static function render_entity_list_page(
		array $config,
		array $items,
		callable $render_card,
		array $empty_item,
	): void {
		$plural   = $config['plural'];
		$singular = $config['singular'];
		?>
		<div class="wrap">
			<div class="pwseo-<?php echo esc_attr( $plural ); ?>-header">
				<h1><?php echo esc_html( $config['title'] ); ?></h1>
				<div class="pwseo-<?php echo esc_attr( $plural ); ?>-header__actions">
		<?php if ( ! empty( $config['extra_action'] ) ) : ?>
						<a href="<?php echo esc_url( $config['extra_action']['url'] ); ?>" class="button button-secondary">
			<?php echo esc_html( $config['extra_action']['label'] ); ?>
						</a>
					<?php endif; ?>
					<button type="button" class="button button-primary" id="pwseo-add-<?php echo esc_attr( $singular ); ?>">
		<?php echo esc_html( $config['add_label'] ); ?>
					</button>
				</div>
			</div>

		<?php
		if ( isset( $config['notices'] ) ) {
			( $config['notices'] )();
		}
		?>

		<?php if ( empty( $items ) ) : ?>
				<div class="pwseo-<?php echo esc_attr( $plural ); ?>-empty" id="pwseo-<?php echo esc_attr( $plural ); ?>-empty">
					<p><?php echo esc_html( $config['empty_text'] ); ?></p>
				</div>
			<?php endif; ?>

			<div class="pwseo-<?php echo esc_attr( $plural ); ?>-list" id="pwseo-<?php echo esc_attr( $plural ); ?>-list">
		<?php
		foreach ( $items as $id => $item ) {
			$render_card( $id, $item );
		}
		?>
			</div>

			<template id="pwseo-<?php echo esc_attr( $singular ); ?>-template">
		<?php $render_card( '', $empty_item ); ?>
			</template>
		</div>
		<?php
	}
}
