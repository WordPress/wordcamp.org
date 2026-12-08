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

/**
 * @param {Object}      props
 * @param {Object|null} props.value        The resources, or null on a date of a series that hasn't ended.
 * @param {Function}    props.onChange     Receives the updated resources.
 * @param {string}      props.classPrefix  BEM block prefix of the host surface.
 * @param {boolean}     props.isSeriesDate Whether they're for one date of a series.
 */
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

	const legend = h( 'legend', { className: `${ classPrefix }__resources-legend` }, __( 'After the event', 'wordcamporg' ) );

	if ( ! value ) {
		return h(
			'fieldset',
			{ className: `${ classPrefix }__field ${ classPrefix }__resources` },
			legend,
			h(
				'p',
				{ className: `${ classPrefix }__resources-help` },
				__( 'Photos, a recording, slides and a recap can be added to a date once it has ended. Open that date\'s page and edit the event from there.', 'wordcamporg' )
			)
		);
	}

	return h(
		'fieldset',
		{ className: `${ classPrefix }__field ${ classPrefix }__resources` },
		legend,
		h(
			'p',
			{ className: `${ classPrefix }__resources-help` },
			isSeriesDate
				? __( 'Optional. Only for the date you opened: each date of a repeating event has its own, shown on its page.', 'wordcamporg' )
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
