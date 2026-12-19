import buildEventPayload from '../src/components/event-form/build-payload';
import { fromSeconds, toSeconds } from '../src/components/event-form/rsvp-window-time';

const form = {
	title: 'Meetup',
	date: '2099-03-04',
	time_start: '12:00',
	time_end: '13:00',
	venue_select: '42',
	directions: 'Gate 3, then the lift to floor 2.\nPark behind building B.',
	is_online: false,
	online_event_link: 'https://example.test/join',
	timezone: 'Australia/Brisbane',
	language: 'es',
	topics: [ 'WordPress' ],
	hosts: [ { id: 3, name: 'Ana', slug: 'ana' }, { id: 9, name: 'Bo', slug: 'bo' } ],
	speakers: [ { id: 12, name: 'Cy', slug: 'cy' }, { id: 3, name: 'Ana', slug: 'ana' } ],
	capacity: '25',
	rsvp_opens: { amount: '2', unit: 'weeks' },
	rsvp_closes: { amount: '', unit: 'days' },
	rsvp_organizer: true,
	rsvp_questions: [],
};

const recurrence = {
	available: true,
	locked: false,
	frequency: 'weekly',
	interval: 1,
	weekdays: [ 'WE' ],
	monthly_mode: 'day',
	monthly_day: 4,
	monthly_order: 'first',
	monthly_weekday: 'WE',
	end_type: 'never',
	until: '',
	count: 12,
};

function build( overrides = {} ) {
	return buildEventPayload( {
		form,
		description: '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->',
		featuredImageId: 7,
		recurrence,
		...overrides,
	} );
}

