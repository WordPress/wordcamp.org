/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import './edit.scss';
import Edit from './edit.js';
import metadata from './block.json';

export const NAME = metadata.name;
export const LABEL = __( 'Speakers', 'wordcamporg' );
export const ICON = 'megaphone';

export const SETTINGS = {
	...metadata,
	title: __( 'Speakers', 'wordcamporg' ),
	description: __( 'Add a list of speakers.', 'wordcamporg' ),
	icon: ICON,
	edit: Edit,
	save: () => null,
};
