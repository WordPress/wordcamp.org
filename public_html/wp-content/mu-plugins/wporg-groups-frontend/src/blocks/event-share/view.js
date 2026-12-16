/**
 * Event share links: the "Other apps" button.
 *
 * The button is server-rendered `hidden`; this shows it only where the browser
 * has a share sheet, and opens the sheet on click with the same message the
 * links send. Without one, the links beside it still work.
 */

/**
 * Reveals and wires every share sheet button under `root`.
 *
 * @param {Document|Element} root      Where to look.
 * @param {Navigator}        navigator The browser's navigator, swappable in tests.
 */
export function init( root = document, navigator = window.navigator ) {
	if ( typeof navigator?.share !== 'function' ) {
		return;
	}

	root.querySelectorAll( '.wporg-event-share__more' ).forEach( ( button ) => {
		const data = {
			title: button.dataset.title,
			text: button.dataset.text,
			url: button.dataset.url,
		};

		if ( typeof navigator.canShare === 'function' && ! navigator.canShare( data ) ) {
			return;
		}

		button.addEventListener( 'click', async () => {
			try {
				await navigator.share( data );
			} catch {
				// Closing the sheet rejects too, and there's nothing to say
				// about that; the links beside the button are still there.
			}
		} );
		button.hidden = false;
	} );
}

init();
