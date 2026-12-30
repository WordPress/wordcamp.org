/* eslint-disable id-length -- Fetch Response fixtures use the native `ok` property. */

import { goToLoginUrl, restFetch, sameOriginUrl } from '../src/components/same-origin';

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
	] )( 'drops %p', ( url ) => {
		expect( sameOriginUrl( url ) ).toBe( '' );
	} );
} );

describe( 'restFetch', () => {
	const root = '/group/seattle/wp-json';
	const route = '/wporg-groups/v1/members/join?source=rsvp';

	beforeEach( () => {
		document.head.innerHTML = `<link rel="https://api.w.org/" href="${ root }/">`;
		global.fetch = jest.fn().mockResolvedValue( { ok: true } );
	} );

	test( "requests the route on this group's site", async () => {
		const options = { method: 'POST' };

		await restFetch( root + route, route, options );

		expect( global.fetch ).toHaveBeenCalledWith( root + route, options );
	} );

	test.each( [
		`https://example.com${ root }${ route }`,
		`/group/portland/wp-json${ route }`,
		`${ root }${ route }&_method=DELETE`,
		`${ root }/wporg-groups/v1/members/9/role?role=member&x=${ root }${ route }`,
		undefined,
	] )( 'does not request %p', async ( url ) => {
		await expect( restFetch( url, route, { method: 'POST' } ) ).rejects.toThrow();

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
	] )( 'stays put for %p', ( url ) => {
		goToLoginUrl( url );

		expect( window.location.href ).toBe( 'http://localhost/event/' );
	} );
} );
