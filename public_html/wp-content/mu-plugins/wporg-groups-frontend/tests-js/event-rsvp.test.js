/* eslint-disable id-length -- Fetch Response fixtures use the native `ok` property. */

let mockContext;
let mockElement;
let mockStoreConfig;

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		store: jest.fn( ( namespace, config ) => {
			mockStoreConfig = config;
			return config;
		} ),
		getContext: jest.fn( () => mockContext ),
		getElement: jest.fn( () => ( { ref: mockElement } ) ),
		withScope: jest.fn( ( callback ) => callback ),
	} ),
	{ virtual: true }
);

function loadStore() {
	jest.resetModules();
	require( '../src/blocks/event-rsvp/view' );
	return mockStoreConfig;
}

function createContext() {
	return {
		apiBase: '/wp-json/gatherpress/v1/event',
		attendingCount: 0,
		currentUserStatus: 'no_status',
		isLoggedIn: true,
		isMember: true,
		isRsvpClosed: false,
		labels: {
			rsvpError: 'Your RSVP could not be updated. Please try again.',
			rsvpSuccessAttending: 'You are now attending this event.',
			rsvpSuccessNotAttending: 'Your RSVP has been canceled.',
		},
		modalOpen: false,
		rsvpLoading: false,
		rsvpNotice: '',
		rsvpNoticeSuccess: false,
		rsvpNoticeError: false,
		rsvpApi: '/wp-json/wporg-groups/v1/event/12/rsvp',
	};
}

// The nonce fetch, the RSVP itself, then the attendee refresh.
function mockRsvp( body ) {
	global.fetch
		.mockResolvedValueOnce( {
			ok: true,
			json: async () => ( { nonce: 'nonce' } ),
		} )
		.mockResolvedValueOnce( {
			ok: true,
			status: 200,
			json: async () => body,
		} )
		.mockResolvedValueOnce( {
			ok: true,
			json: async () => ( { success: false } ),
		} );
}

function renderModal() {
	document.body.innerHTML = `
		<div class="wp-block-wporg-event-rsvp">
			<button class="wporg-event-rsvp__summary" type="button">View attendees</button>
			<div class="wporg-event-rsvp__modal">
				<button class="wporg-event-rsvp__modal-close" type="button">Close</button>
				<button class="wporg-event-rsvp__modal-rsvp-btn" type="button">Attend</button>
				<a class="wporg-event-rsvp__attendee" href="https://example.com/member">Member</a>
			</div>
		</div>
	`;

	return {
		attendee: document.querySelector( '.wporg-event-rsvp__attendee' ),
		close: document.querySelector( '.wporg-event-rsvp__modal-close' ),
		modal: document.querySelector( '.wporg-event-rsvp__modal' ),
		summary: document.querySelector( '.wporg-event-rsvp__summary' ),
	};
}

function renderTwoModals() {
	document.body.innerHTML = `
		<div class="wp-block-wporg-event-rsvp" data-instance="first">
			<button class="wporg-event-rsvp__summary" type="button">
				<span class="wporg-event-rsvp__avatars">First avatars untouched</span>
				View first attendees
			</button>
			<div class="wp-block-button">
				<button class="wp-block-button__link wp-element-button" type="button">RSVP first</button>
			</div>
			<div class="wporg-event-rsvp__modal">
				<button class="wporg-event-rsvp__modal-close" type="button">Close first</button>
				<div class="wporg-event-rsvp__attendee-list">First list untouched</div>
			</div>
		</div>
		<div class="wp-block-wporg-event-rsvp" data-instance="second">
			<button class="wporg-event-rsvp__summary" type="button">
				<span class="wporg-event-rsvp__avatars">Second avatars pending</span>
				View second attendees
			</button>
			<div class="wp-block-button">
				<button class="wp-block-button__link wp-element-button" type="button">RSVP second</button>
			</div>
			<div class="wporg-event-rsvp__modal">
				<button class="wporg-event-rsvp__modal-close" type="button">Close second</button>
				<div class="wporg-event-rsvp__attendee-list">Second list pending</div>
			</div>
		</div>
	`;

	return Array.from( document.querySelectorAll( '.wp-block-wporg-event-rsvp' ) ).map( ( block ) => ( {
		avatars: block.querySelector( '.wporg-event-rsvp__avatars' ),
		close: block.querySelector( '.wporg-event-rsvp__modal-close' ),
		list: block.querySelector( '.wporg-event-rsvp__attendee-list' ),
		rsvp: block.querySelector( '.wp-block-button button' ),
		summary: block.querySelector( '.wporg-event-rsvp__summary' ),
	} ) );
}

