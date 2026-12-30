/**
 * Modal for canceling an upcoming event, or restoring a canceled one (#2471).
 *
 * Canceling emails everyone attending or on the waiting list, with the
 * organizer's optional note. The page reloads afterwards, so the RSVP block
 * and the organizer tools show the event's new state.
 *
 * @package WordCamp\Groups\Frontend
 */

import apiFetch from '@wordpress/api-fetch';
import { Button, Modal, Notice, TextareaControl } from '@wordpress/components';
import { createElement as h, useState } from '@wordpress/element';
import { __, _x } from '@wordpress/i18n';

export default function CancelEventModal( { eventId, restore, onClose, onDone } ) {
	const [ message, setMessage ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );

	const onSubmit = ( event ) => {
		event.preventDefault();
		setSaving( true );
		setError( '' );

		apiFetch( {
			path: `/wporg-groups/v1/event/${ eventId }/status`,
			method: 'POST',
			data: restore ? { status: 'scheduled' } : { status: 'canceled', message },
		} )
			.then( ( response ) => {
				if ( ! response?.success ) {
					throw new Error();
				}

				onDone();
			} )
			.catch( ( requestError ) => {
				setSaving( false );
				setError(
					requestError?.message ||
						__( 'The event could not be updated. Please try again.', 'wordcamporg' )
				);
			} );
	};

	return h(
		Modal,
		{
			title: restore ? __( 'Restore this event', 'wordcamporg' ) : __( 'Cancel this event', 'wordcamporg' ),
			onRequestClose: onClose,
			className: 'wporg-groups-modal-accent wporg-groups-cancel-modal',
			shouldCloseOnClickOutside: false,
		},
		h(
			'form',
			{ onSubmit, className: 'wporg-groups-message-modal__form' },
			error && h( Notice, { status: 'error', isDismissible: false }, error ),
			h(
				'p',
				{},
				restore
					? __(
							'The event will take RSVPs again. Nobody is emailed, so let attendees know with “Message attendees” if you need to.',
							'wordcamporg'
					  )
					: __(
							'The event will show as canceled and stop taking RSVPs. Everyone attending or on the waiting list will get an email.',
							'wordcamporg'
					  )
			),
			! restore &&
				h( TextareaControl, {
					label: __( 'Message to attendees (optional)', 'wordcamporg' ),
					help: __(
						'Added to the email, for example why it’s canceled or when you’ll meet next.',
						'wordcamporg'
					),
					value: message,
					onChange: setMessage,
					rows: 5,
					__nextHasNoMarginBottom: true,
				} ),
			h(
				'div',
				{ className: 'wporg-groups-message-modal__actions' },
				h(
					Button,
					{ variant: 'tertiary', onClick: onClose, disabled: saving },
					_x( 'Keep the event', 'close the cancel dialog without changes', 'wordcamporg' )
				),
				h(
					Button,
					{
						variant: 'primary',
						isDestructive: ! restore,
						type: 'submit',
						isBusy: saving,
						disabled: saving,
					},
					restore ? __( 'Restore event', 'wordcamporg' ) : __( 'Cancel event', 'wordcamporg' )
				)
			)
		)
	);
}
