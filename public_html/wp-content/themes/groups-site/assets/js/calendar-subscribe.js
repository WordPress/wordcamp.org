/**
 * The "Copy feed address" button under "Subscribe to calendar".
 *
 * It's rendered hidden, so it never shows without a working handler; this
 * reveals it and copies the address on click. The outcome is said in words in
 * the status region under the links, which screen readers announce. Where the
 * address can't be copied, or there's no clipboard at all, that's the address.
 */
( function () {
	document.querySelectorAll( '.groups-site-calendar-subscribe__copy' ).forEach( function ( item ) {
		const status = item.closest( '.groups-site-calendar-subscribe' ).querySelector( '[role="status"]' );

		item.querySelector( 'button' ).addEventListener( 'click', async function () {
			// Emptied first so a second copy is announced again.
			status.textContent = '';

			try {
				await window.navigator.clipboard.writeText( item.dataset.url );
				status.textContent = item.dataset.copied;
			} catch {
				status.textContent = item.dataset.failed;
			}
		} );
		item.hidden = false;
	} );
} )();
