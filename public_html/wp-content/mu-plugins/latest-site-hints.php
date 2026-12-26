<?php

namespace WordCamp\Latest_Site_Hints;
use function WordCamp\Sunrise\{ get_cancelled_site_ids, get_flagship_canonical_url, get_url_port };
use const WordCamp\Sunrise\{ PATTERN_YEAR_DOT_CITY_DOMAIN_PATH, PATTERN_CITY_SLASH_YEAR_DOMAIN_PATH, PATTERN_CITY_YEAR_TYPE_PATH };

defined( 'WPINC' ) || die();

wp_cache_add_non_persistent_groups( 'latest-site-hints' );

add_action( 'wp', __NAMESPACE__ . '\maybe_add_latest_site_hints' );
add_filter( 'jetpack_contact_form_html', __NAMESPACE__ . '\maybe_disable_contact_form' );

/*
 * Close comments and pings on past sites to prevent spam.
 *
 * These are registered for every request, rather than from `maybe_add_latest_site_hints()`, because
 * comments and pingbacks also arrive through `wp-comments-post.php` and `xmlrpc.php`, which never fire `wp`.
 */
add_filter( 'comments_open', __NAMESPACE__ . '\close_discussion_on_past_sites' );
add_filter( 'pings_open', __NAMESPACE__ . '\close_discussion_on_past_sites' );

/**
 * If user or bot visits WordCamp site that has newer site for the same city,
 * add some hints for guiding them visit the latest site.
 */
function maybe_add_latest_site_hints() {
	if ( ! get_newer_site_url() ) {
		return;
	}

	// Hook in before `WordPressdotorg\SEO\Canonical::rel_canonical_link()`, so that callback can be removed.
	add_action( 'wp_head', __NAMESPACE__ . '\canonical_link_past_home_pages_to_current_year', 9 );

	/*
	 * Add a banner linking to the latest WordCamp. It prints in the normal document flow at
	 * `wp_body_open`; the `wp_footer` hook is a fallback (a bottom-anchored bar) for the request
	 * where `wp_body_open` never fires.
	 */
	add_action( 'wp_head', __NAMESPACE__ . '\add_notification_styles' );
	add_action( 'wp_body_open', __NAMESPACE__ . '\show_notification_in_flow' );
	add_action( 'wp_footer', __NAMESPACE__ . '\show_notification_overlay' );
}

/**
 * Get the home URL of a newer site for the current site's city, if there is one.
 *
 * A site with a newer one is a past WordCamp. The result is cached for the rest of the request, because
 * `comments_open` and `pings_open` run for every post on a page.
 *
 * @return string|false
 */
function get_newer_site_url() {
	$blog_id   = get_current_blog_id();
	$newer_url = wp_cache_get( $blog_id, 'latest-site-hints', false, $found );

	if ( $found ) {
		return $newer_url;
	}

	$newer_url = false;

	// Allow the hints to be skipped if necessary.
	if ( ! wcorg_skip_feature( 'latest-site-hint', $blog_id ) ) {
		$site       = get_site( $blog_id );
		$latest_url = get_latest_home_url( $site->domain, $site->path );

		if ( $latest_url && trailingslashit( get_site_url() ) !== $latest_url ) {
			$newer_url = $latest_url;
		}
	}

	wp_cache_set( $blog_id, $newer_url, 'latest-site-hints' );

	return $newer_url;
}

/**
 * Close comments and pings on past WordCamp sites.
 *
 * @param bool $open
 *
 * @return bool
 */
function close_discussion_on_past_sites( $open ) {
	return $open && ! get_newer_site_url();
}

/**
 * Add a `<link rel="canonical" ...` tag to the front page of past WordCamps, which points to the current year.
 *
 * This helps search engines know to direct queries for "WordCamp Seattle" to `seattle.wordcamp.org/2020`
 * instead of `seattle.wordcamp.org/2019`, even if `/2019` has a higher historic rank.
 */
