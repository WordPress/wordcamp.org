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
 * Ask GatherPress for a REST nonce.
 *
 * GatherPress 0.37.2 answers `/nonce` on POST only, so no cache keeps a
 * visitor's nonce; 0.37.1 and earlier answer GET only. Try POST and fall back
 * to GET while production may still run either version.
 *
 * @param {string} apiBase GatherPress's `gatherpress/v1/event` REST URL.
 * @return {Promise<string>} The nonce, or an empty string.
 */
export async function fetchGatherPressNonce( apiBase ) {
	const url = apiBase + '/nonce';
	let resp = await sameOriginFetch( url, { method: 'POST', credentials: 'same-origin' } );

	if ( 404 === resp.status || 405 === resp.status ) {
		resp = await sameOriginFetch( url, { credentials: 'same-origin' } );
	}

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
