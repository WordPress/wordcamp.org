/* eslint-disable id-length -- Fetch Response fixtures use the native `ok` property. */

let mockContext;
let mockStoreConfig;

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		store: jest.fn( ( namespace, config ) => {
			mockStoreConfig = config;
			return config;
		} ),
		getContext: jest.fn( () => mockContext ),
	} ),
	{ virtual: true }
);

document.head.innerHTML = '<link rel="https://api.w.org/" href="/wp-json/">';

function loadStore() {
	jest.resetModules();
	require( '../src/blocks/group-membership/view' );
	return mockStoreConfig;
}

function createContext() {
	return {
		isMember: true,
		notificationOptIn: false,
		preferenceApi: '/wp-json/wporg-groups/v1/members/notification-preference',
		preferenceErrorLabel: 'Your email preference could not be saved.',
		preferenceMessage: '',
		preferenceNoticeError: false,
		preferenceNoticeSuccess: false,
		preferenceSavedLabel: 'Your email preference has been saved.',
		preferenceSaving: false,
		restNonce: 'rest-nonce',
	};
}

describe( 'group membership notification preference', () => {
	beforeEach( () => {
		mockContext = createContext();
		mockStoreConfig = null;
		global.fetch = jest.fn();
	} );

	afterEach( () => {
		jest.restoreAllMocks();
	} );

	test( 'saves an opted-in member notification preference', async () => {
		global.fetch.mockResolvedValue( {
			ok: true,
			json: async () => ( { success: true, optIn: true } ),
		} );
		const { actions } = loadStore();

		await actions.updateNotificationPreference( {
			target: { checked: true },
		} );

		expect( global.fetch ).toHaveBeenCalledWith( mockContext.preferenceApi, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': 'rest-nonce',
			},
			body: JSON.stringify( { opt_in: true } ),
		} );
		expect( mockContext.notificationOptIn ).toBe( true );
		expect( mockContext.preferenceMessage ).toBe( mockContext.preferenceSavedLabel );
		expect( mockContext.preferenceNoticeSuccess ).toBe( true );
		expect( mockContext.preferenceNoticeError ).toBe( false );
		expect( mockContext.preferenceSaving ).toBe( false );
	} );

	test( 'rolls back the notification preference when saving fails', async () => {
		mockContext.notificationOptIn = true;
		global.fetch.mockResolvedValue( {
			ok: false,
			json: async () => ( { success: false } ),
		} );
		const { actions } = loadStore();

		await actions.updateNotificationPreference( {
			target: { checked: false },
		} );

		expect( global.fetch ).toHaveBeenCalledWith(
			mockContext.preferenceApi,
			expect.objectContaining( {
				body: JSON.stringify( { opt_in: false } ),
			} )
		);
		expect( mockContext.notificationOptIn ).toBe( true );
		expect( mockContext.preferenceMessage ).toBe( mockContext.preferenceErrorLabel );
		expect( mockContext.preferenceNoticeSuccess ).toBe( false );
		expect( mockContext.preferenceNoticeError ).toBe( true );
		expect( mockContext.preferenceSaving ).toBe( false );
	} );

	test( 'ignores preference changes while a save is pending', async () => {
		let resolveResponse;
		global.fetch.mockImplementation(
			() =>
				new Promise( ( resolve ) => {
					resolveResponse = resolve;
				} )
		);
		const { actions } = loadStore();

		const firstSave = actions.updateNotificationPreference( {
			target: { checked: true },
		} );

		expect( mockContext.notificationOptIn ).toBe( true );
		expect( mockContext.preferenceSaving ).toBe( true );

		const secondSave = actions.updateNotificationPreference( {
			target: { checked: false },
		} );
		await secondSave;
		await Promise.resolve();

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( mockContext.notificationOptIn ).toBe( true );

		resolveResponse( {
			ok: true,
			json: async () => ( { success: true, optIn: true } ),
		} );
		await firstSave;

		expect( mockContext.notificationOptIn ).toBe( true );
		expect( mockContext.preferenceNoticeSuccess ).toBe( true );
		expect( mockContext.preferenceNoticeError ).toBe( false );
		expect( mockContext.preferenceSaving ).toBe( false );
	} );
} );

describe( 'group membership step down', () => {
	beforeEach( () => {
		mockContext = {
			isMember: true,
			loading: false,
			errorMessage: '',
			restNonce: 'rest-nonce',
			stepDownApi: '/wp-json/wporg-groups/v1/members/me/role',
			stepDownConfirm: 'Step down to Member?',
			stepDownError: 'You could not step down.',
		};
		mockStoreConfig = null;
		global.fetch = jest.fn();
		jest.spyOn( window, 'confirm' ).mockReturnValue( true );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
	} );

	test( 'does nothing when the organizer cancels the confirmation', async () => {
		window.confirm.mockReturnValue( false );
		const { actions } = loadStore();

		await actions.stepDown();

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( mockContext.loading ).toBe( false );
	} );

	test( 'asks to become a Member', async () => {
		// jsdom can't reload; a failed response keeps the test on the page.
		global.fetch.mockResolvedValue( {
			ok: false,
			json: async () => ( {} ),
		} );
		const { actions } = loadStore();

		await actions.stepDown();

		expect( global.fetch ).toHaveBeenCalledWith( mockContext.stepDownApi, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': 'rest-nonce',
			},
			body: JSON.stringify( { role: 'subscriber' } ),
		} );
	} );

	test( "shows the server's reason when stepping down is refused", async () => {
		global.fetch.mockResolvedValue( {
			ok: false,
			json: async () => ( {
				code: 'cannot_remove_last_organizer',
				message: 'A group must have at least one organizer. Promote someone else first.',
			} ),
		} );
		const { actions } = loadStore();

		await actions.stepDown();

		expect( mockContext.errorMessage ).toBe(
			'A group must have at least one organizer. Promote someone else first.'
		);
		expect( mockContext.loading ).toBe( false );
	} );

	test( 'falls back to a generic error when the request fails', async () => {
		global.fetch.mockRejectedValue( new Error( 'offline' ) );
		const { actions } = loadStore();

		await actions.stepDown();

		expect( mockContext.errorMessage ).toBe( mockContext.stepDownError );
		expect( mockContext.loading ).toBe( false );
	} );
} );

