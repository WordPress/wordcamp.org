/**
 * The "How to find us" note under the venue (#2505), shared by the event
 * modal and the group-settings Events tab.
 *
 * @package WordCamp\Groups\Frontend
 */

/**
 * WordPress dependencies.
 */
import { createElement as h } from '@wordpress/element';
import { TextareaControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Matches `Event_Directions\MAX_LENGTH`, which the server enforces anyway.
 */
export const MAX_LENGTH = 500;

export default function DirectionsField( { value, onChange, classPrefix } ) {
	return h(
		'div',
		{ className: `${ classPrefix }__field` },
		h( TextareaControl, {
			label: __( 'How to find us', 'wordcamporg' ),
			help: __(
				'Optional. Which gate, building, floor or room, where to park, or who to call at the door. Shown under the venue and in attendee emails.',
				'wordcamporg'
			),
			value: value || '',
			onChange: onChange,
			rows: 3,
			maxLength: MAX_LENGTH,
			__nextHasNoMarginBottom: true,
		} )
	);
}
