/**
 * Event RSVP block — Interactivity API store.
 *
 * Handles the avatar-stack click → full-screen modal, RSVP toggling,
 * and attendee list display.
 */

import { getContext, getElement, store, withScope } from '@wordpress/interactivity';
import { fetchGatherPressNonce, goToLoginUrl, sameOriginFetch } from '../../components/same-origin';

const MAX_TIMEOUT = 2147483647;

let cachedNonce = null;
let activeModalState = null;

const focusableSelector = [
	'a[href]',
	'button:not([disabled])',
	'input:not([disabled])',
	'select:not([disabled])',
	'textarea:not([disabled])',
	'[tabindex]:not([tabindex="-1"])',
].join( ',' );

store( 'wporg/event-rsvp', {
	state: {
		get isWaiting() {
			return isWaiting( getContext() );
		},

		get hasResponse() {
			return hasResponse( getContext() );
		},

		get hasNoAttendees() {
			return 0 === getContext().attendingCount;
		},

		get countLabel() {
			const ctx = getContext();
			const [ key, value ] = getCountParts(
				ctx.attendingCount,
				ctx.currentUserStatus === 'attending',
				!! ctx.isPast
			);

			return null === value ? label( key ) : formatLabel( label( key ), [ formatNumber( value ) ] );
		},

		get waitingLabel() {
			const ctx = getContext();
			const [ key, value ] = getWaitingParts( ctx.waitingCount, isFull( ctx ) );

			return null === value ? label( key ) : formatLabel( label( key ), [ formatNumber( value ) ] );
		},

		get modalTitle() {
			const ctx = getContext();
			return formatLabel( label( 1 === ctx.attendingCount ? 'modalTitleSingular' : 'modalTitlePlural' ), [
				formatNumber( ctx.attendingCount ),
				ctx.eventTitle,
			] );
		},

		get rsvpButtonLabel() {
			const ctx = getContext();
			if ( ctx.rsvpLoading ) {
				return label( 'loading' );
			}
			if ( isUnavailable( ctx ) ) {
				return label( unavailableLabelKey( ctx ) );
			}
			if ( isFull( ctx ) ) {
				return label( 'joinWaitingList' );
			}
			return ctx.isMember ? label( 'rsvp' ) : label( 'joinRsvp' );
		},

		get statusTitle() {
			const ctx = getContext();
			if ( ctx.currentUserStatus === 'attending' ) {
				return label( 'statusTitleAttending' );
			}
			return isWaiting( ctx ) ? label( 'statusTitleWaiting' ) : '';
		},

		// The confirmation prompt takes the hint's place while it's showing.
		get statusHint() {
			const ctx = getContext();
			return isWaiting( ctx ) && ! ctx.confirmingCancel ? label( 'statusHintWaiting' ) : '';
		},

		get confirmPrompt() {
			return isWaiting( getContext() ) ? label( 'confirmLeaveWaiting' ) : label( 'confirmCancelAttending' );
		},

		get keepLabel() {
			return isWaiting( getContext() ) ? label( 'stayOnList' ) : label( 'keepSpot' );
		},

		get isMember() {
			return getContext().isMember;
		},

		get statusText() {
			const ctx = getContext();
			if ( ctx.currentUserStatus === 'attending' ) {
				return label( 'statusAttending' );
			}
			if ( ctx.currentUserStatus === 'waiting_list' ) {
				return label( 'statusWaiting' );
			}
			return label( 'statusNotAttending' );
		},

		get modalRsvpLabel() {
			const ctx = getContext();
			if ( ctx.rsvpLoading ) {
				return label( 'loading' );
			}
			if ( isUnavailable( ctx ) ) {
				return label( unavailableLabelKey( ctx ) );
			}
			return isFull( ctx ) ? label( 'joinWaitingList' ) : label( 'attend' );
		},

		get isUnavailable() {
			return isUnavailable( getContext() );
		},

		get isButtonDisabled() {
			const ctx = getContext();
			return ctx.rsvpLoading || isUnavailable( ctx );
		},

		get cancelLabel() {
			return isWaiting( getContext() ) ? label( 'leaveWaitingList' ) : label( 'cancelRsvp' );
		},

		get canEditGuests() {
			const ctx = getContext();
			return Number( ctx.guestLimit ) > 0 && ! isWaiting( ctx ) && ! ctx.rsvpUnavailable;
		},

		get showGuestsField() {
			const ctx = getContext();
			return (
				Number( ctx.guestLimit ) > 0 &&
				! isWaiting( ctx ) &&
				( hasResponse( ctx ) || ! isFull( ctx ) )
			);
		},

		get isGuestsDisabled() {
			const ctx = getContext();
			return hasResponse( ctx ) && !! ctx.rsvpUnavailable;
		},

		get showSaveDetails() {
			const ctx = getContext();
			return (
				hasResponse( ctx ) &&
				( !! ctx.hasQuestions || ( Number( ctx.guestLimit ) > 0 && ! isWaiting( ctx ) && ! ctx.rsvpUnavailable ) )
			);
		},
	},

	actions: {
		openModal() {
			openRsvpModal( getContext(), getElement().ref );
		},

		closeModal() {
			closeRsvpModal( getContext() );
		},

		handleBackdropClick( event ) {
			const { ref } = getElement();
			if ( event.target === ref ) {
				closeRsvpModal( getContext() );
			}
		},

		handleModalKeydown( event ) {
			const ctx = getContext();
			if ( ! ctx.modalOpen || activeModalState?.context !== ctx ) {
				return;
			}

			if ( event.key === 'Escape' ) {
				event.preventDefault();
				closeRsvpModal( ctx );
				return;
			}

			if ( event.key !== 'Tab' ) {
				return;
			}

			const { modal } = activeModalState;
			const focusable = getFocusableElements( modal );
			if ( ! focusable.length ) {
				event.preventDefault();
				modal.focus();
				return;
			}

			const first = focusable[ 0 ];
			const last = focusable[ focusable.length - 1 ];
			const activeElement = modal.ownerDocument.activeElement;
			const focusOutsideModal = ! modal.contains( activeElement );

			if (
				( event.shiftKey && ( activeElement === first || focusOutsideModal ) ) ||
				( ! event.shiftKey && ( activeElement === last || focusOutsideModal ) )
			) {
				event.preventDefault();
				( event.shiftKey ? last : first ).focus();
			}
		},

		async handleRsvpButton() {
			const ctx = getContext();
			const { ref } = getElement();
			if ( ! ctx.isLoggedIn ) {
				goToLoginUrl( ctx.loginUrl );
				return;
			}
			// Questions or guests to enter first: the modal is where they live.
			if ( ctx.hasQuestions || ( Number( ctx.guestLimit ) > 0 && ! isFull( ctx ) ) ) {
				openRsvpModal( ctx, ref );
				return;
			}
			return doToggleRsvp( ctx, ref );
		},

		async toggleRsvp() {
			const ctx = getContext();
			return doToggleRsvp( ctx, getElement().ref );
		},

		// On a full event the seat goes to someone else, so ask first.
		async requestCancel() {
			const ctx = getContext();
			const { ref } = getElement();
			if ( ! isFull( ctx ) ) {
				return doToggleRsvp( ctx, ref );
			}
			ctx.confirmingCancel = true;
			focusInBlock( ref, '.wporg-event-rsvp__keep' );
		},

		dismissCancel() {
			dismissConfirm( getContext(), getElement().ref );
		},

		handleConfirmKeydown( event ) {
			if ( event.key === 'Escape' ) {
				event.preventDefault();
				dismissConfirm( getContext(), getElement().ref );
			}
		},

		async saveAnswers() {
			const ctx = getContext();
			return doSaveAnswers( ctx, getElement().ref );
		},
	},

	callbacks: {
		openWhenRsvpsOpen() {
			const ctx = getContext();

			if ( ctx.rsvpWindow !== 'not_yet' || ! ctx.rsvpOpensAt ) {
				return;
			}

			const delay = Math.max( 0, ctx.rsvpOpensAt - Date.now() );

			if ( delay > MAX_TIMEOUT ) {
				return;
			}

			const timer = setTimeout(
				withScope( () => {
					ctx.rsvpWindow = 'open';
					ctx.rsvpUnavailable = '';
				} ),
				delay
			);

			return () => clearTimeout( timer );
		},
	},
} );

