import {
	checkInPath,
	countLeftToCheckIn,
	filterAttendees,
	MAX_WALK_INS,
	stepWalkInCount,
	unknownRsvps,
	withChanges,
	withCheckIn,
	withFreshList,
} from '../src/blocks/event-manage/check-in-helpers';

const list = {
	attendees: [
		{ commentId: 1, name: 'Ada Lovelace', login: 'ada', checkedIn: false },
		{ commentId: 2, name: 'Grace Hopper', login: 'grace', checkedIn: true },
	],
	checkedInCount: 1,
	isOpen: true,
};

describe( 'check-in helpers', () => {
	it( 'builds the route path, with the date when there is one', () => {
		expect( checkInPath( 5 ) ).toBe( '/wporg-groups/v1/event/5/check-in' );
		expect( checkInPath( 5, '/9' ) ).toBe( '/wporg-groups/v1/event/5/check-in/9' );
		expect( checkInPath( 5, '/all' ) ).toBe( '/wporg-groups/v1/event/5/check-in/all' );
		expect( checkInPath( 5, '', '2026-10-01 18:00' ) ).toBe(
			'/wporg-groups/v1/event/5/check-in?recurrence_id=2026-10-01%2018%3A00'
		);
		expect( checkInPath( 5, '', '', 'walk-in' ) ).toBe( '/wporg-groups/v1/event/5/walk-in' );
		expect( checkInPath( 5, '', '', 'walk-in-count' ) ).toBe( '/wporg-groups/v1/event/5/walk-in-count' );
	} );

	it( 'checks one attendee in and keeps the count in step', () => {
		const updated = withCheckIn( list, 1, true );

		expect( updated.attendees[ 0 ].checkedIn ).toBe( true );
		expect( updated.checkedInCount ).toBe( 2 );
		expect( list.attendees[ 0 ].checkedIn ).toBe( false );
	} );

	it( 'rolls back by applying the opposite state', () => {
		const rolledBack = withCheckIn( withCheckIn( list, 1, true ), 1, false );

		expect( rolledBack.attendees ).toEqual( list.attendees );
		expect( rolledBack.checkedInCount ).toBe( 1 );
	} );

	it( 'leaves the count alone when nothing changes', () => {
		expect( withCheckIn( list, 2, true ).checkedInCount ).toBe( 1 );
		expect( withCheckIn( list, 99, true ).checkedInCount ).toBe( 1 );
	} );

	it( 'filters by name or username, ignoring case', () => {
		expect( filterAttendees( list.attendees, 'HOP' ).map( ( row ) => row.commentId ) ).toEqual( [ 2 ] );
		expect( filterAttendees( list.attendees, 'ada' ).map( ( row ) => row.commentId ) ).toEqual( [ 1 ] );
		expect( filterAttendees( list.attendees, '  ' ) ).toBe( list.attendees );
	} );

	it( 'steps the walk-in count within what the server accepts', () => {
		expect( stepWalkInCount( 2, 1 ) ).toBe( 3 );
		expect( stepWalkInCount( 2, -1 ) ).toBe( 1 );
		expect( stepWalkInCount( 0, -1 ) ).toBe( 0 );
		expect( stepWalkInCount( MAX_WALK_INS, 1 ) ).toBe( MAX_WALK_INS );
		expect( stepWalkInCount( undefined, 1 ) ).toBe( 1 );
	} );

	it( 'brings every row up to date from a compact response', () => {
		const rows = [ 1, 2, 3, 4 ].map( ( commentId ) => ( {
			commentId,
			name: `P${ commentId }`,
			status: 'attending',
			checkedIn: 2 === commentId,
			noShow: false,
		} ) );
		const updated = withChanges(
			{ attendees: rows, checkedInCount: 1, walkInsWithoutAccount: 0, isOpen: true },
			{
				attending: [ 1, 3 ],
				waitingList: [ 4 ],
				checkedIn: [ 1 ],
				noShow: [ 3 ],
				walkInsWithoutAccount: 5,
				isOpen: true,
			},
			new Set( [ 4 ] )
		);

		// 2 left the list, 1 was checked in elsewhere, 3 marked a no-show, 4 moved to the waiting list.
		expect( updated.attendees ).toEqual( [
			{ ...rows[ 0 ], checkedIn: true },
			{ ...rows[ 2 ], noShow: true },
			{ ...rows[ 3 ], status: 'waiting_list' },
		] );
		expect( updated.checkedInCount ).toBe( 1 );
		expect( updated.walkInsWithoutAccount ).toBe( 5 );
	} );

	it( 'keeps newer toggles over an older response', () => {
		const changes = { attending: [ 1, 2 ], waitingList: [], checkedIn: [ 2 ], noShow: [] };
		const toggled = withCheckIn( list, 1, true );

		expect( withChanges( toggled, changes, new Set( [ 1 ] ) ).checkedInCount ).toBe( 2 );
		expect( withChanges( toggled, changes ).checkedInCount ).toBe( 1 );
		expect( withFreshList( toggled, list, new Set( [ 1 ] ) ).checkedInCount ).toBe( 2 );
		expect( withFreshList( toggled, list ) ).toEqual( list );
		expect( withFreshList( null, list ) ).toEqual( list );
	} );

	it( 'finds the RSVPs it has no row for', () => {
		expect( unknownRsvps( list, { attending: [ 1, 2, 7 ], waitingList: [ 8 ] } ) ).toEqual( [ 7, 8 ] );
		expect( unknownRsvps( list, { attending: [ 1 ], waitingList: [] } ) ).toEqual( [] );
	} );

	it( 'counts who "Check in everyone" would check in (#2468)', () => {
		expect(
			countLeftToCheckIn( [
				{ status: 'attending', checkedIn: false },
				{ status: 'attending', checkedIn: true },
				{ status: 'waiting_list', checkedIn: false },
				{ status: 'attending', checkedIn: false },
				{ status: 'attending', checkedIn: false, noShow: true },
			] )
		).toBe( 2 );
		expect( countLeftToCheckIn( [ { status: 'attending', checkedIn: true } ] ) ).toBe( 0 );
		expect( countLeftToCheckIn( [] ) ).toBe( 0 );
	} );
} );
