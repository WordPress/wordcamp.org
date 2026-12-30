<?php
/**
 * Stands in for the Google Map block's cache functions, which aren't loaded under PHPUnit.
 */

namespace WordPressdotorg\MU_Plugins\Google_Map;

defined( 'WPINC' ) || die();

if ( ! function_exists( __NAMESPACE__ . '\get_cache_key' ) ) {
	/**
	 * A key for the given landing page.
	 */
	function get_cache_key( array $parts ): string {
		return 'events_2023_test_' . $parts['landing_page'];
	}

	/**
	 * The events, unchanged.
	 */
	function prepare_events( array $events ): array {
		return $events;
	}
}
