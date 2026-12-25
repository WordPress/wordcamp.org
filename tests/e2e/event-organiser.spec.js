const { test, expect } = require( '@playwright/test' );
const { STORAGE_STATE } = require( './utils/accounts' );

/**
 * Event Organizers (author role) manage events through wp-admin's native
 * GatherPress editor — the custom `wporg/event-manage` front-end block is
 * registered but not placed in any template (a known, tracked issue; see
 * the "Known-issues appendix" in the groups-gatherpress-compat-test skill),
 * so this exercises the actual working path rather than the unreachable one.
 *
 * Requires the `eventorganiser1` / `password` test user from the skill's
 * environment-setup step.
 */
test.describe( 'event organizer (author role)', () => {
	test.use( { storageState: STORAGE_STATE.eventorganiser1 } );

	test( 'can create and publish an event via wp-admin, and it appears on the front page', async ( { page } ) => {
		test.slow(); // The block editor can be slow to boot on a cold local dev stack.

		await page.goto( 'wp-admin/post-new.php?post_type=gatherpress_event' );
		await page.locator( 'iframe[name="editor-canvas"]' ).waitFor( { state: 'attached', timeout: 60000 } );

		const title = `E2E Test Event ${ Date.now() }`;
		// The block editor's canvas (including the title field) renders
		// inside an iframe.
		const editorCanvas = page.locator( 'iframe[name="editor-canvas"]' ).contentFrame();
		await editorCanvas.getByRole( 'textbox', { name: 'Add title' } ).fill( title );
		await editorCanvas.getByRole( 'textbox', { name: 'Add title' } ).press( 'Tab' );

		// Both the toolbar toggle and (once open) the confirm button inside
		// the publish panel are named exactly "Publish" — scope each to its
		// own labelled region to avoid a strict-mode ambiguity.
		const publishButton = page.getByLabel( 'Editor top bar' ).getByRole( 'button', { name: 'Publish', exact: true } );
		await expect( publishButton ).toBeEnabled( { timeout: 10000 } );
		await publishButton.click();

		const confirmPublishButton = page.getByLabel( 'Editor publish' ).getByRole( 'button', { name: 'Publish', exact: true } );
		await expect( confirmPublishButton ).toBeEnabled( { timeout: 10000 } );
		await confirmPublishButton.click();

		await expect( page.getByTestId( 'snackbar' ).getByText( 'Event published.' ) ).toBeVisible( { timeout: 15000 } );

		// "Upcoming events" is capped, so on a busy site it may not have a slot
		// for this event. Once the organizer attends it, the home page shows it
		// either there or in "My upcoming events", which has no cap.
		const viewLink = page.getByTestId( 'snackbar' ).getByRole( 'link', { name: 'View Event' } );
		await page.goto( await viewLink.getAttribute( 'href' ) );
		await page.locator( '.wp-block-wporg-event-rsvp .wporg-event-rsvp__button' ).click();
		// The button's own text changes before the RSVP is saved. This notice waits for the server.
		await expect( page.getByRole( 'status' ) ).toHaveText( /attending/i );

		await page.goto( '' );
		await expect( page.locator( '#main' ).getByRole( 'heading', { name: title } ) ).toBeVisible();
	} );
} );
