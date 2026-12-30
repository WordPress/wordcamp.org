/**
 * The group settings Members tab keeps its search field mounted while a
 * search loads, so typing doesn't lose focus after every letter (#2487), and
 * shows organizers each member's attended and no-show counts (#2468).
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
			useCallback: React.useCallback,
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
			SearchControl: stub( 'SearchControl' ),
			SelectControl: stub( 'SelectControl' ),
			Button: stub( 'Button' ),
			Spinner: stub( 'Spinner' ),
			Notice: stub( 'Notice' ),
		};
	},
	{ virtual: true }
);

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text ) => text,
		_n: jest.fn( ( single, plural, number ) => ( 1 === number ? single : plural ) ),
		sprintf: ( format, ...args ) =>
			format.replace( /%(?:(\d+)\$)?s/g, ( match, position ) => args[ position ? position - 1 : 0 ] ),
	} ),
	{ virtual: true }
);

jest.mock( '../src/blocks/group-settings/components/ownership-transfer-panel', () => () => null );
jest.mock( '../src/blocks/event-manage/message-members-modal', () => () => null );
jest.mock( '../src/blocks/group-settings/components/remove-member-modal', () => () => null );
jest.mock( '../src/blocks/group-settings/components/banned-list', () => () => null );

const apiFetch = require( '@wordpress/api-fetch' );
const { SearchControl, SelectControl, Spinner } = require( '@wordpress/components' );
const { _n } = require( '@wordpress/i18n' );
const { default: MembersTab, AttendanceRecord } = require( '../src/blocks/group-settings/components/members-tab' );

const MEMBERS = [
	{ id: 1, name: 'Ana', role: 'subscriber', avatar: '' },
	{ id: 2, name: 'Ben', role: 'subscriber', avatar: '' },
];

function respondWith( data ) {
	return Promise.resolve( {
		headers: { get: ( name ) => ( 'X-WP-Total' === name ? String( data.length ) : '1' ) },
		json: () => Promise.resolve( data ),
	} );
}

describe( 'AttendanceRecord', () => {
	test( 'shows attended and no-show counts', () => {
		const renderer = create( <AttendanceRecord attendance={ { attended: 3, noShows: 1 } } /> );

		expect( renderer.toJSON().children.join( '' ) ).toBe( 'Attended 3, no-shows 1' );
	} );

	test( 'shows nothing without a record', () => {
		expect( create( <AttendanceRecord /> ).toJSON() ).toBeNull();
		expect( create( <AttendanceRecord attendance={ { attended: 0, noShows: 0 } } /> ).toJSON() ).toBeNull();
	} );
} );

describe( 'MembersTab search', () => {
	afterEach( () => {
		apiFetch.mockReset();
	} );

	test( 'shows a spinner in place of the tab on the first load', () => {
		apiFetch.mockReturnValue( new Promise( () => {} ) );

		let renderer;
		act( () => {
			renderer = create( <MembersTab /> );
		} );

		expect( renderer.root.findAllByType( SearchControl ) ).toHaveLength( 0 );
		expect( renderer.root.findAllByType( Spinner ) ).toHaveLength( 1 );
	} );

	test( 'keeps the same search field mounted while a search loads', async () => {
		apiFetch.mockImplementationOnce( () => respondWith( MEMBERS ) );

		let renderer;
		await act( async () => {
			renderer = create( <MembersTab /> );
		} );

		const field = renderer.root.findByType( SearchControl );

		let resolveSearch;
		apiFetch.mockImplementationOnce(
			() => new Promise( ( resolve ) => {
				resolveSearch = resolve;
			} )
		);

		await act( async () => {
			field.props.onChange( 'A' );
		} );

		// Still loading: the field the person is typing in must not be replaced.
		expect( renderer.root.findByType( SearchControl ) ).toBe( field );
		expect( renderer.root.findAllByType( Spinner ) ).toHaveLength( 1 );
		expect( apiFetch ).toHaveBeenLastCalledWith(
			expect.objectContaining( { path: expect.stringContaining( 'search=A' ) } )
		);

		await act( async () => {
			resolveSearch( await respondWith( MEMBERS.slice( 0, 1 ) ) );
		} );

		expect( renderer.root.findByType( SearchControl ) ).toBe( field );
		expect( renderer.root.findAllByType( Spinner ) ).toHaveLength( 0 );
	} );
} );

describe( 'MembersTab attendance', () => {
	afterEach( () => {
		apiFetch.mockReset();
	} );

	test( 'asks for the attendance record', async () => {
		apiFetch.mockImplementationOnce( () => respondWith( MEMBERS ) );

		await act( async () => {
			create( <MembersTab /> );
		} );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( { path: expect.stringContaining( 'attendance=1' ) } )
		);
	} );

	test( 'keeps the record on the row after a role change', async () => {
		apiFetch.mockImplementationOnce( () =>
			respondWith( [ { ...MEMBERS[ 0 ], attendance: { attended: 3, noShows: 1 } } ] )
		);

		let renderer;
		await act( async () => {
			renderer = create( <MembersTab canManageRoles /> );
		} );

		// The role response carries no attendance record.
		apiFetch.mockImplementationOnce( () => Promise.resolve( { ...MEMBERS[ 0 ], role: 'author' } ) );

		await act( async () => {
			renderer.root.findByType( SelectControl ).props.onChange( 'author' );
		} );

		expect( renderer.root.findByType( SelectControl ).props.value ).toBe( 'author' );
		expect( renderer.root.findByType( AttendanceRecord ).props.attendance ).toEqual( {
			attended: 3,
			noShows: 1,
		} );
	} );
} );

describe( 'MembersTab for organizers', () => {
	afterEach( () => {
		apiFetch.mockReset();
	} );

	test( 'names each role select after its member, for screen readers', async () => {
		apiFetch.mockImplementationOnce( () => respondWith( MEMBERS ) );

		let renderer;
		await act( async () => {
			renderer = create( <MembersTab canManageRoles /> );
		} );

		const selects = renderer.root.findAllByType( SelectControl );

		expect( selects.map( ( select ) => select.props.label ) ).toEqual( [ 'Role for Ana', 'Role for Ben' ] );
		expect( selects.every( ( select ) => select.props.hideLabelFromVision ) ).toBe( true );
	} );

	test( 'counts members with a plural string translators can inflect', async () => {
		apiFetch.mockImplementationOnce( () => respondWith( MEMBERS ) );

		await act( async () => {
			create( <MembersTab canManageRoles /> );
		} );

		expect( _n ).toHaveBeenCalledWith( '%s member', '%s members', 2, 'wordcamporg' );
	} );
} );