function canonical_link_past_home_pages_to_current_year() {
	// We don't want to penalize historical content, we just want to boost the new site.
	if ( ! is_front_page() ) {
		return;
	}

	$latest_domain = get_newer_site_url();

	// Nothing to do. `wporg-seo` will still print the standard canonical link.
	if ( ! $latest_domain ) {
		return;
	}

	// Remove default canonical link, to avoid duplicates.
	// @todo: This will need to be updated if rel_canonical_link() is ever merged to Core.
	remove_action( 'wp_head', 'WordPressdotorg\SEO\Canonical\rel_canonical_link' );

	printf(
		'<link rel="canonical" href="%s" />' . "\n",
		esc_url( $latest_domain )
	);
}

/**
 * Print the notification's styles in the document `<head>`.
 *
 * One stylesheet covers both variants of the banner:
 *
 * - In-flow (default): printed at `wp_body_open`, it sits in the normal document flow as a sticky
 *   bar at the top of the page, so layout reserves exactly as much room as the text needs however
 *   many lines it wraps to.
 * - Overlay (fallback): printed at `wp_footer` when `wp_body_open` never fired. It can't join the
 *   already-painted flow without shifting content, so it's anchored to the bottom of the viewport
 *   instead — `position: fixed` reserves no space and causes no layout shift. The doubled class
 *   keeps the modifier ahead of the base `position` rules wherever in the document it lands.
 */
function add_notification_styles() { ?>
  <style type="text/css">
		.wordcamp-latest-site-notify {
			box-sizing: border-box;
			background: #1d2327;
			text-align: center;
			padding: 10px 20px;
			font-size: 16px;
			line-height: 1.5;
			position: sticky;
			top: var(--wp-admin--admin-bar--height, 0);
			width: 100%;
			z-index: 99998;
		}

		@media screen and (max-width: 600px) {
			.wordcamp-latest-site-notify {
				/* Scroll away with the page instead of permanently taking up small-screen space. */
				position: static;
			}
		}

		.wordcamp-latest-site-notify.wordcamp-latest-site-notify--overlay {
			position: fixed;
			top: auto;
			bottom: 0;
			left: 0;
			right: 0;
		}

		.wordcamp-latest-site-notify p,
		.wordcamp-latest-site-notify a {
			color: #f0f0f1;
			margin: 0;
		}

		.wordcamp-latest-site-notify a {
			font-weight: 600;
		}

		.wordcamp-latest-site-notify a:hover,
		.wordcamp-latest-site-notify a:active {
			color: #72aee6;
		}
  </style>
<?php }

/**
 * Print the banner in the normal document flow at `wp_body_open`.
 */
function show_notification_in_flow() {
	show_notification_about_latest_site( false );
}

/**
 * Print the banner as a bottom-anchored overlay at `wp_footer`.
 *
 * This is the fallback for requests where `wp_body_open` never fired, like a theme that doesn't
 * call `wp_body_open()` or the offline/500 template. It self-suppresses when the in-flow banner
 * has already printed this request.
 */
function show_notification_overlay() {
	show_notification_about_latest_site( true );
}

/**
 * Show a notification linking to the latest site for this city.
 *
 * Prints at most once per request, guarded by a static flag: in the normal document flow when the
 * theme fired `wp_body_open`, otherwise as a bottom-anchored overlay at `wp_footer`. The static
 * guard also means a theme that fires `wp_body_open` more than once still yields a single banner.
 *
 * @param bool $is_overlay Whether to render the bottom-anchored `wp_footer` fallback variant rather
 *                         than the in-flow banner.
 */
function show_notification_about_latest_site( $is_overlay = false ) {
	global $current_blog;
	static $printed = false;

	if ( $printed ) {
		return;
	}

	$latest_domain = get_newer_site_url();

	// Check if there is newer site for the WordCamp.
	if ( ! $latest_domain ) {
		return;
	}

	$printed = true;

	echo '<div class="wordcamp-latest-site-notify' . ( $is_overlay ? ' wordcamp-latest-site-notify--overlay' : '' ) . '"><p>' .
		wp_kses_post( wp_sprintf(
			// translators: %1$s is the name of the WordCamp, %2$s is the URL of the next edition.
			__( '%1$s is over. Check out <a href="%2$s">the next edition</a>!', 'wordcamporg' ),
			esc_html( get_blog_details( $current_blog->blog_id )->blogname ),
			esc_url( $latest_domain )
		) ) .
	'</p></div>';
}

