/**
 * The cancel dialog (#2471): canceling sends the organizer's note to the
 * status route, restoring sends no note, and a refusal from the server is
 * shown instead of reloading the page.
 */

import { act, create } from 'react-test-renderer';

jest.mock(
	'@wordpress/element',
	() => {
		const React = jest.requireActual( 'react' );

		return {
			createElement: React.createElement,
			useState: React.useState,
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
			Modal: stub( 'Modal' ),
			Notice: stub( 'Notice' ),
			TextareaControl: stub( 'TextareaControl' ),
		};
	},
	{ virtual: true }
);

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( text ) => text,
		_x: ( text ) => text,
	} ),
	{ virtual: true }
);

const apiFetch = require( '@wordpress/api-fetch' );
const { Notice, TextareaControl } = require( '@wordpress/components' );
const CancelEventModal = require( '../src/blocks/event-manage/cancel-event-modal' ).default;

function renderModal( props ) {
	let renderer;
	act( () => {
		renderer = create(
			<CancelEventModal
				eventId={ 7 }
				restore={ false }
				onClose={ () => {} }
				onDone={ () => {} }
				{ ...props }
			/>
		);
	} );

	return renderer;
}

async function submit( renderer ) {
	await act( async () => {
		renderer.root.findByType( 'form' ).props.onSubmit( { preventDefault: () => {} } );
	} );
}

describe( 'CancelEventModal', () => {
	afterEach( () => {
		apiFetch.mockReset();
	} );

	test( 'cancels with the note to attendees, then hands over', async () => {
		const onDone = jest.fn();
		const renderer = renderModal( { onDone } );

		apiFetch.mockResolvedValueOnce( { success: true, canceled: true, emailed: 3 } );

		act( () => {
			renderer.root.findByType( TextareaControl ).props.onChange( 'The venue flooded.' );
		} );
		await submit( renderer );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wporg-groups/v1/event/7/status',
			method: 'POST',
			data: { status: 'canceled', message: 'The venue flooded.' },
		} );
		expect( onDone ).toHaveBeenCalled();
	} );

	test( 'restores with no note field and no note sent', async () => {
		const renderer = renderModal( { restore: true } );

		expect( renderer.root.findAllByType( TextareaControl ) ).toHaveLength( 0 );

		apiFetch.mockResolvedValueOnce( { success: true, canceled: false, emailed: 0 } );
		await submit( renderer );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wporg-groups/v1/event/7/status',
			method: 'POST',
			data: { status: 'scheduled' },
		} );
	} );

	test( 'shows the server’s reason and stays open when refused', async () => {
		const onDone = jest.fn();
		const renderer = renderModal( { onDone } );

		apiFetch.mockRejectedValueOnce( { message: 'This event is already canceled.' } );
		await submit( renderer );

		expect( onDone ).not.toHaveBeenCalled();
		expect( renderer.root.findByType( Notice ).props.children ).toBe( 'This event is already canceled.' );
	} );
} );
