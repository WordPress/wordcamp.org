<?php
/**
 * Group-level location data.
 *
 * A location belongs to the group site, rather than to any particular event.
 * Event venues and online access details remain in GatherPress.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Group_Location;

use WP_Error;

defined( 'WPINC' ) || die();

const TYPE_META_KEY    = 'wporg_group_location_type';
const CITY_META_KEY    = 'wporg_group_location_city';
const COUNTRY_META_KEY = 'wporg_group_location_country';

// Set when an in-person group also meets online.
const ALSO_ONLINE_META_KEY = 'wporg_group_location_also_online';

const TYPE_PHYSICAL = 'physical';
const TYPE_ONLINE   = 'online';

/**
 * Missing metadata is treated as an unspecified location.
 *
 * Whatever is stored is reported back verbatim, including a country code that no
 * longer resolves to a name. Collapsing that to `null` would leave the settings
 * form with no location selected, so the next save of any other field would post
 * `location: null` and silently wipe the city and country. Validation belongs on
 * the write path, in `normalize_location()`.
 */
function get_location( int $site_id = 0 ): ?array {
	$site_id = $site_id ?: get_current_blog_id();
	$type    = (string) get_site_meta( $site_id, TYPE_META_KEY, true );

	if ( TYPE_ONLINE === $type ) {
		return array( 'type' => TYPE_ONLINE );
	}

	if ( TYPE_PHYSICAL !== $type ) {
		return null;
	}

	$city         = trim( (string) get_site_meta( $site_id, CITY_META_KEY, true ) );
	$country_code = strtoupper( (string) get_site_meta( $site_id, COUNTRY_META_KEY, true ) );

	if ( '' === $city && '' === $country_code ) {
		return null;
	}

	return array(
		'type'        => TYPE_PHYSICAL,
		'city'        => $city,
		'countryCode' => $country_code,
		'alsoOnline'  => (bool) get_site_meta( $site_id, ALSO_ONLINE_META_KEY, true ),
	);
}

/**
 * Build localized country options for the group settings form.
 */
function get_country_options(): array {
	return array_values(
		array_map(
			static function ( array $country ): array {
				return array(
					'code' => $country['alpha2'],
					'name' => $country['name'],
				);
			},
			wcorg_get_countries()
		)
	);
}

/**
 * Normalize and validate a submitted location.
 *
 * Online locations contain only their type; physical locations require a city or area and a recognized country,
 * and can also be online.
 */
function normalize_location( array $location ): array|WP_Error {
	$type = sanitize_key( $location['type'] ?? '' );

	if ( TYPE_ONLINE === $type ) {
		return array( 'type' => TYPE_ONLINE );
	}

	if ( TYPE_PHYSICAL !== $type ) {
		return new WP_Error(
			'wporg_groups_invalid_location_type',
			__( 'Choose an in-person or online location.', 'wordcamporg' ),
			array( 'status' => 400 )
		);
	}

	$city         = trim( sanitize_text_field( $location['city'] ?? '' ) );
	$country_code = strtoupper( sanitize_text_field( $location['countryCode'] ?? '' ) );

	if ( '' === $city || '' === $country_code ) {
		return new WP_Error(
			'wporg_groups_incomplete_location',
			__( 'A city or area and a country are required for an in-person group.', 'wordcamporg' ),
			array( 'status' => 400 )
		);
	}

	if ( ! wcorg_get_country_name_from_code( $country_code ) ) {
		return new WP_Error(
			'wporg_groups_invalid_country',
			__( 'Choose a valid country.', 'wordcamporg' ),
			array( 'status' => 400 )
		);
	}

	return array(
		'type'        => TYPE_PHYSICAL,
		'city'        => $city,
		'countryCode' => $country_code,
		'alsoOnline'  => rest_sanitize_boolean( $location['alsoOnline'] ?? false ),
	);
}

/**
 * Persist a normalized location for the current group.
 *
 * Saving an online location removes any stale in-person metadata.
 */
function save_location( array $location ): void {
	$site_id = get_current_blog_id();

	update_site_meta( $site_id, TYPE_META_KEY, $location['type'] );

	if ( TYPE_ONLINE === $location['type'] ) {
		delete_site_meta( $site_id, CITY_META_KEY );
		delete_site_meta( $site_id, COUNTRY_META_KEY );
		delete_site_meta( $site_id, ALSO_ONLINE_META_KEY );

		return;
	}

	update_site_meta( $site_id, CITY_META_KEY, $location['city'] );
	update_site_meta( $site_id, COUNTRY_META_KEY, $location['countryCode'] );
	update_site_meta( $site_id, ALSO_ONLINE_META_KEY, (int) $location['alsoOnline'] );
}

/**
 * Remove all location metadata for the current group.
 */
function clear_location(): void {
	$site_id = get_current_blog_id();

	delete_site_meta( $site_id, TYPE_META_KEY );
	delete_site_meta( $site_id, CITY_META_KEY );
	delete_site_meta( $site_id, COUNTRY_META_KEY );
	delete_site_meta( $site_id, ALSO_ONLINE_META_KEY );
}

/**
 * Build the public location label, or an empty string when unspecified.
 *
 * A stored country code that no longer resolves is dropped from the label rather
 * than shown as a bare code or an empty half of "City, ".
 */
function get_location_label( int $site_id = 0 ): string {
	$location = get_location( $site_id );

	if ( null === $location ) {
		return '';
	}

	if ( TYPE_ONLINE === $location['type'] ) {
		return __( 'Online', 'wordcamporg' );
	}

	$city         = $location['city'];
	$country_name = (string) wcorg_get_country_name_from_code( $location['countryCode'] );

	if ( '' === $city || '' === $country_name ) {
		$label = $city . $country_name;
	} else {
		$label = sprintf(
			/* translators: 1: city name, 2: country name. */
			__( '%1$s, %2$s', 'wordcamporg' ),
			$city,
			$country_name
		);
	}

	if ( '' === $label || ! $location['alsoOnline'] ) {
		return $label;
	}

	return sprintf(
		/* translators: %s: where a group meets in person, e.g. "Riverside, United States". */
		__( '%s · Online', 'wordcamporg' ),
		$label
	);
}
