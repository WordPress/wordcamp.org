/**
 * The group settings About tab sends the group name and tagline only once
 * they are edited. They load decoded, and the route's `sanitize_text_field()`
 * would strip anything in them that looks like a tag on an unrelated save.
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
			TextControl: stub( 'TextControl' ),
			RadioControl: stub( 'RadioControl' ),
			SelectControl: stub( 'SelectControl' ),
			Button: stub( 'Button' ),
			Notice: stub( 'Notice' ),
			Spinner: stub( 'Spinner' ),
		};
	},
	{ virtual: true }
);

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock( '@wordpress/i18n', () => ( { __: ( text ) => text } ), { virtual: true } );

const apiFetch = require( '@wordpress/api-fetch' );
const { TextControl, RadioControl, Button } = require( '@wordpress/components' );
const AboutTab = require( '../src/blocks/group-settings/components/about-tab' ).default;

const GROUP_INFO = {
	title: 'Builders & Co',
	description: 'We <3 WordPress -> join us!',
	location: { type: 'physical', city: 'Pune', countryCode: 'IN' },
	countries: [ { code: 'IN', name: 'India' } ],
	siteLanguage: '',
	siteLanguages: [],
};

async function renderLoaded() {
	apiFetch.mockImplementation( ( options ) => Promise.resolve( options.method ? {} : GROUP_INFO ) );

	let renderer;
	await act( async () => {
		renderer = create( createElement( AboutTab ) );
	} );

	return renderer;
}

function field( renderer, label ) {
	return renderer.root.findAllByType( TextControl ).find( ( node ) => label === node.props.label );
}

async function save( renderer ) {
	const saveButton = renderer.root.findAllByType( Button ).find( ( node ) => 'primary' === node.props.variant );

	await act( async () => {
		await saveButton.props.onClick();
	} );

	return apiFetch.mock.calls.find( ( [ options ] ) => 'POST' === options.method )[ 0 ].data;
}

describe( 'AboutTab save', () => {
	afterEach( () => {
		apiFetch.mockReset();
	} );

	it( 'leaves the name and tagline out when only the location changed', async () => {
		const renderer = await renderLoaded();

		await act( async () => {
			renderer.root.findByType( RadioControl ).props.onChange( 'online' );
		} );

		const data = await save( renderer );

		expect( data ).not.toHaveProperty( 'title' );
		expect( data ).not.toHaveProperty( 'description' );
		expect( data.location ).toEqual( { type: 'online' } );
	} );

	it( 'saves a group that meets both in person and online', async () => {
		const renderer = await renderLoaded();

		await act( async () => {
			renderer.root.findByType( RadioControl ).props.onChange( 'hybrid' );
		} );

		const data = await save( renderer );

		expect( data.location ).toEqual( { type: 'hybrid', city: 'Pune', countryCode: 'IN' } );
	} );

	it( 'sends only the field that was edited', async () => {
		const renderer = await renderLoaded();

		await act( async () => {
			field( renderer, 'Group name' ).props.onChange( 'Builders & Friends' );
		} );

		const data = await save( renderer );

		expect( data.title ).toBe( 'Builders & Friends' );
		expect( data ).not.toHaveProperty( 'description' );
		expect( data ).not.toHaveProperty( 'location' );
	} );
} );
