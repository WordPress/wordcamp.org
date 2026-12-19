/**
 * Builds the request body for the event endpoints from the form state.
 *
 * @package WordCamp\Groups\Frontend
 */

/**
 * Internal dependencies.
 */
import { toSeconds } from './rsvp-window-time';
import { normalizeResources } from './resources';

/**
 * @param {Object}      args
 * @param {Object}      args.form            Field values.
 * @param {string}      args.description     Serialized description blocks.
 * @param {number}      args.featuredImageId
 * @param {Object|null} args.recurrence      Normalized recurrence, or null when unavailable.
 * @return {Object} Payload.
 */
export default function buildEventPayload( { form, description, featuredImageId, recurrence } ) {
	return {
		title: form.title,
		description,
		date: form.date,
		time_start: form.time_start,
		time_end: form.time_end,
		venue_id: parseInt( form.venue_select, 10 ) || 0,
		directions: form.directions || '',
		// Null when the form doesn't show them; left out, the server keeps them.
		...( form.resources !== null && { resources: normalizeResources( form.resources ) } ),
		is_online: form.is_online,
		online_event_link: form.is_online ? form.online_event_link : '',
		featured_image_id: featuredImageId,
		timezone: form.timezone || '',
		language: form.language || '',
		topics: form.topics || [],
		hosts: ( form.hosts || [] ).map( ( host ) => host.id ),
		speakers: ( form.speakers || [] ).map( ( speaker ) => speaker.id ),
		// Empty means no limit, which GatherPress stores as 0.
		capacity: Math.max( 0, parseInt( form.capacity, 10 ) || 0 ),
		// Empty means no guests allowed, also stored as 0.
		guest_limit: Math.max( 0, parseInt( form.guest_limit, 10 ) || 0 ),
		// Seconds before the start, or null to clear.
		rsvp_opens_before: toSeconds( form.rsvp_opens ),
		rsvp_closes_before: toSeconds( form.rsvp_closes ),
		// Acted on only when this request publishes the event.
		rsvp_organizer: !! form.rsvp_organizer,
		// Include recurrence while the schedule is editable, including for drafts.
		// Published schedules are locked, so omit it from later updates.
		...( recurrence && ! recurrence.locked ? { recurrence } : {} ),
		// Blank-labelled rows are just an empty slot the organizer
		// added and never filled in; the server drops them too.
		rsvp_questions: ( form.rsvp_questions || [] ).filter(
			( q ) => q.label.trim() !== ''
		),
	};
}
