<?php

namespace WordCamp\Page_Cache;

defined( 'WPINC' ) || die();

/*
 * WP Super Cache deletes the whole site's page cache whenever a published post of any type is saved, because
 * `$wp_cache_clear_on_post_edit` is on in `wp-cache-config.php`. That includes types that no page shows. On
 * the root site of events.wordpress.org, it also deletes the pages of every event and group below it.
 *
 * This is an mu-plugin rather than something in `wp-super-cache-plugins/`, so that it's also loaded for cron and
 * WP-CLI, where `advanced-cache.php` returns early.
 */
add_filter( 'wp_super_cache_clear_post_cache', __NAMESPACE__ . '\skip_types_no_page_shows', 10, 2 );

/**
 * Get the post types that can be saved without any cached page becoming outdated.
 *
 * This is a list, rather than a check for `public => false`, because some non-public types do affect pages. For
 * example, `tix_attendee` and `tix_ticket` change what's left on the tickets page. Any type that isn't listed
 * keeps clearing the cache.
 *
 * Only add a type if nothing that a logged-out visitor can load depends on it.
 *
 * @return string[]
 */
function get_types_no_page_shows() {
	return array(
		'feedback',  // Jetpack form responses. Read in wp-admin.
		'tix_email', // CampTix Notify jobs. Read by the cron job that sends them.
	);
}

/**
 * Keep the page cache when saving a post that no page shows.
 *
 * Trashing and deleting still clear it. Jetpack can show a response back to whoever sent it, on a URL that's
 * unique to that response, and a copy of that page shouldn't outlive the response.
 *
 * @param bool     $clear Whether to clear the cache.
 * @param \WP_Post $post  The post being saved.
 *
 * @return bool
 */
function skip_types_no_page_shows( $clear, $post ) {
	if ( doing_action( 'wp_trash_post' ) || doing_action( 'delete_post' ) ) {
		return $clear;
	}

	if ( in_array( $post->post_type, get_types_no_page_shows(), true ) ) {
		return false;
	}

	return $clear;
}