describe( 'buildEventPayload', () => {
	test( 'maps the form fields and parses the venue id', () => {
		const payload = build();

		expect( payload ).toMatchObject( {
			title: 'Meetup',
			description: '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->',
			date: '2099-03-04',
			time_start: '12:00',
			time_end: '13:00',
			venue_id: 42,
			is_online: false,
			featured_image_id: 7,
		} );
	} );

	test( 'sends the attendee limit as a number, and an empty one as no limit', () => {
		expect( build().capacity ).toBe( 25 );
		expect( build( { form: { ...form, capacity: '' } } ).capacity ).toBe( 0 );
		expect( build( { form: { ...form, capacity: '-3' } } ).capacity ).toBe( 0 );
	} );

	test( 'sends the guest limit as a number, and an empty one as no guests', () => {
		expect( build( { form: { ...form, guest_limit: '3' } } ).guest_limit ).toBe( 3 );
		expect( build( { form: { ...form, guest_limit: '' } } ).guest_limit ).toBe( 0 );
		expect( build( { form: { ...form, guest_limit: '-2' } } ).guest_limit ).toBe( 0 );
	} );

	test( 'sends when RSVPs open and close in seconds, and an empty one as null', () => {
		expect( build().rsvp_opens_before ).toBe( 14 * 24 * 60 * 60 );
		expect( build().rsvp_closes_before ).toBeNull();
		expect( build( { form: { ...form, rsvp_closes: { amount: '0', unit: 'hours' } } } ).rsvp_closes_before ).toBe( 0 );
	} );

	test( 'shows a saved RSVP window in the largest unit that fits', () => {
		expect( fromSeconds( 14 * 24 * 60 * 60 ) ).toEqual( { amount: '2', unit: 'weeks' } );
		expect( fromSeconds( 3 * 24 * 60 * 60 ) ).toEqual( { amount: '3', unit: 'days' } );
		expect( fromSeconds( 36 * 60 * 60 ) ).toEqual( { amount: '36', unit: 'hours' } );
		expect( fromSeconds( null ) ).toEqual( { amount: '', unit: 'days' } );
		expect( toSeconds( fromSeconds( 36 * 60 * 60 ) ) ).toBe( 36 * 60 * 60 );
	} );

	test( 'sends whether to RSVP the organizer', () => {
		expect( build().rsvp_organizer ).toBe( true );
		expect( build( { form: { ...form, rsvp_organizer: false } } ).rsvp_organizer ).toBe( false );
	} );

	test( 'sends the hosts as user ids, in order', () => {
		expect( build().hosts ).toEqual( [ 3, 9 ] );
		expect( build( { form: { ...form, hosts: [] } } ).hosts ).toEqual( [] );
	} );

	test( 'sends the speakers as user ids, in order', () => {
		expect( build().speakers ).toEqual( [ 12, 3 ] );
		expect( build( { form: { ...form, speakers: [] } } ).speakers ).toEqual( [] );
	} );

	test( 'sends the timezone, and an empty string when it is unset', () => {
		expect( build().timezone ).toBe( 'Australia/Brisbane' );
		expect( build( { form: { ...form, timezone: '' } } ).timezone ).toBe( '' );
		expect( build( { form: { ...form, timezone: undefined } } ).timezone ).toBe( '' );
	} );

	test( 'sends the topics, and an empty list when they are unset', () => {
		expect( build().topics ).toEqual( [ 'WordPress' ] );
		expect( build( { form: { ...form, topics: [] } } ).topics ).toEqual( [] );
		expect( build( { form: { ...form, topics: undefined } } ).topics ).toEqual( [] );
	} );

	test( 'sends the language, and an empty string when it is unset', () => {
		expect( build().language ).toBe( 'es' );
		expect( build( { form: { ...form, language: '' } } ).language ).toBe( '' );
		expect( build( { form: { ...form, language: undefined } } ).language ).toBe( '' );
	} );

	test( 'sends the "After the event" resources with every field, and empty ones when they are unset', () => {
		const resources = {
			album: 'https://photos.example.org/1',
			recording: '',
			slides: 'https://slides.example.org/deck',
			recap: 'Thirty came.\nNext: blocks.',
		};

		expect( build( { form: { ...form, resources } } ).resources ).toEqual( resources );
		expect( build( { form: { ...form, resources: undefined } } ).resources ).toEqual( {
			album: '',
			recording: '',
			slides: '',
			recap: '',
		} );
	} );

	test( 'leaves the "After the event" resources out when the form does not show them', () => {
		expect( build( { form: { ...form, resources: null } } ) ).not.toHaveProperty( 'resources' );
	} );

	test( 'sends the "How to find us" note with its line breaks, and an empty string when it is unset', () => {
		expect( build().directions ).toBe( 'Gate 3, then the lift to floor 2.\nPark behind building B.' );
		expect( build( { form: { ...form, directions: undefined } } ).directions ).toBe( '' );
	} );

	test( 'sends venue_id 0 when no venue is selected', () => {
		expect( build( { form: { ...form, venue_select: '' } } ).venue_id ).toBe( 0 );
	} );

	test( 'clears the online link unless the event is online', () => {
		expect( build().online_event_link ).toBe( '' );
		expect( build( { form: { ...form, is_online: true } } ).online_event_link ).toBe( 'https://example.test/join' );
	} );

	test( 'sends recurrence while it is unlocked', () => {
		expect( build().recurrence ).toBe( recurrence );
	} );

	test( 'omits recurrence once it is locked', () => {
		expect( build( { recurrence: { ...recurrence, locked: true } } ) ).not.toHaveProperty( 'recurrence' );
	} );

	test( 'omits recurrence when the extension is unavailable', () => {
		expect( build( { recurrence: null } ) ).not.toHaveProperty( 'recurrence' );
	} );

	test( 'drops RSVP questions with a blank label', () => {
		const rsvpQuestions = [
			{ label: 'Dietary needs?', required: false },
			{ label: '   ', required: true },
			{ label: '', required: false },
		];

		expect( build( { form: { ...form, rsvp_questions: rsvpQuestions } } ).rsvp_questions ).toEqual( [ rsvpQuestions[ 0 ] ] );
	} );

	test( 'tolerates a form with no rsvp_questions key', () => {
		const { rsvp_questions: unused, ...withoutQuestions } = form; // eslint-disable-line no-unused-vars

		expect( build( { form: withoutQuestions } ).rsvp_questions ).toEqual( [] );
	} );
} );
