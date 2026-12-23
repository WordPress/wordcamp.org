/**
 * Covers the groups-site theme's `assets/js/calendar-subscribe.js`, the "Copy
 * feed address" button.
 */

const FEED_URL = 'https://events.wordpress.test/group/example/event/feed/ical/';

function load() {
	jest.isolateModules( () => {
		require( '../../../themes/groups-site/assets/js/calendar-subscribe.js' );
	} );
}

function mockClipboard( writeText ) {
	Object.defineProperty( window.navigator, 'clipboard', { value: { writeText }, configurable: true } );
}

describe( 'copy feed address button', () => {
	beforeEach( () => {
		document.body.innerHTML = `<div class="groups-site-calendar-subscribe">
			<ul>
				<li class="groups-site-calendar-subscribe__copy" data-url="${ FEED_URL }" data-copied="Copied." data-failed="It's ${ FEED_URL }" hidden>
					<button type="button">Copy feed address</button>
				</li>
			</ul>
			<div role="status"></div>
		</div>`;
	} );

	afterEach( () => {
		delete window.navigator.clipboard;
	} );

	it( 'gives the address without a clipboard to copy to', () => {
		load();
		document.querySelector( 'button' ).click();

		expect( document.querySelector( 'li' ).hidden ).toBe( false );
		expect( document.querySelector( '[role="status"]' ).textContent ).toContain( FEED_URL );
	} );

	it( 'copies the address and says so', async () => {
		const writeText = jest.fn().mockResolvedValue();
		mockClipboard( writeText );

		load();
		document.querySelector( 'button' ).click();
		await new Promise( ( resolve ) => setTimeout( resolve ) );

		expect( document.querySelector( 'li' ).hidden ).toBe( false );
		expect( writeText ).toHaveBeenCalledWith( FEED_URL );
		expect( document.querySelector( '[role="status"]' ).textContent ).toBe( 'Copied.' );
	} );

	it( 'gives the address when the copy fails', async () => {
		mockClipboard( jest.fn().mockRejectedValue( new Error( 'denied' ) ) );

		load();
		document.querySelector( 'button' ).click();
		await new Promise( ( resolve ) => setTimeout( resolve ) );

		expect( document.querySelector( '[role="status"]' ).textContent ).toContain( FEED_URL );
	} );
} );
