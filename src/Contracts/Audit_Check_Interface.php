<?php
/**
 * Audit check interface.
 *
 * @package PressWOW\SEO\Contracts
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Contracts;

use PressWOW\SEO\Audit\Audit_Result;
use PressWOW\SEO\Audit\Url_Fetcher;

/**
 * Contract for individual SEO audit checks.
 */
interface Audit_Check_Interface {

	/**
	 * Get the unique check identifier.
	 *
	 * @return string
	 */
	public function get_id(): string;

	/**
	 * Get the category this check belongs to.
	 *
	 * @return string
	 */
	public function get_category(): string;

	/**
	 * Get the human-readable check name.
	 *
	 * @return string
	 */
	public function get_name(): string;

	/**
	 * Get a description of what this check does.
	 *
	 * @return string
	 */
	public function get_description(): string;

	/**
	 * Run the audit check against a URL.
	 *
	 * @param Url_Fetcher $fetcher URL fetcher with caching.
	 * @param string      $url     The URL being audited.
	 * @return Audit_Result
	 */
	public function run( Url_Fetcher $fetcher, string $url ): Audit_Result;
}
