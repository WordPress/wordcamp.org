/**
 * Modal for checking attendees in at an event, including walk-ins (#2130).
 *
 * Each toggle saves straight away, updating the list first and rolling the
 * row back if the save fails, since this is used at the door with people
 * waiting. Walk-ins are added by their WordPress.org username, and those
 * without an account are only counted (#2138). "Check in everyone" ticks
 * every attending RSVP at once, so at a big event the organizer only
 * unticks the few who didn't come (#2468).
 *
 * @package WordCamp\Groups\Frontend
 */

import apiFetch from '@wordpress/api-fetch';
import { Button, CheckboxControl, Modal, Notice, Spinner, TextControl } from '@wordpress/components';
import { createElement as h, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies.
 */
import {
	checkInPath,
	countLeftToCheckIn,
	filterAttendees,
	stepWalkInCount,
	withCheckIn,
} from './check-in-helpers';

/**
 * The note under an attendee's name: why they're set apart, if they are.
 *
 * A no-show marked in wp-admin is skipped by "Check in everyone", so it says
 * so. Ticking the row by hand clears the mark, as GatherPress keeps one
 * state per RSVP.
 *
 * @param {Object} attendee Attendee row.
 * @return {string|undefined} The note, or nothing.
 */
function attendeeNote( attendee ) {
	if ( 'waiting_list' === attendee.status ) {
		return __( 'Waiting list', 'wordcamporg' );
	}

	if ( attendee.noShow && ! attendee.checkedIn ) {
		return __( 'No-show', 'wordcamporg' );
	}

	return undefined;
}

/**
 * The checkbox label for an attendee, with their guest count when they have one.
 *
 * @param {Object} attendee Attendee row from the API.
 * @return {string} Label text.
 */
function attendeeLabel( attendee ) {
	const name   = attendee.login ? `${ attendee.name } (@${ attendee.login })` : attendee.name;
	const guests = Number( attendee.guests ) || 0;

	if ( guests < 1 ) {
		return name;
	}

	return sprintf(
		/* translators: 1: attendee name, 2: guest count label. */
		'%1$s (%2$s)',
		name,
		sprintf( _n( '+%s guest', '+%s guests', guests, 'wordcamporg' ), guests )
	);
}

export default function CheckInModal( { eventId, recurrenceId, onClose } ) {
	const [ list, setList ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ notice, setNotice ] = useState( null );
	const [ filter, setFilter ] = useState( '' );
	const [ pending, setPending ] = useState( [] );
	const [ walkIn, setWalkIn ] = useState( '' );
	const [ addingWalkIn, setAddingWalkIn ] = useState( false );
	const [ savingWalkIns, setSavingWalkIns ] = useState( false );
	const [ checkingInEveryone, setCheckingInEveryone ] = useState( false );

	// The latest list, for rolling a failed toggle back against whatever
	// other toggles have landed since it started.
	const listRef = useRef( null );
	listRef.current = list;

	// Toggles in flight. A response only reflects the toggles saved before it,
	// so while others are still pending the optimistic list is the newer one,
	// and the server's list is only taken once the last of them lands.
	const inFlight = useRef( 0 );

	useEffect( () => {
		apiFetch( { path: checkInPath( eventId, '', recurrenceId ) } )
			.then( setList )
			.catch( ( error ) => {
				setLoadError( error?.message || __( 'The attendee list could not be loaded.', 'wordcamporg' ) );
			} );
	}, [ eventId, recurrenceId ] );

	const toggle = ( attendee, checkedIn ) => {
		setNotice( null );
		setList( ( current ) => withCheckIn( current, attendee.commentId, checkedIn ) );
		setPending( ( current ) => [ ...current, attendee.commentId ] );
		inFlight.current++;

		apiFetch( {
			path: checkInPath( eventId, `/${ attendee.commentId }`, recurrenceId ),
			method: 'POST',
			data: { checked_in: checkedIn },
		} )
			.then( ( response ) => {
				if ( 1 === inFlight.current ) {
					setList( response );
				}
			} )
			.catch( ( error ) => {
				setList( withCheckIn( listRef.current, attendee.commentId, ! checkedIn ) );
				setNotice( {
					status: 'error',
					message: sprintf(
						/* translators: 1: attendee name, 2: error message. */
						__( 'Could not update %1$s: %2$s', 'wordcamporg' ),
						attendee.name,
						error?.message || __( 'Please try again.', 'wordcamporg' )
					),
				} );
			} )
			.finally( () => {
				inFlight.current--;
				setPending( ( current ) => current.filter( ( id ) => id !== attendee.commentId ) );
			} );
	};

	// Not optimistic, unlike a single toggle: it waits for the server's list,
	// and the rows can't be changed meanwhile, so no toggle can cross it.
	const checkInEveryone = () => {
		setNotice( null );
		setCheckingInEveryone( true );

		apiFetch( {
			path: checkInPath( eventId, '/all', recurrenceId ),
			method: 'POST',
		} )
			.then( ( response ) => {
				// Counted by the server, so check-ins made elsewhere
				// meanwhile aren't counted as this click's.
				const added = response.checkedInNow;

				setList( response );
				setNotice( {
					status: 'success',
					message: sprintf(
						/* translators: %d: number of people checked in. */
						_n(
							'Checked in %d person. Untick anyone who didn’t come.',
							'Checked in %d people. Untick anyone who didn’t come.',
							added,
							'wordcamporg'
						),
						added
					),
				} );
			} )
			.catch( ( error ) => {
				setNotice( {
					status: 'error',
					message: error?.message || __( 'Could not check everyone in. Please try again.', 'wordcamporg' ),
				} );
			} )
			.finally( () => setCheckingInEveryone( false ) );
	};

	const addWalkIn = ( event ) => {
		event.preventDefault();
		setNotice( null );
		setAddingWalkIn( true );

		apiFetch( {
			path: checkInPath( eventId, '', recurrenceId, 'walk-in' ),
			method: 'POST',
			data: { login: walkIn.trim() },
		} )
			.then( ( response ) => {
				setList( response );
				setWalkIn( '' );
				setNotice( { status: 'success', message: response.message } );
			} )
			.catch( ( error ) => {
				setNotice( {
					status: 'error',
					message: error?.message || __( 'The walk-in could not be added.', 'wordcamporg' ),
				} );
			} )
			.finally( () => setAddingWalkIn( false ) );
	};

	// Sends the new total rather than the step, so a retried request can't
	// count the same people twice.
	const changeWalkIns = ( step ) => {
		const count = stepWalkInCount( list.walkInsWithoutAccount, step );

		setNotice( null );
		setSavingWalkIns( true );

		apiFetch( {
			path: checkInPath( eventId, '', recurrenceId, 'walk-in-count' ),
			method: 'POST',
			data: { count },
		} )
			.then( setList )
			.catch( ( error ) => {
				setNotice( {
					status: 'error',
					message: error?.message || __( 'The walk-in count could not be saved.', 'wordcamporg' ),
				} );
			} )
			.finally( () => setSavingWalkIns( false ) );
	};

	const renderWalkInCount = () => {
		const count = list.walkInsWithoutAccount || 0;

		return h(
			'div',
			{
				className: 'wporg-groups-check-in-modal__walk-in-count',
				role: 'group',
				'aria-labelledby': 'wporg-groups-check-in-walk-in-count-label',
			},
			h(
				'div',
				{ className: 'wporg-groups-check-in-modal__walk-in-count-text' },
				h(
					'span',
					{
						id: 'wporg-groups-check-in-walk-in-count-label',
						className: 'wporg-groups-check-in-modal__walk-in-count-label',
					},
					__( 'Walk-ins without an account', 'wordcamporg' )
				),
				h(
					'span',
					{ className: 'wporg-groups-check-in-modal__walk-in-count-help' },
					__( 'Only the number is kept, no names.', 'wordcamporg' )
				)
			),
			h(
				'div',
				{ className: 'wporg-groups-check-in-modal__stepper' },
				h(
					Button,
					{
						variant: 'secondary',
						label: __( 'One fewer walk-in', 'wordcamporg' ),
						onClick: () => changeWalkIns( -1 ),
						// Stay focusable while saving, so a keyboard user pressing
						// again isn't dropped back to the page.
						disabled: savingWalkIns || 0 === count,
						accessibleWhenDisabled: true,
						__next40pxDefaultSize: true,
					},
					'\u2212'
				),
				h( 'span', { className: 'wporg-groups-check-in-modal__stepper-value' }, count ),
				h(
					Button,
					{
						variant: 'secondary',
						label: __( 'One more walk-in', 'wordcamporg' ),
						onClick: () => changeWalkIns( 1 ),
						disabled: savingWalkIns,
						accessibleWhenDisabled: true,
						isBusy: savingWalkIns,
						__next40pxDefaultSize: true,
					},
					'+'
				)
			)
		);
	};

	const renderList = () => {
		if ( loadError ) {
			return h( Notice, { status: 'error', isDismissible: false }, loadError );
		}

		if ( ! list ) {
			return h(
				'p',
				{ className: 'wporg-groups-check-in-modal__loading' },
				h( Spinner ),
				__( 'Loading attendees…', 'wordcamporg' )
			);
		}

		if ( ! list.attendees.length ) {
			return h( 'p', {}, __( 'Nobody has signed up yet. Add walk-ins above.', 'wordcamporg' ) );
		}

		const visible = filterAttendees( list.attendees, filter );
		const leftToCheckIn = countLeftToCheckIn( list.attendees );

		return h(
			'div',
			{ className: 'wporg-groups-check-in-modal__list' },
			( leftToCheckIn > 0 || checkingInEveryone ) &&
				h(
					'div',
					{ className: 'wporg-groups-check-in-modal__everyone' },
					h(
						Button,
						{
							variant: 'secondary',
							onClick: checkInEveryone,
							// Wait for single toggles to land first, so the
							// server's list can't overwrite one still saving.
							disabled: checkingInEveryone || pending.length > 0,
							accessibleWhenDisabled: true,
							isBusy: checkingInEveryone,
							'aria-describedby': 'wporg-groups-check-in-everyone-help',
							__next40pxDefaultSize: true,
						},
						__( 'Check in everyone', 'wordcamporg' )
					),
					h(
						'span',
						{
							id: 'wporg-groups-check-in-everyone-help',
							className: 'wporg-groups-check-in-modal__everyone-help',
						},
						__( 'Everyone who RSVP’d yes. Then untick anyone who didn’t come.', 'wordcamporg' )
					)
				),
			h( TextControl, {
				label: __( 'Find an attendee', 'wordcamporg' ),
				type: 'search',
				value: filter,
				onChange: setFilter,
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} ),
			visible.length
				? h(
						'ul',
						{ className: 'wporg-groups-check-in-modal__attendees' },
						visible.map( ( attendee ) =>
							h(
								'li',
								{ key: attendee.commentId, className: 'wporg-groups-check-in-modal__attendee' },
								attendee.photo &&
									h( 'img', {
										src: attendee.photo,
										alt: '',
										width: 32,
										height: 32,
										className: 'wporg-groups-check-in-modal__avatar',
									} ),
								h( CheckboxControl, {
									label: attendeeLabel( attendee ),
									help: attendeeNote( attendee ),
									checked: attendee.checkedIn,
									disabled: checkingInEveryone || pending.includes( attendee.commentId ),
									onChange: ( checked ) => toggle( attendee, checked ),
									__nextHasNoMarginBottom: true,
								} )
							)
						)
				  )
				: h( 'p', {}, __( 'No attendees match.', 'wordcamporg' ) )
		);
	};

	return h(
		Modal,
		{
			title: __( 'Check in attendees', 'wordcamporg' ),
			onRequestClose: onClose,
			className: 'wporg-groups-modal-accent wporg-groups-check-in-modal',
		},
		h(
			'div',
			{ className: 'wporg-groups-check-in-modal__body' },
			list &&
				h(
					'p',
					{ className: 'wporg-groups-check-in-modal__count', role: 'status', 'aria-live': 'polite' },
					list.walkInsWithoutAccount
						? sprintf(
								/* translators: 1: checked in, 2: attendees, 3: walk-ins without an account. */
								_n(
									'%1$d of %2$d checked in, plus %3$d walk-in without an account',
									'%1$d of %2$d checked in, plus %3$d walk-ins without an account',
									list.walkInsWithoutAccount,
									'wordcamporg'
								),
								list.checkedInCount,
								list.attendees.length,
								list.walkInsWithoutAccount
						  )
						: sprintf(
								/* translators: 1: number checked in, 2: number of attendees. */
								__( '%1$d of %2$d checked in', 'wordcamporg' ),
								list.checkedInCount,
								list.attendees.length
						  )
				),
			notice && h( Notice, { status: notice.status, isDismissible: false }, notice.message ),
			h(
				'form',
				{ onSubmit: addWalkIn, className: 'wporg-groups-check-in-modal__walk-in' },
				h( TextControl, {
					label: __( 'Add a walk-in', 'wordcamporg' ),
					help: __( 'Their WordPress.org username.', 'wordcamporg' ),
					value: walkIn,
					onChange: setWalkIn,
					autoComplete: 'off',
					__nextHasNoMarginBottom: true,
					__next40pxDefaultSize: true,
				} ),
				h(
					Button,
					{
						variant: 'secondary',
						type: 'submit',
						isBusy: addingWalkIn,
						disabled: addingWalkIn || ! walkIn.trim(),
						__next40pxDefaultSize: true,
					},
					__( 'Check in', 'wordcamporg' )
				)
			),
			list && renderWalkInCount(),
			renderList(),
			h(
				'div',
				{ className: 'wporg-groups-check-in-modal__actions' },
				h( Button, { variant: 'primary', onClick: onClose }, __( 'Done', 'wordcamporg' ) )
			)
		)
	);
}
