/**
 * The group settings Members tab keeps its search field mounted while a
 * search loads, so typing doesn't lose focus after every letter (#2487).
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
		sprintf: ( format, ...args ) => args.reduce( ( text, arg ) => text.replace( '%s', arg ), format ),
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
const MembersTab = require( '../src/blocks/group-settings/components/members-tab' ).default;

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
