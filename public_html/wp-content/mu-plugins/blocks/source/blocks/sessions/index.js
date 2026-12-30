/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import './edit.scss';
import Edit from './edit';
import metadata from './block.json';

export const NAME = metadata.name;
export const LABEL = __( 'Sessions', 'wordcamporg' );
export const ICON = 'list-view';

export const SETTINGS = {
	...metadata,
	title: __( 'Sessions', 'wordcamporg' ),
	description: __( 'Add a list of sessions.', 'wordcamporg' ),
	icon: ICON,
	edit: Edit,
	save: () => null,
};
