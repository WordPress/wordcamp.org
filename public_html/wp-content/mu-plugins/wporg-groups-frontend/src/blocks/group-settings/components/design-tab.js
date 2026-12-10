/**
 * Group Settings — Design tab.
 *
 * The group's logo, cover image and site icon, how it writes its event dates
 * and times, and a link to the Full Site Editor for everything else.
 *
 * @package WordCamp\Groups\Frontend
 */

import { createElement as h, useState, useEffect } from '@wordpress/element';
import { Button, RadioControl, Notice, Spinner } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

import FeaturedImagePicker from '../../../components/event-form/featured-image-picker';

/**
 * The "leave it alone" choice, offered first in both lists.
 *
 * An empty value means the templates and GatherPress keep their own formats,
 * which is what every group gets until someone chooses otherwise. Offering it
 * as a real option is what makes the choice reversible.
 */
const THEME_DEFAULT = '';

const NO_IMAGE = { id: 0, url: '' };

/**
 * Each image field, keyed the way the REST payload returns it, with the
 * parameter that saves it.
 */
const IMAGE_PARAMS = {
	logo: 'site_logo',
	cover: 'cover_image',
	icon: 'site_icon',
};

/**
 * Turn the REST choices into RadioControl options.
 *
 * The example is the label: the point of this setting is that an organizer
 * recognizes "Tuesday, September 29" rather than reading `l, F j`.
 *
 * @param {Array}  choices     Choices from the REST payload.
 * @param {string} defaultText Label for the leave-it-alone option.
 * @return {Array} RadioControl options.
 */
function toOptions( choices, defaultText ) {
	return [ { label: defaultText, value: THEME_DEFAULT } ].concat(
		( choices || [] ).map( ( choice ) => ( {
			label: choice.example,
			value: choice.format,
		} ) )
	);
}

