/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';

jest.mock( '@wordpress/data', () => ( { useSelect: jest.fn() } ) );
jest.mock( '../../../data', () => ( { WC_BLOCKS_STORE: 'wordcamp' } ) );

describe( 'useScheduleData', () => {
	let useScheduleData;

	beforeAll( () => {
		global.WordCampBlocks = { schedule: { timezone: 'UTC' } };

		// Loaded here because the module reads `WordCampBlocks` as soon as it's evaluated.
		useScheduleData = require( '../data' ).useScheduleData;
	} );

	afterAll( () => {
		delete global.WordCampBlocks;
	} );

	it( 'should only request the fields that the block uses', () => {
		const getEntities = jest.fn( () => null );
		const select = () => ( { getEntities, getSiteSettings: () => null } );
		useSelect.mockImplementation( ( mapSelect ) => mapSelect( select ) );

		expect( useScheduleData( {} ).loading ).toBe( true );

		const getArgs = ( entityName ) =>
			getEntities.mock.calls.find(
				( [ , name ] ) => entityName === name
			)[ 2 ];

		expect( getArgs( 'wcb_track' )._fields ).toEqual( [
			'id',
			'name',
			'slug',
		] );

		// The partial `meta` is only safe outside of the `edit` context; see `fetchScheduleData()`.
		expect( getArgs( 'wcb_session' ) ).toEqual( {
			context: 'view',
			_fields: [
				'id',
				'link',
				'meta._wcpt_session_time',
				'meta._wcpt_session_duration',
				'meta._wcpt_session_type',
				'session_category',
				'session_speakers',
				'session_track',
				'slug',
				'title',
			],
		} );
	} );
} );
