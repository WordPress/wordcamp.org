/**
 * The event form's start and end times, through the real form (#2500).
 */
import { createElement as h, createRef, createRoot } from '@wordpress/element';
import { act } from 'react';

globalThis.IS_REACT_ACT_ENVIRONMENT = true;
import apiFetch from '@wordpress/api-fetch';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

// Plain inputs in place of the component library, which jsdom can't load.
jest.mock( '@wordpress/components', () => {
	const React = jest.requireActual( 'react' );
	const passThrough = ( props ) => React.createElement( 'div', null, props.children );
	return {
		TextControl: ( { label, type, value, onChange } ) =>
			React.createElement( 'input', { 'aria-label': label, type: type || 'text', value, onChange: ( e ) => onChange( e.target.value ) } ),
		SelectControl: ( { label, value, options, onChange } ) =>
			React.createElement(
				'select',
				{ 'aria-label': label, value, onChange: ( e ) => onChange( e.target.value ) },
				options.map( ( o ) => React.createElement( 'option', { key: o.value, value: o.value }, o.label ) )
			),
		Button: passThrough,
		CheckboxControl: () => null,
		ToggleControl: () => null,
		Notice: passThrough,
		Spinner: () => null,
	};
} );

// Only the fields the times don't touch are stubbed.
jest.mock( '../src/components/event-form/description-editor', () => ( {
	__esModule: true,
	default: () => null,
	ensureCoreBlocksRegistered: () => {},
} ) );
jest.mock( '../src/components/event-form/featured-image-picker', () => ( { __esModule: true, default: () => null } ) );
jest.mock( '../src/components/event-form/venue-field', () => ( { __esModule: true, default: () => null } ) );
jest.mock( '../src/components/event-form/timezone-field', () => ( { __esModule: true, default: () => null } ) );
jest.mock( '../src/components/event-form/language-field', () => ( { __esModule: true, default: () => null } ) );
jest.mock( '../src/components/event-form/topics-field', () => ( { __esModule: true, default: () => null } ) );
jest.mock( '../src/components/event-form/hosts-field', () => ( { __esModule: true, default: () => null } ) );
jest.mock( '../src/components/event-form/speakers-field', () => ( { __esModule: true, default: () => null } ) );
jest.mock( '../src/components/event-form/rsvp-window-field', () => ( { __esModule: true, default: () => null } ) );
jest.mock( '../src/components/event-form/resources-field', () => ( { __esModule: true, default: () => null } ) );
jest.mock( '../src/components/recurrence-controls', () => ( {
	__esModule: true,
	default: () => null,
	normalizeRecurrence: () => null,
} ) );
jest.mock( '../src/blocks/event-manage/rsvp-questions-editor', () => ( { __esModule: true, default: () => null } ) );

const EventForm = require( '../src/components/event-form/event-form' ).default;

let container;
let root;
let ref;

function formData( timeStart, timeEnd ) {
	return {
		is_editing: true,
		is_published: true,
		event_id: 12,
		venues: [],
		timezones: {},
		languages: [],
		topics: [],
		fields: {
			title: 'Meetup',
			description: '',
			date: '2027-01-15',
			time_start: timeStart,
			time_end: timeEnd,
			venue_id: 0,
			is_online: false,
			online_event_link: '',
			timezone: 'UTC',
			language: '',
			topics: [],
			hosts: [],
			speakers: [],
			capacity: 0,
			rsvp_questions: [],
			featured_image_id: 0,
			featured_image_url: '',
		},
	};
}

async function mount( timeStart, timeEnd ) {
	apiFetch.mockImplementation( () => Promise.resolve( formData( timeStart, timeEnd ) ) );
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	ref = createRef();
	root = createRoot( container );
	await act( async () => {
		root.render(
			h( EventForm, {
				ref,
				mode: 'edit',
				eventId: 12,
				classPrefix: 'wporg-event-form',
				className: 'wporg-event-form',
				onSubmitPayload: () => Promise.resolve(),
				onCancel: () => {},
				onOpenVenueEditor: () => {},
			} )
		);
	} );
	await act( async () => {
		await Promise.resolve();
	} );
}

function setTime( index, value ) {
	const input = container.querySelectorAll( 'input[type="time"]' )[ index ];
	const setter = Object.getOwnPropertyDescriptor( window.HTMLInputElement.prototype, 'value' ).set;
	act( () => {
		setter.call( input, value );
		input.dispatchEvent( new window.Event( 'input', { bubbles: true } ) );
	} );
}

const setStart = ( value ) => setTime( 0, value );
const setEnd = ( value ) => setTime( 1, value );
const times = () => {
	const { time_start: start, time_end: end } = ref.current.getPayload();
	return [ start, end ];
};

afterEach( () => {
	act( () => {
		root.unmount();
	} );
	container.remove();
	apiFetch.mockReset();
} );

describe( 'event form times', () => {
	it( 'moves the end with the start, keeping the duration (#2500)', async () => {
		await mount( '18:00', '20:00' );
		setStart( '19:00' );
		expect( times() ).toEqual( [ '19:00', '21:00' ] );
	} );

	it( 'keeps a custom duration', async () => {
		await mount( '18:00', '19:45' );
		setStart( '19:00' );
		expect( times() ).toEqual( [ '19:00', '20:45' ] );
	} );

	it( 'takes the end typed while the start was empty', async () => {
		await mount( '18:00', '19:45' );
		setStart( '' );
		setEnd( '22:00' );
		setStart( '19:00' );
		expect( times() ).toEqual( [ '19:00', '22:00' ] );
	} );

	it( 'leaves an all-day event ending the same day', async () => {
		await mount( '00:00', '23:59' );
		setStart( '18:00' );
		expect( times() ).toEqual( [ '18:00', '23:59' ] );
	} );
} );
