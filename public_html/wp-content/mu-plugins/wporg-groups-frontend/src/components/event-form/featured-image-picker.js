/**
 * Image picker shared by the event modal (featured image) and the
 * group-settings Design tab (logo).
 *
 * @package WordCamp\Groups\Frontend
 */

/**
 * WordPress dependencies.
 */
import { createInterpolateElement, createElement as h } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies.
 */
import { getFeaturedImageHelp, getUploadSpaceNotice } from './featured-image-help';

/**
 * Featured image picker — opens the standard `wp.media` library frame
 * so the organizer can either upload a new image or pick an existing
 * one from the site's media library. The selected attachment id is
 * lifted up to the parent via `onChange` and the thumbnail URL is
 * displayed inline as a preview.
 *
 * The wording is the featured image's unless the caller passes its own.
 * Replace and Remove keep their short text on screen, and say which image
 * they act on to screen readers, since one form can hold several pickers.
 * Pickers that share a `classPrefix`, like one per sponsor, each pass their
 * own `idPrefix` so the help text ids stay unique.
 */
export default function FeaturedImagePicker( {
	imageId,
	imageUrl,
	onChange,
	classPrefix,
	idPrefix = classPrefix,
	label = __( 'Featured image', 'wordcamporg' ),
	frameTitle = __( 'Select a featured image', 'wordcamporg' ),
	chooseLabel = __( 'Choose featured image', 'wordcamporg' ),
	replaceLabel = __( 'Replace featured image', 'wordcamporg' ),
	removeLabel = __( 'Remove featured image', 'wordcamporg' ),
	help = getFeaturedImageHelp( window.wporgGroupsEventModal?.maxUploadSize || '' ),
	disabled = false,
} ) {
	const openMediaFrame = () => {
		if ( ! window.wp || ! window.wp.media ) {
			return;
		}
		const frame = window.wp.media( {
			title: frameTitle,
			button: { text: __( 'Use this image', 'wordcamporg' ) },
			library: { type: 'image' },
			multiple: false,
		} );
		frame.on( 'select', () => {
			const attachment = frame.state().get( 'selection' ).first().toJSON();
			const url = attachment.sizes && attachment.sizes.medium
				? attachment.sizes.medium.url
				: attachment.url;
			onChange( attachment.id, url );
		} );
		frame.open();
	};

	const handleRemove = () => {
		onChange( 0, '' );
	};

	const helpId = `${ idPrefix }__featured-help`;
	const spaceId = `${ idPrefix }__featured-space`;
	const uploadSpace = window.wporgGroupsEventModal?.uploadSpace;
	const spaceNotice = getUploadSpaceNotice( uploadSpace );
	const describedBy = spaceNotice ? `${ helpId } ${ spaceId }` : helpId;

	return h(
		'div',
		{ className: `${ classPrefix }__field` },
		h(
			'label',
			{ className: 'components-base-control__label' },
			label
		),
		h(
			'div',
			{ className: `${ classPrefix }__featured` },
			imageId && imageUrl
				? h(
					'div',
					{ className: `${ classPrefix }__featured-preview` },
					h( 'img', { src: imageUrl, alt: '' } ),
					h(
						'div',
						{ className: `${ classPrefix }__featured-actions` },
						h(
							Button,
							{ variant: 'secondary', isSmall: true, onClick: openMediaFrame, 'aria-label': replaceLabel },
							__( 'Replace', 'wordcamporg' )
						),
						h(
							Button,
							{
								variant: 'tertiary',
								isSmall: true,
								isDestructive: true,
								onClick: handleRemove,
								'aria-label': removeLabel,
							},
							__( 'Remove', 'wordcamporg' )
						)
					)
				)
				: h(
					Button,
					{ variant: 'secondary', onClick: openMediaFrame, disabled, 'aria-describedby': describedBy },
					chooseLabel
				),
			h(
				'p',
				{ id: helpId, className: `${ classPrefix }__featured-help` },
				help
			),
			spaceNotice &&
				h(
					'p',
					{ id: spaceId, className: `${ classPrefix }__featured-space` },
					createInterpolateElement( spaceNotice, {
						a: h( 'a', { href: uploadSpace.moreSpaceUrl, target: '_blank', rel: 'noreferrer' } ),
					} )
				)
		)
	);
}