describe( 'event RSVP accessibility', () => {
	beforeEach( () => {
		mockContext = createContext();
		mockElement = null;
		mockStoreConfig = null;
		global.fetch = jest.fn();
		document.body.style.overflow = '';
		window.requestAnimationFrame = jest.fn( ( callback ) => {
			callback();
			return 1;
		} );
	} );

	afterEach( () => {
		document.body.innerHTML = '';
		document.body.style.overflow = '';
		jest.restoreAllMocks();
	} );

	test( 'moves focus into the modal and restores it to the trigger', () => {
		const elements = renderModal();
		const { actions } = loadStore();

		mockElement = elements.summary;
		elements.summary.focus();
		actions.openModal();

		expect( mockContext.modalOpen ).toBe( true );
		expect( document.activeElement ).toBe( elements.close );

		actions.closeModal();

		expect( mockContext.modalOpen ).toBe( false );
		expect( document.activeElement ).toBe( elements.summary );
	} );

	test( 'keeps focus and scroll state consistent when a second block opens its modal', () => {
		const [ first, second ] = renderTwoModals();
		const firstContext = createContext();
		const secondContext = createContext();
		const { actions } = loadStore();

		document.body.style.overflow = 'clip';
		mockContext = firstContext;
		mockElement = first.summary;
		actions.openModal();

		mockContext = secondContext;
		mockElement = second.summary;
		actions.openModal();

		expect( firstContext.modalOpen ).toBe( false );
		expect( secondContext.modalOpen ).toBe( true );
		expect( document.activeElement ).toBe( second.close );
		expect( document.body.style.overflow ).toBe( 'hidden' );

		mockContext = firstContext;
		actions.closeModal();
		expect( document.activeElement ).toBe( second.close );
		expect( document.body.style.overflow ).toBe( 'hidden' );

		mockContext = secondContext;
		actions.closeModal();
		expect( document.activeElement ).toBe( second.summary );
		expect( document.body.style.overflow ).toBe( 'clip' );
	} );

	test( 'refreshes attendees only in the block whose RSVP changed', async () => {
		const [ first, second ] = renderTwoModals();
		const { actions } = loadStore();

		mockElement = second.rsvp;
		global.fetch
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( { nonce: 'nonce' } ),
			} )
			.mockResolvedValueOnce( {
				ok: true,
				status: 200,
				json: async () => ( {
					success: true,
					status: 'attending',
					responses: { attending: { count: 1 } },
				} ),
			} )
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( {
					success: true,
					data: {
						attending: {
							count: 1,
							records: [
								{
									name: 'Second attendee',
									photo: 'https://example.com/second.jpg',
									profile: 'https://example.com/second',
								},
							],
						},
					},
				} ),
			} );

		await actions.handleRsvpButton();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( first.list.textContent ).toBe( 'First list untouched' );
		expect( first.avatars.textContent ).toBe( 'First avatars untouched' );
		expect( second.list.textContent ).toContain( 'Second attendee' );
		expect( second.avatars.querySelector( 'img' ).getAttribute( 'src' ) ).toBe(
			'https://example.com/second.jpg'
		);
	} );

	test( 'traps Tab and Shift+Tab at the modal boundaries', () => {
		const elements = renderModal();
		const { actions } = loadStore();

		mockElement = elements.summary;
		actions.openModal();

		const backwards = new window.KeyboardEvent( 'keydown', {
			key: 'Tab',
			shiftKey: true,
			cancelable: true,
		} );
		actions.handleModalKeydown( backwards );

		expect( backwards.defaultPrevented ).toBe( true );
		expect( document.activeElement ).toBe( elements.attendee );

		const forwards = new window.KeyboardEvent( 'keydown', {
			key: 'Tab',
			cancelable: true,
		} );
		actions.handleModalKeydown( forwards );

		expect( forwards.defaultPrevented ).toBe( true );
		expect( document.activeElement ).toBe( elements.close );
	} );

	test( 'restores focus after Escape and backdrop dismissal', () => {
		const elements = renderModal();
		const { actions } = loadStore();

		mockElement = elements.summary;
		elements.summary.focus();
		actions.openModal();
		actions.handleModalKeydown(
			new window.KeyboardEvent( 'keydown', {
				key: 'Escape',
				cancelable: true,
			} )
		);
		expect( document.activeElement ).toBe( elements.summary );

		actions.openModal();
		mockElement = elements.modal;
		actions.handleBackdropClick( { target: elements.modal } );
		expect( document.activeElement ).toBe( elements.summary );
	} );

	test( 'announces a successful RSVP update', async () => {
		const { actions } = loadStore();

		global.fetch
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( { nonce: 'nonce' } ),
			} )
			.mockResolvedValueOnce( {
				ok: true,
				status: 200,
				json: async () => ( {
					success: true,
					status: 'attending',
					responses: { attending: { count: 1 } },
				} ),
			} )
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( { success: false } ),
			} );

		await actions.handleRsvpButton();

		expect( mockContext.currentUserStatus ).toBe( 'attending' );
		expect( mockContext.rsvpNotice ).toBe( 'You are now attending this event.' );
	} );

	test( 'announces an RSVP failure and rolls back optimistic state', async () => {
		const { actions } = loadStore();

		global.fetch
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( { nonce: 'nonce' } ),
			} )
			.mockResolvedValueOnce( {
				ok: false,
				status: 500,
				statusText: 'Server Error',
				json: async () => ( { success: false } ),
			} );

		await actions.handleRsvpButton();

		expect( mockContext.currentUserStatus ).toBe( 'no_status' );
		expect( mockContext.attendingCount ).toBe( 0 );
		expect( mockContext.rsvpNotice ).toBe( 'Your RSVP could not be updated. Please try again.' );
	} );
} );