/**
 * Check if contact forms should be disabled on this site.
 *
 * Forms are disabled when:
 * 1. There's a newer event site for this city, OR
 * 2. The event ended more than 18 months ago.
 *
 * This reduces spam sent to organizers of past events.
 *
 * See https://github.com/WordPress/wordcamp.org/issues/1468
 *
 * @param string $html The contact form HTML.
 *
 * @return string The original form HTML or a replacement message.
 */
function maybe_disable_contact_form( $html ) {
	global $current_blog;

	$wordcamp = get_wordcamp_post();

	// Fail open on sites without an associated WordCamp post (e.g. Central), since this filter runs on every form render.
	if ( ! $wordcamp ) {
		return $html;
	}

	$end_date = absint( $wordcamp->meta['End Date (YYYY-mm-dd)'][0] ?? 0 );

	// Check if the event is still ongoing.
	if ( $end_date && time() < ( (int) $end_date + DAY_IN_SECONDS ) ) {
		return $html;
	}

	$has_newer_site  = false;
	$expired_by_time = false;

	// Check if the event ended more than 18 months ago.
	if ( $end_date && time() > ( (int) $end_date + 18 * MONTH_IN_SECONDS ) ) {
		$expired_by_time = true;
	}

	// Check if there's a newer site for this city. The result is cached, so this is cheap on repeat requests.
	$latest_domain = get_latest_home_url( $current_blog->domain, $current_blog->path );
	if ( $latest_domain && trailingslashit( get_site_url() ) !== $latest_domain ) {
		$has_newer_site = true;
	}

	if ( ! $has_newer_site && ! $expired_by_time ) {
		return $html;
	}

	$event_name = '<strong>' . esc_html( get_blog_details( $current_blog->blog_id )->blogname ) . '</strong>';

	if ( $has_newer_site ) {
		$message = wp_kses_post( sprintf(
			// translators: %1$s is the event name, %2$s is the URL of the latest edition.
			__( '%1$s is over. Please visit <a href="%2$s">the next edition</a> for more details and to get in touch.', 'wordcamporg' ),
			$event_name,
			esc_url( $latest_domain )
		) );
	} else {
		$message = wp_kses_post( sprintf(
			// translators: %1$s is the event name, %2$s is the URL to contact WordCamp Central.
			__( '%1$s has concluded, so this contact form is no longer monitored. If you need to get in touch, please <a href="%2$s">contact WordCamp Central</a>.', 'wordcamporg' ),
			$event_name,
			esc_url( 'https://central.wordcamp.org/contact-us/' )
		) );
	}

	$coc_message = wp_kses_post( sprintf(
		// translators: %s is the mailto link for incident reports.
		__( 'If you have a <a href="https://make.wordpress.org/handbook/community-code-of-conduct/">Code of Conduct</a> concern, you can report it to the <a href="mailto:%s">WordPress Incident Response Team</a>.', 'wordcamporg' ),
		'reports@wordpress.org'
	) );

	return sprintf(
		'<div class="wordcamp-contact-form-disabled"><p>%s</p><p>%s</p></div>',
		$message,
		$coc_message
	);
}

/**
 * Get the home URL of the most recent event in a given city.
 *
 * This is a cached wrapper around `query_latest_home_url()`. The result is stored in a per-site transient for an
 * hour, since the underlying queries run on most front-end requests but the answer only changes when a new edition's
 * site is created.
 *
 * @param string $current_domain
 * @param string $current_path
 *
 * @return bool|string
 */
function get_latest_home_url( $current_domain, $current_path ) {
	$cache_key = 'latest_home_url_' . md5( $current_domain . $current_path );
	$cached    = get_transient( $cache_key );

	// Transients can't distinguish a cached `false` from a cache miss, so a negative result is stored as 'none'.
	if ( false !== $cached ) {
		return 'none' === $cached ? false : $cached;
	}

	$latest_home_url = query_latest_home_url( $current_domain, $current_path );

	set_transient( $cache_key, $latest_home_url ?: 'none', HOUR_IN_SECONDS );

	return $latest_home_url;
}

