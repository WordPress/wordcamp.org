/**
 * The check-in modal's "Check in everyone" button (#2468): it shows while
 * someone who RSVP'd attending is left to check in, saves through the
 * `/check-in/all` route, and says how many it checked in.
 */

import { act, create } from 'react-test-renderer';

jest.mock(
	'@wordpress/element',
	() => {
		const React = jest.requireActual( 'react' );

		return {
			createElement: React.createElement,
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
		const stub = ( name ) => {
			const Component = ( props ) => React.createElement( 'div', { 'data-stub': name }, props.children );
			Component.displayName = name;
			return Component;
		};

		return {
			Button: stub( 'Button' ),
			CheckboxControl: stub( 'CheckboxControl' ),
			Modal: stub( 'Modal' ),
			Notice: stub( 'Notice' ),
			Spinner: stub( 'Spinner' ),
			TextControl: stub( 'TextControl' ),
		};
	},
	{ virtual: true }
);

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text ) => text,
		_n: ( single, plural, count ) => ( 1 === count ? single : plural ),
		sprintf: ( format, ...args ) =>
			format.replace( /%(?:(\d+)\$)?[sd]/g, ( match, position ) => args[ position ? position - 1 : 0 ] ),
	} ),
	{ virtual: true }
);

const apiFetch = require( '@wordpress/api-fetch' );
const { Button, CheckboxControl, Notice } = require( '@wordpress/components' );
const CheckInModal = require( '../src/blocks/event-manage/check-in-modal' ).default;

function listOf( attendees ) {
	return {
		attendees,
		checkedInCount: attendees.filter( ( item ) => item.checkedIn ).length,
		walkInsWithoutAccount: 0,
		isOpen: true,
	};
}

function row( commentId, status, checkedIn ) {
	return { commentId, name: `Person ${ commentId }`, login: `p${ commentId }`, photo: '', status, checkedIn };
}

async function renderModal( list ) {
	apiFetch.mockResolvedValueOnce( list );

	let renderer;
	await act( async () => {
		renderer = create( <CheckInModal eventId={ 7 } recurrenceId="" onClose={ () => {} } /> );
	} );

	return renderer;
}

function everyoneButton( renderer ) {
	return renderer.root
		.findAllByType( Button )
		.find( ( button ) => 'Check in everyone' === button.props.children );
}

describe( 'CheckInModal "Check in everyone"', () => {
	afterEach( () => {
		apiFetch.mockReset();
	} );

	test( 'checks everyone in through the route and says how many', async () => {
		const renderer = await renderModal(
			listOf( [ row( 1, 'attending', true ), row( 2, 'attending', false ), row( 3, 'attending', false ) ] )
		);

		apiFetch.mockResolvedValueOnce( {
			...listOf( [ row( 1, 'attending', true ), row( 2, 'attending', true ), row( 3, 'attending', true ) ] ),
			checkedInNow: 2,
		} );

		await act( async () => {
			everyoneButton( renderer ).props.onClick();
		} );

		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/wporg-groups/v1/event/7/check-in/all',
			method: 'POST',
		} );
		expect( renderer.root.findByType( Notice ).props.children ).toBe(
			'Checked in 2 people. Untick anyone who didn’t come.'
		);
		expect( renderer.root.findAllByType( CheckboxControl ).every( ( box ) => box.props.checked ) ).toBe(
			true
		);

		// Nobody left, so the button goes away.
		expect( everyoneButton( renderer ) ).toBeUndefined();
	} );

	test( 'says how many it checked in, not how many others checked in meanwhile', async () => {
		const renderer = await renderModal(
			listOf( [ row( 1, 'attending', false ), row( 2, 'attending', false ) ] )
		);

		// Another organizer checked in person 1 while this request ran.
		apiFetch.mockResolvedValueOnce( {
			...listOf( [ row( 1, 'attending', true ), row( 2, 'attending', true ) ] ),
			checkedInNow: 1,
		} );

		await act( async () => {
			everyoneButton( renderer ).props.onClick();
		} );

		expect( renderer.root.findByType( Notice ).props.children ).toBe(
			'Checked in 1 person. Untick anyone who didn’t come.'
		);
	} );

	test( 'is not offered when only no-shows are left', async () => {
		const renderer = await renderModal(
			listOf( [ row( 1, 'attending', true ), { ...row( 2, 'attending', false ), noShow: true } ] )
		);

		expect( everyoneButton( renderer ) ).toBeUndefined();
	} );

	test( 'labels a no-show, until they are checked in', async () => {
		const renderer = await renderModal(
			listOf( [
				{ ...row( 1, 'attending', false ), noShow: true },
				row( 2, 'attending', false ),
				row( 3, 'waiting_list', false ),
			] )
		);

		const notes = () => renderer.root.findAllByType( CheckboxControl ).map( ( box ) => box.props.help );

		expect( notes() ).toEqual( [ 'No-show', undefined, 'Waiting list' ] );

		// Ticked, before the server answers.
		apiFetch.mockReturnValueOnce( new Promise( () => {} ) );

		await act( async () => {
			renderer.root.findAllByType( CheckboxControl )[ 0 ].props.onChange( true );
		} );

		expect( notes() ).toEqual( [ undefined, undefined, 'Waiting list' ] );
	} );

	test( 'is not offered when only the waiting list is left', async () => {
		const renderer = await renderModal(
			listOf( [ row( 1, 'attending', true ), row( 2, 'waiting_list', false ) ] )
		);

		expect( everyoneButton( renderer ) ).toBeUndefined();
	} );

	test( 'shows the error and keeps the list when it fails', async () => {
		const renderer = await renderModal( listOf( [ row( 1, 'attending', false ) ] ) );

		apiFetch.mockRejectedValueOnce( { message: 'Check-in opens an hour before the event starts.' } );

		await act( async () => {
			everyoneButton( renderer ).props.onClick();
		} );

		expect( renderer.root.findByType( Notice ).props.children ).toBe(
			'Check-in opens an hour before the event starts.'
		);
		expect( renderer.root.findByType( CheckboxControl ).props.checked ).toBe( false );
		expect( everyoneButton( renderer ).props.disabled ).toBe( false );
	} );
} );
