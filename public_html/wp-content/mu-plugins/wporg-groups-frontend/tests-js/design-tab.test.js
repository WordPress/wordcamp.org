/**
 * The group settings Design tab sends an image only once it differs from the
 * saved one, and a refused image or a change made during a save doesn't get
 * stuck (#2593).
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

async function renderLoaded( onPost, groupInfo = GROUP_INFO ) {
	posts = [];
	apiFetch.mockImplementation( ( options ) => {
		if ( ! options.method ) {
			return Promise.resolve( groupInfo );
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

	it( 'leaves a site icon alone when it was chosen and removed again before saving', async () => {
		const renderer = await renderLoaded( () => Promise.resolve( {} ), { ...GROUP_INFO, icon: { id: 0, url: '' } } );

		await act( async () => {
			picker( renderer, 'Site icon' ).props.onChange( 9, 'https://example.test/square.png' );
		} );
		await act( async () => {
			picker( renderer, 'Site icon' ).props.onChange( 0, '' );
		} );
		await act( async () => {
			saveButton( renderer ).props.onClick();
		} );

		// Sending `site_icon: 0` would mark the icon as the organizers' choice,
		// and the Meetup import would then skip the group's photo.
		expect( posts[ 0 ] ).not.toHaveProperty( 'site_icon' );
	} );

	it( 'still sends a saved site icon that was removed', async () => {
		const renderer = await renderLoaded( () => Promise.resolve( {} ) );

		await act( async () => {
			picker( renderer, 'Site icon' ).props.onChange( 0, '' );
		} );
		await act( async () => {
			saveButton( renderer ).props.onClick();
		} );

		expect( posts[ 0 ].site_icon ).toBe( 0 );
	} );

	it( 'names each image on its Replace and Remove buttons', async () => {
		const renderer = await renderLoaded( () => Promise.resolve( {} ) );

		expect( picker( renderer, 'Group logo' ).props ).toMatchObject( {
			replaceLabel: 'Replace logo',
			removeLabel: 'Remove logo',
		} );
		expect( picker( renderer, 'Cover image' ).props ).toMatchObject( {
			replaceLabel: 'Replace cover image',
			removeLabel: 'Remove cover image',
		} );
		expect( picker( renderer, 'Site icon' ).props ).toMatchObject( {
			replaceLabel: 'Replace site icon',
			removeLabel: 'Remove site icon',
		} );
	} );

	it( 'keeps an icon chosen while a refused one was saving, and says so', async () => {
		let refuse;
		const renderer = await renderLoaded( () => new Promise( ( resolve, reject ) => ( refuse = reject ) ) );

		await act( async () => {
			picker( renderer, 'Site icon' ).props.onChange( 9, 'https://example.test/wide.png' );
		} );
		await act( async () => {
			saveButton( renderer ).props.onClick();
		} );
		await act( async () => {
			picker( renderer, 'Site icon' ).props.onChange( 11, 'https://example.test/square.png' );
		} );
		await act( async () => {
			refuse( {
				code: 'wporg_groups_invalid_site_icon',
				message: 'The site icon must be a square image, at least 512 × 512 pixels.',
			} );
		} );

		const notice = renderer.root.findByType( Notice ).props.children;

		expect( picker( renderer, 'Site icon' ).props.imageId ).toBe( 11 );
		expect( notice ).toContain( 'is kept' );
		expect( notice ).not.toContain( 'put back' );

		apiFetch.mockImplementation( ( options ) => {
			posts.push( options.data );
			return Promise.resolve( {} );
		} );
		await act( async () => {
			saveButton( renderer ).props.onClick();
		} );

		expect( posts[ 1 ].site_icon ).toBe( 11 );
	} );
} );
