/**
 * Photos, recording and slides links and a recap for after the event
 * (#2502), shared by the event modal and the group-settings Events tab.
 *
 * @package WordCamp\Groups\Frontend
 */

/**
 * WordPress dependencies.
 */
import { createElement as h } from '@wordpress/element';
import { TextControl, TextareaControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies.
 */
import { MAX_RECAP_LENGTH, normalizeResources } from './resources';

export default function ResourcesField( { value, onChange, classPrefix, isSeriesDate = false } ) {
	const resources = normalizeResources( value );
	const update = ( key ) => ( next ) => onChange( { ...resources, [ key ]: next } );

	const link = ( key, label ) =>
		h( TextControl, {
			label,
			type: 'url',
			value: resources[ key ],
			onChange: update( key ),
			placeholder: 'https://',
			__nextHasNoMarginBottom: true,
		} );

	return h(
		'fieldset',
		{ className: `${ classPrefix }__field ${ classPrefix }__resources` },
		h( 'legend', { className: `${ classPrefix }__resources-legend` }, __( 'After the event', 'wordcamporg' ) ),
		h(
			'p',
			{ className: `${ classPrefix }__resources-help` },
			isSeriesDate
				? __( 'Optional. Only for the date you opened: each date of a repeating event has its own, shown on its page once it has ended.', 'wordcamporg' )
				: __( 'Optional. Shown on the event page in a "From this event" section once the event has ended.', 'wordcamporg' )
		),
		link( 'album', __( 'Photo album link', 'wordcamporg' ) ),
		link( 'recording', __( 'Recording link (WordPress.tv, YouTube…)', 'wordcamporg' ) ),
		link( 'slides', __( 'Slides link', 'wordcamporg' ) ),
		h( TextareaControl, {
			label: __( 'Recap', 'wordcamporg' ),
			help: __( 'A few lines on how it went: what was covered, how many came, what is next.', 'wordcamporg' ),
			value: resources.recap,
			onChange: update( 'recap' ),
			rows: 4,
			maxLength: MAX_RECAP_LENGTH,
			__nextHasNoMarginBottom: true,
		} )
	);
}