describe( 'event RSVP custom registration questions', () => {
	beforeEach( () => {
		mockContext = createContext();
		mockContext.hasQuestions = true;
		mockContext.questionsError = '';
		mockContext.rsvpApi = '/wp-json/wporg-groups/v1/event/12/rsvp';
		mockContext.labels.missingAnswers = 'Please answer the required questions.';
		mockElement = null;
		mockStoreConfig = null;
		global.fetch = jest.fn();
		document.body.style.overflow = '';
		window.requestAnimationFrame = jest.fn( ( callback ) => {
			callback();
			return 1;
		} );
	} );

	function mockRsvpSuccess() {
		global.fetch
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( { nonce: 'nonce' } ),
			} )
			.mockResolvedValueOnce( {
				ok: true,
				status: 200,
				json: async () => ( {
					success: true,
					status: 'attending',
					responses: { attending: { count: 1 } },
				} ),
			} )
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( { success: false } ),
			} );
	}

	function renderModalWithQuestions() {
		document.body.innerHTML = `
			<div class="wp-block-wporg-event-rsvp">
				<div class="wp-block-button">
					<button class="wp-block-button__link wp-element-button" type="button">RSVP</button>
				</div>
				<div class="wporg-event-rsvp__modal">
					<input class="wporg-event-rsvp__guests-input" type="number" />
					<fieldset class="wporg-event-rsvp__questions">
						<input class="wporg-event-rsvp__question-input" data-question-id="diet" required />
						<input class="wporg-event-rsvp__question-input" data-question-id="company" />
					</fieldset>
					<button class="wporg-event-rsvp__modal-rsvp-btn" type="button">Attend</button>
				</div>
			</div>
		`;

		return {
			company: document.querySelector( '[data-question-id="company"]' ),
			diet: document.querySelector( '[data-question-id="diet"]' ),
			guests: document.querySelector( '.wporg-event-rsvp__guests-input' ),
			rsvp: document.querySelector( '.wp-block-button button' ),
		};
	}

	test( 'opens the modal instead of RSVPing when the event asks questions', async () => {
		const { actions } = loadStore();
		const { rsvp } = renderModalWithQuestions();
		mockElement = rsvp;

		await actions.handleRsvpButton();

		expect( mockContext.modalOpen ).toBe( true );
		expect( global.fetch ).not.toHaveBeenCalled();
	} );

	test( 'blocks the RSVP when a required question is unanswered', async () => {
		const { actions } = loadStore();
		const { rsvp } = renderModalWithQuestions();
		mockElement = rsvp;

		await actions.toggleRsvp();

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( mockContext.currentUserStatus ).toBe( 'no_status' );
		expect( mockContext.questionsError ).toBe( 'Please answer the required questions.' );
	} );

	test( 'identifies which required question is unanswered', async () => {
		const { actions } = loadStore();
		const { company, diet, rsvp } = renderModalWithQuestions();
		mockElement = rsvp;

		await actions.toggleRsvp();

		// The generic error is announced via the live region, but the field in
		// error also has to be identifiable. WCAG 2.1 3.3.1.
		expect( diet.getAttribute( 'aria-invalid' ) ).toBe( 'true' );
		expect( company.hasAttribute( 'aria-invalid' ) ).toBe( false );
	} );

	test( 'clears the invalid flag once the required question is answered', async () => {
		const { actions } = loadStore();
		const { diet, rsvp } = renderModalWithQuestions();
		mockElement = rsvp;

		await actions.toggleRsvp();
		expect( diet.getAttribute( 'aria-invalid' ) ).toBe( 'true' );

		diet.value = 'Vegetarian';
		await actions.toggleRsvp();

		expect( diet.hasAttribute( 'aria-invalid' ) ).toBe( false );
	} );

	test( 'sends the answers alongside the RSVP', async () => {
		const { actions } = loadStore();
		const { company, diet, rsvp } = renderModalWithQuestions();
		mockElement = rsvp;
		diet.value = 'Vegetarian';
		company.value = 'Automattic';

		global.fetch
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( { nonce: 'nonce' } ),
			} )
			.mockResolvedValueOnce( {
				ok: true,
				status: 200,
				json: async () => ( {
					success: true,
					status: 'attending',
					responses: { attending: { count: 1 } },
				} ),
			} )
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( { success: false } ),
			} );

		await actions.toggleRsvp();

		const [ url, options ] = global.fetch.mock.calls[ 1 ];
		expect( url ).toBe( '/wp-json/wporg-groups/v1/event/12/rsvp' );
		expect( JSON.parse( options.body ) ).toEqual( {
			status: 'attending',
			answers: { company: 'Automattic', diet: 'Vegetarian' },
			guests: 0,
		} );
		expect( mockContext.currentUserStatus ).toBe( 'attending' );
		expect( mockContext.rsvpNoticeSuccess ).toBe( true );
		expect( mockContext.modalOpen ).toBe( false );
	} );

	test( 'sends the guest count from the modal, capped at the event limit', async () => {
		const { actions } = loadStore();
		const { diet, guests, rsvp } = renderModalWithQuestions();
		mockElement = rsvp;
		mockContext.guestLimit = 2;
		diet.value = 'Vegetarian';
		guests.value = '5';

		mockRsvpSuccess();

		await actions.toggleRsvp();

		expect( JSON.parse( global.fetch.mock.calls[ 1 ][ 1 ].body ).guests ).toBe( 2 );
	} );

	test( 'sends no guests when the event has no guest limit', async () => {
		const { actions } = loadStore();
		const { diet, guests, rsvp } = renderModalWithQuestions();
		mockElement = rsvp;
		diet.value = 'Vegetarian';
		guests.value = '3';

		mockRsvpSuccess();

		await actions.toggleRsvp();

		expect( JSON.parse( global.fetch.mock.calls[ 1 ][ 1 ].body ).guests ).toBe( 0 );
	} );

	test( 'sends blank optional answers so the server can tell cleared from absent', async () => {
		const { actions } = loadStore();
		const { diet, rsvp } = renderModalWithQuestions();
		mockElement = rsvp;
		diet.value = '  Vegetarian  ';

		mockRsvpSuccess();

		await actions.toggleRsvp();

		expect( JSON.parse( global.fetch.mock.calls[ 1 ][ 1 ].body ).answers ).toEqual( {
			company: '',
			diet: 'Vegetarian',
		} );
	} );

	test( 'saves edited answers without changing attendance and closes modal', async () => {
		const { actions } = loadStore();
		const { diet, rsvp } = renderModalWithQuestions();
		mockElement = rsvp;
		mockContext.modalOpen = true;
		mockContext.currentUserStatus = 'attending';
		mockContext.attendingCount = 1;
		mockContext.labels.answersSaved = 'Your answers have been saved.';
		diet.value = 'Vegan';

		mockRsvpSuccess();

		await actions.saveAnswers();

		expect( JSON.parse( global.fetch.mock.calls[ 1 ][ 1 ].body ).status ).toBe( 'attending' );
		expect( mockContext.currentUserStatus ).toBe( 'attending' );
		expect( mockContext.attendingCount ).toBe( 1 );
		expect( mockContext.rsvpNotice ).toBe( 'Your answers have been saved.' );
		expect( mockContext.rsvpNoticeSuccess ).toBe( true );
		expect( mockContext.modalOpen ).toBe( false );
	} );

	test( 'surfaces the server validation message instead of the generic error', async () => {
		const { actions } = loadStore();
		const { diet, rsvp } = renderModalWithQuestions();
		mockElement = rsvp;
		// Passes the client check — "0" is a filled-in field in the browser.
		diet.value = '0';

		global.fetch
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( { nonce: 'nonce' } ),
			} )
			.mockResolvedValueOnce( {
				ok: false,
				status: 400,
				statusText: 'Bad Request',
				json: async () => ( {
					code: 'wporg_groups_missing_answers',
					message: 'Please answer: Dietary requirements',
				} ),
			} );

		await actions.toggleRsvp();

		expect( mockContext.rsvpNotice ).toBe( 'Please answer: Dietary requirements' );
		expect( mockContext.questionsError ).toBe( 'Please answer: Dietary requirements' );
		expect( mockContext.currentUserStatus ).toBe( 'no_status' );
	} );

	test( 'keeps the generic wording for failures that are not ours', async () => {
		const { actions } = loadStore();
		const { diet, rsvp } = renderModalWithQuestions();
		mockElement = rsvp;
		diet.value = 'Vegetarian';

		global.fetch
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( { nonce: 'nonce' } ),
			} )
			.mockResolvedValueOnce( {
				ok: false,
				status: 500,
				statusText: 'Internal Server Error',
				json: async () => ( {} ),
			} );

		await actions.toggleRsvp();

		expect( mockContext.rsvpNotice ).toBe( 'Your RSVP could not be updated. Please try again.' );
		expect( mockContext.questionsError ).toBe( '' );
	} );
} );

