/**
 * WordPress-logo confetti, for when someone joins a group.
 */

const STORAGE_KEY = 'wporg-groups-joined';
const PIECES = 60;
const COLORS = [ 'blueberry-1', 'blueberry-2', 'pomegranate-1', 'acid-green-1' ];
const LOGO_PATH =
	'M20 10c0-5.51-4.49-10-10-10C4.48 0 0 4.49 0 10c0 5.52 4.48 10 10 10 5.51 0 10-4.48 10-10zM7.78 15.37L4.37 6.22c.55-.02 1.17-.08 1.17-.08.5-.06.44-1.13-.06-1.11 0 0-1.45.11-2.37.11-.18 0-.37 0-.58-.01C4.12 2.69 6.87 1.11 10 1.11c2.33 0 4.45.87 6.05 2.34-.68-.11-1.65.39-1.65 1.58 0 .74.45 1.36.9 2.1.35.61.55 1.36.55 2.46 0 1.49-1.4 5-1.4 5l-3.03-8.37c.54-.02.82-.17.82-.17.5-.05.44-1.25-.06-1.22 0 0-1.44.12-2.38.12-.87 0-2.33-.12-2.33-.12-.5-.03-.56 1.2-.06 1.22l.92.08 1.26 3.41zM17.41 10c.24-.64.74-1.87.43-4.25.7 1.29 1.05 2.71 1.05 4.25 0 3.29-1.73 6.24-4.4 7.78.97-2.59 1.94-5.2 2.92-7.78zM6.1 18.09C3.12 16.65 1.11 13.53 1.11 10c0-1.3.23-2.48.72-3.59C3.25 10.3 4.67 14.2 6.1 18.09zm4.03-6.63l2.58 6.98c-.86.29-1.76.45-2.71.45-.79 0-1.57-.11-2.29-.33.81-2.38 1.62-4.74 2.42-7.1z';

/**
 * A random number in a range.
 *
 * @param {number} min Lowest value.
 * @param {number} max Highest value.
 * @return {number} The number.
 */
function between( min, max ) {
	return min + Math.random() * ( max - min );
}

/**
 * Celebrate on the next page load, since joining reloads the page.
 */
export function celebrateAfterReload() {
	try {
		window.sessionStorage.setItem( STORAGE_KEY, '1' );
	} catch {
		// Storage can be blocked, and joining works without the confetti.
	}
}

/**
 * Drop the confetti if the visitor has just joined.
 */
export function celebrateIfJustJoined() {
	try {
		if ( ! window.sessionStorage.getItem( STORAGE_KEY ) ) {
			return;
		}
		window.sessionStorage.removeItem( STORAGE_KEY );
	} catch {
		return;
	}

	if ( ! window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) {
		dropConfetti();
	}
}

/**
 * Let logos fall over the page once, then remove them.
 */
async function dropConfetti() {
	const overlay = document.createElement( 'div' );
	overlay.className = 'wporg-group-membership-confetti';
	overlay.setAttribute( 'aria-hidden', 'true' );
	overlay.innerHTML = `<svg viewBox="0 0 20 20"><path d="${ LOGO_PATH }"/></svg>`.repeat( PIECES );
	document.body.append( overlay );

	const falls = Array.from( overlay.children, ( piece, index ) => {
		const size = between( 16, 36 );
		const drift = between( -120, 120 );
		const spin = between( -540, 540 );
		piece.style.width = `${ size }px`;
		piece.style.left = `${ between( 0, 100 ) }%`;
		piece.style.fill = `var(--wp--preset--color--${ COLORS[ index % COLORS.length ] })`;

		return piece.animate(
			[
				{ transform: 'none' },
				{ transform: `translate(${ drift }px, calc(100vh + ${ 2 * size }px)) rotate(${ spin }deg)` },
			],
			{
				duration: between( 2000, 3500 ),
				delay: between( 0, 800 ),
				easing: 'cubic-bezier(0.3, 0.2, 0.7, 0.8)',
				fill: 'both',
			}
		).finished;
	} );

	await Promise.allSettled( falls );
	overlay.remove();
}
