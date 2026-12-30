/**
 * In the group settings Events tab, Enter on an event's Clone button clones
 * it, rather than also reaching the row and opening the original for editing.
 */

import { act } from 'react';

jest.mock(
	'@wordpress/element',
	() => {
		const React = jest.requireActual( 'react' );

		return {
			createElement: React.createElement,
			Fragment: React.Fragment,
			useState: React.useState,
			useEffect: React.useEffect,
			useRef: React.useRef,
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/components',
	() => {
		const React = jest.requireActual( 'react' );

		return {
			Button: ( { onClick, disabled, children } ) =>
				React.createElement( 'button', { type: 'button', onClick, disabled }, children ),
			Spinner: () => null,
		};
	},
	{ virtual: true }
);

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@wordpress/i18n', () => ( { __: ( text ) => text } ), { virtual: true } );
jest.mock( '../src/blocks/event-manage/venue-editor', () => () => null );

const mockForms = [];

jest.mock( '../src/components/event-form/event-form', () => {
	const React = jest.requireActual( 'react' );

	return {
		NS: 'wporg-groups/v1',
		__esModule: true,
		default: React.forwardRef( ( props, ref ) => {
			React.useImperativeHandle( ref, () => ( {} ) );
			mockForms.push( props.eventId );
			return null;
		} ),
	};
} );

global.IS_REACT_ACT_ENVIRONMENT = true;

const { createRoot } = require( 'react-dom/client' );
const apiFetch = require( '@wordpress/api-fetch' );
const EventsTab = require( '../src/blocks/group-settings/components/events-tab' ).default;

const PAST = { id: 7, title: { rendered: 'Block Themes Deep Dive' }, status: 'publish', meta: {} };

describe( 'EventsTab Clone button', () => {
	let container;
	let root;

	beforeEach( async () => {
		mockForms.length = 0;
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve( path.includes( 'wporg_groups_event_list=past' ) ? [ PAST ] : [] )
		);

		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );

		await act( async () => {
			root.render( <EventsTab /> );
		} );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
		apiFetch.mockReset();
	} );

	const pressEnter = ( element ) =>
		act( () => {
			element.dispatchEvent( new window.KeyboardEvent( 'keydown', { key: 'Enter', bubbles: true } ) );
		} );

	test( 'Enter on Clone does not open the original event', () => {
		const clone = [ ...container.querySelectorAll( 'button' ) ].find(
			( button ) => 'Clone' === button.textContent
		);

		pressEnter( clone );

		expect( mockForms ).toEqual( [] );
		expect( container.textContent ).toContain( 'Block Themes Deep Dive' );
	} );

	test( 'Enter on the row still opens the event', () => {
		pressEnter( container.querySelector( '.wporg-settings-tab__list-item' ) );

		expect( mockForms ).toEqual( [ PAST.id ] );
	} );

	test( 'decodes HTML entities in rendered event titles', async () => {
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path.includes( 'wporg_groups_event_list=upcoming' )
					? [
						{
							id: 9,
							title: { rendered: 'Coffee &amp; Code: Organizer&#8217;s &lt;Q&amp;A&gt;' },
							status: 'publish',
							meta: {},
						},
					]
					: []
			)
		);

		// Re-mount cleanly so the effect re-runs with the new mock data.
		act( () => root.unmount() );
		root = createRoot( container );
		await act( async () => {
			root.render( <EventsTab /> );
		} );

		expect( container.textContent ).toContain( 'Coffee & Code: Organizer’s <Q&A>' );
		expect( container.textContent ).not.toContain( '&amp;' );
	} );
} );
