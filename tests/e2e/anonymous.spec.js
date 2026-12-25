const { test, expect } = require( '@playwright/test' );

/**
 * A logged-out visitor should be able to browse the group site normally.
 */
test.describe( 'anonymous visitor', () => {
	test( 'front page renders', async ( { page } ) => {
		const response = await page.goto( '' );
		expect( response.status() ).toBe( 200 );

		// The count lives in the hero's meta row; the sidebar's membership
		// block deliberately leaves it out.
		const heroCount = page.locator( '.groups-site-hero-meta .wporg-group-membership__count' );
		await expect( heroCount ).toBeVisible();
		await expect( heroCount ).toHaveText( /\d+ members?/ );
		await expect( heroCount ).toHaveAttribute( 'href', /\/members\/$/ );

		const sidebar = page.locator( '.groups-site-sidebar' );
		await expect( sidebar.getByRole( 'button', { name: 'Join this group' } ) ).toBeVisible();
		await expect( sidebar.locator( '.wporg-group-membership__count' ) ).toHaveCount( 0 );
	} );

	test( 'phones get a Join button in the hero, ahead of the content', async ( { page } ) => {
		await page.goto( '' );

		const heroJoin = page.locator( '.groups-site-hero-join button' );

		// On desktop the sidebar's button is already beside the hero.
		await page.setViewportSize( { width: 1280, height: 900 } );
		await expect( heroJoin ).toBeHidden();

		await page.setViewportSize( { width: 375, height: 800 } );
		await expect( heroJoin ).toBeVisible();
	} );

	test( '404 page keeps a route back to the group', async ( { page } ) => {
		const response = await page.goto( `missing-page-${ Date.now() }` );
		expect( response.status() ).toBe( 404 );

		// The route home is the group-name crumb in the local navigation
		// bar's breadcrumb trail ("{group} / Page not found").
		const groupBackLink = page.locator( '.wp-block-wporg-site-breadcrumbs a' ).first();
		await expect( groupBackLink ).toBeVisible();
		await expect( groupBackLink ).toHaveAttribute( 'href', /\/group\/sunshine-coast-qld\/?$/ );
	} );
} );
