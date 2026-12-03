<?php
/**
 * The page listing every event a member attended, at `/attended-events/` on
 * each group's site (#2489).
 *
 * The group's front page shows the two most recent and links here, so a long
 * history has room without pushing the rest of the front page down.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Attended_Events;

defined( 'WPINC' ) || die();

const QUERY_VAR = 'wporg_attended_events';
const PATH      = 'attended-events';

/** Registers the route and what the page needs around it. */
function bootstrap(): void {
	add_action( 'init', __NAMESPACE__ . '\register_rewrite_rule' );
	add_filter( 'query_vars', __NAMESPACE__ . '\add_query_var' );
	add_action( 'template_redirect', __NAMESPACE__ . '\prepare_request' );
	add_filter( 'redirect_canonical', __NAMESPACE__ . '\keep_url' );
	add_filter( 'document_title_parts', __NAMESPACE__ . '\filter_title' );
}

/**
 * Adds the rewrite rule, flushing the stored rules when it's missing.
 *
 * Same approach as `Event_Flyer\register_rewrite_rules()`, so a deploy needs
 * no manual flush on each group's site.
 */
function register_rewrite_rule(): void {
	$pattern = '^' . PATH . '/?$';
	$query   = 'index.php?' . QUERY_VAR . '=1';

	add_rewrite_rule( $pattern, $query, 'top' );

	$stored = get_option( 'rewrite_rules' );
	if ( is_array( $stored ) && ( $stored[ $pattern ] ?? null ) !== $query ) {
		delete_option( 'rewrite_rules' );
	}
}

/**
 * Makes the query var public.
 *
 * @param string[] $query_vars Public query variables.
 * @return string[]
 */
function add_query_var( array $query_vars ): array {
	$query_vars[] = QUERY_VAR;

	return $query_vars;
}

/** Whether this request is for the attended-events page. */
function is_attended_events_request(): bool {
	return '' !== (string) get_query_var( QUERY_VAR );
}

/** The page's URL on the current group's site. */
function get_url(): string {
	return home_url( '/' . PATH . '/' );
}

/** Sends logged-out visitors to log in, and keeps the personal page out of caches and search. */
function prepare_request(): void {
	if ( ! is_attended_events_request() ) {
		return;
	}

	if ( ! is_user_logged_in() ) {
		auth_redirect();
	}

	nocache_headers();
	add_filter( 'wp_robots', 'wp_robots_no_robots' );
}

/**
 * Keeps the page on its own URL rather than the front page's.
 *
 * @param string|false $redirect_url Proposed canonical URL.
 * @return string|false
 */
function keep_url( $redirect_url ) {
	return is_attended_events_request() ? false : $redirect_url;
}

/**
 * Names the page in the browser tab.
 *
 * @param array<string, string> $parts Document title parts.
 * @return array<string, string>
 */
function filter_title( array $parts ): array {
	if ( is_attended_events_request() ) {
		$parts['tagline'] = $parts['title'] ?? '';
		$parts['title']   = __( 'Events I attended', 'wordcamporg' );
	}

	return $parts;
}
