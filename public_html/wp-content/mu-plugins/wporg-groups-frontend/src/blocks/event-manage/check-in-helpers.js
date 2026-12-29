/**
 * Pure helpers for the check-in modal, kept apart from the component so they
 * can be unit tested without rendering it.
 *
 * @package WordCamp\Groups\Frontend
 */

/**
 * REST path for an event's check-in routes.
 *
 * @param {number} eventId      Event post ID.
 * @param {string} suffix       Route suffix after `/check-in`, e.g. `/12`, or `''`.
 * @param {string} recurrenceId Recurrence ID of the date, or `''`.
 * @param {string} base         Route base, `check-in` or `walk-in`.
 * @return {string} API path.
 */
export function checkInPath( eventId, suffix = '', recurrenceId = '', base = 'check-in' ) {
	const path = `/wporg-groups/v1/event/${ eventId }/${ base }${ suffix }`;

	return recurrenceId ? `${ path }?recurrence_id=${ encodeURIComponent( recurrenceId ) }` : path;
}

/**
 * The list with one attendee's check-in changed, for the optimistic update
 * and for rolling it back. The count is kept in step with the rows.
 *
 * @param {Object}  list      List as returned by the API.
 * @param {number}  commentId RSVP comment ID.
 * @param {boolean} checkedIn New state.
 * @return {Object} Updated list.
 */
export function withCheckIn( list, commentId, checkedIn ) {
	let delta = 0;

	const attendees = list.attendees.map( ( attendee ) => {
		if ( attendee.commentId !== commentId || attendee.checkedIn === checkedIn ) {
			return attendee;
		}

		delta += checkedIn ? 1 : -1;

		return { ...attendee, checkedIn };
	} );

	return {
		...list,
		attendees,
		checkedInCount: list.checkedInCount + delta,
	};
}

/**
 * The list brought up to date from a compact response, which names RSVPs by
 * ID only. Rows no longer on the list are dropped; someone new has no row to
 * show until the full list is loaded, see `unknownRsvps()`.
 *
 * @param {Object}      list    List as returned by the API.
 * @param {Object}      changes Compact response.
 * @param {Set<number>} keep    RSVPs whose check-in changed here after the
 *                              request was sent, so this side is the newer one.
 * @return {Object} Updated list.
 */
export function withChanges( list, changes, keep = new Set() ) {
	const waiting = new Set( changes.waitingList );
	const listed = new Set( [ ...changes.attending, ...changes.waitingList ] );
	const checkedIn = new Set( changes.checkedIn );
	const noShow = new Set( changes.noShow );

	const attendees = list.attendees
		.filter( ( { commentId } ) => listed.has( commentId ) )
		.map( ( attendee ) => ( {
			...attendee,
			status: waiting.has( attendee.commentId ) ? 'waiting_list' : 'attending',
			checkedIn: keep.has( attendee.commentId ) ? attendee.checkedIn : checkedIn.has( attendee.commentId ),
			noShow: noShow.has( attendee.commentId ),
		} ) );

	return {
		...list,
		attendees,
		checkedInCount: attendees.filter( ( attendee ) => attendee.checkedIn ).length,
		walkInsWithoutAccount: changes.walkInsWithoutAccount,
		isOpen: changes.isOpen,
	};
}

/**
 * A full list from the API, with the check-ins changed here after it was
 * asked for left as they are.
 *
 * @param {Object|null} current List on screen, if any.
 * @param {Object}      fresh   List as returned by the API.
 * @param {Set<number>} keep    RSVPs to keep as they are on screen.
 * @return {Object} Updated list.
 */
export function withFreshList( current, fresh, keep = new Set() ) {
	return ( current?.attendees || [] )
		.filter( ( attendee ) => keep.has( attendee.commentId ) )
		.reduce( ( list, attendee ) => withCheckIn( list, attendee.commentId, attendee.checkedIn ), fresh );
}

/**
 * RSVPs a compact response names that the list has no row for, such as a
 * walk-in another organizer added.
 *
 * @param {Object} list    List as returned by the API.
 * @param {Object} changes Compact response.
 * @return {number[]} RSVP comment IDs.
 */
export function unknownRsvps( list, changes ) {
	const known = new Set( list.attendees.map( ( attendee ) => attendee.commentId ) );

	return [ ...changes.attending, ...changes.waitingList ].filter( ( id ) => ! known.has( id ) );
}

/**
 * How many people "Check in everyone" would check in: those who RSVP'd
 * attending and aren't checked in yet. The waiting list, and anyone marked
 * as a no-show in wp-admin, are left to be checked in one by one, as on the
 * server.
 *
 * @param {Array} attendees Attendee rows.
 * @return {number} Number of rows it would check in.
 */
export function countLeftToCheckIn( attendees ) {
	return attendees.filter(
		( attendee ) => 'attending' === attendee.status && ! attendee.checkedIn && ! attendee.noShow
	).length;
}

/**
 * Attendees whose name or username contains the filter text.
 *
 * @param {Array}  attendees Attendee rows.
 * @param {string} query     Filter text.
 * @return {Array} Matching rows, in their original order.
 */
export function filterAttendees( attendees, query ) {
	const needle = query.trim().toLowerCase();

	if ( ! needle ) {
		return attendees;
	}

	return attendees.filter(
		( attendee ) =>
			attendee.name.toLowerCase().includes( needle ) || attendee.login.toLowerCase().includes( needle )
	);
}

/**
 * Most walk-ins without an account one date can record. Mirrors
 * `Check_In\MAX_WALK_INS` on the server.
 */
export const MAX_WALK_INS = 9999;

/**
 * The walk-in count after a step, kept within what the server accepts.
 *
 * @param {number} current Current count.
 * @param {number} step    Change, e.g. `1` or `-1`.
 * @return {number} New count.
 */
export function stepWalkInCount( current, step ) {
	return Math.min( MAX_WALK_INS, Math.max( 0, ( Number( current ) || 0 ) + step ) );
}
