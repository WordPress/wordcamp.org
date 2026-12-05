/* eslint-disable id-length -- Fetch Response fixtures use the native `ok` property. */

import { goToLoginUrl, sameOriginFetch, sameOriginUrl } from '../src/components/same-origin';

describe( 'sameOriginUrl', () => {
	test.each( [
		'/wp-json/wporg-groups/v1/event/12/rsvp',
		'wp-login.php?redirect_to=%2F',
		`${ window.location.origin }/wp-login.php`,
	] )( 'keeps %s', ( url ) => {
		expect( sameOriginUrl( url ) ).toBe( url );
	} );

	test.each( [
		'https://example.com/wp-json/',
		'//example.com/wp-json/',
		'/\\example.com/wp-json/',
		'javascript:void(0)',
		' JavaScript:void(0)',
		'data:text/html,hi',
		'',
		undefined,
		null,
		42,
	] )( 'drops %p', ( url ) => {
		expect( sameOriginUrl( url ) ).toBe( '' );
	} );
} );

describe( 'sameOriginFetch', () => {
	beforeEach( () => {
		global.fetch = jest.fn().mockResolvedValue( { ok: true } );
	} );

	test( 'passes same-origin requests through', async () => {
		const options = { method: 'POST' };

		await sameOriginFetch( '/wp-json/wporg-groups/v1/members/join', options );

		expect( global.fetch ).toHaveBeenCalledWith( '/wp-json/wporg-groups/v1/members/join', options );
	} );

	test( 'does not request other origins', async () => {
		await expect( sameOriginFetch( 'https://example.com/collect', { method: 'POST' } ) ).rejects.toThrow();

		expect( global.fetch ).not.toHaveBeenCalled();
	} );
} );

describe( 'goToLoginUrl', () => {
	let originalLocation;

	beforeEach( () => {
		originalLocation = window.location;
		delete window.location;
		window.location = { href: 'http://localhost/event/', origin: 'http://localhost' };
	} );

	afterEach( () => {
		window.location = originalLocation;
	} );

	test.each( [
		'https://login.wordpress.org/?redirect_to=https%3A%2F%2Fevents.wordpress.org%2Fgroup%2Fa%2F&locale=en_US',
		'http://localhost/wp-login.php?redirect_to=%2Fevent%2F',
		'/wp-login.php?redirect_to=%2Fevent%2F',
	] )( 'goes to %s', ( url ) => {
		goToLoginUrl( url );

		expect( window.location.href ).toBe( url );
	} );

	test.each( [
		'https://login.wordpress.org.example.com/',
		'http://login.wordpress.org/',
		'https://example.com/wp-login.php',
		'//example.com/',
		'javascript:void(0)',
		'',
		undefined,
	] )( 'stays put for %p', ( url ) => {
		goToLoginUrl( url );

		expect( window.location.href ).toBe( 'http://localhost/event/' );
	} );
} );