function dismissConfirm( ctx, ref ) {
	ctx.confirmingCancel = false;
	focusInBlock( ref, '.wporg-event-rsvp__cancel' );
}

function focusInBlock( ref, selector ) {
	scheduleFocus( ref?.closest( '.wp-block-wporg-event-rsvp' )?.querySelector( selector ) );
}

// The page control for the current status: the status panel once you've responded, the RSVP button before.
function rsvpControl( ctx, ref ) {
	return ref
		?.closest( '.wp-block-wporg-event-rsvp' )
		?.querySelector( hasResponse( ctx ) ? '.wporg-event-rsvp__status' : '.wporg-event-rsvp__button' );
}

/**
 * Keep focus on the page control that replaced the one just pressed.
 *
 * RSVPing hides the RSVP button and cancelling hides the status panel, which
 * drops focus to the top of the page. Only steps in when focus went with
 * them, never pulling someone back from wherever they've moved since.
 *
 * @param {Object}  ctx The block's interactivity context.
 * @param {Element} ref Any element inside the block.
 */
function focusRsvpControl( ctx, ref ) {
	window.requestAnimationFrame( () => {
		const active = ref?.ownerDocument.activeElement;
		if ( active && active !== ref.ownerDocument.body && ! active.closest( '.is-hidden' ) ) {
			return;
		}
		rsvpControl( ctx, ref )?.focus();
	} );
}

