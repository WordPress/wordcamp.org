import {
	addMinutesToTime,
	followStartTime,
	getDuration,
	getMinutesBetween,
} from '../src/components/event-form/event-time';

describe( 'event times', () => {
	it( 'adds minutes and wraps past midnight', () => {
		expect( addMinutesToTime( '18:00', 120 ) ).toBe( '20:00' );
		expect( addMinutesToTime( '23:30', 90 ) ).toBe( '01:00' );
		expect( addMinutesToTime( '', 60 ) ).toBe( '' );
	} );

	it( 'counts minutes across midnight', () => {
		expect( getMinutesBetween( '18:00', '20:00' ) ).toBe( 120 );
		expect( getMinutesBetween( '22:00', '01:00' ) ).toBe( 180 );
		expect( getMinutesBetween( '', '20:00' ) ).toBe( 0 );
	} );

	it( 'has no duration without both times', () => {
		expect( getDuration( '18:00', '20:00' ) ).toBe( 120 );
		expect( getDuration( '', '20:00' ) ).toBeNull();
		expect( getDuration( '18:00', '' ) ).toBeNull();
	} );

	it( 'keeps no duration for equal times or an all-day event', () => {
		expect( getDuration( '10:00', '10:00' ) ).toBeNull();
		expect( getDuration( '00:00', '23:59' ) ).toBeNull();
		expect( getDuration( '00:00', '23:30' ) ).toBe( 1410 );
	} );

	it( 'keeps the duration when the start moves (#2500)', () => {
		const duration = getDuration( '18:00', '20:00' );

		expect( followStartTime( '19:00', duration, '20:00' ) ).toBe( '21:00' );
		expect( followStartTime( '17:30', duration, '20:00' ) ).toBe( '19:30' );
	} );

	it( 'keeps a custom duration and wraps it past midnight', () => {
		const duration = getDuration( '18:00', '19:45' );

		expect( followStartTime( '23:00', duration, '19:45' ) ).toBe( '00:45' );
	} );

	it( 'leaves the end alone when there is nothing to shift', () => {
		expect( followStartTime( '19:00', null, '' ) ).toBe( '' );
		expect( followStartTime( '19:00', null, '20:00' ) ).toBe( '20:00' );
		expect( followStartTime( '', 120, '20:00' ) ).toBe( '20:00' );
	} );
} );
