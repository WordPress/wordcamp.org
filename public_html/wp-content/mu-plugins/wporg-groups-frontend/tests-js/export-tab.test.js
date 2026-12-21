/**
 * Group Settings — Export tab decodes HTML entities in event picker suggestions.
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
			useCallback: React.useCallback,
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
			Notice: ( { children } ) => React.createElement( 'div', {}, children ),
			FormTokenField: ( { label, suggestions } ) =>
				React.createElement(
					'div',
					{ 'data-label': label },
					( suggestions || [] ).map( ( item, index ) =>
						React.createElement( 'span', { key: index, className: 'token-suggestion' }, item )
					)
				),
			SelectControl: () => null,
			TextControl: () => null,
		};
	},
	{ virtual: true }
);

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@wordpress/i18n', () => ( { __: ( text ) => text } ), { virtual: true } );

global.IS_REACT_ACT_ENVIRONMENT = true;

const { createRoot } = require( 'react-dom/client' );
const apiFetch = require( '@wordpress/api-fetch' );
const ExportTab = require( '../src/blocks/group-settings/components/export-tab' ).default;

describe( 'ExportTab event picker', () => {
	let container;
	let root;

	beforeEach( async () => {
		apiFetch.mockResolvedValue( {
			json: async () => [
				{
					id: 42,
					title: { rendered: 'Coffee &amp; Code &#8217;26' },
				},
			],
			headers: {
				get: () => '1',
			},
		} );

		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );

		await act( async () => {
			root.render( <ExportTab /> );
		} );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
		apiFetch.mockReset();
	} );

	test( 'decodes HTML entities in event suggestions', () => {
		const suggestions = [ ...container.querySelectorAll( '.token-suggestion' ) ].map(
			( el ) => el.textContent
		);

		expect( suggestions ).toContain( 'Coffee & Code ’26 (#42)' );
		expect( suggestions.join( ' ' ) ).not.toContain( '&amp;' );
	} );
} );