function openRsvpModal( ctx, trigger ) {
	const block = trigger?.closest( '.wp-block-wporg-event-rsvp' );
	const modal = block?.querySelector( '.wporg-event-rsvp__modal' );

	if ( ! modal ) {
		return;
	}

	const previousBodyOverflow = activeModalState?.previousBodyOverflow ?? document.body.style.overflow;
	if ( activeModalState ) {
		// Full-screen, aria-modal dialogs must not remain open behind one another.
		activeModalState.context.modalOpen = false;
	}

	activeModalState = {
		context: ctx,
		modal,
		previousBodyOverflow,
		trigger,
	};
	ctx.modalOpen = true;
	document.body.style.overflow = 'hidden';

	const guestsInput = modal.querySelector( '.wporg-event-rsvp__guests-input' );
	if ( guestsInput ) {
		guestsInput.value = String( Number( ctx.currentUserGuests ) || 0 );
	}

	const focusable = getFocusableElements( modal );
	scheduleFocus( focusable[ 0 ] || modal );
}

function closeRsvpModal( ctx ) {
	ctx.modalOpen = false;
	ctx.questionsError = '';
	if ( activeModalState?.context !== ctx ) {
		return;
	}

	const { previousBodyOverflow, trigger } = activeModalState;
	activeModalState = null;
	document.body.style.overflow = previousBodyOverflow;

	window.requestAnimationFrame( () => {
		// The status change may have hidden the trigger, such as the RSVP button.
		const target = trigger?.closest( '.is-hidden' ) ? rsvpControl( ctx, trigger ) : trigger;
		if ( target && document.contains( target ) ) {
			target.focus();
		}
	} );
}

function getFocusableElements( modal ) {
	return Array.from( modal.querySelectorAll( focusableSelector ) ).filter(
		( element ) => ! element.hasAttribute( 'hidden' ) && element.getAttribute( 'aria-hidden' ) !== 'true'
	);
}

function scheduleFocus( element ) {
	if ( ! element ) {
		return;
	}

	window.requestAnimationFrame( () => {
		if ( document.contains( element ) ) {
			element.focus();
		}
	} );
}

