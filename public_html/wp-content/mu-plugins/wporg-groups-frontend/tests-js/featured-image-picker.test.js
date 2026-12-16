/**
 * The image picker's Replace and Remove buttons say which image they act on,
 * since one form can hold several pickers (#2593).
 */

import { createElement } from 'react';
import { act, create } from 'react-test-renderer';

jest.mock(
	'@wordpress/element',
	() => {
		const React = jest.requireActual( 'react' );

		return {
			createElement: React.createElement,
			createInterpolateElement: ( text ) => text,
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/components',
	() => {
		const React = jest.requireActual( 'react' );
		const Button = ( props ) => React.createElement( 'button', { 'aria-label': props[ 'aria-label' ] }, props.children );

		return { Button };
	},
	{ virtual: true }
);

jest.mock( '@wordpress/i18n', () => ( { __: ( text ) => text } ), { virtual: true } );

const FeaturedImagePicker = require( '../src/components/event-form/featured-image-picker' ).default;

function renderPicker( props ) {
	let renderer;
	act( () => {
		renderer = create(
			createElement( FeaturedImagePicker, {
				imageId: 5,
				imageUrl: 'https://example.test/cover.png',
				onChange: () => {},
				classPrefix: 'test-picker',
				help: 'Help text',
				...props,
			} )
		);
	} );

	return renderer;
}

function buttonsByText( renderer ) {
	return Object.fromEntries(
		renderer.root.findAllByType( 'button' ).map( ( node ) => [ node.props.children, node.props[ 'aria-label' ] ] )
	);
}

describe( 'FeaturedImagePicker', () => {
	it( 'names the image on Replace and Remove', () => {
		const buttons = buttonsByText(
			renderPicker( { replaceLabel: 'Replace cover image', removeLabel: 'Remove cover image' } )
		);

		expect( buttons.Replace ).toBe( 'Replace cover image' );
		expect( buttons.Remove ).toBe( 'Remove cover image' );
	} );

	it( 'names the featured image when the caller passes no names', () => {
		const buttons = buttonsByText( renderPicker( {} ) );

		expect( buttons.Replace ).toBe( 'Replace featured image' );
		expect( buttons.Remove ).toBe( 'Remove featured image' );
	} );
} );
