/**
 * WPorg Groups Frontend — Event Modal.
 *
 * A small React app that mounts a modal dialog for creating or editing
 * GatherPress events. Listens for clicks on `[data-wporg-groups-modal]`
 * buttons anywhere in the document and wraps the shared `EventForm` with
 * the modal's own chrome: draft picker, autosave and the close-confirmation
 * prompt.
 *
 * @package WordCamp\Groups\Frontend
 */
import {
	createElement as h,
	useState,
	useEffect,
	useRef,
	render,
} from '@wordpress/element';
import { Modal, SelectControl } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies.
 */
import VenueEditor from './venue-editor';
import MessageMembersModal from './message-members-modal';
import CheckInModal from './check-in-modal';
import CancelEventModal from './cancel-event-modal';
import EventForm, { NS } from '../../components/event-form/event-form';

	const AUTOSAVE_INTERVAL_MS = 5000;

	/**
	 * Modal containing the create/edit form. Mode is `'create'`, `'edit'` or
	 * `'copy'`; `eventId` is the integer post id being edited or copied. A
	 * copy is a new event prefilled from the copied one (#2398).
	 * `recurrenceId` is the date of a series the form was opened from, or `''`.
	 */
	function EventModal( { mode, eventId, recurrenceId, onClose } ) {
		const isEdit = mode === 'edit' && eventId > 0;
		const isCopy = mode === 'copy' && eventId > 0;
		// A new event from scratch, which can start from a draft or template.
		const isFresh = ! isEdit && ! isCopy;
		const formRef = useRef( null );

		// Drafts: list of available drafts (create mode only) and the id
		// of the draft we're currently autosaving to (0 = none yet).
		const [ drafts, setDrafts ] = useState( [] );
		const [ draftId, setDraftIdState ] = useState( 0 );
		// Read by in-flight requests, which would otherwise see the draft id of the render that started them.
		const draftIdRef = useRef( 0 );
		const setDraftId = ( id ) => {
			draftIdRef.current = id;
			setDraftIdState( id );
		};

		// Templates: the group's published events a new one can start from
		// (create mode only), and the one the form was last filled from.
		const [ templates, setTemplates ] = useState( [] );
		const [ templateId, setTemplateId ] = useState( 0 );
		const [ autosaveStatus, setAutosaveStatus ] = useState( '' );
		const [ autosaveTime, setAutosaveTime ] = useState( null );
		const [ venueEditorOpen, setVenueEditorOpen ] = useState( false );
		const [ venueEditorId, setVenueEditorId ] = useState( 0 );

		// Dirty tracking — set on any user input. Drives autosave + the
		// close-confirmation prompt.
		const [ dirty, setDirty ] = useState( false );
		const dirtyRef = useRef( false );
		dirtyRef.current = dirty;

		// Bumped on every field change and load so the autosave countdown
		// below restarts.
		const [ changeCount, setChangeCount ] = useState( 0 );
		const restartAutosave = () => setChangeCount( ( c ) => c + 1 );

		// Counts edits, so a draft save only marks the form clean when nothing changed while it ran.
		const editCountRef = useRef( 0 );

		const markDirty = () => {
			editCountRef.current += 1;
			if ( ! dirtyRef.current ) {
				setDirty( true );
			}
		};

		// Create mode: fetch the drafts and templates for the pickers.
		useEffect( () => {
			if ( ! isFresh ) {
				return;
			}
			apiFetch( { path: `/${ NS }/drafts` } )
				.then( ( res ) => setDrafts( Array.isArray( res ) ? res : [] ) )
				.catch( () => {} );
			apiFetch( { path: `/${ NS }/event-templates` } )
				.then( ( res ) => setTemplates( Array.isArray( res ) ? res : [] ) )
				.catch( () => {} );
		}, [ isFresh ] );

		// The draft save in flight, if any, which publishing waits for.
		const draftRequestRef = useRef( null );
		const [ savingDraft, setSavingDraft ] = useState( false );

		const saveDraft = () => {
			const form = formRef.current;
			if ( draftRequestRef.current || ! form || form.isSaving() || form.isLoading() ) {
				return;
			}
			const requestDraftId = draftIdRef.current;
			const requestEditCount = editCountRef.current;
			setSavingDraft( true );
			setAutosaveStatus( 'saving' );
			const path = requestDraftId
				? `/${ NS }/draft/${ requestDraftId }`
				: `/${ NS }/draft`;
			draftRequestRef.current = apiFetch( { path, method: 'POST', data: form.getPayload() } )
				.then( ( res ) => {
					// Another draft, a template or a fresh start may have been picked while this ran.
					if ( draftIdRef.current !== requestDraftId ) {
						return;
					}
					if ( res && res.id && ! requestDraftId ) {
						setDraftId( res.id );
					}
					setAutosaveStatus( 'saved' );
					setAutosaveTime( new Date() );
					if ( editCountRef.current === requestEditCount ) {
						setDirty( false );
					}
				} )
				.catch( () => {
					setAutosaveStatus( 'error' );
				} )
				.finally( () => {
					draftRequestRef.current = null;
					setSavingDraft( false );
				} );
		};

		// Autosave: every AUTOSAVE_INTERVAL_MS, if the form is dirty, push a
		// draft. Only runs in create mode — for edit mode, autosaving over a
		// published event would be too surprising. The user's safety net
		// there is the close-confirm prompt instead.
		useEffect( () => {
			if ( isEdit ) {
				return undefined;
			}
			const interval = setInterval( () => {
				if ( dirtyRef.current ) {
					saveDraft();
				}
			}, AUTOSAVE_INTERVAL_MS );
			return () => clearInterval( interval );
		// eslint-disable-next-line react-hooks/exhaustive-deps
		}, [ isEdit, draftId, changeCount ] );

		const handleSelectDraft = ( id ) => {
			if ( ! id ) {
				return;
			}
			setDraftId( parseInt( id, 10 ) );
			setTemplateId( 0 );
			formRef.current.loadEvent( parseInt( id, 10 ) );
		};

		const handleStartFresh = () => {
			setDraftId( 0 );
			setTemplateId( 0 );
			setAutosaveStatus( '' );
			setAutosaveTime( null );
			formRef.current.loadEvent( 0 );
		};

		// Starting from a template makes a new event, never an edit of the
		// draft that may be open: the next autosave creates a fresh draft.
		const handleSelectTemplate = ( id ) => {
			if ( ! id ) {
				handleStartFresh();
				return;
			}
			setDraftId( 0 );
			setTemplateId( parseInt( id, 10 ) );
			setAutosaveStatus( '' );
			setAutosaveTime( null );
			formRef.current.loadTemplate( parseInt( id, 10 ) );
		};

		const submitPayload = ( payload ) => Promise.resolve( draftRequestRef.current ).then( () => {
			let path;
			if ( isEdit ) {
				path = `/${ NS }/event/${ eventId }`;
			} else if ( draftIdRef.current ) {
				// Promoting a draft to a published event.
				path = `/${ NS }/draft/${ draftIdRef.current }/publish`;
			} else {
				path = `/${ NS }/event`;
			}

			const data = isEdit && recurrenceId ? { ...payload, recurrence_id: recurrenceId } : payload;

			return apiFetch( { path, method: 'POST', data } )
				.then( ( res ) => {
					setDirty( false );
					if ( res && res.permalink ) {
						window.location.href = res.permalink;
					} else {
						window.location.reload();
					}
				} );
		} );

		// `handleClose` prompts before closing only when the user has
		// actually interacted with the form. We *don't* poke at form values
		// here — pre-filled defaults (next-week date, last venue, last
		// time-of-day) and the editor's empty-paragraph initial state both
		// look like "content" but should not trigger the prompt. The
		// `dirty` flag is our source of truth: it's set by `markDirty()`
		// from any field's `onChange` and from the inline editor's
		// `onDirty` callback the first time the user touches it.
		//
		// We also prompt when there's an existing draft id, because
		// closing a draft mid-edit is worth confirming even if the
		// current keystrokes are already auto-saved.
		const handleClose = () => {
			if ( formRef.current && formRef.current.isSaving() ) {
				return;
			}
			const shouldPrompt = dirty || draftId > 0;
			if ( shouldPrompt ) {
				const message = draftId
					? __( 'This event has been auto-saved as a draft. Close the form?', 'wordcamporg' )
					: __( 'You have unsaved changes. Close this form anyway?', 'wordcamporg' );
				if ( ! window.confirm( message ) ) {
					return;
				}
			}
			onClose();
		};

		useEffect( () => {
			const onEscape = ( ev ) => {
				if ( ev.key === 'Escape' ) {
					ev.stopPropagation();
					ev.preventDefault();
					handleClose();
				}
			};
			document.addEventListener( 'keydown', onEscape, true );
			return () => document.removeEventListener( 'keydown', onEscape, true );
		} );

		const showDraftPicker = isFresh && drafts.length > 0;
		const showTemplatePicker = isFresh && templates.length > 0;

		let title = __( 'Create event', 'wordcamporg' );
		if ( isEdit ) {
			title = __( 'Edit event', 'wordcamporg' );
		} else if ( isCopy ) {
			title = __( 'Copy event', 'wordcamporg' );
		}

		const autosaveLabel = ( () => {
			if ( isEdit ) {
				return '';
			}
			if ( autosaveStatus === 'saving' ) {
				return __( 'Saving draft…', 'wordcamporg' );
			}
			if ( autosaveStatus === 'error' ) {
				return __( 'Couldn\u2019t autosave', 'wordcamporg' );
			}
			if ( autosaveStatus === 'saved' && autosaveTime ) {
				const t = autosaveTime;
				const hh = String( t.getHours() ).padStart( 2, '0' );
				const mm = String( t.getMinutes() ).padStart( 2, '0' );
				return __( 'Draft saved at', 'wordcamporg' ) + ` ${ hh }:${ mm }`;
			}
			return '';
		} )();

		return h(
			Modal,
			{
				title,
				onRequestClose: handleClose,
				className: 'wporg-groups-modal-accent wporg-groups-event-modal',
				shouldCloseOnClickOutside: false,
			},
			h( EventForm, {
				ref: formRef,
				mode: isEdit ? 'edit' : 'create',
				eventId: isEdit ? eventId : 0,
				recurrenceId: isEdit ? recurrenceId : '',
				copyId: isCopy ? eventId : 0,
				classPrefix: 'wporg-groups-event-modal',
				className: 'wporg-groups-event-modal__form',
				onSubmitPayload: submitPayload,
				onCancel: handleClose,
				onSaveDraft: isEdit ? undefined : saveDraft,
				isSavingDraft: savingDraft,
				onOpenVenueEditor: ( id ) => {
					setVenueEditorId( id );
					setVenueEditorOpen( true );
				},
				onChange: restartAutosave,
				onDirty: markDirty,
				onLoad: () => {
					setDirty( false );
					restartAutosave();
				},
				header: ( showTemplatePicker || showDraftPicker ) && h(
					'div',
					{ className: 'wporg-groups-event-modal__pickers' },
					showTemplatePicker && h(
						'div',
						{ className: 'wporg-groups-event-modal__template-picker' },
						h(
							SelectControl,
							{
								label: __( 'Start from a past event', 'wordcamporg' ),
								help: __( 'Copies everything except the date and time.', 'wordcamporg' ),
								value: templateId ? String( templateId ) : '',
								options: [
									{ label: __( '— Start from scratch —', 'wordcamporg' ), value: '' },
								].concat(
									templates.map( ( t ) => ( {
										label: ( t.title || __( '(Untitled)', 'wordcamporg' ) )
											+ ( t.event_date ? ` — ${ t.event_date.slice( 0, 10 ) }` : '' ),
										value: String( t.id ),
									} ) )
								),
								onChange: handleSelectTemplate,
								__nextHasNoMarginBottom: true,
							}
						)
					),
					showDraftPicker &&
					h(
						'div',
						{ className: 'wporg-groups-event-modal__draft-picker' },
						h(
							SelectControl,
							{
								label: __( 'Continue from a draft', 'wordcamporg' ),
								value: draftId ? String( draftId ) : '',
								options: [
									{ label: __( '— Start fresh —', 'wordcamporg' ), value: '' },
								].concat(
									drafts.map( ( d ) => ( {
										label: ( d.title || __( '(Untitled)', 'wordcamporg' ) )
											+ ( d.event_date ? ` — ${ d.event_date.slice( 0, 10 ) }` : '' ),
										value: String( d.id ),
									} ) )
								),
								onChange: ( v ) => {
									if ( v === '' ) {
										handleStartFresh();
									} else {
										handleSelectDraft( v );
									}
								},
								__nextHasNoMarginBottom: true,
							}
						)
					)
				),
				footerStart: h(
					'span',
					{
						className: 'wporg-groups-event-modal__autosave wporg-groups-event-modal__autosave--' + ( autosaveStatus || 'idle' ),
					},
					autosaveLabel
				),
			} ),
			venueEditorOpen && h( VenueEditor, {
				venueId: venueEditorId,
				onSave: ( saved ) => {
					setVenueEditorOpen( false );
					formRef.current.selectVenue( saved );
				},
				onCancel: () => setVenueEditorOpen( false ),
			} )
		);
	}

	/**
	 * Top-level mounted component. Owns the open/closed state and listens
	 * for `[data-wporg-groups-modal]` button clicks anywhere on the page.
	 */
	function App() {
		const [ state, setState ] = useState( { open: false, mode: 'create', eventId: 0 } );

		useEffect( () => {
			const onClick = ( ev ) => {
				const trigger = ev.target.closest( '[data-wporg-groups-modal]' );
				if ( ! trigger ) {
					return;
				}
				ev.preventDefault();
				const mode = trigger.getAttribute( 'data-wporg-groups-modal' );
				const eventId = parseInt( trigger.getAttribute( 'data-wporg-groups-event-id' ) || '0', 10 );
				const recurrenceId = trigger.getAttribute( 'data-wporg-groups-recurrence-id' ) || '';
				setState( { open: true, mode: mode, eventId: eventId, recurrenceId: recurrenceId } );
			};
			document.addEventListener( 'click', onClick );
			return () => {
				document.removeEventListener( 'click', onClick );
			};
		}, [] );

		// Open the create form when the page is reached through the toolbar
		// link, whose fragment comes from the config. The fragment is dropped
		// once read: a reload doesn't reopen the form, and following the link
		// again from this page is a fresh hash change that does.
		useEffect( () => {
			const openFromHash = () => {
				const fragment = window.wporgGroupsEventModal?.createEventFragment;
				if ( ! fragment || window.location.hash !== '#' + fragment ) {
					return;
				}
				window.history.replaceState(
					window.history.state,
					'',
					window.location.pathname + window.location.search
				);
				setState( { open: true, mode: 'create', eventId: 0 } );
			};
			openFromHash();
			window.addEventListener( 'hashchange', openFromHash );
			return () => {
				window.removeEventListener( 'hashchange', openFromHash );
			};
		}, [] );

		if ( ! state.open ) {
			return null;
		}

		if ( 'check-in' === state.mode ) {
			return h( CheckInModal, {
				eventId: state.eventId,
				recurrenceId: state.recurrenceId,
				onClose: () => setState( { open: false, mode: 'create', eventId: 0 } ),
			} );
		}

		if ( [ 'cancel', 'restore' ].includes( state.mode ) ) {
			return h( CancelEventModal, {
				eventId: state.eventId,
				restore: 'restore' === state.mode,
				onClose: () => setState( { open: false, mode: 'create', eventId: 0 } ),
				onDone: () => window.location.reload(),
			} );
		}

		if ( [ 'message-all', 'message-attendees' ].includes( state.mode ) ) {
			return h( MessageMembersModal, {
				eventId: state.eventId,
				recipientMode: state.mode,
				onClose: () => setState( { open: false, mode: 'create', eventId: 0 } ),
			} );
		}

		return h( EventModal, {
			mode: state.mode,
			eventId: state.eventId,
			recurrenceId: state.recurrenceId,
			onClose: () => setState( { open: false, mode: 'create', eventId: 0 } ),
		} );
	}

	function mount() {
		const root = document.getElementById( 'wporg-groups-event-modal-root' );
		if ( ! root ) {
			return;
		}
		render( h( App, {} ), root );
	}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', mount );
} else {
	mount();
}