/**
 * Read the custom registration questions out of this block's modal.
 *
 * The inputs are server-rendered from the event's stored questions, so they're
 * read from the DOM rather than mirrored into interactivity state. Scoped to
 * the block so a page listing several events reads the right one.
 *
 * @param {Element} block The `.wp-block-wporg-event-rsvp` element.
 * @return {{answers: Object, missingRequired: boolean, missingInputs: Element[]}} Collected answers.
 */
function collectAnswers( block ) {
	const answers = {};
	const missingInputs = [];
	let answersChanged = false;

	block?.querySelectorAll( '.wporg-event-rsvp__question-input' ).forEach( ( input ) => {
		const value = input.value.trim();
		if ( value !== ( input.defaultValue ?? '' ).trim() ) {
			answersChanged = true;
		}
		if ( ! value && input.required ) {
			missingInputs.push( input );
		}
		// Blanks are sent too, so the server can tell "cleared this answer"
		// from "never rendered this question".
		answers[ input.dataset.questionId ] = value;
	} );

	return { answers, answersChanged, missingRequired: 0 < missingInputs.length, missingInputs };
}

/**
 * Marks the unanswered required inputs so assistive tech can find them.
 *
 * The error text itself is announced through the block's live region, but that
 * only tells someone that an answer is missing. With several questions the
 * field in error also has to be identifiable, which is the other half of
 * WCAG 2.1 3.3.1, so flag them and move focus to the first.
 *
 * @param {Element}   block         The `.wp-block-wporg-event-rsvp` element.
 * @param {Element[]} missingInputs Inputs that are required and still empty.
 */
function flagMissingAnswers( block, missingInputs ) {
	block?.querySelectorAll( '.wporg-event-rsvp__question-input' ).forEach( ( input ) => {
		if ( missingInputs.includes( input ) ) {
			input.setAttribute( 'aria-invalid', 'true' );
		} else {
			input.removeAttribute( 'aria-invalid' );
		}
	} );

	scheduleFocus( missingInputs[ 0 ] );
}

/**
 * Read the guest count out of this block's modal, within the event's limit.
 *
 * @param {Element} block The `.wp-block-wporg-event-rsvp` element.
 * @param {Object}  ctx   The block's interactivity context.
 * @return {number} The number of guests to send.
 */
function collectGuests( block, ctx ) {
	const limit = Number( ctx.guestLimit ) || 0;
	const input = block?.querySelector( '.wporg-event-rsvp__guests-input' );

	if ( ! input || limit <= 0 || isWaiting( ctx ) || ( ! hasResponse( ctx ) && isFull( ctx ) ) ) {
		return 0;
	}

	const guests = parseInt( input.value, 10 );

	if ( ! Number.isFinite( guests ) || guests < 0 ) {
		return 0;
	}

	return Math.min( guests, limit );
}

async function doToggleRsvp( ctx, actionElement ) {
	// Sending `attending` from the waiting list would only queue them again,
	// so leaving it is a withdrawal like cancelling.
	const newStatus = hasResponse( ctx ) ? 'not_attending' : 'attending';

	return submitRsvp( ctx, actionElement, newStatus );
}

/**
 * Save edited answers without changing the attendance itself.
 *
 * Re-sending `attending` is idempotent in `Rsvp::save()`, so this updates the
 * answers on the existing RSVP rather than requiring a cancel/re-RSVP round
 * trip — which would delete the answers and, on a capped event, surrender the
 * seat to the waiting list. On the waiting list it keeps their place, since
 * the existing RSVP is updated rather than recreated.
 */
async function doSaveAnswers( ctx, actionElement ) {
	return submitRsvp( ctx, actionElement, 'attending', true );
}

