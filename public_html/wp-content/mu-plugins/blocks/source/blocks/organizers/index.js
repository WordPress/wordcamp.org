/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import Edit from './edit';
import metadata from './block.json';

export const NAME = metadata.name;
export const LABEL = __( 'Organizers', 'wordcamporg' );
export const ICON = 'groups';

export const SETTINGS = {
	...metadata,
	title: __( 'Organizers', 'wordcamporg' ),
	description: __( 'Add a list of organizers.', 'wordcamporg' ),
	icon: ICON,
	edit: Edit,
	save: () => null,
};
