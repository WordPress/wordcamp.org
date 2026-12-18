/**
 * Group Settings — Sponsors tab.
 *
 * The group's own sponsors, like the venue that hosts its meetups (#2659).
 * They're shown ahead of the network's sponsors on the group home and on
 * event pages. The whole list is saved at once, in the order shown here.
 *
 * @package WordCamp\Groups\Frontend
 */

import { createElement as h, useState, useEffect, useRef } from '@wordpress/element';
import { Button, Notice, Spinner, TextControl } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import FeaturedImagePicker from '../../../components/event-form/featured-image-picker';

const PATH = '/wporg-groups/v1/local-sponsors';

/**
 * A sponsor as the form edits it. `key` only exists in the browser, so a
 * card keeps its fields and focus when the cards around it move.
 *
 * @param {Object} sponsor Sponsor from the server, or nothing for a new one.
 * @param {number} key     Unique key.
 * @return {Object} Form sponsor.
 */
function toFormSponsor( sponsor, key ) {
	return {
		key,
		name: sponsor?.name || '',
		url: sponsor?.url || '',
		description: sponsor?.description || '',
		logo: sponsor?.logo || 0,
		logoUrl: sponsor?.logoUrl || '',
	};
}

export default function SponsorsTab() {
	const [ loading, setLoading ] = useState( true );
	const [ loadFailed, setLoadFailed ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ notice, setNotice ] = useState( '' );
	const [ noticeType, setNoticeType ] = useState( 'success' );
	const [ sponsors, setSponsors ] = useState( [] );
	const [ maxSponsors, setMaxSponsors ] = useState( 20 );
	// The card the server refused, highlighted until it's changed or saved.
	const [ invalidKey, setInvalidKey ] = useState( null );
	const nextKey = useRef( 0 );
	// Cards whose name field should take focus once rendered: a new one.
	const focusKey = useRef( null );

	const withKeys = ( list ) =>
		( list || [] ).map( ( sponsor ) => toFormSponsor( sponsor, nextKey.current++ ) );

	useEffect( () => {
		apiFetch( { path: PATH } )
			.then( ( data ) => {
				setSponsors( withKeys( data.sponsors ) );
				setMaxSponsors( data.maxSponsors || 20 );
				setLoading( false );
			} )
			.catch( ( err ) => {
				// Saving after a failed read would wipe the list.
				setLoadFailed( true );
				setNoticeType( 'error' );
				setNotice( err.message || __( 'Could not load sponsors.', 'wordcamporg' ) );
				setLoading( false );
			} );
	}, [] );

	useEffect( () => {
		if ( focusKey.current === null ) {
			return;
		}

		document.getElementById( `wporg-settings-sponsor-${ focusKey.current }-name` )?.focus();
		focusKey.current = null;
	}, [ sponsors ] );

	const update = ( key, changes ) => {
		setSponsors( ( current ) =>
			current.map( ( sponsor ) => ( sponsor.key === key ? { ...sponsor, ...changes } : sponsor ) )
		);
		if ( key === invalidKey ) {
			setInvalidKey( null );
		}
	};

	const add = () => {
		const key = nextKey.current++;
		focusKey.current = key;
		setSponsors( ( current ) => [ ...current, toFormSponsor( null, key ) ] );
	};

	const remove = ( key ) => {
		setSponsors( ( current ) => current.filter( ( sponsor ) => sponsor.key !== key ) );
	};

	const move = ( index, offset ) => {
		setSponsors( ( current ) => {
			const target = index + offset;
			if ( target < 0 || target >= current.length ) {
				return current;
			}
			const next = [ ...current ];
			[ next[ index ], next[ target ] ] = [ next[ target ], next[ index ] ];
			return next;
		} );
	};

	const handleSave = async () => {
		setSaving( true );
		setNotice( '' );
		setInvalidKey( null );

		try {
			const data = await apiFetch( {
				path: PATH,
				method: 'POST',
				data: {
					sponsors: sponsors.map( ( { name, url, description, logo } ) => ( {
						name,
						url,
						description,
						logo,
					} ) ),
				},
			} );
			setSponsors( withKeys( data.sponsors ) );
			setNoticeType( 'success' );
			setNotice( __( 'Sponsors saved.', 'wordcamporg' ) );
		} catch ( err ) {
			const index = err.data?.index;
			if ( Number.isInteger( index ) && sponsors[ index ] ) {
				setInvalidKey( sponsors[ index ].key );
			}
			setNoticeType( 'error' );
			setNotice( err.message || __( 'Could not save sponsors.', 'wordcamporg' ) );
		} finally {
			setSaving( false );
		}
	};

	if ( loading ) {
		return h( 'div', { className: 'wporg-settings-tab__loading' }, h( Spinner ) );
	}

	const atMax = sponsors.length >= maxSponsors;

	return h(
		'div',
		{ className: 'wporg-settings-tab wporg-settings-sponsors' },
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

		h(
			'p',
			{},
			__(
				'Credit the sponsors who support your group, like the venue that hosts your meetups. They’re shown before WordPress’s global sponsors on your group’s home page and event pages.',
				'wordcamporg'
			)
		),

		sponsors.length === 0
			? h( 'p', { className: 'wporg-settings-tab__empty' }, __( 'No sponsors yet.', 'wordcamporg' ) )
			: h(
					'ol',
					{ className: 'wporg-settings-sponsors__list' },
					sponsors.map( ( sponsor, index ) => {
						const idPrefix = `wporg-settings-sponsor-${ sponsor.key }`;
						const label = sponsor.name.trim() ||
							sprintf(
								/* translators: %d: the sponsor's position in the list. */
								__( 'Sponsor %d', 'wordcamporg' ),
								index + 1
							);

						return h(
							'li',
							{
								key: sponsor.key,
								className: 'wporg-settings-sponsors__item' +
									( sponsor.key === invalidKey ? ' is-invalid' : '' ),
							},
							h(
								'fieldset',
								{ className: 'wporg-settings-sponsors__fieldset' },
								h( 'legend', { className: 'wporg-settings-sponsors__legend' }, label ),
								h( TextControl, {
									id: `${ idPrefix }-name`,
									label: __( 'Name', 'wordcamporg' ),
									value: sponsor.name,
									required: true,
									maxLength: 100,
									onChange: ( value ) => update( sponsor.key, { name: value } ),
									__nextHasNoMarginBottom: true,
								} ),
								h( TextControl, {
									label: __( 'Website', 'wordcamporg' ),
									type: 'url',
									value: sponsor.url,
									placeholder: 'https://example.org/',
									onChange: ( value ) => update( sponsor.key, { url: value } ),
									__nextHasNoMarginBottom: true,
								} ),
								h( TextControl, {
									label: __( 'Note', 'wordcamporg' ),
									help: __( 'Optional. Shown under the name, like “Venue sponsor”.', 'wordcamporg' ),
									value: sponsor.description,
									maxLength: 150,
									onChange: ( value ) => update( sponsor.key, { description: value } ),
									__nextHasNoMarginBottom: true,
								} ),
								h( FeaturedImagePicker, {
									imageId: sponsor.logo,
									imageUrl: sponsor.logoUrl,
									onChange: ( id, url ) => update( sponsor.key, { logo: id, logoUrl: url } ),
									classPrefix: 'wporg-settings-sponsor-logo',
									idPrefix,
									label: __( 'Logo', 'wordcamporg' ),
									frameTitle: __( 'Select a sponsor logo', 'wordcamporg' ),
									chooseLabel: __( 'Choose logo', 'wordcamporg' ),
									replaceLabel: sprintf(
										/* translators: %s: sponsor name. */
										__( 'Replace logo for %s', 'wordcamporg' ),
										label
									),
									removeLabel: sprintf(
										/* translators: %s: sponsor name. */
										__( 'Remove logo for %s', 'wordcamporg' ),
										label
									),
									help: __( 'Optional. Leave it empty to show only the name.', 'wordcamporg' ),
								} ),
								h(
									'div',
									{ className: 'wporg-settings-sponsors__item-actions' },
									h(
										Button,
										{
											variant: 'tertiary',
											size: 'small',
											icon: 'arrow-up-alt2',
											disabled: index === 0,
											accessibleWhenDisabled: true,
											onClick: () => move( index, -1 ),
											label: sprintf(
												/* translators: %s: sponsor name. */
												__( 'Move %s up', 'wordcamporg' ),
												label
											),
										}
									),
									h(
										Button,
										{
											variant: 'tertiary',
											size: 'small',
											icon: 'arrow-down-alt2',
											disabled: index === sponsors.length - 1,
											accessibleWhenDisabled: true,
											onClick: () => move( index, 1 ),
											label: sprintf(
												/* translators: %s: sponsor name. */
												__( 'Move %s down', 'wordcamporg' ),
												label
											),
										}
									),
									h(
										Button,
										{
											variant: 'tertiary',
											size: 'small',
											isDestructive: true,
											onClick: () => remove( sponsor.key ),
											'aria-label': sprintf(
												/* translators: %s: sponsor name. */
												__( 'Remove %s', 'wordcamporg' ),
												label
											),
										},
										__( 'Remove', 'wordcamporg' )
									)
								)
							)
						);
					} )
				),

		h(
			'div',
			{ className: 'wporg-settings-tab__actions wporg-settings-sponsors__actions' },
			h(
				Button,
				{
					variant: 'secondary',
					onClick: add,
					disabled: atMax || loadFailed,
					accessibleWhenDisabled: true,
				},
				__( '+ Add sponsor', 'wordcamporg' )
			),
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
		atMax &&
			h(
				'p',
				{ className: 'wporg-settings-sponsors__limit' },
				sprintf(
					/* translators: %d: the most sponsors a group can list. */
					__( 'A group can list up to %d sponsors.', 'wordcamporg' ),
					maxSponsors
				)
			)
	);
}
