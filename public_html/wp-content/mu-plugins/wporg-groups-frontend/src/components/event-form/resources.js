/**
 * The "After the event" resources (#2502) as the form and the endpoints
 * hold them: three links and a recap, each a string.
 *
 * @package WordCamp\Groups\Frontend
 */

/**
 * Matches `Event_Resources\MAX_RECAP_LENGTH`, which the server enforces anyway.
 */
export const MAX_RECAP_LENGTH = 1000;

/**
 * The fields with nothing in them.
 */
export const EMPTY_RESOURCES = Object.freeze( {
	album: '',
	recording: '',
	slides: '',
	recap: '',
} );

/**
 * The resources as the endpoints take them: every key, each a string.
 *
 * @param {Object|undefined} resources Form value, possibly partial or unset.
 * @return {Object} Resources with every key present.
 */
export function normalizeResources( resources ) {
	const value = resources && typeof resources === 'object' ? resources : {};

	return Object.fromEntries(
		Object.keys( EMPTY_RESOURCES ).map( ( key ) => [
			key,
			typeof value[ key ] === 'string' ? value[ key ] : '',
		] )
	);
}