async function submitRsvp( ctx, actionElement, newStatus, answersOnly = false ) {
	if ( ! ctx.isLoggedIn ) {
		goToLoginUrl( ctx.loginUrl );
		return;
	}

	if ( ctx.isRsvpClosed || ctx.rsvpLoading ) {
		return;
	}

	if ( newStatus === 'attending' && isUnavailable( ctx ) ) {
		return;
	}

	ctx.rsvpNotice = '';
	ctx.rsvpNoticeSuccess = false;
	ctx.rsvpNoticeError = false;
	ctx.questionsError = '';

	// Join group first if not a member.
	if ( ! ctx.isMember && ctx.joinApi ) {
		ctx.rsvpLoading = true;
		try {
			const nonce = await getNonce( ctx.apiBase );
			const joinResp = await sameOriginFetch( ctx.joinApi, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': nonce },
			} );
			const joinData = await joinResp.json();
			if ( ! joinResp.ok || ! joinData.success ) {
				throw new Error( 'Unable to join the group.' );
			}
			ctx.isMember = true;
		} catch {
			ctx.rsvpLoading = false;
			ctx.rsvpNotice = labelFromContext( ctx, 'rsvpError' );
			ctx.rsvpNoticeError = true;
			if ( ctx.modalOpen ) {
				ctx.questionsError = ctx.rsvpNotice;
			}
			return;
		}
	}

	const block = actionElement?.closest( '.wp-block-wporg-event-rsvp' );
	const { answers, answersChanged, missingRequired, missingInputs } = ctx.hasQuestions
		? collectAnswers( block )
		: { answers: {}, answersChanged: false, missingRequired: false, missingInputs: [] };
	const guestsDisabled = hasResponse( ctx ) && !! ctx.rsvpUnavailable;
	const guests = guestsDisabled ? undefined : collectGuests( block, ctx );

	// The server rejects this too — checking here just saves a round trip and
	// keeps whatever the attendee already typed on screen.
	if ( newStatus === 'attending' && missingRequired ) {
		const message = labelFromContext( ctx, 'missingAnswers' );
		ctx.questionsError = message;
		ctx.rsvpNotice = message;
		ctx.rsvpNoticeError = true;
		openRsvpModal( ctx, actionElement );
		flagMissingAnswers( block, missingInputs );
		return;
	}

	if ( ctx.hasQuestions ) {
		flagMissingAnswers( block, [] );
	}

	const oldStatus = ctx.currentUserStatus;
	const oldCount = ctx.attendingCount;
	const oldWaiting = ctx.waitingCount;
	const oldGuests = Number( ctx.currentUserGuests ) || 0;
	if ( ! answersOnly ) {
		applyOptimisticStatus( ctx, newStatus );
		if ( ! ctx.modalOpen ) {
			focusRsvpControl( ctx, block );
		}
	}
	ctx.rsvpLoading = true;

	try {
		const data = await sendRsvp( ctx, newStatus, answers, guests );
		const newGuests = Number( data.guests ) || 0;
		const guestsChanged = guests !== undefined && newGuests !== oldGuests;

		ctx.currentUserStatus = data.status;
		ctx.currentUserGuests = newGuests;
		ctx.attendingCount = data.responses.attending.count;
		ctx.waitingCount = data.responses.waiting_list?.count ?? ctx.waitingCount;

		if ( answersOnly ) {
			if ( ! ctx.hasQuestions || ( guestsChanged && ! answersChanged ) ) {
				ctx.rsvpNotice = labelFromContext( ctx, 'guestsSaved' ) || labelFromContext( ctx, 'answersSaved' );
			} else if ( guestsChanged && answersChanged ) {
				ctx.rsvpNotice = labelFromContext( ctx, 'rsvpUpdated' ) || labelFromContext( ctx, 'answersSaved' );
			} else {
				ctx.rsvpNotice = labelFromContext( ctx, 'answersSaved' );
			}
		} else {
			ctx.rsvpNotice = getRsvpSuccessNotice( ctx, data.status, oldStatus );
		}
		ctx.rsvpNoticeSuccess = true;
		ctx.rsvpNoticeError = false;

		block?.querySelectorAll( '.wporg-event-rsvp__question-input' ).forEach( ( input ) => {
			input.defaultValue = input.value.trim();
		} );
		const guestsInput = block?.querySelector( '.wporg-event-rsvp__guests-input' );
		if ( guestsInput ) {
			guestsInput.value = String( newGuests );
		}

		// Organizers see answers and the waiting list inline in the attendee
		// list, which the client-side refresh can't rebuild — reload so their
		// view stays complete.
		if ( ctx.canViewAnswers || ( ctx.canViewWaiting && ( oldWaiting > 0 || ctx.waitingCount > 0 ) ) ) {
			window.location.reload();
			return;
		}

		announceRsvpChange( ctx, data );

		refreshAttendees( ctx, actionElement );
		closeRsvpModal( ctx );
	} catch ( error ) {
		ctx.currentUserStatus = oldStatus;
		ctx.attendingCount = oldCount;
		ctx.waitingCount = oldWaiting;

		// Our own validation failures carry a message the attendee can act on
		// ("Please answer: Dietary requirements"). Anything else - a network
		// blip, a 500 - gets the generic retry wording.
		const ours = error?.code?.startsWith?.( 'wporg_groups_' ) && error.message;
		ctx.rsvpNotice = ours ? error.message : labelFromContext( ctx, 'rsvpError' );
		ctx.rsvpNoticeError = true;
		const windowStates = { wporg_groups_rsvp_not_open: 'not_yet', wporg_groups_rsvp_closed: 'closed' };
		if ( ours && windowStates[ error.code ] ) {
			// The window moved while the page was open. Show the button as
			// the next page load would, rather than asking for answers.
			ctx.rsvpWindow = windowStates[ error.code ];
			ctx.rsvpUnavailable = error.message;
			if ( ctx.modalOpen ) {
				ctx.questionsError = error.message;
			}
		} else if ( ours ) {
			ctx.questionsError = error.message;
			openRsvpModal( ctx, actionElement );
		} else if ( ctx.modalOpen ) {
			ctx.questionsError = ctx.rsvpNotice;
		}
	} finally {
		ctx.rsvpLoading = false;
		if ( ! answersOnly && ! ctx.modalOpen ) {
			focusRsvpControl( ctx, block );
		}
	}
}

