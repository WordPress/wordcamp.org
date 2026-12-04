/**
 * Helpers for URLs that a block's context hands to its view script.
 */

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
 * `fetch()`, for URLs on this site's origin.
 *
 * @param {string} url     Request URL.
 * @param {Object} options `fetch()` options.
 * @return {Promise<Response>} The response.
 */
export function sameOriginFetch( url, options ) {
	const target = sameOriginUrl( url );

	if ( ! target ) {
		return Promise.reject( new Error( 'Request URL is not on this site.' ) );
	}

	return options === undefined ? fetch( target ) : fetch( target, options );
}

/**
 * Send the browser to a URL on this site's origin.
 *
 * @param {string} url Destination.
 */
export function goToSameOriginUrl( url ) {
	const target = sameOriginUrl( url );

	if ( target ) {
		window.location.href = target;
	}
}
