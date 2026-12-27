<?php
/**
 * Admin feature interface.
 *
 * @package PressWOW\SEO\Contracts
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Contracts;

/**
 * Contract for SEO features that register admin-only hooks.
 */
interface Admin_Feature_Interface {

	/**
	 * Register admin-only WordPress hooks for this feature.
	 *
	 * Called only when is_admin() is true.
	 *
	 * @return void
	 */
	public function register_admin_hooks(): void;
}
