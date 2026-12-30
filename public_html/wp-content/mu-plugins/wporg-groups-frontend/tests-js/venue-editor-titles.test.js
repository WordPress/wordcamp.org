/**
 * VenueEditor decodes HTML entities when loading an existing venue and when
 * handing the saved venue name back to its caller.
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
			useRef: React.useRef,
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
			TextControl: ( { label, value, onChange } ) =>
				React.createElement( 'input', {
					'aria-label': label,
					value: value || '',
					onChange: ( ev ) => onChange && onChange( ev.target.value ),
				} ),
			TextareaControl: ( { label, value } ) =>
				React.createElement( 'textarea', {
					'aria-label': label,
					value: value || '',
					readOnly: true,
				} ),
			Button: ( { onClick, type, disabled, children } ) =>
				React.createElement(
					'button',
					{ type: type || 'button', onClick, disabled },
					children
				),
			Spinner: () => null,
			Notice: ( { children } ) => React.createElement( 'div', {}, children ),
		};
	},
	{ virtual: true }
);

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@wordpress/i18n', () => ( { __: ( text ) => text, _x: ( text ) => text } ), { virtual: true } );
jest.mock( 'leaflet', () => ( {} ), { virtual: true } );

global.IS_REACT_ACT_ENVIRONMENT = true;

const { createRoot } = require( 'react-dom/client' );
const apiFetch = require( '@wordpress/api-fetch' );
const VenueEditor = require( '../src/blocks/event-manage/venue-editor' ).default;

describe( 'VenueEditor title entity decoding', () => {
	let container;
	let root;

	beforeEach( () => {
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( () => {
		act( () => root.unmount() );
		container.remove();
		apiFetch.mockReset();
	} );

	test( 'decodes rendered entities when loading a venue and raw entities when saving', async () => {
		const onSave = jest.fn();

		apiFetch
			.mockResolvedValueOnce( {
				id: 5,
				title: { rendered: 'Hall &lt; 100 &gt; &amp; Joe&#8217;s' },
				meta: {},
			} )
			.mockResolvedValueOnce( {
				id: 5,
				title: { raw: 'Hall &lt; 100 &gt; &amp; Joe&#039;s' },
			} );

		await act( async () => {
			root.render( <VenueEditor venueId={ 5 } onSave={ onSave } onCancel={ jest.fn() } /> );
		} );

		const nameInput = container.querySelector( 'input[aria-label="Venue name"]' );
		expect( nameInput.value ).toBe( 'Hall < 100 > & Joe’s' );

		const saveButton = [ ...container.querySelectorAll( 'button' ) ].find(
			( button ) => 'Save venue' === button.textContent
		);
		await act( async () => {
			saveButton.click();
		} );

		expect( onSave ).toHaveBeenCalledWith( {
			id: 5,
			name: "Hall < 100 > & Joe's",
		} );
	} );
} );
