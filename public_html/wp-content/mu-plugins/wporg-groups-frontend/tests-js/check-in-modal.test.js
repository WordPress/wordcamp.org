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

describe( 'CheckInModal single check-ins', () => {
	afterEach( () => {
		apiFetch.mockReset();
	} );

	// Compact response for rows given as in `listOf()`.
	const changesOf = ( attendees ) => {
		const ids = ( test ) => attendees.filter( test ).map( ( item ) => item.commentId );

		return {
			attending: ids( ( item ) => 'attending' === item.status ),
			waitingList: ids( ( item ) => 'waiting_list' === item.status ),
			checkedIn: ids( ( item ) => item.checkedIn ),
			noShow: ids( ( item ) => item.noShow ),
			walkInsWithoutAccount: 0,
			isOpen: true,
		};
	};

	// Requests the test answers by hand, in any order.
	const holdRequests = () => {
		const requests = [];
		apiFetch.mockImplementation(
			( options ) =>
				new Promise( ( resolve, reject ) => {
					requests.push( {
						options,
						resolve: ( value ) => act( async () => resolve( value ) ),
						reject: ( error ) => act( async () => reject( error ) ),
					} );
				} )
		);
		return requests;
	};

	const boxes = ( renderer ) => renderer.root.findAllByType( CheckboxControl );
	const ticks = ( renderer ) => boxes( renderer ).map( ( box ) => box.props.checked );
	const tick = ( renderer, index, checked ) =>
		act( async () => {
			boxes( renderer )[ index ].props.onChange( checked );
		} );

	const three = [ row( 1, 'attending', false ), row( 2, 'attending', false ), row( 3, 'attending', false ) ];
	const withTicks = ( ...ids ) =>
		three.map( ( item ) => ( { ...item, checkedIn: ids.includes( item.commentId ) } ) );

	test( 'asks for the compact response and shows what others changed', async () => {
		const renderer = await renderModal( listOf( three ) );
		const requests = holdRequests();

		await tick( renderer, 0, true );
		expect( requests[ 0 ].options ).toEqual( {
			path: '/wporg-groups/v1/event/7/check-in/1',
			method: 'POST',
			data: { checked_in: true, compact: true },
		} );
		expect( boxes( renderer )[ 0 ].props.disabled ).toBe( true );

		// Another organizer checked in 3 meanwhile.
		await requests[ 0 ].resolve( changesOf( withTicks( 1, 3 ) ) );
		expect( ticks( renderer ) ).toEqual( [ true, false, true ] );
		expect( boxes( renderer )[ 0 ].props.disabled ).toBe( false );
		expect( requests ).toHaveLength( 1 );
	} );

	test( 'takes the full list from a server that does not know the compact response', async () => {
		const renderer = await renderModal( listOf( three ) );

		apiFetch.mockResolvedValueOnce( listOf( withTicks( 1, 2 ) ) );
		await tick( renderer, 0, true );
		expect( ticks( renderer ) ).toEqual( [ true, true, false ] );
	} );

	test( 'loads the list once for a walk-in someone else added', async () => {
		const renderer = await renderModal( listOf( three ) );
		const requests = holdRequests();
		const four = [ ...withTicks( 1 ), row( 4, 'attending', true ) ];

		await tick( renderer, 0, true );
		await requests[ 0 ].resolve( changesOf( [ ...four, row( 5, 'attending', false ) ] ) );
		expect( requests ).toHaveLength( 2 );
		expect( requests[ 1 ].options ).toEqual( { path: '/wporg-groups/v1/event/7/check-in' } );

		// Ticked while the list loads, which it then doesn't know about.
		await tick( renderer, 1, true );
		await requests[ 1 ].resolve( listOf( four ) );
		expect( ticks( renderer ) ).toEqual( [ true, true, false, true ] );

		await requests[ 2 ].resolve( changesOf( [ ...withTicks( 1, 2 ), row( 4, 'attending', true ) ] ) );
		expect( requests ).toHaveLength( 3 );
		expect( ticks( renderer ) ).toEqual( [ true, true, false, true ] );
	} );

	test( 'keeps looking for someone the full list lacked, but not on every tick', async () => {
		const renderer = await renderModal( listOf( three ) );
		const requests = holdRequests();
		const now = jest.spyOn( Date, 'now' ).mockReturnValue( 1000000 );
		const four = [ ...three, row( 4, 'attending', false ) ];
		// Ticks 1 or unticks it, and answers with 4 on the list.
		const tickAndAnswer = async ( checked ) => {
			await tick( renderer, 0, checked );
			await requests[ requests.length - 1 ].resolve( changesOf( four ) );
		};

		// Missing once can be a cached list, so the next tick asks again.
		await tickAndAnswer( true );
		await requests[ 1 ].resolve( listOf( three ) );
		await tickAndAnswer( true );
		expect( requests ).toHaveLength( 4 );
		await requests[ 3 ].resolve( listOf( three ) );

		// Missing twice is more likely an account that's gone.
		await tickAndAnswer( true );
		await tickAndAnswer( true );
		expect( requests ).toHaveLength( 6 );

		now.mockReturnValue( 1000000 + 61000 );
		await tickAndAnswer( true );
		expect( requests ).toHaveLength( 8 );
		await requests[ 7 ].resolve( listOf( four ) );
		expect( ticks( renderer ) ).toHaveLength( 4 );
		now.mockRestore();
	} );

	const oneMoreWalkIn = ( renderer ) =>
		act( async () => {
			renderer.root
				.findAllByType( Button )
				.find( ( button ) => 'One more walk-in' === button.props.label )
				.props.onClick();
		} );

	test( 'keeps the walk-in count over late responses, so the next step is right', async () => {
		const renderer = await renderModal( { ...listOf( three ), walkInsWithoutAccount: 3 } );
		const requests = holdRequests();
		const answer = ( count, ...ids ) => ( {
			...changesOf( withTicks( ...ids ) ),
			walkInsWithoutAccount: count,
		} );

		await tick( renderer, 0, true );
		await oneMoreWalkIn( renderer );
		await tick( renderer, 1, true );
		expect( requests[ 1 ].options.data ).toEqual( { count: 4, compact: true } );

		// Both ticks were handled before the count was saved. One answer comes
		// before the count's own, the other after it.
		await requests[ 2 ].resolve( answer( 3, 1, 2 ) );
		await requests[ 1 ].resolve( answer( 4, 1, 2 ) );
		await requests[ 0 ].resolve( answer( 3, 1 ) );
		await oneMoreWalkIn( renderer );
		expect( requests[ 3 ].options.data.count ).toBe( 5 );
		await requests[ 3 ].resolve( answer( 5, 1, 2 ) );

		// A count another organizer set still comes through.
		await tick( renderer, 2, true );
		await requests[ 4 ].resolve( answer( 8, 1, 2, 3 ) );
		await oneMoreWalkIn( renderer );
		expect( requests[ 5 ].options.data.count ).toBe( 9 );
	} );

	test( 'shows a tick as saved when only its response was lost', async () => {
		const renderer = await renderModal( listOf( three ) );
		const requests = holdRequests();

		await tick( renderer, 0, true );
		await tick( renderer, 1, true );
		await requests[ 0 ].reject( { message: 'You are probably offline.' } );
		expect( ticks( renderer ) ).toEqual( [ false, true, false ] );

		await requests[ 1 ].resolve( changesOf( withTicks( 1, 2 ) ) );
		expect( ticks( renderer ) ).toEqual( [ true, true, false ] );
	} );

	test( 'loads the list again for someone added while it was loading', async () => {
		const renderer = await renderModal( listOf( three ) );
		const requests = holdRequests();
		const four = [ ...withTicks( 1 ), row( 4, 'attending', true ) ];
		const five = [ ...withTicks( 1, 2 ), row( 4, 'attending', true ), row( 5, 'attending', true ) ];

		await tick( renderer, 0, true );
		await requests[ 0 ].resolve( changesOf( four ) );
		await tick( renderer, 1, true );
		await requests[ 2 ].resolve( changesOf( five ) );
		expect( requests ).toHaveLength( 3 );

		await requests[ 1 ].resolve( listOf( four ) );
		expect( requests ).toHaveLength( 4 );
		await requests[ 3 ].resolve( listOf( five ) );
		expect( ticks( renderer ) ).toEqual( [ true, true, false, true, true ] );
		expect( requests ).toHaveLength( 4 );
	} );

	test( 'still works when loading the new row fails, and asks again next time', async () => {
		const renderer = await renderModal( listOf( three ) );
		const requests = holdRequests();
		const four = [ ...withTicks( 1 ), row( 4, 'attending', true ) ];

		await tick( renderer, 0, true );
		await requests[ 0 ].resolve( changesOf( four ) );
		await requests[ 1 ].reject( { message: 'You are probably offline.' } );
		expect( ticks( renderer ) ).toEqual( [ true, false, false ] );
		expect( renderer.root.findAllByType( Notice ) ).toHaveLength( 0 );

		await tick( renderer, 0, false );
		await requests[ 2 ].resolve( changesOf( four ) );
		expect( requests ).toHaveLength( 4 );
	} );

	test( 'keeps every tick when responses arrive out of order', async () => {
		const renderer = await renderModal( listOf( three ) );
		const requests = holdRequests();

		await tick( renderer, 0, true );
		await tick( renderer, 1, true );

		// The second was saved after the first, but its response came first.
		await requests[ 1 ].resolve( changesOf( withTicks( 1, 2 ) ) );
		await requests[ 0 ].resolve( changesOf( withTicks( 1 ) ) );
		expect( ticks( renderer ) ).toEqual( [ true, true, false ] );
	} );

	test( 'takes back only the tick that failed to save', async () => {
		const renderer = await renderModal( listOf( three ) );
		const requests = holdRequests();

		await tick( renderer, 0, true );
		await tick( renderer, 1, true );
		await requests[ 0 ].reject( { message: 'You are probably offline.' } );
		expect( ticks( renderer ) ).toEqual( [ false, true, false ] );
		expect( boxes( renderer )[ 0 ].props.disabled ).toBe( false );
		expect( renderer.root.findByType( Notice ).props.children ).toBe(
			'Could not update Person 1: You are probably offline.'
		);

		await requests[ 1 ].resolve( changesOf( withTicks( 2 ) ) );
		expect( ticks( renderer ) ).toEqual( [ false, true, false ] );
	} );

	test( 'shows the row unticked when the server did not store it', async () => {
		const renderer = await renderModal( listOf( three ) );

		apiFetch.mockResolvedValueOnce( changesOf( three ) );
		await tick( renderer, 0, true );
		expect( ticks( renderer ) ).toEqual( [ false, false, false ] );
	} );
} );
