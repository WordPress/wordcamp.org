/**
 * The loader for the event and settings modals.
 *
 * jsdom doesn't fetch scripts, so the tests settle each one by hand.
 */
const SRC = '../js/organizer-tools';

/** Render a page with both modals' scripts held back, and start the loader. */
function start() {
	document.head.innerHTML = '';
	document.body.innerHTML = `
		<button id="create" data-wporg-groups-modal="create">Create event</button>
		<a id="settings" href="/members/" data-wporg-settings-open="members">Settings</a>
		<div id="wporg-groups-event-modal-root"></div>
		<template id="wporg-groups-organizer-tools" data-create-hash="#create-event">
			<script src="https://example.org/one.js" id="one-js"></script>
			<script id="one-js-after">window.inlineRuns = ( window.inlineRuns || 0 ) + 1;</script>
			<script src="https://example.org/two.js" id="two-js"></script>
		</template>
		<div id="wporg-groups-organizer-tools-status" role="status"
			data-loading="Loading" data-failed="Failed" data-retry="Try again"></div>`;
	jest.isolateModules( () => require( SRC ) );
}

const byId = ( id ) => document.getElementById( id );
const status = () => byId( 'wporg-groups-organizer-tools-status' );
const added = () => [ ...document.querySelectorAll( 'body > script[src]' ) ].map( ( { id } ) => id );
const flush = async ( time = 0 ) => jest.advanceTimersByTimeAsync( time );

/**
 * Finish loading one script.
 *
 * @param {string} id    Script ID.
 * @param {string} event How it went: `load` or `error`.
 */
async function settle( id, event = 'load' ) {
	document.querySelector( `body > #${ id }` ).dispatchEvent( new Event( event ) );
	await flush();
}

/** What the modal does once it listens for clicks. */
async function mount() {
	byId( 'wporg-groups-event-modal-root' ).dataset.ready = '';
	await flush( 20 );
}

describe( 'organizer tools loader', () => {
	const listeners = [];

	beforeEach( () => {
		jest.useFakeTimers();
		delete window.inlineRuns;
		window.location.hash = '';

		// Every start() listens on the document again, so drop them after each test.
		for ( const target of [ document, window ] ) {
			const add = target.addEventListener.bind( target );
			jest.spyOn( target, 'addEventListener' ).mockImplementation( ( ...args ) => {
				listeners.push( [ target, ...args ] );
				add( ...args );
			} );
		}
	} );

	afterEach( () => {
		listeners.splice( 0 ).forEach( ( [ target, ...args ] ) => target.removeEventListener( ...args ) );
		jest.restoreAllMocks();
		jest.useRealTimers();
	} );

	it( 'loads nothing until it is needed', () => {
		start();

		expect( added() ).toEqual( [] );
		expect( window.inlineRuns ).toBeUndefined();
	} );

	it( 'runs the scripts in order, then repeats the click once', async () => {
		start();
		byId( 'create' ).click();
		await flush();

		expect( byId( 'create' ).getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( added() ).toEqual( [ 'one-js' ] );
		expect( window.inlineRuns ).toBeUndefined();

		await settle( 'one-js' );
		expect( window.inlineRuns ).toBe( 1 );
		expect( added() ).toEqual( [ 'one-js', 'two-js' ] );

		// A second click while loading changes nothing.
		byId( 'create' ).click();
		await settle( 'two-js' );

		const opened = jest.fn();
		byId( 'create' ).addEventListener( 'click', opened );
		await mount();

		expect( opened ).toHaveBeenCalledTimes( 1 );
		expect( document.activeElement ).toBe( byId( 'create' ) );
		expect( byId( 'create' ).hasAttribute( 'aria-busy' ) ).toBe( false );
		expect( added() ).toEqual( [ 'one-js', 'two-js' ] );
	} );

	it( 'says it is loading only when that takes a while', async () => {
		start();
		byId( 'create' ).click();
		await flush( 100 );
		expect( status().textContent ).toBe( '' );

		await flush( 400 );
		expect( status().textContent ).toBe( 'Loading' );
	} );

	it( 'offers a retry that carries on where it stopped', async () => {
		start();
		byId( 'create' ).click();
		await flush();
		await settle( 'one-js' );
		await settle( 'two-js', 'error' );

		expect( status().textContent ).toBe( 'FailedTry again' );
		expect( byId( 'create' ).hasAttribute( 'aria-busy' ) ).toBe( false );

		status().querySelector( 'button' ).click();
		await flush();
		expect( document.activeElement ).toBe( byId( 'create' ) );
		expect( added() ).toEqual( [ 'one-js', 'two-js' ] );

		await settle( 'two-js' );
		const opened = jest.fn();
		byId( 'create' ).addEventListener( 'click', opened );
		await mount();

		expect( opened ).toHaveBeenCalledTimes( 1 );
		expect( window.inlineRuns ).toBe( 1 );
		expect( status().textContent ).toBe( '' );
	} );

	// Chrome hands a failed preload's error to the next request for the file.
	it( 'asks again for a script whose preload failed', async () => {
		start();
		byId( 'create' ).click();
		document.querySelector( 'link[rel="preload"][href$="one.js"]' ).dispatchEvent( new Event( 'error' ) );
		await flush();
		await settle( 'one-js', 'error' );

		expect( added() ).toEqual( [ 'one-js' ] );
		expect( status().querySelector( 'button' ) ).toBeNull();

		// The second failure is a real one.
		await settle( 'one-js', 'error' );
		expect( status().querySelector( 'button' ) ).not.toBeNull();
	} );

	it( 'leaves a link alone when its modal is not on the page', () => {
		start();
		let prevented;
		document.addEventListener( 'click', ( event ) => {
			prevented = event.defaultPrevented;
			event.preventDefault(); // jsdom can't follow links.
		} );
		byId( 'settings' ).click();

		expect( prevented ).toBe( false );
		expect( added() ).toEqual( [] );
	} );

	it( 'loads for the toolbar link’s fragment', async () => {
		window.location.hash = '#create-event';
		start();
		await flush();

		expect( added() ).toEqual( [ 'one-js' ] );
	} );

	it( 'loads ahead on keyboard focus, but not with data saver on', async () => {
		window.navigator.connection = { saveData: true };
		start();
		byId( 'create' ).focus();
		await flush();
		expect( added() ).toEqual( [] );

		byId( 'create' ).blur();
		delete window.navigator.connection;
		byId( 'create' ).focus();
		await flush();
		expect( added() ).toEqual( [ 'one-js' ] );
		expect( byId( 'create' ).hasAttribute( 'aria-busy' ) ).toBe( false );
	} );
} );
