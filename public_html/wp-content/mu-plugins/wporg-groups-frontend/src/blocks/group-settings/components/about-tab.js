/**
 * Group Settings — About tab.
 *
 * Group description, location, social links.
 *
 * @package WordCamp\Groups\Frontend
 */

import {
	createElement as h,
	useState,
	useEffect,
} from '@wordpress/element';
import {
	TextControl,
	RadioControl,
	SelectControl,
	Button,
	Notice,
	Spinner,
} from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

export default function AboutTab() {
	const [ loading, setLoading ] = useState( true );
	const [ loadFailed, setLoadFailed ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ notice, setNotice ] = useState( '' );
	const [ noticeType, setNoticeType ] = useState( 'success' );
	const [ countries, setCountries ] = useState( [] );
	const [ siteLanguages, setSiteLanguages ] = useState( [] );
	const [ form, setForm ] = useState( {
		blogname: '',
		blogdescription: '',
		siteLanguage: '',
		locationType: '',
		city: '',
		countryCode: '',
	} );
	// A stored code the country list no longer recognizes has no option to
	// select in the dropdown, so the field starts blank — which would make
	// the location look incomplete even though the user hasn't touched it.
	// Tracking whether they've actually edited the location lets save leave
	// it out of the request entirely when they haven't, so the backend's own
	// re-validation (which would reject that same stale code right back)
	// never runs, and unrelated fields like the group name can still be
	// saved. Only an explicit edit — including "Clear location" — should
	// submit a location change.
	const [ locationDirty, setLocationDirty ] = useState( false );
	const [ languageDirty, setLanguageDirty ] = useState( false );
	// The name and tagline are loaded decoded, and the route runs them through
	// `sanitize_text_field()`, which strips anything that looks like a tag. Sent
	// back unedited, `We <3 WordPress -> join us!` would lose `<3 WordPress ->`,
	// so they are only sent once the user edits them.
	const [ titleDirty, setTitleDirty ] = useState( false );
	const [ descriptionDirty, setDescriptionDirty ] = useState( false );

	useEffect( () => {
		apiFetch( { path: '/wporg-groups/v1/group-info' } )
			.then( ( data ) => {
				const location = data.location || {};
				const countryOptions = data.countries || [];
				const storedCountry = location.countryCode || '';
				const isKnownCountry = countryOptions.some( ( country ) => country.code === storedCountry );
				const languageOptions = data.siteLanguages || [];
				const storedLanguage = data.siteLanguage || '';
				const isKnownLanguage = languageOptions.some( ( lang ) => lang.code === storedLanguage );

				setForm( {
					blogname: data.title || '',
					blogdescription: data.description || '',
					siteLanguage: isKnownLanguage ? storedLanguage : '',
					locationType: location.type || '',
					city: location.city || '',
					countryCode: isKnownCountry ? storedCountry : '',
				} );
				setCountries( countryOptions );
				setSiteLanguages( languageOptions );
				setLoading( false );
			} )
			.catch( ( err ) => {
				// Prevent a failed read from being saved back as blank values.
				setLoadFailed( true );
				setNoticeType( 'error' );
				setNotice(
					err.message ||
						__( 'Could not load group settings.', 'wordcamporg' )
				);
				setLoading( false );
			} );
	}, [] );

	const meetsInPerson = [ 'physical', 'hybrid' ].includes( form.locationType );

	const handleSave = async () => {
		setSaving( true );
		setNotice( '' );
		try {
			const data = {};

			if ( titleDirty ) {
				data.title = form.blogname;
			}

			if ( descriptionDirty ) {
				data.description = form.blogdescription;
			}

			if ( languageDirty ) {
				data.site_language = form.siteLanguage;
			}

			if ( locationDirty ) {
				if ( 'online' === form.locationType ) {
					data.location = { type: 'online' };
				} else if ( meetsInPerson ) {
					data.location = {
						type: form.locationType,
						city: form.city,
						countryCode: form.countryCode,
					};
				} else {
					data.location = null;
				}
			}

			await apiFetch( {
				path: '/wporg-groups/v1/group-info',
				method: 'POST',
				data,
			} );
			setLanguageDirty( false );
			setTitleDirty( false );
			setDescriptionDirty( false );
			setNoticeType( 'success' );
			setNotice( __( 'Settings saved.', 'wordcamporg' ) );
		} catch ( err ) {
			setNoticeType( 'error' );
			setNotice( err.message || __( 'Could not save settings.', 'wordcamporg' ) );
		} finally {
			setSaving( false );
		}
	};

	const physicalLocationIsIncomplete =
		locationDirty &&
		meetsInPerson &&
		( '' === form.city.trim() || '' === form.countryCode );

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
		h( TextControl, {
			label: __( 'Group name', 'wordcamporg' ),
			value: form.blogname,
			onChange: ( v ) => {
				setTitleDirty( true );
				setForm( { ...form, blogname: v } );
			},
			disabled: loadFailed,
			__nextHasNoMarginBottom: true,
		} ),
		// blogdescription is sanitized as a single line.
		h( TextControl, {
			label: __( 'Description', 'wordcamporg' ),
			value: form.blogdescription,
			onChange: ( v ) => {
				setDescriptionDirty( true );
				setForm( { ...form, blogdescription: v } );
			},
			disabled: loadFailed,
			help: __( 'A short tagline for your group, used in the browser title and search results.', 'wordcamporg' ),
			__nextHasNoMarginBottom: true,
		} ),
		siteLanguages.length > 1 &&
			h( SelectControl, {
				label: __( 'Site language', 'wordcamporg' ),
				value: form.siteLanguage,
				options: siteLanguages.map( ( lang ) => ( {
					label: lang.name,
					value: lang.code,
				} ) ),
				onChange: ( v ) => {
					setLanguageDirty( true );
					setForm( { ...form, siteLanguage: v } );
				},
				disabled: loadFailed,
				help: __(
					'The default language visitors see on your group site. Logged-in members who chose a language in their WordPress.org profile still see their own.',
					'wordcamporg'
				),
				__nextHasNoMarginBottom: true,
			} ),
		h(
			'div',
			{ className: 'wporg-settings-tab__location' },
			h( 'h3', { className: 'wporg-settings-tab__section-title' }, __( 'Location', 'wordcamporg' ) ),
			h( RadioControl, {
				label: __( 'How does this group meet?', 'wordcamporg' ),
				help: __( 'This appears in the group header. Individual event venues and online access details are managed with each event.', 'wordcamporg' ),
				selected: form.locationType,
				disabled: loadFailed,
				options: [
					{ label: __( 'In person', 'wordcamporg' ), value: 'physical' },
					{ label: __( 'Online', 'wordcamporg' ), value: 'online' },
					{ label: __( 'In person and online', 'wordcamporg' ), value: 'hybrid' },
				],
				onChange: ( v ) => {
					setLocationDirty( true );
					setForm( { ...form, locationType: v } );
				},
			} ),
			meetsInPerson &&
				h(
					'div',
					{ className: 'wporg-settings-tab__location-fields' },
					h( TextControl, {
						label: __( 'City or area', 'wordcamporg' ),
						help: __( 'One city, several cities, or a region.', 'wordcamporg' ),
						value: form.city,
						onChange: ( v ) => {
							setLocationDirty( true );
							setForm( { ...form, city: v } );
						},
						disabled: loadFailed,
						required: true,
						__nextHasNoMarginBottom: true,
					} ),
					h( SelectControl, {
						label: __( 'Country', 'wordcamporg' ),
						value: form.countryCode,
						options: [
							{ label: __( 'Select a country', 'wordcamporg' ), value: '' },
						].concat(
							countries.map( ( country ) => ( {
								label: country.name,
								value: country.code,
							} ) )
						),
						onChange: ( v ) => {
							setLocationDirty( true );
							setForm( { ...form, countryCode: v } );
						},
						disabled: loadFailed,
						required: true,
						__nextHasNoMarginBottom: true,
					} )
				),
			'' === form.locationType &&
				h(
					'p',
					{ className: 'wporg-settings-tab__empty' },
					__( 'No location specified.', 'wordcamporg' )
				),
			'' !== form.locationType &&
				h(
					Button,
					{
						variant: 'link',
						isDestructive: true,
						disabled: loadFailed,
						onClick: () => {
							setLocationDirty( true );
							setForm( {
								...form,
								locationType: '',
								city: '',
								countryCode: '',
							} );
						},
					},
					__( 'Clear location', 'wordcamporg' )
				)
		),
		window.wporgGroupsEventModal?.contactAdminUrl &&
			h(
				'div',
				{},
				h( 'h3', { className: 'wporg-settings-tab__section-title' }, __( 'Contact', 'wordcamporg' ) ),
				h(
					'a',
					{ className: 'wporg-settings-tab__link', href: window.wporgGroupsEventModal.contactAdminUrl },
					__( 'Contact messages and settings', 'wordcamporg' )
				)
			),
		h(
			'div',
			{ className: 'wporg-settings-tab__actions' },
			h(
				Button,
				{
					variant: 'primary',
					onClick: handleSave,
					isBusy: saving,
					disabled: saving || loadFailed || '' === form.blogname.trim() || physicalLocationIsIncomplete,
				},
				__( 'Save', 'wordcamporg' )
			)
		)
	);
}