/**
 * The browser-side half of the RSVP count line.
 *
 * These cases mirror `data_count_labels()` in `tests/test-rsvp-labels.php` —
 * same counts, same expected wording — because the branching exists twice by
 * necessity: PHP renders the line, this re-renders it after an RSVP changes
 * the count without a reload. A change to one set of branches should fail the
 * other suite.
 *
 * The fixture below is what `get_count_formats()` produces for English, and it
 * carries only the documented keys, so asking for a key PHP doesn't ship
 * renders empty and fails the assertion rather than passing quietly.
 */
describe( 'event RSVP count label', () => {
	const countFormats = {
		countZero: 'Be the first to RSVP',
		countSingular: '%s going',
		countPlural: '%s going',
		countYouFirst: 'First one in',
		countYouAndOneOther: 'You and %s other',
		countYouAndOthers: 'You and %s others',
		countPastSingular: '%s attended',
		countPastPlural: '%s attended',
	};

	beforeEach( () => {
		mockContext = createContext();
		mockContext.labels = countFormats;
		mockElement = null;
		mockStoreConfig = null;
	} );

	test.each( [
		[ 'nobody yet', 0, 'no_status', 'Be the first to RSVP' ],
		[ 'one other person', 1, 'no_status', '1 going' ],
		[ 'several other people', 14, 'no_status', '14 going' ],
		[ 'you, alone', 1, 'attending', 'First one in' ],
		[ 'you and one other', 2, 'attending', 'You and 1 other' ],
		[ 'you and several others', 15, 'attending', 'You and 14 others' ],
		[ 'attending with a zero count', 0, 'attending', 'First one in' ],
	] )( 'describes %s', ( _name, attendingCount, currentUserStatus, expected ) => {
		const { state } = loadStore();
		mockContext.attendingCount = attendingCount;
		mockContext.currentUserStatus = currentUserStatus;

		expect( state.countLabel ).toBe( expected );
	} );

	test( 'follows the count as an RSVP changes it', () => {
		const { state } = loadStore();
		mockContext.attendingCount = 3;
		mockContext.currentUserStatus = 'no_status';

		expect( state.countLabel ).toBe( '3 going' );

		mockContext.attendingCount = 4;
		mockContext.currentUserStatus = 'attending';

		expect( state.countLabel ).toBe( 'You and 3 others' );
	} );

	test.each( [
		[ 'one attendee', 1, 'no_status', '1 attended' ],
		[ 'several attendees', 5, 'no_status', '5 attended' ],
		[ 'several attendees, you among them', 5, 'attending', '5 attended' ],
	] )( 'says how many attended a past event: %s', ( _name, attendingCount, currentUserStatus, expected ) => {
		const { state } = loadStore();
		mockContext.isPast = true;
		mockContext.attendingCount = attendingCount;
		mockContext.currentUserStatus = currentUserStatus;

		expect( state.countLabel ).toBe( expected );
	} );
} );

/**
 * The online-event line sits outside this block and a reload used to be the
 * only thing that moved it. #2094.
 */
