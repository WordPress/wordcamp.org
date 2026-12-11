/**
 * The group settings Design tab sends an image only once it changes, and a
 * refused image or a change made during a save doesn't get stuck (#2593).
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
			RadioControl: stub( 'RadioControl' ),
			Button: stub( 'Button' ),
			Notice: stub( 'Notice' ),
			Spinner: stub( 'Spinner' ),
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
		sprintf: ( format, ...args ) => args.reduce( ( text, arg ) => text.replace( '%s', arg ), format ),
	} ),
	{ virtual: true }
);

const apiFetch = require( '@wordpress/api-fetch' );
const { Button, Notice } = require( '@wordpress/components' );
const FeaturedImagePicker = require( '../src/components/event-form/featured-image-picker' ).default;
const DesignTab = require( '../src/blocks/group-settings/components/design-tab' ).default;

const SAVED_ICON = { id: 7, url: 'https://example.test/icon.png' };

const GROUP_INFO = {
	dateFormat: '',
	timeFormat: '',
	dateChoices: [],
	timeChoices: [],
	logo: { id: 0, url: '' },
	cover: { id: 0, url: '' },
	icon: SAVED_ICON,
};

/**
 * The POST bodies the tab sent.
 */
let posts;

async function renderLoaded( onPost ) {
	posts = [];
	apiFetch.mockImplementation( ( options ) => {
		if ( ! options.method ) {
			return Promise.resolve( GROUP_INFO );
		}

		posts.push( options.data );
		return onPost( options.data );
	} );

	let renderer;
	await act( async () => {
		renderer = create( createElement( DesignTab ) );
	} );

	return renderer;
}

function picker( renderer, label ) {
	return renderer.root.findAllByType( FeaturedImagePicker ).find( ( node ) => label === node.props.label );
}

function saveButton( renderer ) {
	return renderer.root.findAllByType( Button ).find( ( node ) => 'primary' === node.props.variant );
}

describe( 'Design tab', () => {
	it( 'always offers a cover image, Home page or not', async () => {
		const renderer = await renderLoaded( () => Promise.resolve( {} ) );

		expect( picker( renderer, 'Cover image' ) ).toBeDefined();
	} );

	it( 'puts a refused icon back, so the next save goes through', async () => {
		const renderer = await renderLoaded( ( data ) =>
			'site_icon' in data
				? Promise.reject( {
					code: 'wporg_groups_invalid_site_icon',
					message: 'The site icon must be a square image, at least 512 × 512 pixels.',
				} )
				: Promise.resolve( {} )
		);

		await act( async () => {
			picker( renderer, 'Site icon' ).props.onChange( 9, 'https://example.test/wide.png' );
		} );
		await act( async () => {
			saveButton( renderer ).props.onClick();
		} );

		expect( posts[ 0 ].site_icon ).toBe( 9 );
		expect( picker( renderer, 'Site icon' ).props.imageId ).toBe( SAVED_ICON.id );
		expect( renderer.root.findByType( Notice ).props.children ).toContain( 'Save again' );

		await act( async () => {
			saveButton( renderer ).props.onClick();
		} );

		expect( posts[ 1 ] ).not.toHaveProperty( 'site_icon' );
		expect( renderer.root.findByType( Notice ).props.status ).toBe( 'success' );
	} );

	it( 'keeps a change made while a save is in flight', async () => {
		let finish;
		const renderer = await renderLoaded( () => new Promise( ( resolve ) => ( finish = resolve ) ) );

		await act( async () => {
			picker( renderer, 'Group logo' ).props.onChange( 3, 'https://example.test/first.png' );
		} );
		await act( async () => {
			saveButton( renderer ).props.onClick();
		} );
		await act( async () => {
			picker( renderer, 'Group logo' ).props.onChange( 4, 'https://example.test/second.png' );
		} );
		await act( async () => {
			finish( {} );
		} );

		expect( posts[ 0 ].site_logo ).toBe( 3 );

		apiFetch.mockImplementation( ( options ) => {
			posts.push( options.data );
			return Promise.resolve( {} );
		} );
		await act( async () => {
			saveButton( renderer ).props.onClick();
		} );

		expect( posts[ 1 ].site_logo ).toBe( 4 );
	} );
} );
