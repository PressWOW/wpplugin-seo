<?php
/**
 * Shared JSON-LD node builders and location/duration helpers.
 *
 * @package PressWOW\SEO\Schema
 */

declare( strict_types=1 );

namespace PressWOW\SEO\Schema;

use PressWOW\SEO\Options\Settings_Repository;

/**
 * Reusable builders for PostalAddress, ImageObject, locations, opening hours, and ISO 8601 durations.
 */
final class Schema_Nodes {

	/** @var array<string, string> */
	private const ADDRESS_MAP = array(
		'street'  => 'streetAddress',
		'city'    => 'addressLocality',
		'region'  => 'addressRegion',
		'postal'  => 'postalCode',
		'country' => 'addressCountry',
	);

	/** @var array<int, string> */
	private const DAY_NAMES = array( 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' );

	/** @var array<string, array<string, mixed>>|null */
	private static ?array $locations_cache = null;

	/** @return array<string, array<string, mixed>> */
	public static function get_valid_locations(): array {
		if ( ! has_action( 'switch_blog', array( self::class, 'reset_cache' ) ) ) {
			foreach ( array( 'switch_blog', 'update_option_pwseo_locations', 'add_option_pwseo_locations', 'delete_option_pwseo_locations' ) as $hook ) {
				add_action( $hook, array( self::class, 'reset_cache' ), 10, 0 );
			}
		}

		if ( null !== self::$locations_cache ) {
			return self::$locations_cache;
		}

		$raw   = Settings_Repository::shared()->array( 'pwseo_locations' );
		$valid = array();
		foreach ( $raw as $id => $location ) {
			if ( is_string( $id ) && is_array( $location ) ) {
				$valid[ $id ] = $location;
			}
		}

		self::$locations_cache = $valid;

		return $valid;
	}

	public static function reset_cache(): void {
		self::$locations_cache = null;
	}

	/** @param array<string, mixed> $location Location data. */
	public static function resolve_location_field( array $location, string $field, string $custom_flag, string $fallback ): string {
		$value = ! empty( $location[ $custom_flag ] ) ? trim( (string) ( $location[ $field ] ?? '' ) ) : '';

		return '' !== $value ? $value : $fallback;
	}

	/**
	 * @param array<string, mixed> $location Location data.
	 * @return array<string, string>|null
	 */
	public static function postal_address( array $location ): ?array {
		$street = trim( (string) ( $location['street'] ?? '' ) );
		$city   = trim( (string) ( $location['city'] ?? '' ) );

		if ( '' === $street && '' === $city ) {
			return null;
		}

		$address = array( '@type' => 'PostalAddress' );
		foreach ( self::ADDRESS_MAP as $source_key => $schema_prop ) {
			$value = trim( (string) ( $location[ $source_key ] ?? '' ) );
			if ( '' !== $value ) {
				$address[ $schema_prop ] = $value;
			}
		}

		return $address;
	}

	/** @param array<string, mixed> $location Location data. */
	public static function format_location_address( array $location ): string {
		$parts = array();
		foreach ( array_keys( self::ADDRESS_MAP ) as $key ) {
			$value = trim( (string) ( $location[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$parts[] = $value;
			}
		}

		return implode( ', ', $parts );
	}

	/**
	 * @param array<int, array<string, mixed>> $hours Weekly opening hours entries.
	 * @return array<int, array<string, mixed>>
	 */
	public static function opening_hours( array $hours ): array {
		$grouped = array();

		foreach ( $hours as $day_index => $day ) {
			if ( ! is_array( $day ) || ! empty( $day['closed'] ) || ! isset( self::DAY_NAMES[ $day_index ] ) ) {
				continue;
			}
			foreach ( is_array( $day['slots'] ?? null ) ? $day['slots'] : array() as $slot ) {
				if ( ! is_array( $slot ) ) {
					continue;
				}
				$open  = trim( (string) ( $slot['open'] ?? '' ) );
				$close = trim( (string) ( $slot['close'] ?? '' ) );
				if ( '' !== $open && '' !== $close ) {
					$day_name                                   = self::DAY_NAMES[ $day_index ];
					$grouped[ "{$open}-{$close}" ][ $day_name ] = $day_name;
				}
			}
		}

		$specs = array();
		foreach ( $grouped as $time_key => $days ) {
			$days                 = array_values( $days );
			list( $open, $close ) = explode( '-', $time_key );
			$specs[]              = array(
				'@type'     => 'OpeningHoursSpecification',
				'dayOfWeek' => count( $days ) === 1 ? $days[0] : $days,
				'opens'     => $open,
				'closes'    => $close,
			);
		}

		return $specs;
	}

	/**
	 * @param array<int, array<string, mixed>> $areas Service area entries.
	 * @return array<int, array<string, string>>
	 */
	public static function service_areas( array $areas ): array {
		$result = array();
		foreach ( $areas as $area ) {
			if ( ! is_array( $area ) ) {
				continue;
			}
			$name = trim( (string) ( $area['name'] ?? '' ) );
			if ( '' !== $name ) {
				$area_type = trim( (string) ( $area['type'] ?? 'City' ) );
				$result[]  = array(
					'@type' => '' !== $area_type ? $area_type : 'City',
					'name'  => $name,
				);
			}
		}

		return $result;
	}

	/** @param array<string, mixed> $location Location data. */
	public static function service_areas_text( array $location ): string {
		$areas = is_array( $location['service_areas'] ?? null ) ? self::service_areas( $location['service_areas'] ) : array();

		return implode( ', ', array_column( $areas, 'name' ) );
	}

	/**
	 * Parse an ISO 8601 duration, HH:MM:SS, MM:SS, or raw minutes/seconds string into ISO 8601 (PT...) or total seconds.
	 *
	 * @param string $value        Raw duration string.
	 * @param bool   $bare_minutes When true, bare integer is treated as minutes (recipes); when false, as seconds (videos).
	 */
	public static function parse_duration_seconds( string $value, bool $bare_minutes = false ): ?int {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}
		if ( preg_match( '/^PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/i', $value, $m ) && ( '' !== ( $m[1] ?? '' ) || '' !== ( $m[2] ?? '' ) || '' !== ( $m[3] ?? '' ) ) ) {
			$total = ( (int) ( $m[1] ?? 0 ) * 3600 ) + ( (int) ( $m[2] ?? 0 ) * 60 ) + (int) ( $m[3] ?? 0 );
			return $total > 0 ? $total : null;
		}
		if ( preg_match( '/^(\d+):(\d{1,2}):(\d{1,2})$/', $value, $m ) ) {
			$total = ( (int) $m[1] * 3600 ) + ( (int) $m[2] * 60 ) + (int) $m[3];
			return $total > 0 ? $total : null;
		}
		if ( preg_match( '/^(\d+):(\d{1,2})$/', $value, $m ) ) {
			$total = ( (int) $m[1] * 60 ) + (int) $m[2];
			return $total > 0 ? $total : null;
		}
		if ( preg_match( '/^\d+$/', $value ) ) {
			$num = (int) $value;
			return $num > 0 ? ( $bare_minutes ? $num * 60 : $num ) : null;
		}

		return null;
	}

	/** Convert a raw duration string into ISO 8601 (`PT...`) format, preserving valid `PT...` inputs. */
	public static function format_duration_iso8601( string $value, bool $bare_minutes = true ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		if ( preg_match( '/^PT(?:\d+H)?(?:\d+M)?(?:\d+S)?$/i', $value ) && 'PT' !== strtoupper( $value ) ) {
			return strtoupper( $value );
		}

		$seconds = self::parse_duration_seconds( $value, $bare_minutes );
		if ( null === $seconds ) {
			return 1 === preg_match( '/^\d+$/', $value ) ? '' : $value;
		}

		$h   = intdiv( $seconds, 3600 );
		$m   = intdiv( $seconds % 3600, 60 );
		$s   = $seconds % 60;
		$iso = 'PT' . ( $h > 0 ? "{$h}H" : '' ) . ( $m > 0 ? "{$m}M" : '' ) . ( $s > 0 ? "{$s}S" : '' );

		return 'PT' !== $iso ? $iso : '';
	}

	/**
	 * @param array<string, mixed> $meta Optional attachment metadata (width/height).
	 * @return array<string, mixed>
	 */
	public static function image_object( string $id, string $url, array $meta = array(), string $caption = '' ): array {
		$node   = array(
			'@type'      => 'ImageObject',
			'@id'        => $id,
			'url'        => $url,
			'contentUrl' => $url,
		);
		$width  = (int) ( $meta['width'] ?? 0 );
		$height = (int) ( $meta['height'] ?? 0 );

		if ( $width > 0 ) {
			$node['width'] = $width;
		}
		if ( $height > 0 ) {
			$node['height'] = $height;
		}
		if ( '' !== $caption ) {
			$node['caption'] = $caption;
		}

		return $node;
	}

	/** @return array<string, mixed> */
	public static function image_object_from_attachment( string $id, int $attachment_id, string $url ): array {
		$raw_meta = wp_get_attachment_metadata( $attachment_id );
		$raw_cap  = wp_get_attachment_caption( $attachment_id );

		return self::image_object(
			$id,
			$url,
			is_array( $raw_meta ) ? $raw_meta : array(),
			is_string( $raw_cap ) ? $raw_cap : ''
		);
	}
}
