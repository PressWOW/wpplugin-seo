<?php
/**
 * Feature interface.
 *
 * @package PressWOW\SEO\Contracts
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Contracts;

/**
 * Contract for SEO feature modules.
 *
 * All features are auto-discovered and always active.
 */
interface Feature_Interface {

	/**
	 * Register WordPress hooks for this feature.
	 *
	 * Called on both admin and frontend for all discovered features.
	 *
	 * @return void
	 */
	public function register_hooks(): void;
}
