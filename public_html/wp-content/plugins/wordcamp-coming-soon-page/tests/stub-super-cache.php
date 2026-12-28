<?php

/**
 * Stand-in for the WP Super Cache function, which isn't loaded in tests. It records the site IDs it's called with.
 */

if ( ! function_exists( 'wp_cache_clear_cache' ) ) {
	/**
	 * Record the call instead of deleting files.
	 *
	 * @param int $blog_id
	 */
	function wp_cache_clear_cache( $blog_id = 0 ) {
		$GLOBALS['wccsp_test_cleared_sites'][] = $blog_id;
	}
}
