/**
 * Escape in the venue editor closes only the venue editor. The event form and
 * Settings modals that open it close on Escape themselves, from a capture
 * listener on document.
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
			TextControl: stub( 'TextControl' ),
			TextareaControl: stub( 'TextareaControl' ),
			Button: stub( 'Button' ),
			Spinner: stub( 'Spinner' ),
			Notice: stub( 'Notice' ),
		};
	},
	{ virtual: true }
);

jest.mock( '@wordpress/api-fetch', () => jest.fn( () => Promise.resolve( {} ) ), { virtual: true } );

jest.mock( '@wordpress/i18n', () => ( { __: ( text ) => text, _x: ( text ) => text } ), { virtual: true } );

jest.mock( 'leaflet', () => ( {} ), { virtual: true } );

const VenueEditor = require( '../src/blocks/event-manage/venue-editor' ).default;

describe( 'VenueEditor Escape', () => {
	it( 'closes the venue editor without reaching the modal that opened it', async () => {
		const parentClose = jest.fn();
		const parentListener = ( event ) => {
			if ( 'Escape' === event.key ) {
				parentClose();
			}
		};
		document.addEventListener( 'keydown', parentListener, true );

		const onCancel = jest.fn();
		let renderer;
		await act( async () => {
			renderer = create( createElement( VenueEditor, { venueId: 0, onSave: jest.fn(), onCancel, inline: true } ) );
		} );

		document.body.dispatchEvent( new KeyboardEvent( 'keydown', { key: 'Escape', bubbles: true } ) );

		expect( onCancel ).toHaveBeenCalledTimes( 1 );
		expect( parentClose ).not.toHaveBeenCalled();

		document.removeEventListener( 'keydown', parentListener, true );
		act( () => renderer.unmount() );
	} );
} );
