<?php
/**
 * Stands in for the Google Map block's `get_events()`, which isn't loaded under PHPUnit.
 *
 * Returns the events a test puts in `$GLOBALS['events_2023_test_events']`.
 */

namespace WordPressdotorg\MU_Plugins\Google_Map;

defined( 'WPINC' ) || die();

if ( ! function_exists( __NAMESPACE__ . '\get_events' ) ) {
	/**
	 * The events the test set.
	 *
	 * @return array
	 */
	function get_events() {
		return $GLOBALS['events_2023_test_events'] ?? array();
	}

	define( 'EVENTS_2023_TEST_GET_EVENTS', true );
}
