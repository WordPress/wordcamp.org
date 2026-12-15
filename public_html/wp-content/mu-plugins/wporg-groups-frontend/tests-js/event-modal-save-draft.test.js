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

global.IS_REACT_ACT_ENVIRONMENT = true;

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

function posts() {
	return apiFetch.mock.calls.map( ( [ args ] ) => args ).filter( ( args ) => 'POST' === args.method ).map( ( args ) => args.path );
}

describe( 'Event modal Save draft', () => {
	let resolveDraft;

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
		apiFetch.mockImplementation( ( { path } ) => {
			if ( path.endsWith( '/draft' ) ) {
				return new Promise( ( resolve ) => {
					resolveDraft = () => resolve( { id: 42 } );
				} );
			}
			return Promise.resolve( path.includes( '/draft/' ) ? { id: 42 } : [] );
		} );
		Object.keys( mockFormProps ).forEach( ( key ) => delete mockFormProps[ key ] );
	} );

	// Closing the modal unmounts it, so the next test starts without a draft.
	afterEach( async () => {
		jest.useRealTimers();
		window.confirm = () => true;
		await act( async () => {
			mockFormProps.onCancel();
		} );
	} );

	it( 'saves a new event as a draft, then updates that draft', async () => {
		openModal( 'create' );

		act( () => {
			mockFormProps.onSaveDraft();
		} );
		expect( mockFormProps.isSavingDraft ).toBe( true );
		await act( async () => {
			resolveDraft();
		} );
		expect( mockFormProps.isSavingDraft ).toBe( false );
		await act( async () => {
			mockFormProps.onSaveDraft();
		} );

		expect( posts() ).toEqual( [ '/wporg-groups/v1/draft', '/wporg-groups/v1/draft/42' ] );
	} );

	it( 'publishes the draft being saved rather than a second event', async () => {
		delete window.location;
		window.location = { href: '', reload: () => {} };
		openModal( 'create' );

		act( () => {
			mockFormProps.onSaveDraft();
		} );
		let published;
		act( () => {
			published = mockFormProps.onSubmitPayload( { title: 'Meetup' } );
		} );
		await act( async () => {
			resolveDraft();
			await published;
		} );

		expect( posts() ).toEqual( [ '/wporg-groups/v1/draft', '/wporg-groups/v1/draft/42/publish' ] );
	} );

	it( 'keeps edits made during a save for the next autosave', async () => {
		jest.useFakeTimers();
		openModal( 'create' );

		act( () => {
			mockFormProps.onDirty();
			mockFormProps.onSaveDraft();
		} );
		act( () => {
			mockFormProps.onDirty();
		} );
		await act( async () => {
			resolveDraft();
		} );
		await act( async () => {
			jest.advanceTimersByTime( 5000 );
		} );

		expect( posts() ).toEqual( [ '/wporg-groups/v1/draft', '/wporg-groups/v1/draft/42' ] );
	} );

	it( 'offers no Save draft when editing an existing event', () => {
		openModal( 'edit', 7 );

		expect( mockFormProps.mode ).toBe( 'edit' );
		expect( mockFormProps.onSaveDraft ).toBeUndefined();
	} );
} );
