<?php

namespace WordCamp\Sunrise;
defined( 'WPINC' ) || die();


/*
 * Matches `2020-foo.narnia.wordcamp.org/`, with or without additional `REQUEST_URI` params.
 */
const PATTERN_YEAR_DOT_CITY_DOMAIN_PATH = '
	@ ^
	( \d{4} [\w-]* )           # Capture the year, plus any optional extra identifier.
	\.
	( [\w-]+ )                 # Capture the city.
	\.
	( wordcamp | buddycamp )   # Capture the second-level domain.
	\.
	( org | test )             # Capture the top level domain.
	/
	@ix
';

/*
 * Matches `narnia.wordcamp.org/2020-foo/`, with or without additional `REQUEST_URI` params.
 */
const PATTERN_CITY_SLASH_YEAR_DOMAIN_PATH = '
	@ ^
	( [\w-]+ )                 # Capture the city.
	\.
	( wordcamp | buddycamp )   # Capture the second-level domain.
	\.
	( org | test )             # Capture the top-level domain.
	( / \d{4} [\w-]* / )       # Capture the site path (the year, plus any optional extra identifier).
	@ix
';

/*
 * Matches a request URI like `/2020/2019/save-the-date-for-wordcamp-vancouver-2020/`.
 */
const PATTERN_CITY_SLASH_YEAR_REQUEST_URI_WITH_DUPLICATE_DATE = '
	@ ^
	( / \d{4} [\w-]* / )   # Capture the site path (the year, plus any optional extra identifier).

	(                      # Capture the `/%year%/%monthnum%/%day%/` permastruct tags.
		[0-9]{4} /         # The year is required.

		(?:                # The month and day are optional.
			[0-9]{2} /
		){0,2}
	)

	(.+)                   # Capture the slug.
	$ @ix
';

/*
 * Matches a URL path like '/vancouver/2023/diversity-day/`.
 *
 * These are used by the `events.wordpress.org` network.
 */
const PATTERN_CITY_YEAR_TYPE_PATH = '
	@ ^
	/
	( [\w-]+ )    # Capture the city.
	/
	( \d{4} )     # Capture the year.
	/
	( [\w-]+ )    # Capture the event type.
	/?
	@ix
';

/*
 * Matches a URL path like '/vancouver/`.
 *
 * These are used by the `campus.wordpress.org` network.
 */
const PATTERN_CITY_PATH = '
	@ ^
	/
	( [\w-]+ )    # Capture the city.
	/?
	@ix
';

/*
 * Matches a URL path like `/group/sunshine-coast-qld/`.
 *
 * These are used by the `events.wordpress.org` network.
 */
const PATTERN_GROUP_PATH = '
	@ ^
	/ group /
	( [\w-]+ )    # Capture the group slug.
	/?
	@ix
';

/**
 * Load the sunrise file for the current network.
 */
function load_network_sunrise() {
	switch ( SITE_ID_CURRENT_SITE ) {
		case GROUPS_NETWORK_ID:
			require __DIR__ . '/sunrise-groups.php';
			break;

		case CAMPUS_NETWORK_ID:
			// Intentional Fall through. Load Events plugins for now.
		case EVENTS_NETWORK_ID:
			require __DIR__ . '/sunrise-events.php';
			break;

		case WORDCAMP_NETWORK_ID:
		default:
			require __DIR__ . '/sunrise-wordcamp.php';
			break;
	}
}

/**
 * Get the TLD for the current environment.
 *
 * @return string
 */
function get_top_level_domain() {
	return 'local' === WORDCAMP_ENVIRONMENT ? 'test' : 'org';
}

/**
 * Get the port to append to a redirect URL's host, if any.
 *
 * The local Docker stack can bind HTTPS to a non-standard host port so it can
 * run alongside another environment that wants 443 (`WORDCAMP_HTTPS_PORT` in
 * `.env` -- see `.docker/readme.md`). Redirects built by hand here have to
 * carry it, or they send the browser to a port nothing is listening on.
 *
 * `WORDCAMP_LOCAL_URL_PORT` is defined only by `.docker/wp-config.php`, and is
 * an empty string on the default port, so this is a no-op in production and
 * under PHPUnit.
 *
 * @return string e.g. `:8443`, or `''`.
 */
function get_url_port(): string {
	return defined( 'WORDCAMP_LOCAL_URL_PORT' ) ? WORDCAMP_LOCAL_URL_PORT : '';
}

/**
 * Get the Network ID for a given domain (and optionally a request path).
 *
 * The events and groups networks share a hostname (`events.wordpress.org`),
 * so for that host the request path is also needed to disambiguate. Anything
 * under `/group/` routes to the groups network; everything else routes to the
 * events network. For the other hosts the path argument is ignored.
 *
 * The path is optional so existing callers that only have a hostname (e.g.
 * `wcpt-wordcamp/wordcamp-new-site.php` creating a new WordCamp site) keep
 * working without changes.
 *
 * @param string $domain The domain to check.
 * @param string $path   Optional. The request path, used to disambiguate the
 *                       events/groups networks on shared `events.wordpress.org`.
 * @return int The Network ID.
 */
