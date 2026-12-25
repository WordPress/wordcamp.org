/**
 * Loads the event and settings modals when an organizer goes to open one.
 *
 * Their scripts are in a `<template>` in the footer, in the order WordPress
 * would have printed them. See `inc/organizer-tools.php`.
 */
( function () {
	const ROOTS = {
		'[data-wporg-groups-modal]': 'wporg-groups-event-modal-root',
		'[data-wporg-settings-open]': 'wporg-group-settings-root',
	};
	const TEMPLATE_ID = 'wporg-groups-organizer-tools';
	const HOVER_MS = 80;
	const STATUS_DELAY_MS = 400;
	const MOUNT_TIMEOUT_MS = 15000;

	let remaining = null; // The scripts still to run, in order.
	let loading = null; // The load in progress, or the finished one.
	let trigger = null; // The button to click again once loaded.
	let status = null; // Where it says how loading is going.
	let statusTimer = 0;

	// Files that failed to download ahead. Chrome gives the next request for one the same failure.
	const failedPreloads = new Set();

	const isReady = ( id ) => 'ready' in document.getElementById( id ).dataset;

	/**
	 * The button around an element, if it opens a modal that hasn't loaded.
	 *
	 * Without the modal's root on the page nothing handles the button, so
	 * it's left alone: the link to Settings goes to the Members page then.
	 *
	 * @param {EventTarget} target
	 * @return {Element|null} The button or link.
	 */
	function findTrigger( target ) {
		for ( const [ selector, id ] of Object.entries( ROOTS ) ) {
			const found = target instanceof window.Element && target.closest( selector );
			if ( found && document.getElementById( id ) && ! isReady( id ) ) {
				return found;
			}
		}
		return null;
	}

	/**
	 * Put one script on the page. Resolves when it has run.
	 *
	 * It's copied to a new element because one from a template may not run.
	 *
	 * @param {HTMLScriptElement} source
	 * @return {Promise} Rejects if the file can't be loaded.
	 */
	function run( source ) {
		const script = document.createElement( 'script' );
		for ( const { name, value } of source.attributes ) {
			script.setAttribute( name, value );
		}
		script.nonce = source.nonce;
		script.async = false;
		script.textContent = source.textContent;

		if ( ! source.hasAttribute( 'src' ) ) {
			document.body.append( script );
			return Promise.resolve();
		}

		return new Promise( ( resolve, reject ) => {
			script.onload = resolve;
			script.onerror = () => {
				script.remove();
				reject( new Error( 'Could not load ' + script.src ) );
			};
			document.body.append( script );
		} );
	}

	/**
	 * Start downloading scripts together, although they run one by one.
	 *
	 * One that failed before is prefetched instead, which asks for it again.
	 * Safari has no prefetch, but there preloading it again does the same.
	 *
	 * @param {HTMLScriptElement[]} scripts
	 */
	function preload( scripts ) {
		const files = scripts.filter( ( script ) => script.hasAttribute( 'src' ) );

		files.forEach( ( script ) => {
			const link = document.createElement( 'link' );
			const src = script.getAttribute( 'src' );
			link.rel = failedPreloads.has( src ) && link.relList.supports( 'prefetch' ) ? 'prefetch' : 'preload';
			link.setAttribute( 'as', 'script' );
			[ 'crossorigin', 'integrity', 'referrerpolicy' ].forEach( ( name ) => {
				if ( script.hasAttribute( name ) ) {
					link.setAttribute( name, script.getAttribute( name ) );
				}
			} );
			link.nonce = script.nonce;
			link.href = src;
			link.onload = () => link.remove();
			link.onerror = () => {
				failedPreloads.add( src );
				link.remove();
			};
			document.head.append( link );
		} );
	}

	/**
	 * Wait until the modals on this page listen for clicks.
	 *
	 * @return {Promise} Rejects if they don't get there.
	 */
	function mounted() {
		const ids = Object.values( ROOTS ).filter( ( id ) => document.getElementById( id ) );
		const deadline = Date.now() + MOUNT_TIMEOUT_MS;

		return new Promise( ( resolve, reject ) => {
			( function check() {
				if ( ids.every( isReady ) ) {
					resolve();
				} else if ( Date.now() > deadline ) {
					reject( new Error( 'The organizer tools did not start' ) );
				} else {
					setTimeout( check, 10 );
				}
			} )();
		} );
	}

	async function loadScripts() {
		if ( ! remaining ) {
			const template = document.getElementById( TEMPLATE_ID );
			remaining = Array.from( template.content.querySelectorAll( 'script' ) );
		}

		preload( remaining );

		// After a failure this carries on from the script that failed, so none runs twice.
		while ( remaining.length ) {
			const script = remaining[ 0 ];
			try {
				await run( script );
			} catch ( error ) {
				// If that was the failed preload again, this one is a real request.
				if ( ! failedPreloads.delete( script.getAttribute( 'src' ) ) ) {
					throw error;
				}
				await run( script );
			}
			remaining.shift();
		}

		await mounted();
	}

	/**
	 * Load the modals, once.
	 *
	 * @return {Promise} Rejects if that failed. The next call tries again.
	 */
	function load() {
		if ( ! loading ) {
			loading = loadScripts();
			loading.catch( () => {
				loading = null;
			} );
		}
		return loading;
	}

	/**
	 * Say how it's going, in a region that screen readers announce.
	 *
	 * It's added empty on the first click, some time before there's anything
	 * to say: a region that appears together with its text may not be read out.
	 *
	 * @param {string} state `loading`, `failed`, or empty for nothing.
	 */
	function showStatus( state ) {
		const text = document.getElementById( TEMPLATE_ID ).dataset;

		if ( ! status ) {
			status = document.createElement( 'div' );
			status.className = 'wporg-groups-tools-status';
			status.setAttribute( 'role', 'status' );
			document.body.append( status );
		}

		clearTimeout( statusTimer );
		status.textContent = '';

		if ( ! state ) {
			return;
		}

		const message = document.createElement( 'p' );
		message.textContent = text[ state ];
		status.append( message );

		if ( 'failed' === state ) {
			const retry = document.createElement( 'button' );
			retry.type = 'button';
			retry.textContent = text.retry;
			retry.addEventListener( 'click', () => {
				trigger?.focus();
				open( trigger );
			} );
			status.append( retry );
		}
	}

	/**
	 * Load the modals, then open the one that was asked for.
	 *
	 * @param {Element|null} from The button that was clicked, or null when the
	 *                            address asks for a modal, which opens itself.
	 */
	async function open( from ) {
		trigger?.removeAttribute( 'aria-busy' );
		trigger = from;
		trigger?.setAttribute( 'aria-busy', 'true' );
		showStatus( '' );
		statusTimer = setTimeout( showStatus, STATUS_DELAY_MS, 'loading' );

		try {
			await load();
		} catch {
			trigger?.removeAttribute( 'aria-busy' );
			showStatus( 'failed' );
			return;
		}

		showStatus( '' );

		// A second click while loading gets here twice.
		const button = trigger;
		trigger = null;
		if ( ! button ) {
			return;
		}

		button.removeAttribute( 'aria-busy' );
		// The modal gives focus back to what had it. Safari doesn't focus a clicked button.
		if ( ! document.querySelector( ':focus' ) ) {
			button.focus();
		}
		button.click();
	}

	/**
	 * Load ahead of a likely click, unless that could waste a slow or metered
	 * connection. If it fails, the click tries again and says so.
	 */
	function warmUp() {
		const { saveData, effectiveType = '' } = window.navigator.connection || {};

		if ( ! saveData && ! effectiveType.includes( '2g' ) ) {
			load().catch( () => {} );
		}
	}

	document.addEventListener( 'click', ( event ) => {
		const found = findTrigger( event.target );
		if ( found ) {
			event.preventDefault();
			open( found );
		}
	} );

	document.addEventListener( 'pointerover', ( event ) => {
		const found = findTrigger( event.target );
		if ( found ) {
			// Not for a pointer that's only passing over.
			setTimeout( () => found.matches( ':hover' ) && warmUp(), HOVER_MS );
		}
	} );

	document.addEventListener( 'focusin', ( event ) => findTrigger( event.target ) && warmUp() );

	function openFromHash() {
		const root = document.getElementById( ROOTS[ '[data-wporg-groups-modal]' ] );
		const { createHash } = document.getElementById( TEMPLATE_ID ).dataset;
		if ( root && ! ( 'ready' in root.dataset ) && createHash === window.location.hash ) {
			open( null );
		}
	}

	window.addEventListener( 'hashchange', openFromHash );
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', openFromHash );
	} else {
		openFromHash();
	}
} )();
