/**
 * The group settings Sponsors tab saves the whole list in the order shown,
 * and points at the sponsor the server refused (#2659).
 */

import { createElement } from 'react';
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
			Notice: stub( 'Notice' ),
			Spinner: stub( 'Spinner' ),
			TextControl: stub( 'TextControl' ),
		};
	},
	{ virtual: true }
);

jest.mock(
	'../src/components/event-form/featured-image-picker',
	() => {
		const React = jest.requireActual( 'react' );
		const Picker = ( props ) => React.createElement( 'div', { 'data-stub': 'FeaturedImagePicker' }, props.label );
		Picker.displayName = 'FeaturedImagePicker';
		return { __esModule: true, default: Picker };
	}
);

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text ) => text,
		sprintf: ( format, ...args ) => args.reduce( ( text, arg ) => text.replace( /%[sd]/, arg ), format ),
	} ),
	{ virtual: true }
);

const apiFetch = require( '@wordpress/api-fetch' );
const { Button, Notice, TextControl } = require( '@wordpress/components' );
const FeaturedImagePicker = require( '../src/components/event-form/featured-image-picker' ).default;
const SponsorsTab = require( '../src/blocks/group-settings/components/sponsors-tab' ).default;

const SAVED = {
	sponsors: [
		{ name: 'Greenfield Community College', url: 'https://gcc.example.org/', description: 'Venue sponsor', logo: 5, logoUrl: 'https://example.test/gcc.png' },
		{ name: 'Pizza Place', url: '', description: '', logo: 0, logoUrl: '' },
	],
	maxSponsors: 3,
};

/**
 * The POST bodies the tab sent.
 */
let posts;

async function renderLoaded( onPost = ( data ) => Promise.resolve( data ), loaded = SAVED ) {
	posts = [];
	apiFetch.mockImplementation( ( options ) => {
		if ( ! options.method ) {
			return loaded instanceof Error ? Promise.reject( loaded ) : Promise.resolve( loaded );
		}

		posts.push( options.data );
		return onPost( options.data );
	} );

	let renderer;
	await act( async () => {
		renderer = create( createElement( SponsorsTab ) );
	} );

	return renderer;
}

function button( renderer, text ) {
	return renderer.root.findAllByType( Button ).find(
		( node ) => text === node.props.children || text === node.props.label || text === node.props[ 'aria-label' ]
	);
}

function names( renderer ) {
	return renderer.root.findAllByType( TextControl )
		.filter( ( node ) => 'Name' === node.props.label )
		.map( ( node ) => node.props.value );
}

async function click( node ) {
	await act( async () => {
		node.props.onClick();
	} );
}

describe( 'Sponsors tab', () => {
	it( 'shows the saved sponsors in order', async () => {
		const renderer = await renderLoaded();

		expect( names( renderer ) ).toEqual( [ 'Greenfield Community College', 'Pizza Place' ] );
		expect( renderer.root.findAllByType( FeaturedImagePicker )[ 0 ].props.imageId ).toBe( 5 );
	} );

	it( 'saves the whole list in the order shown, without browser-only fields', async () => {
		const renderer = await renderLoaded();

		await click( button( renderer, 'Move Pizza Place up' ) );
		await click( button( renderer, 'Save' ) );

		expect( posts[ 0 ].sponsors ).toEqual( [
			{ name: 'Pizza Place', url: '', description: '', logo: 0 },
			{ name: 'Greenfield Community College', url: 'https://gcc.example.org/', description: 'Venue sponsor', logo: 5 },
		] );
		expect( renderer.root.findByType( Notice ).props.status ).toBe( 'success' );
	} );

	it( 'adds and removes sponsors', async () => {
		const renderer = await renderLoaded();

		await click( button( renderer, '+ Add sponsor' ) );

		expect( names( renderer ) ).toEqual( [ 'Greenfield Community College', 'Pizza Place', '' ] );

		await act( async () => {
			renderer.root.findAllByType( TextControl ).filter( ( node ) => 'Name' === node.props.label )[ 2 ].props.onChange( 'Coffee Co' );
		} );
		await click( button( renderer, 'Remove Greenfield Community College' ) );
		await click( button( renderer, 'Save' ) );

		expect( posts[ 0 ].sponsors.map( ( sponsor ) => sponsor.name ) ).toEqual( [ 'Pizza Place', 'Coffee Co' ] );
	} );

	it( 'stops offering to add sponsors at the limit', async () => {
		const renderer = await renderLoaded();

		await click( button( renderer, '+ Add sponsor' ) );

		expect( button( renderer, '+ Add sponsor' ).props.disabled ).toBe( true );
	} );

	it( 'can\'t move the first sponsor up or the last one down', async () => {
		const renderer = await renderLoaded();

		expect( button( renderer, 'Move Greenfield Community College up' ).props.disabled ).toBe( true );
		expect( button( renderer, 'Move Pizza Place down' ).props.disabled ).toBe( true );
	} );

	it( 'marks the sponsor the server refused, and keeps the list as typed', async () => {
		const renderer = await renderLoaded( () =>
			Promise.reject( {
				code: 'wporg_groups_invalid_sponsor_url',
				message: 'The link for Pizza Place isn\'t a web address.',
				data: { status: 400, index: 1 },
			} )
		);

		await click( button( renderer, 'Save' ) );

		const items = renderer.root.findAllByType( 'li' );

		expect( items[ 0 ].props.className ).not.toContain( 'is-invalid' );
		expect( items[ 1 ].props.className ).toContain( 'is-invalid' );
		expect( renderer.root.findByType( Notice ).props.status ).toBe( 'error' );
		expect( names( renderer ) ).toEqual( [ 'Greenfield Community College', 'Pizza Place' ] );
	} );

	it( 'won\'t save after a failed load, which would wipe the list', async () => {
		const renderer = await renderLoaded( undefined, new Error( 'Nope' ) );

		expect( button( renderer, 'Save' ).props.disabled ).toBe( true );
		expect( button( renderer, '+ Add sponsor' ).props.disabled ).toBe( true );
	} );
} );