describe( 'event RSVP announces the change to the rest of the page', () => {
	let events;

	function listen() {
		events = [];
		const handler = ( event ) => events.push( event.detail );
		document.addEventListener( 'wporg-groups-rsvp-changed', handler );
		return () => document.removeEventListener( 'wporg-groups-rsvp-changed', handler );
	}

	beforeEach( () => {
		mockContext = createContext();
		mockContext.postId = 12;
		mockContext.rsvpApi = '/wp-json/wporg-groups/v1/event/12/rsvp';
		mockElement = null;
		mockStoreConfig = null;
		global.fetch = jest.fn();
		window.requestAnimationFrame = jest.fn( ( callback ) => {
			callback();
			return 1;
		} );
	} );

	afterEach( () => {
		document.body.innerHTML = '';
		jest.restoreAllMocks();
	} );

	test( 'passes on the meeting link the RSVP just unlocked', async () => {
		const stop = listen();
		const { actions } = loadStore();

		mockRsvp( {
			success: true,
			status: 'attending',
			responses: { attending: { count: 1 } },
			online_event_link: 'https://meet.example.test/online-meetup',
		} );

		await actions.toggleRsvp();
		stop();

		expect( events ).toEqual( [
			{
				postId: 12,
				status: 'attending',
				onlineEventLink: 'https://meet.example.test/online-meetup',
			},
		] );
	} );

	test( 'passes on the withdrawal when the RSVP is cancelled', async () => {
		const stop = listen();
		mockContext.currentUserStatus = 'attending';
		mockContext.attendingCount = 1;
		const { actions } = loadStore();

		mockRsvp( {
			success: true,
			status: 'not_attending',
			responses: { attending: { count: 0 } },
			online_event_link: '',
		} );

		await actions.toggleRsvp();
		stop();

		expect( events ).toEqual( [ { postId: 12, status: 'not_attending', onlineEventLink: '' } ] );
	} );

	test( 'says nothing about the link when the response carries none', async () => {
		const stop = listen();
		const { actions } = loadStore();

		mockRsvp( {
			success: true,
			status: 'attending',
			responses: { attending: { count: 1 } },
		} );

		await actions.toggleRsvp();
		stop();

		// Undefined rather than '', so a listener leaves what is on screen
		// alone instead of wiping a link an older server didn't mention.
		expect( events[ 0 ].onlineEventLink ).toBeUndefined();
	} );

	test( 'stays quiet when the RSVP fails', async () => {
		const stop = listen();
		const { actions } = loadStore();

		mockRsvp( { success: false } );

		await actions.toggleRsvp();
		stop();

		expect( events ).toEqual( [] );
	} );

	test( 'shares the refreshed attendees with the Attendees block', async () => {
		document.body.innerHTML =
			'<div class="wp-block-wporg-event-rsvp"><button type="button">Attend</button></div>';
		mockElement = document.querySelector( 'button' );

		const shared = [];
		const handler = ( event ) => shared.push( event.detail );
		document.addEventListener( 'wporg-groups-rsvp-responses', handler );

		const { actions } = loadStore();
		const attending = {
			count: 1,
			records: [ { name: 'New attendee', photo: '', profile: 'https://example.com/new' } ],
		};

		global.fetch
			.mockResolvedValueOnce( { ok: true, json: async () => ( { nonce: 'nonce' } ) } )
			.mockResolvedValueOnce( {
				ok: true,
				status: 200,
				json: async () => ( {
					success: true,
					status: 'attending',
					responses: { attending: { count: 1 } },
				} ),
			} )
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( { success: true, data: { attending } } ),
			} );

		await actions.toggleRsvp();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		document.removeEventListener( 'wporg-groups-rsvp-responses', handler );

		expect( shared ).toEqual( [ { postId: 12, attending } ] );
	} );
} );

