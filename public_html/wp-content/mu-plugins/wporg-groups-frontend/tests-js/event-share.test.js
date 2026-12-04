import { init } from '../src/blocks/event-share/view';

const SHARE = {
	title: 'Share Test Meetup',
	text: 'Share Test Meetup, December 10, 2026 6:00 pm',
	url: 'https://events.wordpress.test/group/example/e/42/',
};

function shareMarkup() {
	return `<div class="wporg-event-share">
		<ul class="wporg-event-share__links"><li><a href="https://wa.me/">WhatsApp</a></li></ul>
		<button type="button" class="wporg-event-share__more"
			data-title="${ SHARE.title }" data-text="${ SHARE.text }" data-url="${ SHARE.url }" hidden>Other apps</button>
	</div>`;
}

const button = () => document.querySelector( '.wporg-event-share__more' );

describe( 'event share sheet button', () => {
	beforeEach( () => {
		document.body.innerHTML = shareMarkup();
	} );

	it( 'stays hidden without a share sheet', () => {
		init( document, {} );

		expect( button().hidden ).toBe( true );
	} );

	it( 'stays hidden when the browser says it can’t share this', () => {
		init( document, { share: jest.fn(), canShare: () => false } );

		expect( button().hidden ).toBe( true );
	} );

	it( 'shows and opens the share sheet with the event’s message', async () => {
		const share = jest.fn().mockResolvedValue( undefined );

		init( document, { share, canShare: () => true } );
		expect( button().hidden ).toBe( false );

		button().click();
		await Promise.resolve();

		expect( share ).toHaveBeenCalledWith( SHARE );
	} );

	it( 'shrugs off a closed share sheet', async () => {
		const share = jest.fn().mockRejectedValue( new DOMException( 'Share canceled', 'AbortError' ) );

		init( document, { share } );

		expect( () => button().click() ).not.toThrow();
		await Promise.resolve();
		expect( share ).toHaveBeenCalledTimes( 1 );
	} );
} );