describe( 'group membership join', () => {
	afterEach( () => {
		jest.restoreAllMocks();
	} );

	test( 'sends a logged-out visitor to the WordPress.org login', async () => {
		const originalLocation = window.location;
		const loginUrl =
			'https://login.wordpress.org/?redirect_to=https%3A%2F%2Fevents.wordpress.org%2Fgroup%2Fa%2F&locale=en_US';
		delete window.location;
		window.location = { href: 'http://localhost/', origin: 'http://localhost' };
		mockContext = { isLoggedIn: false, isMember: false, loading: false, loginUrl };
		global.fetch = jest.fn();
		const { actions } = loadStore();

		try {
			await actions.join();

			expect( window.location.href ).toBe( loginUrl );
			expect( global.fetch ).not.toHaveBeenCalled();
		} finally {
			window.location = originalLocation;
		}
	} );

	test( 'tells the visitor when joining fails', async () => {
		mockContext = {
			isLoggedIn: true,
			isMember: false,
			loading: false,
			errorMessage: '',
			restNonce: 'rest-nonce',
			joinApi: '/wp-json/wporg-groups/v1/members/join',
			joinError: 'You could not join this group.',
		};
		global.fetch = jest.fn().mockResolvedValue( {
			ok: false,
			json: async () => ( {} ),
		} );
		jest.spyOn( console, 'error' ).mockImplementation( () => {} );
		const { actions } = loadStore();

		await actions.join();

		expect( mockContext.errorMessage ).toBe( mockContext.joinError );
		expect( mockContext.loading ).toBe( false );
	} );
} );

describe( 'group membership join celebration', () => {
	const confetti = () => document.querySelector( '.wporg-group-membership-confetti' );
	let finishFalling;

	beforeEach( () => {
		window.sessionStorage.clear();
		window.matchMedia = jest.fn( () => ( { matches: false } ) );
		const finished = new Promise( ( resolve ) => {
			finishFalling = resolve;
		} );
		window.Element.prototype.animate = jest.fn( () => ( { finished } ) );
	} );

	afterEach( () => {
		confetti()?.remove();
		delete window.matchMedia;
		delete window.Element.prototype.animate;
		jest.restoreAllMocks();
	} );

	async function join( response ) {
		const originalLocation = window.location;
		delete window.location;
		window.location = { href: 'http://localhost/', origin: 'http://localhost', reload: jest.fn() };
		mockContext = {
			isLoggedIn: true,
			isMember: false,
			loading: false,
			restNonce: 'rest-nonce',
			joinApi: '/wp-json/wporg-groups/v1/members/join',
		};
		global.fetch = jest.fn().mockResolvedValue( response );

		try {
			await loadStore().actions.join();
			return window.location.reload.mock.calls.length;
		} finally {
			window.location = originalLocation;
		}
	}

	const joined = { ok: true, json: async () => ( { success: true, memberCount: 2 } ) };

	test( 'drops confetti once, on the page load after joining', async () => {
		expect( await join( joined ) ).toBe( 1 );
		expect( confetti() ).toBeNull();

		loadStore();
		expect( confetti().getAttribute( 'aria-hidden' ) ).toBe( 'true' );
		expect( confetti().children.length ).toBeGreaterThan( 0 );

		finishFalling();
		await new Promise( ( resolve ) => setTimeout( resolve ) );
		expect( confetti() ).toBeNull();

		loadStore();
		expect( confetti() ).toBeNull();
	} );

	test( 'does not celebrate a failed join', async () => {
		jest.spyOn( console, 'error' ).mockImplementation( () => {} );
		await join( { ok: false, json: async () => ( {} ) } );

		loadStore();
		expect( confetti() ).toBeNull();
	} );

	test( 'skips the confetti for visitors who prefer reduced motion', async () => {
		await join( joined );
		window.matchMedia.mockReturnValue( { matches: true } );

		loadStore();
		expect( confetti() ).toBeNull();
	} );

	test( 'still joins when session storage is blocked', async () => {
		jest.spyOn( window.Storage.prototype, 'setItem' ).mockImplementation( () => {
			throw new Error( 'Blocked' );
		} );

		expect( await join( joined ) ).toBe( 1 );
	} );
} );