describe( 'event RSVP waiting list', () => {
	const waitingFormats = {
		waitingFull: 'Full',
		waitingSingular: 'Full, %s on the waiting list',
		waitingPlural: 'Full, %s on the waiting list',
	};

	beforeEach( () => {
		mockContext = createContext();
		mockContext.labels = {
			...mockContext.labels,
			...waitingFormats,
			statusTitleWaiting: "You're on the waiting list",
			joinWaitingList: 'Join waiting list',
			leaveWaitingList: 'Leave waiting list',
			rsvpSuccessWaitingList: 'You have joined the event waiting list.',
			rsvpSuccessLeftWaitingList: 'You left the waiting list.',
		};
		mockContext.capacity = 1;
		mockContext.attendingCount = 1;
		mockContext.waitingCount = 0;
		mockElement = null;
		mockStoreConfig = null;
		global.fetch = jest.fn();
	} );

	test( 'leaving the waiting list sends not_attending', async () => {
		const { actions, state } = loadStore();
		mockContext.currentUserStatus = 'waiting_list';
		mockContext.waitingCount = 3;

		expect( state.cancelLabel ).toBe( 'Leave waiting list' );

		mockRsvp( {
			success: true,
			status: 'not_attending',
			responses: { attending: { count: 1 }, waiting_list: { count: 2 } },
		} );

		await actions.toggleRsvp();

		expect( JSON.parse( global.fetch.mock.calls[ 1 ][ 1 ].body ).status ).toBe( 'not_attending' );
		expect( mockContext.currentUserStatus ).toBe( 'not_attending' );
		expect( mockContext.attendingCount ).toBe( 1 );
		expect( mockContext.waitingCount ).toBe( 2 );
		expect( mockContext.rsvpNotice ).toBe( 'You left the waiting list.' );
		expect( state.waitingLabel ).toBe( 'Full, 2 on the waiting list' );
	} );

	test( 'saves answers from the waiting list without leaving it', async () => {
		const { actions } = loadStore();
		mockContext.currentUserStatus = 'waiting_list';
		mockContext.waitingCount = 3;
		mockContext.hasQuestions = true;
		mockContext.labels.answersSaved = 'Your answers have been saved.';

		mockRsvp( {
			success: true,
			status: 'waiting_list',
			responses: { attending: { count: 1 }, waiting_list: { count: 3 } },
		} );

		await actions.saveAnswers();

		expect( JSON.parse( global.fetch.mock.calls[ 1 ][ 1 ].body ).status ).toBe( 'attending' );
		expect( mockContext.currentUserStatus ).toBe( 'waiting_list' );
		expect( mockContext.waitingCount ).toBe( 3 );
		expect( mockContext.rsvpNotice ).toBe( 'Your answers have been saved.' );
	} );

	test( 'sends a logged-out visitor to the WordPress.org login, and back to the event', async () => {
		const { actions } = loadStore();
		const originalLocation = window.location;
		const loginUrl =
			'https://login.wordpress.org/?redirect_to=https%3A%2F%2Fevents.wordpress.org%2Fgroup%2Fa%2Fevent%2Fb%2F&locale=en_US';
		delete window.location;
		window.location = { href: 'http://localhost/', origin: 'http://localhost' };
		mockContext.isLoggedIn = false;
		mockContext.loginUrl = loginUrl;

		try {
			await actions.handleRsvpButton();

			expect( window.location.href ).toBe( loginUrl );
			expect( global.fetch ).not.toHaveBeenCalled();
		} finally {
			window.location = originalLocation;
		}
	} );

	test( 'reloads for an organizer once the waiting list has someone on it', async () => {
		const { actions } = loadStore();
		const originalLocation = window.location;
		delete window.location;
		window.location = { href: 'http://localhost/', origin: 'http://localhost', reload: jest.fn() };
		mockContext.canViewWaiting = true;

		mockRsvp( {
			success: true,
			status: 'waiting_list',
			responses: { attending: { count: 1 }, waiting_list: { count: 1 } },
		} );

		try {
			await actions.handleRsvpButton();

			expect( window.location.reload ).toHaveBeenCalled();
		} finally {
			window.location = originalLocation;
		}
	} );

	test( 'cancelling on a full event asks first, and only withdraws once confirmed', async () => {
		const { actions } = loadStore();
		mockContext.currentUserStatus = 'attending';
		mockContext.labels.rsvpSuccessNotAttending = 'Your RSVP has been canceled.';

		await actions.requestCancel();

		expect( mockContext.confirmingCancel ).toBe( true );
		expect( global.fetch ).not.toHaveBeenCalled();

		actions.dismissCancel();
		expect( mockContext.confirmingCancel ).toBe( false );

		await actions.requestCancel();
		mockRsvp( {
			success: true,
			status: 'not_attending',
			responses: { attending: { count: 0 }, waiting_list: { count: 0 } },
		} );
		await actions.toggleRsvp();

		expect( JSON.parse( global.fetch.mock.calls[ 1 ][ 1 ].body ).status ).toBe( 'not_attending' );
		expect( mockContext.currentUserStatus ).toBe( 'not_attending' );
		expect( mockContext.confirmingCancel ).toBe( false );
	} );

	test( 'cancelling with seats to spare withdraws straight away', async () => {
		const { actions } = loadStore();
		mockContext.currentUserStatus = 'attending';
		mockContext.capacity = 5;

		mockRsvp( {
			success: true,
			status: 'not_attending',
			responses: { attending: { count: 0 }, waiting_list: { count: 0 } },
		} );
		await actions.requestCancel();

		expect( mockContext.confirmingCancel ).toBeFalsy();
		expect( JSON.parse( global.fetch.mock.calls[ 1 ][ 1 ].body ).status ).toBe( 'not_attending' );
	} );

	test( 'joining a full event puts the member on the waiting list', async () => {
		const { actions, state } = loadStore();

		expect( state.rsvpButtonLabel ).toBe( 'Join waiting list' );
		expect( state.waitingLabel ).toBe( 'Full' );

		mockRsvp( {
			success: true,
			status: 'waiting_list',
			responses: { attending: { count: 1 }, waiting_list: { count: 1 } },
		} );

		// The prediction lands before the request does.
		const saving = actions.handleRsvpButton();
		expect( mockContext.currentUserStatus ).toBe( 'waiting_list' );
		expect( mockContext.waitingCount ).toBe( 1 );
		await saving;

		expect( mockContext.attendingCount ).toBe( 1 );
		expect( mockContext.waitingCount ).toBe( 1 );
		expect( mockContext.rsvpNotice ).toBe( 'You have joined the event waiting list.' );
		expect( state.statusTitle ).toBe( "You're on the waiting list" );
		expect( state.waitingLabel ).toBe( 'Full, 1 on the waiting list' );
	} );
} );

/**
 * Outside the event's RSVP window, a new RSVP can't be made but an existing
 * one can still be cancelled. #2397.
 */
