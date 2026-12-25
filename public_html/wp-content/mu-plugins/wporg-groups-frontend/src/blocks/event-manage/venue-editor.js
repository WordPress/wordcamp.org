/**
 * Venue Editor — overlay component for creating/editing venues.
 *
 * Renders inside the event modal as a full-cover overlay. Uses the
 * standard wp/v2/gatherpress_venues REST API for CRUD and Photon
 * (photon.komoot.io) for geocoding.
 *
 * @package WordCamp\Groups\Frontend
 */

import {
	createElement as h,
	useState,
	useEffect,
	useRef,
	useCallback,
} from '@wordpress/element';
import {
	TextControl,
	TextareaControl,
	Button,
	Spinner,
	Notice,
} from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { decodeEntities } from '@wordpress/html-entities';
import { __, _x } from '@wordpress/i18n';
import 'leaflet/dist/leaflet.css';
import markerIcon from 'leaflet/dist/images/marker-icon.png';
import markerIcon2x from 'leaflet/dist/images/marker-icon-2x.png';
import markerShadow from 'leaflet/dist/images/marker-shadow.png';

const PHOTON_API = 'https://photon.komoot.io/api/';

let leafletPromise = null;

/**
 * Loads Leaflet once and points its default icon at the bundled images.
 * Leaflet guesses its icon folder from the stylesheet's background-image
 * URL, which the build has hashed.
 */
function loadLeaflet() {
	if ( ! leafletPromise ) {
		leafletPromise = import( 'leaflet' )
			.then( ( module ) => {
				const L = module.default || module;
				delete L.Icon.Default.prototype._getIconUrl;

				L.Icon.Default.mergeOptions( {
					iconUrl: markerIcon,
					iconRetinaUrl: markerIcon2x,
					shadowUrl: markerShadow,
				} );

				return L;
			} )
			.catch( ( error ) => {
				leafletPromise = null;
				throw error;
			} );
	}

	return leafletPromise;
}

