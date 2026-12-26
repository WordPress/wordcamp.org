/**
 * Event form shared by the event modal and the group-settings Events tab.
 *
 * Owns the field state, the `event-form-data` fetch and the request payload.
 *
 * @package WordCamp\Groups\Frontend
 */

/**
 * WordPress dependencies.
 */
import {
	useState,
	useEffect,
	useRef,
	forwardRef,
	useImperativeHandle,
} from '@wordpress/element';
import {
	TextControl,
	Button,
	CheckboxControl,
	ToggleControl,
	Notice,
	Spinner,
} from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __, _x } from '@wordpress/i18n';

/**
 * Internal dependencies.
 */
import RecurrenceControls, { normalizeRecurrence } from '../recurrence-controls';
import { followEventDate } from '../recurrence-dates';
import RsvpQuestionsEditor from '../../blocks/event-manage/rsvp-questions-editor';
import DescriptionEditor, { ensureCoreBlocksRegistered } from './description-editor';
import buildEventPayload from './build-payload';
import FeaturedImagePicker from './featured-image-picker';
import DurationField from './duration-field';
import { getDuration, followStartTime } from './event-time';
import VenueField from './venue-field';
import DirectionsField from './directions-field';
import ResourcesField from './resources-field';
import { EMPTY_RESOURCES } from './resources';
import TimezoneField from './timezone-field';
import LanguageField from './language-field';
import TopicsField from './topics-field';
import HostsField from './hosts-field';
import SpeakersField from './speakers-field';
import RsvpWindowField from './rsvp-window-field';
import { fromSeconds } from './rsvp-window-time';
import { NS } from './constants';

export { NS };
const MINIMUM_EVENT_DATE = window.wporgGroupsEventModal?.minimumEventDate || '';

const EMPTY_FORM = {
	title: '',
	date: '',
	time_start: '',
	time_end: '',
	venue_select: '',
	directions: '',
	resources: EMPTY_RESOURCES,
	is_online: false,
	online_event_link: '',
	timezone: '',
	language: '',
	topics: [],
	hosts: [],
	speakers: [],
	capacity: '',
	guest_limit: '',
	rsvp_opens: fromSeconds( null ),
	rsvp_closes: fromSeconds( null ),
	rsvp_organizer: true,
	rsvp_questions: [],
};

/**
 * @param {Object}   props
 * @param {string}   props.mode              `'create'` or `'edit'`.
 * @param {number}   props.eventId           Post id to load; 0 loads the create defaults.
 * @param {string}   props.recurrenceId      Optional; the date of a series the form was opened from.
 * @param {number}   props.copyId            Optional; the post id to prefill a new event from as a copy.
 * @param {string}   props.classPrefix       BEM block prefix of the host surface.
 * @param {string}   props.className         Class of the `<form>` element.
 * @param {Function} props.onSubmitPayload   Receives the payload, returns a promise; a rejection's message is shown as the save error.
 * @param {Function} props.onCancel
 * @param {Function} props.onSaveDraft       Optional; shows a Save draft button that calls it.
 * @param {boolean}  props.isSavingDraft     Optional; whether that draft save is in flight.
 * @param {Function} props.onOpenVenueEditor Receives the venue id (0 = new venue).
 * @param {Function} props.onChange          Optional; called when a field value changes.
 * @param {Function} props.onDirty           Optional; called on any edit, including the description.
 * @param {Function} props.onLoad            Optional; called once event data has been loaded into the form.
 * @param {*}        props.header            Rendered above the fields.
 * @param {*}        props.footerStart       Rendered at the start of the actions row.
 * @param {Object}   ref                     Exposes `getPayload()`, `loadEvent( id )`, `loadTemplate( id )`, `selectVenue( venue )`, `isLoading()`, `isSaving()`.
 */
