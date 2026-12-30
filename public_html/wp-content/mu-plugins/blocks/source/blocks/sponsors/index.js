/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import Edit from './edit.js';
import metadata from './block.json';

export const NAME = metadata.name;
export const LABEL = __( 'Sponsors', 'wordcamporg' );
export const ICON = 'heart';

export const SETTINGS = {
	...metadata,
	title: __( 'Sponsors', 'wordcamporg' ),
	description: __(
		"We wouldn't have WordCamp without their support.",
		'wordcamporg'
	),
	icon: ICON,
	edit: Edit,
	save: () => null,
};