/**
 * Tell the rest of the page that this event's RSVP changed.
 *
 * Anything outside this block that a reload would have re-rendered has to hear
 * about an RSVP made in place. The online-event link is the case that prompted
 * this: it is attendees-only, so the meeting URL can only come from the server
 * response to the RSVP itself, and the words around it belong to whoever
 * rendered it rather than to this block (#2094). A DOM event keeps that the
 * listener's business — the theme owns its own markup and strings, and a site
 * without one loses nothing.
 *
 * @param {Object} ctx  The block's interactivity context.
 * @param {Object} data The RSVP endpoint's response.
 */
function announceRsvpChange( ctx, data ) {
	document.dispatchEvent(
		new CustomEvent( 'wporg-groups-rsvp-changed', {
			detail: {
				postId: Number( ctx.postId ) || 0,
				status: data.status,
				// Absent rather than empty on an older response body, which
				// tells a listener to leave what is on screen alone.
				onlineEventLink: data.online_event_link,
			},
		} )
	);
}

async function getNonce( apiBase ) {
	if ( cachedNonce ) {
		return cachedNonce;
	}
	cachedNonce = await fetchGatherPressNonce( apiBase );
	return cachedNonce;
}

/**
 * Save the RSVP through our own endpoint rather than GatherPress's, so the
 * status and the answers to the event's custom registration questions are
 * written in one request and required questions can block the RSVP.
 */
async function sendRsvp( ctx, status, answers, guests, retry = false ) {
	const nonce = await getNonce( ctx.apiBase );
	const resp = await sameOriginFetch( ctx.rsvpApi, {
		method: 'POST',
		credentials: 'same-origin',
		headers: {
			'Content-Type': 'application/json',
			'X-WP-Nonce': nonce,
		},
		body: JSON.stringify( {
			status,
			answers: answers || {},
			guests,
			recurrence_id: ctx.recurrenceId || undefined,
		} ),
	} );

	if ( resp.status === 403 && ! retry ) {
		cachedNonce = null;
		return sendRsvp( ctx, status, answers, guests, true );
	}

	const data = await resp.json();
	if ( ! resp.ok || ! data?.success ) {
		const error = new Error( data?.message || resp.statusText );
		// Keep the code so the caller can tell a message meant for the
		// attendee ("Please answer: …") from an opaque transport failure.
		error.code = data?.code || '';
		throw error;
	}

	return data;
}