describe( 'event RSVP window', () => {
	beforeEach( () => {
		mockContext = createContext();
		mockContext.postId = 12;
		mockContext.rsvpApi = '/wp-json/wporg-groups/v1/event/12/rsvp';
		mockContext.labels = {
			...mockContext.labels,
			rsvp: 'RSVP',
			rsvpNotOpen: 'RSVPs not open yet',
			rsvpClosed: 'RSVPs closed',
			attending: 'Attending',
			cancelRsvp: 'Cancel RSVP',
		};
		mockElement = null;
		mockStoreConfig = null;
		global.fetch = jest.fn();
	} );

	afterEach( () => {
		jest.restoreAllMocks();
	} );

	test( 'says RSVPs are not open yet and disables the button', () => {
		const { state } = loadStore();
		mockContext.rsvpWindow = 'not_yet';
		mockContext.rsvpUnavailable = 'RSVPs open on Nov 30, 2026 at 6:00 PM IST.';

		expect( state.rsvpButtonLabel ).toBe( 'RSVPs not open yet' );
		expect( state.isButtonDisabled ).toBe( true );
		expect( state.isUnavailable ).toBe( true );
	} );

	test( 'does not send a new RSVP once RSVPs are closed', async () => {
		const { actions, state } = loadStore();
		mockContext.rsvpWindow = 'closed';
		mockContext.rsvpUnavailable = 'RSVPs for this event are closed.';

		await actions.toggleRsvp();

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( state.rsvpButtonLabel ).toBe( 'RSVPs closed' );
	} );

	test( 'keeps an attendee able to cancel after RSVPs close', () => {
		const { state } = loadStore();
		mockContext.currentUserStatus = 'attending';
		mockContext.rsvpWindow = 'closed';
		mockContext.rsvpUnavailable = 'RSVPs for this event are closed.';

		expect( state.hasResponse ).toBe( true );
		expect( state.cancelLabel ).toBe( 'Cancel RSVP' );
		expect( state.isUnavailable ).toBe( false );

		mockContext.currentUserStatus = 'not_attending';

		expect( state.rsvpButtonLabel ).toBe( 'RSVPs closed' );
		expect( state.isButtonDisabled ).toBe( true );
	} );

	test( 'shows the closed state when the server says RSVPs just closed', async () => {
		const { actions, state } = loadStore();

		global.fetch
			.mockResolvedValueOnce( { ok: true, json: async () => ( { nonce: 'nonce' } ) } )
			.mockResolvedValueOnce( {
				ok: false,
				status: 400,
				json: async () => ( {
					code: 'wporg_groups_rsvp_closed',
					message: 'RSVPs for this event are closed.',
				} ),
			} );

		await actions.toggleRsvp();

		expect( mockContext.currentUserStatus ).toBe( 'no_status' );
		expect( mockContext.rsvpNotice ).toBe( 'RSVPs for this event are closed.' );
		expect( mockContext.modalOpen ).toBe( false );
		expect( state.rsvpButtonLabel ).toBe( 'RSVPs closed' );
	} );
} );

describe( 'event RSVP window opening while the page is open', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		jest.setSystemTime( new Date( '2026-12-01T10:00:00Z' ) );
		mockContext = createContext();
		mockContext.labels = {
			...mockContext.labels,
			rsvp: 'RSVP',
			rsvpNotOpen: 'RSVPs not open yet',
		};
		mockContext.rsvpWindow = 'not_yet';
		mockContext.rsvpUnavailable = 'RSVPs open on Dec 1, 2026 at 11:00 AM UTC.';
		mockContext.rsvpOpensAt = Date.parse( '2026-12-01T11:00:00Z' );
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	test( 'enables the button when RSVPs open', () => {
		const { callbacks, state } = loadStore();

		callbacks.openWhenRsvpsOpen();
		expect( state.isButtonDisabled ).toBe( true );

		jest.advanceTimersByTime( 60 * 60 * 1000 );

		expect( mockContext.rsvpWindow ).toBe( 'open' );
		expect( state.isUnavailable ).toBe( false );
		expect( state.isButtonDisabled ).toBe( false );
	} );

	test( 'opens straight away if the time has already passed', () => {
		mockContext.rsvpOpensAt = Date.parse( '2026-12-01T09:00:00Z' );
		const { callbacks, state } = loadStore();

		callbacks.openWhenRsvpsOpen();
		jest.advanceTimersByTime( 0 );

		expect( state.isUnavailable ).toBe( false );
	} );

	test( 'does nothing once RSVPs are open or closed', () => {
		mockContext.rsvpWindow = 'closed';
		mockContext.rsvpUnavailable = 'RSVPs for this event are closed.';
		const { callbacks, state } = loadStore();

		expect( callbacks.openWhenRsvpsOpen() ).toBeUndefined();
		jest.runAllTimers();

		expect( state.isUnavailable ).toBe( true );
	} );
} );