function get_domain_network_id( string $domain, string $path = '' ): int {
	$tld = get_top_level_domain();

	switch ( $domain ) {
		case "campus.wordpress.{$tld}":
			return CAMPUS_NETWORK_ID;

		case "events.wordpress.{$tld}":
			if ( '' !== $path && 1 === preg_match( PATTERN_GROUP_PATH, $path ) ) {
				return GROUPS_NETWORK_ID;
			}
			return EVENTS_NETWORK_ID;

		default:
			return WORDCAMP_NETWORK_ID;
	}
}

/**
 * Look up the current URL for a site that was previously at the given domain/path.
 *
 * When a site's domain or path is changed, the old URL is stored in `blogmeta`
 * by the `site-url-history` mu-plugin. This queries that data so the caller can
 * redirect old URLs to the current location.
 *
 * @param string $domain The requested domain.
 * @param string $path   The requested path.
 *
 * @return string|false The new URL to redirect to, or false if no match.
 */
function get_renamed_site_url( string $domain, string $path ) {
	global $wpdb;

	$old_home_url = 'https://' . $domain . trailingslashit( $path );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sunrise runs before caching is available.
	$site = $wpdb->get_row( $wpdb->prepare(
		"SELECT b.domain, b.path
		FROM {$wpdb->blogmeta} bm
		JOIN {$wpdb->blogs} b ON b.blog_id = bm.blog_id
		WHERE bm.meta_key = 'old_home_url'
			AND bm.meta_value = %s
			AND b.public = 1
			AND b.deleted = 0
		LIMIT 1",
		$old_home_url
	) );

	if ( ! $site ) {
		return false;
	}

	return 'https://' . $site->domain . get_url_port() . $site->path;
}

/**
 * Get the current URL for any page of a group site that has since been renamed.
 *
 * `get_renamed_site_url()` only matches a site's old home URL exactly, so a
 * link deeper into a renamed group (an event, the About page) would find
 * nothing. This looks the group up by its old `/group/{slug}/` path, and
 * keeps the rest of the path under the new one.
 *
 * @param string $domain Request domain.
 * @param string $path   Request path, without the query string.
 *
 * @return string|false The URL on the renamed group, or false if no group used that slug.
 */
function get_renamed_group_url( string $domain, string $path ) {
	if ( 1 !== preg_match( '#^(/group/[\w-]+)(?:/(.*))?$#', $path, $matches ) ) {
		return false;
	}

	$home = get_renamed_site_url( $domain, $matches[1] );

	if ( ! $home ) {
		return false;
	}

	return $home . ( $matches[2] ?? '' );
}


/**
 * Get the canonical URL for a flagship city whose next site is created before the current edition is over.
 *
 * The sites for next year's flagship camps -- and sometimes a placeholder for the year after that -- are
 * often created well before the current edition is over. Until then, both the canonical redirect and the
 * "latest site" banner should stay on the listed path rather than advancing to an event that hasn't
 * happened yet. The dates are maintained here, in one place, for both callers to share.
 *
 * See also `get_canonical_year_url()` and `WordCamp\Latest_Site_Hints\get_latest_home_url()`.
 *
 * @param string $domain
 *
 * @return string|false The canonical URL, or false if the domain has no active special case.
 */
function get_flagship_canonical_url( $domain ) {
	$tld = get_top_level_domain();

	$upcoming = array(
		"europe.wordcamp.$tld" => array(
			'until' => '2026-06-20',
			'path'  => '/2026/',
		),
		"us.wordcamp.$tld"     => array(
			'until' => '2026-09-02',
			'path'  => '/2026/',
		),
		"asia.wordcamp.$tld"   => array(
			'until' => '2026-04-25',
			'path'  => '/2026/',
		),
	);

	$flagship = $upcoming[ $domain ] ?? null;

	if ( $flagship && time() <= strtotime( $flagship['until'] ) ) {
		return "https://{$domain}" . get_url_port() . $flagship['path'];
	}

	return false;
}

/**
 * Get the IDs of the sites whose camp was cancelled, cached for an hour.
 *
 * A site can belong to more than one camp, so it only counts when all of them were cancelled.
 *
 * This is a query of its own because HyperDB picks a server by table, and `sunrise.php` runs too early for `get_posts()`.
 *
 * @return int[]
 */
function get_cancelled_site_ids(): array {
	global $wpdb;

	$site_ids = wp_cache_get( 'cancelled_site_ids', 'site-options' );

	if ( is_array( $site_ids ) ) {
		return $site_ids;
	}

	$prefix = $wpdb->get_blog_prefix( WORDCAMP_ROOT_BLOG_ID );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The prefix comes from `get_blog_prefix()`.
	$site_ids = $wpdb->get_col( "
		SELECT site_id.meta_value
		FROM {$prefix}posts AS camp
		JOIN {$prefix}postmeta AS site_id ON site_id.post_id = camp.ID
		WHERE
			camp.post_type = 'wordcamp' AND
			camp.post_status != 'trash' AND
			site_id.meta_key IN ( '_site_id', '_secondary_site_id' )
		GROUP BY site_id.meta_value
		HAVING SUM( camp.post_status != 'wcpt-cancelled' ) = 0"
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	$site_ids = array_filter( array_map( 'absint', $site_ids ) );

	wp_cache_set( 'cancelled_site_ids', $site_ids, 'site-options', HOUR_IN_SECONDS );

	return $site_ids;
}

load_network_sunrise();