function getRsvpSuccessNotice( ctx, status, oldStatus ) {
	if ( status === 'attending' ) {
		return labelFromContext( ctx, 'rsvpSuccessAttending' );
	}
	if ( status === 'waiting_list' ) {
		return labelFromContext( ctx, 'rsvpSuccessWaitingList' );
	}
	if ( oldStatus === 'waiting_list' ) {
		return labelFromContext( ctx, 'rsvpSuccessLeftWaitingList' );
	}
	return labelFromContext( ctx, 'rsvpSuccessNotAttending' );
}

async function refreshAttendees( ctx, actionElement ) {
	const block = actionElement?.closest( '.wp-block-wporg-event-rsvp' );
	if ( ! block ) {
		return;
	}

	try {
		const resp = await sameOriginFetch( ctx.apiBase + '/rsvp-responses?post_id=' + ctx.postId );
		const data = await resp.json();

		if ( data.success && data.data?.attending?.records ) {
			// The Attendees block in the main column renders the same list
			// (#2451).
			document.dispatchEvent(
				new CustomEvent( 'wporg-groups-rsvp-responses', {
					detail: {
						postId: Number( ctx.postId ) || 0,
						attending: data.data.attending,
					},
				} )
			);

			const list = block.querySelector( '.wporg-event-rsvp__attendee-list' );
			if ( ! list ) {
				return;
			}

			const records = data.data.attending.records;
			ctx.attendingCount = data.data.attending.count;
			ctx.waitingCount = data.data.waiting_list?.count ?? ctx.waitingCount;

			list.innerHTML = records.length
				? records
						.map( ( record ) => {
							const guests = Number( record.guests ) || 0;
							const guestFormat = 1 === guests ? ctx.guestFormatOne : ctx.guestFormatMany;
							const guestsHtml =
								guests > 0 && guestFormat
									? '<span class="wporg-event-rsvp__attendee-guests">' +
									  escHtml( formatLabel( guestFormat, [ formatNumber( guests ) ] ) ) +
									  '</span>'
									: '';

							return (
								'<a class="wporg-event-rsvp__attendee" href="' +
								escAttr( record.profile ) +
								'" target="_blank" rel="noopener">' +
								'<img class="wporg-event-rsvp__attendee-avatar" src="' +
								escAttr( record.photo ) +
								'" alt="" width="48" height="48" loading="lazy" />' +
								'<div class="wporg-event-rsvp__attendee-info">' +
								'<span class="wporg-event-rsvp__attendee-name">' +
								escHtml( record.name ) +
								'</span>' +
								guestsHtml +
								'</div></a>'
							);
						} )
						.join( '' )
				: '<p class="wporg-event-rsvp__empty">' +
				  escHtml( labelFromContext( ctx, 'emptyAttendees' ) ) +
				  '</p>';

			const avatars = block.querySelector( '.wporg-event-rsvp__avatars' );
			if ( avatars ) {
				const visible = records.slice( 0, ctx.maxAvatars );
				const overflow = Math.max( 0, records.length - ctx.maxAvatars );

				avatars.innerHTML =
					visible
						.map(
							( record ) =>
								'<img class="wporg-event-rsvp__avatar" src="' +
								escAttr( record.photo ) +
								'" alt="" width="28" height="28" loading="lazy" />'
						)
						.join( '' ) +
					( overflow > 0 ? '<span class="wporg-event-rsvp__overflow">+' + overflow + '</span>' : '' );
			}
		}
	} catch {
		// The optimistic context update already reflects the new state.
	}
}