export default function DesignTab() {
	const editorUrl = window.wporgGroupsEventModal?.siteEditorUrl || '/wp-admin/site-editor.php';

	const [ loading, setLoading ] = useState( true );
	const [ loadFailed, setLoadFailed ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ notice, setNotice ] = useState( '' );
	const [ noticeType, setNoticeType ] = useState( 'success' );
	const [ dateChoices, setDateChoices ] = useState( [] );
	const [ timeChoices, setTimeChoices ] = useState( [] );
	// `cover` is null when the site has no Home page to hold one.
	const [ images, setImages ] = useState( {
		logo: NO_IMAGE,
		cover: null,
		icon: NO_IMAGE,
	} );
	// Only a changed image is sent, so saving a date format can't undo an
	// image someone else has set since this tab was opened.
	const [ dirtyImages, setDirtyImages ] = useState( [] );
	const [ form, setForm ] = useState( {
		dateFormat: THEME_DEFAULT,
		timeFormat: THEME_DEFAULT,
	} );

	useEffect( () => {
		apiFetch( { path: '/wporg-groups/v1/group-info' } )
			.then( ( data ) => {
				setDateChoices( data.dateChoices || [] );
				setTimeChoices( data.timeChoices || [] );
				setImages( {
					logo: data.logo || NO_IMAGE,
					cover: data.cover || null,
					icon: data.icon || NO_IMAGE,
				} );
				setForm( {
					dateFormat: data.dateFormat || THEME_DEFAULT,
					timeFormat: data.timeFormat || THEME_DEFAULT,
				} );
				setLoading( false );
			} )
			.catch( ( err ) => {
				// Prevent a failed read from being saved back as "no choice".
				setLoadFailed( true );
				setNoticeType( 'error' );
				setNotice(
					err.message || __( 'Could not load group settings.', 'wordcamporg' )
				);
				setLoading( false );
			} );
	}, [] );

	const handleSave = async () => {
		setSaving( true );
		setNotice( '' );
		try {
			await apiFetch( {
				path: '/wporg-groups/v1/group-info',
				method: 'POST',
				data: {
					date_format: form.dateFormat,
					time_format: form.timeFormat,
					...Object.fromEntries(
						dirtyImages.map( ( key ) => [ IMAGE_PARAMS[ key ], images[ key ].id ] )
					),
				},
			} );
			setDirtyImages( [] );
			setNoticeType( 'success' );
			setNotice( __( 'Settings saved.', 'wordcamporg' ) );
		} catch ( err ) {
			setNoticeType( 'error' );
			setNotice( err.message || __( 'Could not save settings.', 'wordcamporg' ) );
		} finally {
			setSaving( false );
		}
	};

	/**
	 * The picker's change handler for one image field.
	 *
	 * @param {string} key Key in IMAGE_PARAMS.
	 * @return {Function} Handler taking the new attachment ID and URL.
	 */
	const changeImage = ( key ) => ( id, url ) => {
		setImages( ( current ) => ( { ...current, [ key ]: { id, url } } ) );
		setDirtyImages( ( current ) => ( current.includes( key ) ? current : [ ...current, key ] ) );
	};

	if ( loading ) {
		return h( 'div', { className: 'wporg-settings-tab__loading' }, h( Spinner ) );
	}

	return h(
		'div',
		{ className: 'wporg-settings-tab' },
		notice &&
			h(
				Notice,
				{
					status: noticeType,
					isDismissible: true,
					onDismiss: () => setNotice( '' ),
				},
				notice
			),

		h( FeaturedImagePicker, {
			imageId: images.logo.id,
			imageUrl: images.logo.url,
			onChange: changeImage( 'logo' ),
			classPrefix: 'wporg-settings-logo',
			label: __( 'Group logo', 'wordcamporg' ),
			frameTitle: __( 'Select a logo', 'wordcamporg' ),
			chooseLabel: __( 'Choose logo', 'wordcamporg' ),
			help: __(
				'Shown next to your group’s name on the home page. Leave it empty to show only the name.',
				'wordcamporg'
			),
			disabled: loadFailed,
		} ),

		images.cover &&
			h( FeaturedImagePicker, {
				imageId: images.cover.id,
				imageUrl: images.cover.url,
				onChange: changeImage( 'cover' ),
				classPrefix: 'wporg-settings-cover',
				label: __( 'Cover image', 'wordcamporg' ),
				frameTitle: __( 'Select a cover image', 'wordcamporg' ),
				chooseLabel: __( 'Choose cover image', 'wordcamporg' ),
				help: __(
					'Shown beside your group’s name at the top of the home page, cropped to 16:9. It’s also the Home page’s featured image. Leave it empty and the name takes the full width.',
					'wordcamporg'
				),
				disabled: loadFailed,
			} ),

		h( FeaturedImagePicker, {
			imageId: images.icon.id,
			imageUrl: images.icon.url,
			onChange: changeImage( 'icon' ),
			classPrefix: 'wporg-settings-icon',
			label: __( 'Site icon', 'wordcamporg' ),
			frameTitle: __( 'Select a site icon', 'wordcamporg' ),
			chooseLabel: __( 'Choose site icon', 'wordcamporg' ),
			help: __(
				'Shown in browser tabs and when someone adds your group’s site to their phone’s home screen. Use a square image, at least 512 × 512 pixels.',
				'wordcamporg'
			),
			disabled: loadFailed,
		} ),

		h( 'h3', { className: 'wporg-settings-tab__section-title' },
			__( 'Date and time format', 'wordcamporg' )
		),
		h( 'p', {},
			__(
				'How dates and times are written on your event pages, in the events list, and in the emails your members receive.',
				'wordcamporg'
			)
		),

		h( RadioControl, {
			label: __( 'Date format', 'wordcamporg' ),
			selected: form.dateFormat,
			options: toOptions(
				dateChoices,
				__( 'Use this site’s design default', 'wordcamporg' )
			),
			onChange: ( value ) => setForm( { ...form, dateFormat: value } ),
		} ),

		h( RadioControl, {
			label: __( 'Time format', 'wordcamporg' ),
			selected: form.timeFormat,
			options: toOptions(
				timeChoices,
				__( 'Use this site’s design default', 'wordcamporg' )
			),
			onChange: ( value ) => setForm( { ...form, timeFormat: value } ),
		} ),

		h(
			'div',
			{ className: 'wporg-settings-tab__actions' },
			h(
				Button,
				{
					variant: 'primary',
					onClick: handleSave,
					isBusy: saving,
					disabled: saving || loadFailed,
				},
				__( 'Save', 'wordcamporg' )
			)
		),

		h( 'h3', { className: 'wporg-settings-tab__section-title' },
			__( 'Everything else', 'wordcamporg' )
		),
		h( 'p', {},
			__( 'Use the WordPress Site Editor to customize your group site — change colors, fonts, page layouts, and more.', 'wordcamporg' )
		),
		h(
			Button,
			{
				variant: 'secondary',
				href: editorUrl,
				target: '_self',
			},
			__( 'Open Site Editor', 'wordcamporg' )
		)
	);
}