export default function VenueEditor( { venueId, onSave, onCancel, inline, hideHeader } ) {
	const [ loading, setLoading ] = useState( !! venueId );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );

	const [ name, setName ] = useState( '' );
	const [ fullAddress, setFullAddress ] = useState( '' );
	const [ description, setDescription ] = useState( '' );
	const [ website, setWebsite ] = useState( '' );
	const [ accessRequirements, setAccessRequirements ] = useState( '' );
	const [ latitude, setLatitude ] = useState( '' );
	const [ longitude, setLongitude ] = useState( '' );

	const [ suggestions, setSuggestions ] = useState( [] );
	const [ showSuggestions, setShowSuggestions ] = useState( false );
	const debounceRef = useRef( null );
	const mapRef = useRef( null );
	const mapInstanceRef = useRef( null );
	const markerRef = useRef( null );

	useEffect( () => {
		if ( ! venueId ) {
			return;
		}
		apiFetch( { path: `/wp/v2/gatherpress_venues/${ venueId }` } )
			.then( ( venue ) => {
				setName(
					decodeEntities(
						venue.title?.raw || venue.title?.rendered || ''
					)
				);
				setDescription( venue.content?.raw || '' );
				const meta = venue.meta || {};
				setFullAddress( meta.gatherpress_address || '' );
				setWebsite( meta.gatherpress_website || '' );
				setLatitude( meta.gatherpress_latitude || '' );
				setLongitude( meta.gatherpress_longitude || '' );
				setAccessRequirements( meta.gatherpress_access_requirements || '' );
				setLoading( false );
			} )
			.catch( () => {
				setError( __( 'Could not load venue data.', 'wordcamporg' ) );
				setLoading( false );
			} );
	}, [ venueId ] );

	// Geocode address via Photon.
	const geocodeAddress = useCallback( ( query ) => {
		if ( query.length < 3 ) {
			setSuggestions( [] );
			return;
		}
		clearTimeout( debounceRef.current );
		debounceRef.current = setTimeout( () => {
			fetch( `${ PHOTON_API }?q=${ encodeURIComponent( query ) }&limit=5` )
				.then( ( r ) => r.json() )
				.then( ( data ) => {
					if ( data.features ) {
						setSuggestions(
							data.features.map( ( f ) => {
								const p = f.properties;
								const parts = [
									p.name,
									p.street,
									p.city,
									p.state,
									p.country,
								].filter( Boolean );
								return {
									label: parts.join( ', ' ),
									lat: String( f.geometry.coordinates[ 1 ] ),
									lng: String( f.geometry.coordinates[ 0 ] ),
								};
							} )
						);
						setShowSuggestions( true );
					}
				} )
				.catch( () => {} );
		}, 400 );
	}, [] );

	const selectSuggestion = ( suggestion ) => {
		setFullAddress( suggestion.label );
		setLatitude( suggestion.lat );
		setLongitude( suggestion.lng );
		setSuggestions( [] );
		setShowSuggestions( false );
	};

	// Leaflet map — use a callback ref so the map initializes as soon as
	// the DOM element mounts, even if latitude/longitude were set in the
	// same render cycle.
	const mapCallbackRef = useCallback(
		( node ) => {
			mapRef.current = node;
			if ( ! node ) {
				return;
			}

			const lat = parseFloat( latitude );
			const lng = parseFloat( longitude );
			if ( isNaN( lat ) || isNaN( lng ) ) {
				return;
			}

			loadLeaflet().then( ( L ) => {
				if ( ! mapRef.current ) {
					return;
				}

				if ( mapInstanceRef.current ) {
					mapInstanceRef.current.setView( [ lat, lng ], 15 );
					if ( markerRef.current ) {
						markerRef.current.setLatLng( [ lat, lng ] );
					}
					return;
				}

				const map = L.map( mapRef.current ).setView( [ lat, lng ], 15 );
				L.tileLayer(
					'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
					{
						attribution: '&copy; OpenStreetMap contributors',
						maxZoom: 19,
					}
				).addTo( map );

				const marker = L.marker( [ lat, lng ], {
					draggable: true,
				} ).addTo( map );

				marker.on( 'dragend', () => {
					const pos = marker.getLatLng();
					setLatitude( String( pos.lat.toFixed( 6 ) ) );
					setLongitude( String( pos.lng.toFixed( 6 ) ) );
				} );

				mapInstanceRef.current = map;
				markerRef.current = marker;

				setTimeout( () => map.invalidateSize(), 200 );
			} );
		},
		[ latitude, longitude ]
	);

	// Update existing map when coordinates change (after geocode selection).
	useEffect( () => {
		if ( ! mapInstanceRef.current || ! markerRef.current ) {
			return;
		}
		const lat = parseFloat( latitude );
		const lng = parseFloat( longitude );
		if ( isNaN( lat ) || isNaN( lng ) ) {
			return;
		}
		mapInstanceRef.current.setView( [ lat, lng ], 15 );
		markerRef.current.setLatLng( [ lat, lng ] );
	}, [ latitude, longitude ] );

	// Cleanup map on unmount.
	useEffect( () => {
		return () => {
			if ( mapInstanceRef.current ) {
				mapInstanceRef.current.remove();
				mapInstanceRef.current = null;
				markerRef.current = null;
			}
		};
	}, [] );

	const handleSave = async () => {
		if ( ! name.trim() ) {
			setError( __( 'Venue name is required.', 'wordcamporg' ) );
			return;
		}

		setSaving( true );
		setError( '' );

		const body = {
			title: name,
			content: description,
			status: 'publish',
			meta: {
				gatherpress_address: fullAddress,
				gatherpress_website: website,
				gatherpress_access_requirements: accessRequirements,
				gatherpress_latitude: latitude,
				gatherpress_longitude: longitude,
				gatherpress_map_show: !! ( latitude && longitude ),
				gatherpress_map_zoom: 15,
			},
		};

		try {
			const path = venueId
				? `/wp/v2/gatherpress_venues/${ venueId }`
				: '/wp/v2/gatherpress_venues';

			const result = await apiFetch( {
				path,
				method: 'POST',
				data: body,
			} );

			onSave( {
				id: result.id,
				name: decodeEntities(
					result.title?.raw || result.title?.rendered || name
				),
			} );
		} catch ( err ) {
			setError(
				err.message ||
					__( 'Could not save venue.', 'wordcamporg' )
			);
			setSaving( false );
		}
	};

	// Intercept Escape to close overlay, not the parent modal. The parent modals
	// listen on document, so listen on window: its capture listeners run first.
	useEffect( () => {
		const onEscape = ( ev ) => {
			if ( ev.key === 'Escape' ) {
				ev.stopPropagation();
				ev.preventDefault();
				onCancel();
			}
		};
		window.addEventListener( 'keydown', onEscape, true );
		return () =>
			window.removeEventListener( 'keydown', onEscape, true );
	}, [ onCancel ] );

	const wrapperClass = inline
		? 'wporg-groups-venue-editor--inline'
		: 'wporg-groups-modal-accent wporg-groups-venue-editor';

	if ( loading ) {
		return h(
			'div',
			{ className: wrapperClass },
			h( 'div', { className: 'wporg-groups-venue-editor__inner' },
				h(
					'div',
					{ className: 'wporg-groups-venue-editor__loading' },
					h( Spinner )
				)
			)
		);
	}

	return h(
		'div',
		{ className: wrapperClass },
		h(
		'div',
		{ className: 'wporg-groups-venue-editor__inner' },
		! hideHeader && h(
			'div',
			{ className: 'wporg-groups-venue-editor__header' },
			h(
				'h2',
				{},
				venueId
					? __( 'Edit venue', 'wordcamporg' )
					: __( 'New venue', 'wordcamporg' )
			),
			h( Button, {
				icon: 'no-alt',
				label: __( 'Close', 'wordcamporg' ),
				onClick: onCancel,
				className: 'wporg-groups-venue-editor__close',
			} )
		),
		h(
			'div',
			{ className: 'wporg-groups-venue-editor__form' },
			error &&
				h(
					Notice,
					{
						status: 'error',
						isDismissible: true,
						onDismiss: () => setError( '' ),
					},
					error
				),
			h( TextControl, {
				label: __( 'Venue name', 'wordcamporg' ),
				value: name,
				onChange: setName,
				required: true,
				__nextHasNoMarginBottom: true,
			} ),
			h(
				'div',
				{
					className: 'wporg-groups-venue-editor__field',
					style: { position: 'relative' },
				},
				h( TextControl, {
					label: __( 'Address', 'wordcamporg' ),
					value: fullAddress,
					onChange: ( v ) => {
						setFullAddress( v );
						geocodeAddress( v );
					},
					onFocus: () => {
						if ( suggestions.length ) {
							setShowSuggestions( true );
						}
					},
					placeholder: __(
						'Start typing to search…',
						'wordcamporg'
					),
					__nextHasNoMarginBottom: true,
				} ),
				showSuggestions &&
					suggestions.length > 0 &&
					h(
						'ul',
						{
							className:
								'wporg-groups-venue-editor__suggestions',
						},
						suggestions.map( ( s, i ) =>
							h(
								'li',
								{
									key: i,
									onClick: () => selectSuggestion( s ),
									onKeyDown: ( ev ) => {
										if (
											ev.key === 'Enter' ||
											ev.key === ' '
										) {
											selectSuggestion( s );
										}
									},
									role: 'option',
									tabIndex: 0,
								},
								s.label
							)
						)
					)
			),
			latitude &&
				longitude &&
				h( 'div', {
					className: 'wporg-groups-venue-editor__map',
					ref: mapCallbackRef,
				} ),
			h( TextareaControl, {
				label: __( 'Description', 'wordcamporg' ),
				value: description,
				onChange: setDescription,
				rows: 3,
				__nextHasNoMarginBottom: true,
			} ),
			h( TextControl, {
				label: __( 'Website', 'wordcamporg' ),
				type: 'url',
				value: website,
				onChange: setWebsite,
				placeholder: 'https://',
				__nextHasNoMarginBottom: true,
			} ),
			h( TextareaControl, {
				label: __( 'Access requirements', 'wordcamporg' ),
				value: accessRequirements,
				onChange: setAccessRequirements,
				rows: 2,
				help: __(
					'Parking, public transit, wheelchair access, etc.',
					'wordcamporg'
				),
				__nextHasNoMarginBottom: true,
			} ),
			h(
				'div',
				{ className: 'wporg-groups-venue-editor__actions' },
				h(
					Button,
					{
						variant: 'tertiary',
						onClick: onCancel,
						disabled: saving,
					},
					_x( 'Cancel', 'abort current action', 'wordcamporg' )
				),
				h(
					Button,
					{
						variant: 'primary',
						onClick: handleSave,
						isBusy: saving,
						disabled: saving,
					},
					venueId
						? __( 'Save venue', 'wordcamporg' )
						: __( 'Create venue', 'wordcamporg' )
				)
			)
		)
		)
	);
}