/**
 * The count line's label key and the number that goes into it.
 *
 * The browser-side half of `get_count_parts()` in `inc/rsvp-labels.php`, which
 * this mirrors branch for branch: PHP renders the line initially, this
 * re-renders it when an RSVP changes the count without a reload. Script
 * modules can't depend on `wp-i18n`, so the translated formats arrive
 * pre-resolved in `context.labels` and this only picks between them — see
 * `get_count_formats()` for how that table is built. Adding a state means
 * editing both functions.
 *
 * @param {number}  count       Number of attendees.
 * @param {boolean} isAttending Whether the current user is one of them.
 * @param {boolean} isPast      Whether the event has ended.
 * @return {[string, number|null]} Key into `context.labels`, and the number to
 *                                 substitute — or null when the format takes
 *                                 no argument.
 */
function getCountParts( count, isAttending, isPast ) {
	if ( isPast ) {
		return [ 1 === count ? 'countPastSingular' : 'countPastPlural', count ];
	}

	const others = Math.max( 0, count - 1 );

	if ( isAttending && others > 0 ) {
		return [ 1 === others ? 'countYouAndOneOther' : 'countYouAndOthers', others ];
	}

	if ( isAttending ) {
		return [ 'countYouFirst', null ];
	}

	if ( count > 0 ) {
		return [ 1 === count ? 'countSingular' : 'countPlural', count ];
	}

	return [ 'countZero', null ];
}

// Mirrors `get_waiting_parts()` in `inc/rsvp-labels.php`; a null key means no line.
function getWaitingParts( waiting, full ) {
	if ( waiting > 0 ) {
		return [ 1 === waiting ? 'waitingSingular' : 'waitingPlural', waiting ];
	}

	if ( full ) {
		return [ 'waitingFull', null ];
	}

	return [ null, null ];
}

function hasResponse( ctx ) {
	return ctx.currentUserStatus === 'attending' || isWaiting( ctx );
}

function isWaiting( ctx ) {
	return ctx.currentUserStatus === 'waiting_list';
}

// Outside the event's RSVP window, someone without an RSVP can't make one.
// Cancelling stays possible (#2397).
function isUnavailable( ctx ) {
	return ! hasResponse( ctx ) && !! ctx.rsvpUnavailable;
}

function unavailableLabelKey( ctx ) {
	return ctx.rsvpWindow === 'not_yet' ? 'rsvpNotOpen' : 'rsvpClosed';
}

function isFull( ctx ) {
	return ctx.capacity > 0 && ctx.attendingCount >= ctx.capacity;
}

// A full event puts a new RSVP on the waiting list, so predict that. Leaving
// the waiting list frees no seat.
function applyOptimisticStatus( ctx, newStatus ) {
	const oldStatus = ctx.currentUserStatus;
	ctx.confirmingCancel = false;

	if ( newStatus === 'attending' && isFull( ctx ) ) {
		ctx.currentUserStatus = 'waiting_list';
		ctx.waitingCount += 1;
		return;
	}

	ctx.currentUserStatus = newStatus;

	if ( newStatus === 'attending' ) {
		ctx.attendingCount += 1;
	} else if ( oldStatus === 'attending' ) {
		ctx.attendingCount -= 1;
	} else if ( oldStatus === 'waiting_list' ) {
		ctx.waitingCount = Math.max( 0, ctx.waitingCount - 1 );
	}
}

function label( key ) {
	return labelFromContext( getContext(), key );
}

function labelFromContext( ctx, key ) {
	return ctx.labels?.[ key ] || '';
}

function formatNumber( value ) {
	return Number( value || 0 ).toLocaleString();
}

function formatLabel( format, values ) {
	let index = 0;

	return String( format ).replace( /%(\d+\$)?s/g, ( match, position ) => {
		const valueIndex = position ? parseInt( position, 10 ) - 1 : index++;
		return values[ valueIndex ] ?? '';
	} );
}

function escHtml( str ) {
	const element = document.createElement( 'span' );
	element.textContent = str;
	return element.innerHTML;
}

function escAttr( str ) {
	return str.replace( /&/g, '&amp;' ).replace( /"/g, '&quot;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );
}
