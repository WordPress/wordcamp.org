/* eslint-disable id-length -- Fetch Response fixtures use the native `ok` property. */

import { sameOriginFetch, sameOriginUrl } from '../src/components/same-origin';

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
