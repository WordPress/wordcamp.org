/**
 * Group Settings — Design tab.
 *
 * The group's logo, cover image and site icon, how it writes its event dates
 * and times, and a link to the Full Site Editor for everything else.
 *
 * @package WordCamp\Groups\Frontend
 */

import { createElement as h, useState, useEffect, useRef } from '@wordpress/element';
import { Button, RadioControl, Notice, Spinner } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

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
 * The image field each of the route's image errors is about.
 */
const IMAGE_ERRORS = {
	wporg_groups_invalid_site_logo: 'logo',
	wporg_groups_invalid_cover_image: 'cover',
	wporg_groups_invalid_site_icon: 'icon',
};

const NO_IMAGES = { logo: NO_IMAGE, cover: NO_IMAGE, icon: NO_IMAGE };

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
	const [ images, setImages ] = useState( NO_IMAGES );
	// What the server has, to go back to when it refuses an image.
	const [ savedImages, setSavedImages ] = useState( NO_IMAGES );
	// Only a changed image is sent, so saving a date format can't undo an
	// image someone else has set since this tab was opened.
	const [ dirtyImages, setDirtyImages ] = useState( [] );
	// The images as they are now, for a save that finishes after more changes.
	const imagesRef = useRef( images );
	imagesRef.current = images;
	const [ form, setForm ] = useState( {
		dateFormat: THEME_DEFAULT,
		timeFormat: THEME_DEFAULT,
	} );

	useEffect( () => {
		apiFetch( { path: '/wporg-groups/v1/group-info' } )
			.then( ( data ) => {
				setDateChoices( data.dateChoices || [] );
				setTimeChoices( data.timeChoices || [] );
				const loaded = {
					logo: data.logo || NO_IMAGE,
					cover: data.cover || NO_IMAGE,
					icon: data.icon || NO_IMAGE,
				};
				setImages( loaded );
				setSavedImages( loaded );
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

	/**
	 * Stop treating these images as changed, unless they were changed again
	 * while the save was in flight.
	 *
	 * @param {Object} sent The images the save sent, by key.
	 */
	const settle = ( sent ) => {
		setDirtyImages( ( current ) =>
			current.filter(
				( key ) => ! sent[ key ] || imagesRef.current[ key ].id !== sent[ key ].id
			)
		);
	};

	const handleSave = async () => {
		// An image changed and then changed back, like a site icon chosen and
		// removed again, is left alone: sending it would still count as the
		// organizers' choice, and the Meetup import would then skip it.
		const sent = Object.fromEntries(
			dirtyImages
				.filter( ( key ) => images[ key ].id !== savedImages[ key ].id )
				.map( ( key ) => [ key, images[ key ] ] )
		);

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
						Object.entries( sent ).map( ( [ key, image ] ) => [ IMAGE_PARAMS[ key ], image.id ] )
					),
				},
			} );
			setSavedImages( ( current ) => ( { ...current, ...sent } ) );
			settle( sent );
			setNoticeType( 'success' );
			setNotice( __( 'Settings saved.', 'wordcamporg' ) );
		} catch ( err ) {
			const refused = IMAGE_ERRORS[ err.code ];

			setNoticeType( 'error' );

			// Put a refused image back the way it's saved, so the next save
			// doesn't send it again and fail the same way.
			// One chosen again while the save was in flight is kept for the next save.
			if ( refused && sent[ refused ] ) {
				if ( imagesRef.current[ refused ].id === sent[ refused ].id ) {
					setImages( ( current ) => ( { ...current, [ refused ]: savedImages[ refused ] } ) );
					setDirtyImages( ( current ) => current.filter( ( key ) => key !== refused ) );
					setNotice(
						sprintf(
							/* translators: %s: Why the image was refused. */
							__( '%s The image was put back as it was. Save again to keep your other changes.', 'wordcamporg' ),
							err.message
						)
					);
				} else {
					setNotice(
						sprintf(
							/* translators: %s: Why the image was refused. */
							__( '%s The image you chose since then is kept. Save again to try it.', 'wordcamporg' ),
							err.message
						)
					);
				}
			} else {
				setNotice( err.message || __( 'Could not save settings.', 'wordcamporg' ) );
			}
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
			replaceLabel: __( 'Replace logo', 'wordcamporg' ),
			removeLabel: __( 'Remove logo', 'wordcamporg' ),
			help: __(
				'Shown next to your group’s name on the home page. Leave it empty to show only the name.',
				'wordcamporg'
			),
			disabled: loadFailed,
		} ),

		h( FeaturedImagePicker, {
			imageId: images.cover.id,
			imageUrl: images.cover.url,
			onChange: changeImage( 'cover' ),
			classPrefix: 'wporg-settings-cover',
			label: __( 'Cover image', 'wordcamporg' ),
			frameTitle: __( 'Select a cover image', 'wordcamporg' ),
			chooseLabel: __( 'Choose cover image', 'wordcamporg' ),
			replaceLabel: __( 'Replace cover image', 'wordcamporg' ),
			removeLabel: __( 'Remove cover image', 'wordcamporg' ),
			help: __(
				'Shown beside your group’s name at the top of the home page, cropped to 16:9. Leave it empty and the name takes the full width.',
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
			replaceLabel: __( 'Replace site icon', 'wordcamporg' ),
			removeLabel: __( 'Remove site icon', 'wordcamporg' ),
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
