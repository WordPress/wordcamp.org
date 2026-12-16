/**
 * Covers the groups-site theme's `assets/js/online-event-link.js`, which
 * listens for the RSVP block's `wporg-groups-rsvp-changed` event.
 */

const TOOLTIP_LABEL =
	'<span class="gatherpress-tooltip" data-gatherpress-tooltip="Link available for attendees only." data-gatherpress-tooltip-bg-color="#000">Online &amp; in person</span>';

function onlineEventLink( { interactive = true, joinLabel = 'Join event', descriptionLabel = TOOLTIP_LABEL } = {} ) {
	const block = document.createElement( 'div' );
	block.className = 'wp-block-gatherpress-online-event-link gatherpress-online-event__link';
	if ( interactive ) {
		block.setAttribute( 'data-wp-interactive', 'gatherpress' );
	}
	block.setAttribute( 'data-wp-context', JSON.stringify( { postId: 12 } ) );
	block.setAttribute( 'data-groups-site-join-label', joinLabel );
	block.setAttribute( 'data-groups-site-description-label', descriptionLabel );
	block.innerHTML = '<span class="gatherpress-online-event__text">Online event</span>';
	document.body.appendChild( block );

	return block;
}

function rsvpChanged( onlineEventLink ) {
	document.dispatchEvent(
		new CustomEvent( 'wporg-groups-rsvp-changed', {
			detail: { postId: 12, status: onlineEventLink ? 'attending' : 'not_attending', onlineEventLink },
		} )
	);
}

describe( 'online event link after an RSVP', () => {
	beforeAll( () => {
		require( '../../../themes/groups-site/assets/js/online-event-link.js' );
	} );

	beforeEach( () => {
		document.body.innerHTML = '';
	} );

	test( 'links to the meeting with the join label', () => {
		const block = onlineEventLink();

		rsvpChanged( 'https://example.com/meet' );

		const link = block.querySelector( 'a.gatherpress-online-event__text' );
		expect( link.getAttribute( 'href' ) ).toBe( 'https://example.com/meet' );
		expect( link.textContent ).toBe( 'Join event' );
	} );

	test( 'restores the description with its tooltip', () => {
		const block = onlineEventLink();

		rsvpChanged( '' );

		const label = block.querySelector( 'span.gatherpress-online-event__text' );
		const tooltip = label.querySelector( 'span.gatherpress-tooltip' );
		expect( tooltip.getAttribute( 'data-gatherpress-tooltip' ) ).toBe( 'Link available for attendees only.' );
		expect( tooltip.getAttribute( 'data-gatherpress-tooltip-bg-color' ) ).toBe( '#000' );
		expect( tooltip.textContent ).toBe( 'Online & in person' );
	} );

	test( 'labels are text', () => {
		const block = onlineEventLink( {
			joinLabel: '<em>Join</em> now',
			descriptionLabel: '<b>Online</b> <span class="gatherpress-tooltip" data-gatherpress-tooltip="Tip"><i>event</i></span>',
		} );

		rsvpChanged( 'https://example.com/meet' );
		expect( block.querySelector( 'a em' ) ).toBeNull();
		expect( block.querySelector( 'a' ).textContent ).toBe( 'Join now' );

		rsvpChanged( '' );
		const label = block.querySelector( 'span.gatherpress-online-event__text' );
		expect( label.querySelector( 'b, i' ) ).toBeNull();
		expect( label.textContent ).toBe( 'Online event' );
	} );

	test( 'only http(s) meeting URLs become links', () => {
		const block = onlineEventLink();

		rsvpChanged( 'javascript:void(0)' );

		expect( block.querySelector( 'a' ) ).toBeNull();
		expect( block.querySelector( 'span.gatherpress-online-event__text' ) ).not.toBeNull();
	} );

	test( 'leaves elements GatherPress did not render alone', () => {
		const block = onlineEventLink( { interactive: false } );

		rsvpChanged( 'https://example.com/meet' );

		expect( block.querySelector( 'a' ) ).toBeNull();
		expect( block.textContent ).toBe( 'Online event' );
	} );
} );
