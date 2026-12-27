<?php
/**
 * Language plugin detector.
 *
 * @package PressWOW\SEO\Language
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Language;

use PressWOW\SEO\Contracts\Language_Provider_Interface;

/**
 * Detects the active language plugin and returns the appropriate provider.
 */
class Language_Detector {

	/**
	 * Detect the active language plugin and return the appropriate provider.
	 *
	 * Checks in priority order:
	 * 1. PressWOW Multi-Language
	 * 2. Polylang
	 * 3. Null (fallback)
	 *
	 * @return Language_Provider_Interface
	 */
	public function detect(): Language_Provider_Interface {
		if ( defined( 'PWMLANG_VERSION' ) && function_exists( 'pwmlang_get_languages' ) ) {
			return new PressWOW_Multilanguage_Provider();
		}

		// Polylang detection.
		if ( defined( 'POLYLANG_VERSION' ) && function_exists( 'pll_languages_list' ) ) {
			return new Polylang_Provider();
		}

		// Fallback: no language plugin.
		return new Null_Provider();
	}
}
