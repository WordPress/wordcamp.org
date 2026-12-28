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
	const route = '/wporg-groups/v1/event/12/rsvp';

	beforeEach( () => {
		document.head.innerHTML = '<link rel="https://api.w.org/" href="/group/seattle/wp-json/">';
		global.fetch = jest.fn().mockResolvedValue( { ok: true } );
	} );

	test.each( [
		'/group/seattle/wp-json/wporg-groups/v1/event/12/rsvp',
		`${ window.location.origin }/group/seattle/wp-json/wporg-groups/v1/event/12/rsvp`,
	] )( 'requests %s', async ( url ) => {
		const options = { method: 'POST' };

		await restFetch( url, route, options );

		expect( global.fetch ).toHaveBeenCalledWith( url, options );
	} );

	test( 'matches the query string when the route has one', async () => {
		await restFetch( '/group/seattle/wp-json/a/v1/join?source=rsvp', '/a/v1/join?source=rsvp' );

		expect( global.fetch ).toHaveBeenCalledWith( '/group/seattle/wp-json/a/v1/join?source=rsvp' );
	} );

	test.each( [
		'https://example.com/group/seattle/wp-json/wporg-groups/v1/event/12/rsvp',
		'/group/seattle/wp-json/wporg-groups/v1/event/13/rsvp',
		'/group/seattle/wp-json/wporg-groups/v1/event/12/rsvp?_method=DELETE',
		'/group/seattle/wp-json/wporg-groups/v1/event/12/rsvp/../../../members/9/role',
		'/group/seattle/wp-json/wporg-groups/v1/members/9/role?role=member&x=/group/seattle/wp-json/wporg-groups/v1/event/12/rsvp',
		'/?rest_route=/wp/v2/posts&x=/group/seattle/wp-json/wporg-groups/v1/event/12/rsvp',
		'/wp-admin/admin-ajax.php#/group/seattle/wp-json/wporg-groups/v1/event/12/rsvp',
		'/group/portland/wp-json/wporg-groups/v1/event/12/rsvp',
		'/wp-json/wporg-groups/v1/event/12/rsvp',
		'/wp-admin/admin-ajax.php/wp-json/wporg-groups/v1/event/12/rsvp',
		'/group/seattle/wp-json/wporg-groups/v1/event/12/rsvp#x',
		'',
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
