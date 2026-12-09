/**
 * The create-event modal has a Save draft button that saves through the
 * same draft endpoint as autosave (#2564).
 */

import { act } from 'react';

jest.mock(
	'@wordpress/element',
	() => {
		const React = jest.requireActual( 'react' );
		const { createRoot } = jest.requireActual( 'react-dom/client' );

		return {
			createElement: React.createElement,
			useState: React.useState,
			useEffect: React.useEffect,
			useRef: React.useRef,
			render: ( element, container ) => createRoot( container ).render( element ),
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/components',
	() => {
		const React = jest.requireActual( 'react' );

		return {
			Modal: ( props ) => React.createElement( 'div', null, props.children ),
			SelectControl: () => null,
		};
	},
	{ virtual: true }
);

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@wordpress/i18n', () => ( { __: ( text ) => text } ), { virtual: true } );
jest.mock( '../src/blocks/event-manage/venue-editor', () => () => null );
jest.mock( '../src/blocks/event-manage/message-members-modal', () => () => null );
jest.mock( '../src/blocks/event-manage/check-in-modal', () => () => null );

const mockFormProps = {};

jest.mock( '../src/components/event-form/event-form', () => {
	const React = jest.requireActual( 'react' );

	return {
		NS: 'wporg-groups/v1',
		__esModule: true,
		default: React.forwardRef( ( props, ref ) => {
			Object.assign( mockFormProps, props );
			React.useImperativeHandle( ref, () => ( {
				getPayload: () => ( { title: 'Meetup' } ),
				isSaving: () => false,
				isLoading: () => false,
				loadEvent: () => {},
			} ) );
			return null;
		} ),
	};
} );

const apiFetch = require( '@wordpress/api-fetch' );

function openModal( mode, eventId = 0 ) {
	const trigger = document.createElement( 'button' );
	trigger.setAttribute( 'data-wporg-groups-modal', mode );
	trigger.setAttribute( 'data-wporg-groups-event-id', String( eventId ) );
	document.body.appendChild( trigger );
	act( () => {
		trigger.click();
	} );
	trigger.remove();
}

global.IS_REACT_ACT_ENVIRONMENT = true;

describe( 'Event modal Save draft', () => {
	beforeAll( () => {
		const root = document.createElement( 'div' );
		root.id = 'wporg-groups-event-modal-root';
		document.body.appendChild( root );
		act( () => {
			require( '../src/blocks/event-manage/event-modal-app' );
		} );
	} );

	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockImplementation( ( { path } ) => Promise.resolve( path.endsWith( '/draft' ) ? { id: 42 } : [] ) );
		Object.keys( mockFormProps ).forEach( ( key ) => delete mockFormProps[ key ] );
	} );

	it( 'saves a new event as a draft, then updates that draft', async () => {
		openModal( 'create' );

		await act( async () => {
			mockFormProps.onSaveDraft();
		} );
		await act( async () => {
			mockFormProps.onSaveDraft();
		} );

		const saves = apiFetch.mock.calls.map( ( [ args ] ) => args ).filter( ( args ) => 'POST' === args.method );
		expect( saves ).toEqual( [
			{ path: '/wporg-groups/v1/draft', method: 'POST', data: { title: 'Meetup' } },
			{ path: '/wporg-groups/v1/draft/42', method: 'POST', data: { title: 'Meetup' } },
		] );
	} );

	it( 'offers no Save draft when editing an existing event', () => {
		openModal( 'edit', 7 );

		expect( mockFormProps.mode ).toBe( 'edit' );
		expect( mockFormProps.onSaveDraft ).toBeUndefined();
	} );
} );