describe( 'event RSVP guests', () => {
	beforeEach( () => {
		mockContext = createContext();
		mockContext.postId = 12;
		mockContext.rsvpApi = '/wp-json/wporg-groups/v1/event/12/rsvp';
		mockContext.labels = {
			...mockContext.labels,
			answersSaved: 'Your answers have been saved.',
			guestsSaved: 'Your guest count has been saved.',
			rsvpUpdated: 'Your RSVP has been updated.',
		};
		mockElement = null;
		mockStoreConfig = null;
		global.fetch = jest.fn();
		document.body.style.overflow = '';
		window.requestAnimationFrame = jest.fn( ( callback ) => {
			callback();
			return 1;
		} );
	} );

	afterEach( () => {
		document.body.innerHTML = '';
		document.body.style.overflow = '';
		jest.restoreAllMocks();
	} );

	function renderGuestsBlock( { withQuestions = false } = {} ) {
		document.body.innerHTML = `
			<div class="wp-block-wporg-event-rsvp">
				<button class="wporg-event-rsvp__summary" type="button">
					<span class="wporg-event-rsvp__avatars"></span>
				</button>
				<div class="wp-block-button">
					<button class="wp-block-button__link wp-element-button" type="button">RSVP</button>
				</div>
				<div class="wporg-event-rsvp__modal">
					<button class="wporg-event-rsvp__modal-close" type="button">Close</button>
					<input class="wporg-event-rsvp__guests-input" type="number" value="0" />
					${
						withQuestions
							? '<fieldset class="wporg-event-rsvp__questions"><input class="wporg-event-rsvp__question-input" data-question-id="diet" value="None" /></fieldset>'
							: ''
					}
					<button class="wporg-event-rsvp__save-answers" type="button">Save</button>
					<button class="wporg-event-rsvp__modal-rsvp-btn" type="button">Attend</button>
					<div class="wporg-event-rsvp__attendee-list"></div>
				</div>
			</div>
		`;

		return {
			diet: document.querySelector( '[data-question-id="diet"]' ),
			guests: document.querySelector( '.wporg-event-rsvp__guests-input' ),
			rsvp: document.querySelector( '.wp-block-button button' ),
			save: document.querySelector( '.wporg-event-rsvp__save-answers' ),
		};
	}

	test( 'opens the modal on RSVP when guests are allowed without questions', async () => {
		const { actions } = loadStore();
		const { rsvp } = renderGuestsBlock();
		mockContext.guestLimit = 2;
		mockElement = rsvp;

		await actions.handleRsvpButton();

		expect( mockContext.modalOpen ).toBe( true );
		expect( global.fetch ).not.toHaveBeenCalled();
	} );

	test( 'does not open the guest modal on a full event without questions', async () => {
		const { actions } = loadStore();
		const { rsvp } = renderGuestsBlock();
		mockContext.guestLimit = 2;
		mockContext.capacity = 3;
		mockContext.attendingCount = 3;
		mockElement = rsvp;

		mockRsvp( {
			success: true,
			status: 'waiting_list',
			guests: 0,
			responses: { attending: { count: 3 }, waiting_list: { count: 1 } },
		} );

		await actions.handleRsvpButton();

		expect( mockContext.modalOpen ).toBe( false );
		expect( global.fetch ).toHaveBeenCalledTimes( 3 );
	} );

	test( 'uses guestsSaved when only guests changed and rsvpUpdated when both changed', async () => {
		const { actions } = loadStore();
		const { diet, guests, save } = renderGuestsBlock( { withQuestions: true } );
		mockContext.hasQuestions = true;
		mockContext.guestLimit = 2;
		mockContext.currentUserStatus = 'attending';
		mockContext.currentUserGuests = 0;
		mockContext.modalOpen = true;
		mockElement = save;

		guests.value = '2';
		mockRsvp( {
			success: true,
			status: 'attending',
			guests: 2,
			responses: { attending: { count: 3 } },
		} );
		await actions.saveAnswers();

		expect( mockContext.rsvpNotice ).toBe( 'Your guest count has been saved.' );

		mockContext.modalOpen = true;
		guests.value = '1';
		diet.value = 'Vegan';
		// cachedNonce is already populated from the first request in this module.
		global.fetch
			.mockResolvedValueOnce( {
				ok: true,
				status: 200,
				json: async () => ( {
					success: true,
					status: 'attending',
					guests: 1,
					responses: { attending: { count: 2 } },
				} ),
			} )
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( { success: false } ),
			} );
		await actions.saveAnswers();

		expect( mockContext.rsvpNotice ).toBe( 'Your RSVP has been updated.' );
	} );

	test( 'counts avatar overflow from attendee records rather than guests', async () => {
		const { actions } = loadStore();
		const { rsvp } = renderGuestsBlock();
		mockContext.maxAvatars = 5;
		mockElement = rsvp;

		const records = Array.from( { length: 6 }, ( _, index ) => ( {
			name: `Member ${ index + 1 }`,
			photo: `https://example.com/${ index + 1 }.jpg`,
			profile: `https://example.com/${ index + 1 }`,
			guests: index === 0 ? 4 : 0,
		} ) );

		global.fetch
			.mockResolvedValueOnce( { ok: true, json: async () => ( { nonce: 'nonce' } ) } )
			.mockResolvedValueOnce( {
				ok: true,
				status: 200,
				json: async () => ( {
					success: true,
					status: 'attending',
					guests: 0,
					responses: { attending: { count: 10 } },
				} ),
			} )
			.mockResolvedValueOnce( {
				ok: true,
				json: async () => ( {
					success: true,
					data: {
						attending: {
							count: 10,
							records,
						},
					},
				} ),
			} );

		await actions.toggleRsvp();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( document.querySelector( '.wporg-event-rsvp__overflow' ).textContent ).toBe( '+1' );
	} );

	test( 'omits guests when saving answers after RSVPs close', async () => {
		const { actions } = loadStore();
		const { diet, save } = renderGuestsBlock( { withQuestions: true } );
		mockContext.hasQuestions = true;
		mockContext.guestLimit = 2;
		mockContext.currentUserStatus = 'attending';
		mockContext.currentUserGuests = 2;
		mockContext.rsvpWindow = 'closed';
		mockContext.rsvpUnavailable = 'RSVPs for this event are closed.';
		mockElement = save;
		diet.value = 'Vegetarian';

		mockRsvp( {
			success: true,
			status: 'attending',
			guests: 2,
			responses: { attending: { count: 3 } },
		} );

		await actions.saveAnswers();

		const sent = JSON.parse( global.fetch.mock.calls[ 1 ][ 1 ].body );
		expect( sent.guests ).toBeUndefined();
		expect( sent.answers ).toEqual( { diet: 'Vegetarian' } );
	} );
} );
