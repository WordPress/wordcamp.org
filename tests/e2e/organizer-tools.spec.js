const { test, expect } = require( '@playwright/test' );
const { STORAGE_STATE } = require( './utils/accounts' );

/**
 * The event and settings modals' scripts load when an organizer opens one,
 * not with the page.
 *
 * Requires the `eventorganiser1` / `password` test user.
 */
test.describe( 'organizer tools', () => {
	test.use( { storageState: STORAGE_STATE.eventorganiser1 } );

	test( 'load on demand, and can be retried after losing the connection', async ( { page, context } ) => {
		await page.goto( '' );
		const create = page.locator( '[data-wporg-groups-modal="create"]' ).first();
		await expect( create ).toBeVisible();
		expect( await page.evaluate( () => !! window.wp?.blockEditor ) ).toBe( false );

		await context.setOffline( true );
		await create.click();
		const retry = page.getByRole( 'button', { name: 'Try again' } );
		await expect( retry ).toBeVisible();

		await context.setOffline( false );
		await retry.click();
		const dialog = page.getByRole( 'dialog', { name: 'Create event' } );
		await expect( dialog ).toBeVisible();
		await expect( retry ).toBeHidden();

		await dialog.getByRole( 'button', { name: 'Close', exact: true } ).click();
		await expect( create ).toBeFocused();
	} );
} );