function EventForm(
	{
		mode,
		eventId,
		recurrenceId = '',
		copyId = 0,
		classPrefix,
		className,
		onSubmitPayload,
		onCancel,
		onSaveDraft,
		isSavingDraft = false,
		onOpenVenueEditor,
		onChange,
		onDirty,
		onLoad,
		header,
		footerStart,
	},
	ref
) {
	const isEdit = mode === 'edit';

	const [ loading, setLoading ] = useState( true );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );

	// The browser-side minimum date only applies to a brand-new event; the server validates a loaded post's date.
	const [ isExistingPost, setIsExistingPost ] = useState( false );

	// A draft, even one opened for editing, is published by this form's next save.
	const [ isPublished, setIsPublished ] = useState( false );

	/**
	 * Description is intentionally NOT in form state - the inline block editor
	 * owns it. We grab the current value via `descriptionRef` only at
	 * submit/autosave time.
	 */
	const [ form, setForm ] = useState( EMPTY_FORM );
	const [ initialDescription, setInitialDescription ] = useState( '' );
	const [ featuredImage, setFeaturedImage ] = useState( { id: 0, url: '' } );
	const [ recurrence, setRecurrence ] = useState( null );
	const [ venues, setVenues ] = useState( [] );
	const [ timezones, setTimezones ] = useState( {} );
	const [ languages, setLanguages ] = useState( [] );
	const [ topicSuggestions, setTopicSuggestions ] = useState( [] );
	const descriptionRef = useRef( () => '' );
	const cancelLoadRef = useRef( () => {} );
	// Minutes from start to end, kept outside the form state so it survives
	// the start field being briefly empty while the organizer types.
	const durationRef = useRef( null );

	// Bumped whenever we load fresh data into the form.
	const [ editorKey, setEditorKey ] = useState( 0 );

	const markDirty = () => {
		if ( onDirty ) {
			onDirty();
		}
	};

	const markChanged = () => {
		if ( onChange ) {
			onChange();
		}
		markDirty();
	};

	const updateField = ( field, value ) => {
		setForm( ( prev ) => ( { ...prev, [ field ]: value } ) );
		markChanged();
	};

	// A new start time moves the end time too, so the duration stays put.
	const updateTimeStart = ( value ) => {
		const timeEnd = followStartTime( value, durationRef.current, form.time_end );
		if ( value && timeEnd ) {
			// Picks up an end time that was set before there was a start.
			durationRef.current = getDuration( value, timeEnd );
		}
		setForm( ( prev ) => ( { ...prev, time_start: value, time_end: timeEnd } ) );
		markChanged();
	};

	// Picking a duration or an end time is what sets how long the event is.
	const updateTimeEnd = ( value ) => {
		// With no start yet, the duration is taken once a start is typed.
		durationRef.current = value && form.time_start ? getDuration( form.time_start, value ) : null;
		updateField( 'time_end', value );
	};

	// `query` names what to load, e.g. `event_id=12`; empty loads the create defaults.
	const loadFormData = ( query ) => {
		cancelLoadRef.current();
		let cancelled = false;
		cancelLoadRef.current = () => {
			cancelled = true;
		};
		setLoading( true );
		setError( '' );

		const path = `/${ NS }/event-form-data` + ( query ? `?${ query }` : '' );

		apiFetch( { path } )
			.then( ( res ) => {
				if ( cancelled ) {
					return;
				}
				setVenues( res.venues || [] );
				setTimezones( res.timezones || {} );
				setLanguages( res.languages || [] );
				setTopicSuggestions( res.topics || [] );
				setIsExistingPost( !! res.is_editing );
				setIsPublished( !! res.is_published );
				setInitialDescription( res.fields.description || '' );
				setFeaturedImage( {
					id: res.fields.featured_image_id || 0,
					url: res.fields.featured_image_url || '',
				} );
				setRecurrence( normalizeRecurrence( res.fields.recurrence ) );
				durationRef.current = getDuration( res.fields.time_start || '', res.fields.time_end || '' );
				setForm( {
					title: res.fields.title || '',
					date: res.fields.date || '',
					time_start: res.fields.time_start || '',
					time_end: res.fields.time_end || '',
					venue_select: res.fields.venue_id ? String( res.fields.venue_id ) : '',
					directions: res.fields.directions || '',
					// Null for a series, unless opened from a date that has ended.
					resources: res.fields.resources || null,
					is_online: !! res.fields.is_online,
					online_event_link: res.fields.online_event_link || '',
					timezone: res.fields.timezone || '',
					language: res.fields.language || '',
					topics: res.fields.topics || [],
					hosts: res.fields.hosts || [],
					speakers: res.fields.speakers || [],
					// 0 is "no limit", shown as an empty field.
					capacity: res.fields.capacity ? String( res.fields.capacity ) : '',
					guest_limit: res.fields.guest_limit ? String( res.fields.guest_limit ) : '',
					rsvp_opens: fromSeconds( res.fields.rsvp_opens_before ),
					rsvp_closes: fromSeconds( res.fields.rsvp_closes_before ),
					// Only a new event or a draft is published by this form.
					rsvp_organizer: ! res.is_published,
					rsvp_questions: res.fields.rsvp_questions || [],
				} );
				setEditorKey( ( k ) => k + 1 );
				setLoading( false );
				if ( onLoad ) {
					onLoad();
				}
			} )
			.catch( ( err ) => {
				if ( cancelled ) {
					return;
				}
				setError( err && err.message ? err.message : __( 'Failed to load event data.', 'wordcamporg' ) );
				setLoading( false );
			} );
	};

	// Initial mount: register core blocks + fetch the form data.
	useEffect( () => {
		ensureCoreBlocksRegistered();
		const date = recurrenceId ? `&recurrence_id=${ encodeURIComponent( recurrenceId ) }` : '';
		loadFormData( copyId ? `template_id=${ copyId }&copy=1` : eventId && `event_id=${ eventId }${ date }` );
		return () => cancelLoadRef.current();
	// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ eventId, recurrenceId, copyId ] );

	const buildPayload = () => buildEventPayload( {
		form,
		description: descriptionRef.current ? descriptionRef.current() : '',
		featuredImageId: featuredImage.id,
		recurrence,
	} );

	useImperativeHandle( ref, () => ( {
		getPayload: buildPayload,
		loadEvent: ( id ) => {
			loadFormData( id && `event_id=${ id }` );
		},
		loadTemplate: ( templateId ) => {
			loadFormData( `template_id=${ templateId }` );
		},
		selectVenue: ( venue ) => {
			updateField( 'venue_select', String( venue.id ) );
			setVenues( ( prev ) => {
				const exists = prev.find( ( v ) => v.id === venue.id );
				if ( exists ) {
					return prev.map( ( v ) =>
						v.id === venue.id ? { ...v, name: venue.name } : v
					);
				}
				return [ ...prev, { id: venue.id, name: venue.name } ];
			} );
		},
		isLoading: () => loading,
		isSaving: () => saving,
	} ) );

	const onSubmit = ( e ) => {
		e.preventDefault();
		setSaving( true );
		setError( '' );

		onSubmitPayload( buildPayload() ).catch( ( err ) => {
			setSaving( false );
			setError( err && err.message ? err.message : __( 'Failed to save the event.', 'wordcamporg' ) );
		} );
	};

	if ( loading ) {
		return (
			<div className={ `${ classPrefix }__loading` }>
				<Spinner />
			</div>
		);
	}

	return (
		<form onSubmit={ onSubmit } className={ className }>
			{ header }

			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }

			<TextControl
				label={ __( 'Event title', 'wordcamporg' ) }
				value={ form.title }
				onChange={ ( v ) => updateField( 'title', v ) }
				required
				__nextHasNoMarginBottom
			/>

			<div className={ `${ classPrefix }__field` }>
				<label className="components-base-control__label">
					{ __( 'Description', 'wordcamporg' ) }
				</label>
				<DescriptionEditor
					key={ editorKey }
					initialValue={ initialDescription }
					getValueRef={ descriptionRef }
					onDirty={ onDirty }
					classPrefix={ classPrefix }
				/>
			</div>

			<FeaturedImagePicker
				imageId={ featuredImage.id }
				imageUrl={ featuredImage.url }
				onChange={ ( id, url ) => {
					setFeaturedImage( { id, url } );
					markDirty();
				} }
				classPrefix={ classPrefix }
			/>

			<div className={ `${ classPrefix }__row` }>
				<TextControl
					label={ __( 'Date', 'wordcamporg' ) }
					type="date"
					value={ form.date }
					min={ isExistingPost ? undefined : MINIMUM_EVENT_DATE }
					onChange={ ( v ) => {
						setRecurrence( ( current ) => followEventDate( current, form.date, v ) );
						updateField( 'date', v );
					} }
					required
					__nextHasNoMarginBottom
				/>
				<TextControl
					label={ __( 'Start time', 'wordcamporg' ) }
					type="time"
					value={ form.time_start }
					onChange={ updateTimeStart }
					required
					__nextHasNoMarginBottom
				/>
				<DurationField
					timeStart={ form.time_start }
					timeEnd={ form.time_end }
					onChange={ updateTimeEnd }
					classPrefix={ classPrefix }
				/>
			</div>

			<TimezoneField
				timezones={ timezones }
				value={ form.timezone }
				onChange={ ( v ) => updateField( 'timezone', v ) }
				classPrefix={ classPrefix }
			/>

			<RecurrenceControls
				value={ recurrence }
				eventDate={ form.date }
				onChange={ ( value ) => {
					setRecurrence( value );
					markChanged();
				} }
			/>

			<VenueField
				venues={ venues }
				venueId={ form.venue_select }
				onSelect={ ( v ) => updateField( 'venue_select', v ) }
				onOpenVenueEditor={ onOpenVenueEditor }
				classPrefix={ classPrefix }
			/>

			{ /* Only with a venue to find: the note is shown under it, and
			   nowhere for an online-only event. Kept in the form state
			   either way, so picking "No venue" and back doesn't lose it. */ }
			{ form.venue_select && form.venue_select !== '__new__' && (
				<DirectionsField
					value={ form.directions }
					onChange={ ( v ) => updateField( 'directions', v ) }
					classPrefix={ classPrefix }
				/>
			) }

			<div className={ `${ classPrefix }__online-event` }>
				<ToggleControl
					label={ __( 'This is an online event', 'wordcamporg' ) }
					checked={ form.is_online }
					onChange={ ( value ) => updateField( 'is_online', value ) }
					__nextHasNoMarginBottom
				/>
				{ form.is_online && (
					<TextControl
						label={ __( 'Online event link', 'wordcamporg' ) }
						type="url"
						value={ form.online_event_link }
						onChange={ ( value ) => updateField( 'online_event_link', value ) }
						placeholder="https://"
						__nextHasNoMarginBottom
					/>
				) }
			</div>

			<LanguageField
				languages={ languages }
				value={ form.language }
				onChange={ ( v ) => updateField( 'language', v ) }
				classPrefix={ classPrefix }
			/>

			<TopicsField
				suggestions={ topicSuggestions }
				value={ form.topics }
				onChange={ ( v ) => updateField( 'topics', v ) }
				classPrefix={ classPrefix }
			/>

			<HostsField
				value={ form.hosts }
				onChange={ ( v ) => updateField( 'hosts', v ) }
				classPrefix={ classPrefix }
			/>

			<SpeakersField
				value={ form.speakers }
				onChange={ ( v ) => updateField( 'speakers', v ) }
				classPrefix={ classPrefix }
			/>

			<TextControl
				label={ __( 'Attendee limit', 'wordcamporg' ) }
				help={ __( 'Leave empty for no limit. Once the event is full, new attendees go on a waiting list.', 'wordcamporg' ) }
				type="number"
				min="1"
				step="1"
				value={ form.capacity }
				onChange={ ( v ) => updateField( 'capacity', v ) }
				__nextHasNoMarginBottom
			/>

			<TextControl
				label={ __( 'Guest limit', 'wordcamporg' ) }
				help={ __( 'The most guests each attendee may bring. Leave empty for no guests.', 'wordcamporg' ) }
				type="number"
				min="0"
				step="1"
				value={ form.guest_limit }
				onChange={ ( v ) => updateField( 'guest_limit', v ) }
				__nextHasNoMarginBottom
			/>

			<RsvpWindowField
				opens={ form.rsvp_opens }
				closes={ form.rsvp_closes }
				onChange={ updateField }
				classPrefix={ classPrefix }
			/>

			{ ! isPublished && (
				<CheckboxControl
					label={ __( "I'm attending", 'wordcamporg' ) }
					help={ __( 'Adds you to the attendee list when the event is published. For a repeating event, that is the first date.', 'wordcamporg' ) }
					checked={ !! form.rsvp_organizer }
					onChange={ ( checked ) => updateField( 'rsvp_organizer', checked ) }
					__nextHasNoMarginBottom
				/>
			) }

			<RsvpQuestionsEditor
				questions={ form.rsvp_questions }
				onChange={ ( value ) => updateField( 'rsvp_questions', value ) }
			/>

			{ /* Photos, recording, slides and a recap (#2502): only once the
			   event exists, since they're added after it has taken place, and
			   on a series only for a date that has ended. Opened from another
			   date, it says where to add them instead. */ }
			{ isExistingPost && ( form.resources || recurrenceId ) && (
				<ResourcesField
					value={ form.resources }
					isSeriesDate={ !! recurrenceId }
					onChange={ ( v ) => updateField( 'resources', v ) }
					classPrefix={ classPrefix }
				/>
			) }


			<div className={ `${ classPrefix }__actions` }>
				{ footerStart }
				<Button variant="tertiary" onClick={ onCancel } disabled={ saving }>
					{ _x( 'Cancel', 'abort current action', 'wordcamporg' ) }
				</Button>
				{ onSaveDraft && (
					<Button
						variant="secondary"
						onClick={ onSaveDraft }
						isBusy={ isSavingDraft }
						disabled={ saving || isSavingDraft }
					>
						{ __( 'Save draft', 'wordcamporg' ) }
					</Button>
				) }
				<Button variant="primary" type="submit" isBusy={ saving } disabled={ saving }>
					{ isEdit
						? __( 'Save changes', 'wordcamporg' )
						: __( 'Create event', 'wordcamporg' ) }
				</Button>
			</div>
		</form>
	);
}

export default forwardRef( EventForm );
