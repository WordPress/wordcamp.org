/**
 * Helpers for URLs that a block's context hands to its view script.
 */

/**
 * Where WordPress.org sends people to log in (`wp_login_url()` on
 * production), besides this site's own `wp-login.php`.
 */
const LOGIN_ORIGINS = [ 'https://login.wordpress.org' ];

/**
 * The URL, if it resolves to this site's origin.
 *
 * @param {string} url A URL, absolute or relative to the page.
 * @return {string} The URL as given, or an empty string.
 */
export function sameOriginUrl( url ) {
	if ( 'string' !== typeof url || '' === url ) {
		return '';
	}

	try {
		return new URL( url, window.location.href ).origin === window.location.origin ? url : '';
	} catch {
		return '';
	}
}

/**
 * `fetch()`, for one REST route on this site.
 *
 * @param {string} url     Request URL.
 * @param {string} route   The REST route the URL has to be for, with its query string if it has one.
 * @param {Object} options `fetch()` options.
 * @return {Promise<Response>} The response.
 */
export function restFetch( url, route, options ) {
	if ( ! isRestRoute( url, route ) ) {
		return Promise.reject( new Error( 'Unexpected request URL.' ) );
	}

	return options === undefined ? fetch( url ) : fetch( url, options );
}

/**
 * Whether a URL is for exactly this REST route on this site.
 *
 * Other groups share the origin, so the REST root comes from the link WordPress prints in the head.
 *
 * @param {string} url   A URL, absolute or relative to the page.
 * @param {string} route REST route, such as `/wporg-groups/v1/members/join`.
 * @return {boolean} True if it is.
 */
function isRestRoute( url, route ) {
	const root = document.head.querySelector( 'link[rel="https://api.w.org/"]' )?.href;

	if ( ! root || ! sameOriginUrl( url ) ) {
		return false;
	}

	return new URL( url, window.location.href ).href === root.replace( /\/$/, '' ) + route;
}

/**
 * The REST route an event's nonce and attendee list are under.
 *
 * A date of a recurring event has its own.
 *
 * @param {string} recurrenceId Recurrence ID of the date, if the event has one.
 * @return {string} The route.
 */
export function eventRoute( recurrenceId ) {
	return /^\d{8}(T\d{6})?$/.test( recurrenceId || '' )
		? `/gpre/v1/event/${ recurrenceId }`
		: '/gatherpress/v1/event';
}

/**
 * Ask GatherPress for a REST nonce.
 *
 * GatherPress answers `/nonce` on POST only, so no cache keeps a visitor's nonce.
 *
 * @param {string} apiBase      The event REST URL, without `/nonce`.
 * @param {string} recurrenceId Recurrence ID of the date, if the event has one.
 * @return {Promise<string>} The nonce, or an empty string.
 */
export async function fetchGatherPressNonce( apiBase, recurrenceId ) {
	const resp = await restFetch( apiBase + '/nonce', eventRoute( recurrenceId ) + '/nonce', {
		method: 'POST',
		credentials: 'same-origin',
	} );
	const data = await resp.json();

	return data?.nonce || '';
}

/**
 * Send the browser to a login URL: on this site's origin, or WordPress.org's login.
 *
 * @param {string} url Login URL, from `wp_login_url()`.
 */
export function goToLoginUrl( url ) {
	if ( sameOriginUrl( url ) ) {
		window.location.href = url;
		return;
	}

	try {
		if ( LOGIN_ORIGINS.includes( new URL( url ).origin ) ) {
			window.location.href = url;
		}
	} catch {}
}
