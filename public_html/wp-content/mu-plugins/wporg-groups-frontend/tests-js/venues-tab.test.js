/**
 * Group Settings — Venues tab decodes HTML entities in REST venue titles.
 */

import { act } from 'react';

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

		return {
			Button: ( { onClick, children } ) =>
				React.createElement( 'button', { type: 'button', onClick }, children ),
			Spinner: () => null,
		};
	},
	{ virtual: true }
);

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@wordpress/i18n', () => ( { __: ( text ) => text } ), { virtual: true } );
jest.mock( '../src/blocks/event-manage/venue-editor', () => () => null );

global.IS_REACT_ACT_ENVIRONMENT = true;

const { createRoot } = require( 'react-dom/client' );
const apiFetch = require( '@wordpress/api-fetch' );
const VenuesTab = require( '../src/blocks/group-settings/components/venues-tab' ).default;

describe( 'VenuesTab title decoding', () => {
	let container;
	let root;

	beforeEach( async () => {
		apiFetch.mockResolvedValue( [
			{
				id: 12,
				title: { rendered: 'Joe&#8217;s Café &amp; Hall &lt;100&gt;' },
				meta: { gatherpress_address: '123 Main St' },
			},
		] );

		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );

		await act( async () => {
			root.render( <VenuesTab /> );
		} );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
		apiFetch.mockReset();
	} );

	test( 'decodes HTML entities in rendered venue names', () => {
		expect( container.textContent ).toContain( 'Joe’s Café & Hall <100>' );
		expect( container.textContent ).not.toContain( '&amp;' );
		expect( container.textContent ).not.toContain( '&#8217;' );
	} );
} );