/**
 * Query the home URL of the most recent event in a given city.
 *
 * For WordCamps, this is just the most recent WordCamp in the city. For NextGen events, it's the most recent event in that city with the same type.
 *
 * For example:
 * - `narnia.wordcamp.org/2023/` -> `narnia.wordcamp.org/2024/`
 * - `events.wordpress.org/narnia/2023/training/` -> `events.wordpress.org/narnia/2024/training/`
 *
 * Use the cached `get_latest_home_url()` wrapper instead of calling this directly.
 *
 * @param string $current_domain
 * @param string $current_path
 *
 * @return bool|string
 */
function query_latest_home_url( $current_domain, $current_path ) {
	global $wpdb;

	$wordcamp = get_wordcamp_post();
	$end_date = absint( $wordcamp->meta['End Date (YYYY-mm-dd)'][0] ?? 0 );

	/**
	 * In rare cases, the site for next year's camp will be created before this year's camp is over. When that
	 * happens, we should wait to add the canonical link until after the current year's camp is over.
	 *
	 * This won't prevent the link from being added to past years, but that edge case isn't significant enough
	 * to warrant the extra complexity.
	 *
	 * See also `WordCamp\Sunrise\get_canonical_year_url()`.
	 */
	if ( $end_date && time() < ( (int) $end_date + DAY_IN_SECONDS ) ) {
		return false;
	}

	/*
	 * Flagship camps create next year's site (and sometimes the one after) before the current edition is
	 * over, so the query below would otherwise link to an event that hasn't happened yet. Until then, stay
	 * on the current edition. The shared list of dates lives with the redirect logic in sunrise.
	 */
	$flagship_url = get_flagship_canonical_url( $current_domain );

	if ( $flagship_url ) {
		return $flagship_url;
	}

	if ( preg_match( PATTERN_YEAR_DOT_CITY_DOMAIN_PATH, $current_domain . $current_path ) ) {
		// Remove the year prefix.
		$city_domain = substr(
			$current_domain,
			strpos( $current_domain, '.' ) + 1
		);

		$order_by = 'domain';
		$where    = $wpdb->prepare(
			"`domain` LIKE %s AND
			SUBSTR( domain, 1, 4 ) REGEXP '^-?[0-9]+$' -- exclude secondary language domains like 2013-fr.ottawa.wordcamp.org",
			'%.' . $city_domain
		);

	} elseif ( preg_match( PATTERN_CITY_SLASH_YEAR_DOMAIN_PATH, $current_domain . $current_path ) ) {
		$order_by = 'path';
		$where    = $wpdb->prepare( '`domain` = %s', $current_domain );

	} elseif ( preg_match( PATTERN_CITY_YEAR_TYPE_PATH, $current_path, $matches ) ) {
		$city        = $matches[1] ?? '';
		$type        = $matches[3] ?? '';
		$latest_path = "/$city/%/$type/";

		$order_by = 'path';
		$where    = $wpdb->prepare( '`domain` = %s AND `path` LIKE %s', $current_domain, $latest_path );

	} else {
		return false;
	}

	// Skip hidden sites and sort cancelled camps last. The current site is exempt from both, so that it doesn't link to an
	// older camp as the next edition.
	$current_id    = get_current_blog_id();
	$cancelled_ids = implode( ',', array_diff( get_cancelled_site_ids(), array( $current_id ) ) ?: array( 0 ) );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- `$where` is prepared above, and the IDs are integers.
	$latest_site = $wpdb->get_results( "
		SELECT `domain`, `path`
		FROM `$wpdb->blogs`
		WHERE
			$where
			AND ( `blog_id` = $current_id OR ( `public` AND NOT `deleted` ) )
		ORDER BY `blog_id` IN ( $cancelled_ids ), `$order_by` DESC
		LIMIT 1"
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	if ( ! $latest_site ) {
		return false;
	}

	return set_url_scheme( trailingslashit( '//' . $latest_site[0]->domain . get_url_port() . $latest_site[0]->path ) );
}
