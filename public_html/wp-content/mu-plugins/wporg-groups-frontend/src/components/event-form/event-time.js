/**
 * Start and end time helpers for the event form. Kept apart from the fields
 * so they can be unit tested without the component library.
 *
 * Times are `HH:MM` strings, as a `type="time"` input gives them.
 *
 * @package WordCamp\Groups\Frontend
 */

/**
 * Adds minutes to a time, wrapping past midnight.
 *
 * @param {string} time    Time in `HH:MM` format.
 * @param {number} minutes Minutes to add.
 * @return {string} The new time, or '' when `time` is empty.
 */
export function addMinutesToTime( time, minutes ) {
	if ( ! time ) {
		return '';
	}
	const [ h, m ] = time.split( ':' ).map( Number );
	const total = h * 60 + m + minutes;
	const newH = Math.floor( total / 60 ) % 24;
	const newM = total % 60;
	return String( newH ).padStart( 2, '0' ) + ':' + String( newM ).padStart( 2, '0' );
}

/**
 * Minutes from start to end. An end before the start crosses midnight.
 *
 * @param {string} start Start time in `HH:MM` format.
 * @param {string} end   End time in `HH:MM` format.
 * @return {number} Minutes between the two, or 0 when either is empty.
 */
export function getMinutesBetween( start, end ) {
	if ( ! start || ! end ) {
		return 0;
	}
	const [ sh, sm ] = start.split( ':' ).map( Number );
	const [ eh, em ] = end.split( ':' ).map( Number );
	let diff = ( eh * 60 + em ) - ( sh * 60 + sm );
	if ( diff < 0 ) {
		diff += 24 * 60;
	}
	return diff;
}

/**
 * Minutes from 00:00 to 23:59, the times an all-day event loads with.
 */
const ALL_DAY_MINUTES = 23 * 60 + 59;

/**
 * The duration to keep when the start time moves.
 *
 * Nothing is kept when the times don't describe a span the form can carry:
 * equal times, and an all-day event's 00:00 to 23:59, which moved along
 * would end the next day.
 *
 * @param {string} start Start time in `HH:MM` format.
 * @param {string} end   End time in `HH:MM` format.
 * @return {number|null} Minutes, or null when there is no duration to keep.
 */
export function getDuration( start, end ) {
	if ( ! start || ! end ) {
		return null;
	}
	const minutes = getMinutesBetween( start, end );
	return minutes > 0 && minutes < ALL_DAY_MINUTES ? minutes : null;
}

/**
 * The end time after the start time changes.
 *
 * Moving the start moves the end with it, so the event keeps the duration
 * the organizer picked rather than getting shorter or longer (#2500). Only
 * changing the duration or the end time changes how long the event is.
 *
 * @param {string}      nextStart New start time in `HH:MM` format.
 * @param {number|null} duration  Minutes to keep, from `getDuration()`.
 * @param {string}      end       Current end time, kept when there is nothing to shift.
 * @return {string} The end time to save.
 */
export function followStartTime( nextStart, duration, end ) {
	if ( ! nextStart || null === duration ) {
		return end;
	}
	return addMinutesToTime( nextStart, duration );
}
