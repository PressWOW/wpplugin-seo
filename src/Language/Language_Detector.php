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
 * Detects the active language plugin and returns the matching provider.
 */
class Language_Detector {

	public function detect(): Language_Provider_Interface {
		if ( defined( 'PWMLANG_VERSION' ) && function_exists( 'pwmlang_get_languages' ) ) {
			return new PressWOW_Multilanguage_Provider();
		}

		return new Null_Provider();
	}
}
