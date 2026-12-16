<?php
/**
 * The page listing every event a member attended, at `/attended-events/` on
 * each group's site (#2489).
 *
 * The group's front page shows the two most recent and links here, so a long
 * history has room without pushing the rest of the front page down. The page
 * is the events archive's card grid and pagination, over a main query cut down
 * to the dates the member attended.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Attended_Events;

defined( 'WPINC' ) || die();

use WP_Query;
use function WordCamp\Groups\Frontend\My_Events\get_past_events;

const QUERY_VAR       = 'wporg_attended_events';
const DATES_QUERY_VAR = 'wporg_attended_dates';
const PATH            = 'attended-events';

// A multiple of the grid's three columns.
const PER_PAGE = 12;

/** Registers the route and what the page needs around it. */
function bootstrap(): void {
	add_action( 'init', __NAMESPACE__ . '\register_rewrite_rules' );
	add_filter( 'query_vars', __NAMESPACE__ . '\add_query_var' );
	add_filter( 'request', __NAMESPACE__ . '\filter_request' );

	// Ahead of GatherPress (10), which reads the list type set here.
	add_action( 'pre_get_posts', __NAMESPACE__ . '\prepare_query', 5 );

	// After the recurring-events extension (30), whose occurrence join it narrows.
	add_filter( 'posts_clauses', __NAMESPACE__ . '\restrict_to_attended_dates', 40, 2 );

	add_action( 'template_redirect', __NAMESPACE__ . '\prepare_request' );
	add_filter( 'redirect_canonical', __NAMESPACE__ . '\keep_url' );
	add_filter( 'document_title_parts', __NAMESPACE__ . '\filter_title' );
}

/**
 * The page's rewrite rules, keyed by pattern: the list, and its later pages.
 *
 * @return array<string, string>
 */
function get_rewrite_rules(): array {
	return array(
		'^' . PATH . '/?$'                   => 'index.php?' . QUERY_VAR . '=1',
		'^' . PATH . '/page/([0-9]+)/?$' => 'index.php?' . QUERY_VAR . '=1&paged=$matches[1]',
	);
}

/**
 * Adds the rewrite rules, flushing the stored rules when they're missing.
 *
 * Same approach as `Event_Flyer\register_rewrite_rules()`, so a deploy needs
 * no manual flush on each group's site.
 */
function register_rewrite_rules(): void {
	$stored = get_option( 'rewrite_rules' );

	foreach ( get_rewrite_rules() as $pattern => $query ) {
		add_rewrite_rule( $pattern, $query, 'top' );

		if ( is_array( $stored ) && ( $stored[ $pattern ] ?? null ) !== $query ) {
			delete_option( 'rewrite_rules' );
			$stored = null;
		}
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

/**
 * Drops the query var unless the request came through the route.
 *
 * It has to be public for the rewrite rule to set it, but
 * `?wporg_attended_events=1` on another page shouldn't make it act like this one.
 *
 * @param array<string, mixed> $query_vars Parsed query variables.
 * @return array<string, mixed>
 */
function filter_request( array $query_vars ): array {
	global $wp;

	if ( isset( $query_vars[ QUERY_VAR ] ) && ! isset( get_rewrite_rules()[ $wp->matched_rule ?? '' ] ) ) {
		unset( $query_vars[ QUERY_VAR ] );
	}

	return $query_vars;
}

/** Whether this request is for the attended-events page. */
function is_attended_events_request(): bool {
	return ! empty( get_query_var( QUERY_VAR ) );
}

/** The page's URL on the current group's site. */
function get_url(): string {
	return home_url( '/' . PATH . '/' );
}

/**
 * Turns the page's main query into the member's attended dates, newest first.
 *
 * A past-events query, so the events archive's sorting and the recurring
 * extension's one-row-per-date join apply, limited here to the member's
 * events and, in `restrict_to_attended_dates()`, to the dates they went to.
 * Nobody logged in, or nothing attended, matches nothing.
 *
 * @param WP_Query $query The query being prepared.
 */
function prepare_query( WP_Query $query ): void {
	if ( empty( $query->get( QUERY_VAR ) ) ) {
		return;
	}

	$dates = get_past_events( get_current_user_id() );

	$query->set( 'post_type', 'gatherpress_event' );
	$query->set( 'gatherpress_event_query', 'past' );
	$query->set( 'orderby', 'datetime' );
	$query->set( 'order', 'DESC' );
	$query->set( 'posts_per_page', PER_PAGE );
	$query->set( 'ignore_sticky_posts', true );
	$query->set( 'post__in', $dates ? array_values( array_unique( array_column( $dates, 'event_id' ) ) ) : array( 0 ) );
	$query->set( DATES_QUERY_VAR, $dates );
}

/**
 * Keeps only the dates the member attended out of each event's dates.
 *
 * `post__in` alone would list every past date of a series they went to once.
 * A plain event has no occurrence row, so its recurrence id reads as empty,
 * as it does in the member's RSVP.
 *
 * @param array<string, string> $clauses SQL clauses.
 * @param WP_Query              $query   The query being run.
 * @return array<string, string>
 */
function restrict_to_attended_dates( array $clauses, WP_Query $query ): array {
	$dates = $query->get( DATES_QUERY_VAR );

	// Set by the extension when it has joined its occurrence rows as `gpre_occ_query`.
	if ( ! $dates || ! is_array( $dates ) || ! $query->get( 'gpre_occurrence_query' ) ) {
		return $clauses;
	}

	global $wpdb;

	$pairs = array_map(
		static fn( array $date ): string => $wpdb->prepare( '(%d, %s)', $date['event_id'], $date['recurrence_id'] ),
		$dates
	);

	$clauses['where'] .= " AND ( {$wpdb->posts}.ID, COALESCE( gpre_occ_query.recurrence_id, '' ) ) IN ( " . implode( ', ', $pairs ) . ' )';

	return $clauses;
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
 * Names the page in the browser tab, keeping the page number on later pages.
 *
 * @param array<string, string> $parts Document title parts.
 * @return array<string, string>
 */
function filter_title( array $parts ): array {
	// A page past the end is a 404, and keeps the 404 title.
	if ( is_attended_events_request() && ! is_404() ) {
		$parts = array_merge(
			array( 'title' => __( 'Events I attended', 'wordcamporg' ) ),
			array_intersect_key( $parts, array( 'page' => true ) ),
			array( 'site' => get_bloginfo( 'name', 'display' ) )
		);
	}

	return $parts;
}
