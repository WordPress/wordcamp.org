const { test, expect } = require( '@playwright/test' );
const { STORAGE_STATE } = require( './utils/accounts' );

test.describe( 'event RSVP accessibility', () => {
	test.use( { storageState: STORAGE_STATE.organiser1 } );

	test( 'attendee dialog traps focus and restores it to its native trigger', async ( { page } ) => {
		test.slow(); // A cold boot of the inline block editor behind the modal.

		// The seeded events are all in the past with no RSVPs, and a past event
		// with nobody attended shows no attendee count to open (#2501). So
		// publish an upcoming event, which RSVPs the organizer.
		await page.goto( '' );
		await page.getByRole( 'button', { name: '+ Create event', exact: true } ).click();

		const modal = page.locator( '.wporg-groups-event-modal' );
		await modal.getByLabel( 'Event title' ).fill( `RSVP accessibility E2E ${ Date.now() }` );
		// Far enough out to stay clear of the front page's capped "Upcoming events"
		// ranking that other specs' events compete for (see utils/pin-event-far-future.js).
		await modal.getByLabel( 'Date', { exact: true } ).fill( '2099-03-05' );
		await modal.getByLabel( 'Start time' ).fill( '12:00' );
		await modal.getByLabel( 'Duration' ).selectOption( { label: '1 hour' } );
		await modal.getByRole( 'button', { name: 'Create event' } ).click();
		await page.waitForURL( /\/event\//, { timeout: 30000 } );

		const trigger = page.getByRole( 'button', { name: 'View attendees' } );
		await expect( trigger ).toHaveCount( 1 );
		expect( await trigger.evaluate( ( element ) => element.tagName ) ).toBe( 'BUTTON' );

		const notice = page.getByRole( 'status' ).and( page.locator( '.wporg-event-rsvp__notice' ) );
		await expect( notice ).toHaveAttribute( 'aria-live', 'polite' );
		await expect( notice ).toHaveAttribute( 'aria-atomic', 'true' );

		await trigger.click();

		const dialog = page.getByRole( 'dialog', { name: 'Event attendees' } );
		await expect( dialog ).toBeVisible();

		const close = dialog.getByRole( 'button', { name: 'Close' } );
		await expect( close ).toBeFocused();

		const focusable = dialog.locator(
			'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
		);
		const focusableCount = await focusable.count();
		expect( focusableCount ).toBeGreaterThan( 0 );

		await page.keyboard.press( 'Shift+Tab' );
		await expect( focusable.nth( focusableCount - 1 ) ).toBeFocused();

		await page.keyboard.press( 'Tab' );
		await expect( close ).toBeFocused();

		await page.keyboard.press( 'Escape' );
		await expect( dialog ).toBeHidden();
		await expect( trigger ).toBeFocused();
	} );
} );
