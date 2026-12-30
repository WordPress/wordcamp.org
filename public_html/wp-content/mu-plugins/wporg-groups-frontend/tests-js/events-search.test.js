/**
 * Covers the groups-site theme's `assets/js/events-search.js`, which resets
 * the events archive when its search field is cleared.
 */

const { readFileSync } = require( 'fs' );
const { resolve } = require( 'path' );

const ARCHIVE_URL = 'https://events.wordpress.test/group/example/events/';
const SCRIPT = readFileSync(
	resolve( __dirname, '../../../themes/groups-site/assets/js/events-search.js' ),
	'utf8'
);

let fakeLocation;

// jsdom's `location` can't be replaced or navigated, so the script runs with a stand-in.
function load() {
	new Function( 'location', SCRIPT )( fakeLocation );
}

function renderForm( hiddenFields ) {
	const hidden = Object.entries( hiddenFields )
		.map( ( [ name, value ] ) => `<input type="hidden" name="${ name }" value="${ value }" />` )
		.join( '' );

	document.body.innerHTML = `<form class="wp-block-search" data-events-search-form="1" action="${ ARCHIVE_URL }">
		<input type="search" name="s" value="" />
		<button type="submit">Search</button>
		${ hidden }
	</form>`;
}

describe( 'clearing the events search', () => {
	beforeEach( () => {
		fakeLocation = { href: `${ ARCHIVE_URL }?s=meetup&event_time=all&event_format=online` };
	} );

	it( 'keeps the applied filters when the clear button empties the field', () => {
		renderForm( { event_time: 'all', event_format: 'online', event_language: 'es', event_topic: 'blocks' } );
		load();

		document.querySelector( 'input[name="s"]' ).dispatchEvent( new Event( 'search' ) );

		expect( fakeLocation.href ).toBe(
			`${ ARCHIVE_URL }?event_format=online&event_language=es&event_topic=blocks`
		);
	} );

	it( 'keeps the applied filters when an empty search is submitted', () => {
		renderForm( { event_time: 'all', event_format: 'in-person' } );
		load();

		document.querySelector( 'form' ).dispatchEvent( new Event( 'submit', { cancelable: true } ) );

		expect( fakeLocation.href ).toBe( `${ ARCHIVE_URL }?event_format=in-person` );
	} );

	it( 'goes back to the plain archive when no filter is applied', () => {
		renderForm( { event_time: 'all' } );
		load();

		document.querySelector( 'input[name="s"]' ).dispatchEvent( new Event( 'search' ) );

		expect( fakeLocation.href ).toBe( ARCHIVE_URL );
	} );
} );
