<?php
/**
 * REST API endpoints for the front-end event management UI.
 *
 * Namespace: `wporg-groups/v1`
 *
 *   GET  /event-form-data?event_id={id?}
 *        Returns the data needed to render the create/edit form in one
 *        request: prefilled field values, the venue list for the dropdown,
 *        and (when editing) the existing event's stored values.
 *
 *   POST /event
 *        Creates a new gatherpress_event from the form payload.
 *
 *   POST /event/{id}
 *        Updates an existing gatherpress_event.
 *
 *   POST /event/{id}/rsvp
 *        RSVPs the current user to an event, together with their answers to
 *        the event's custom registration questions. Wraps GatherPress's own
 *        RSVP save so the answers and the RSVP are written in one request and
 *        required questions are enforced server-side.
 *
 *   GET  /group-info
 *   POST /group-info
 *        Reads and writes the group's name, description, and location.
 *
 * The event routes require the `current_user_can_manage_events()` capability,
 * plus post-specific capabilities when operating on an existing event. The
 * group-info routes require `current_user_can_manage_group_settings()`.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\REST;

defined( 'WPINC' ) || die();

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp\Rsvp;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use GatherPress\Core\Venue\Venue;
use WordPressdotorg\GatherPress_Recurring_Events\Context;
use WordPressdotorg\GatherPress_Recurring_Events\Occurrences;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WordCamp\Groups\Frontend\Member_Bans;
use WordCamp\Groups\Frontend\Member_Joined;
use WordCamp\Groups\Frontend\RSVP_Window;

use const WordCamp\Groups\Frontend\Defaults\DESCRIPTION_BLOCK_NAMES;

use function WordCamp\Groups\Frontend\Capabilities\current_user_can_manage_events;
use function WordCamp\Groups\Frontend\Capabilities\current_user_can_manage_group_settings;
use function WordCamp\Groups\Frontend\Defaults\extract_description_blocks;
use function WordCamp\Groups\Frontend\Defaults\filter_to_description_blocks;
use function WordCamp\Groups\Frontend\Defaults\get_default_event_data;
use function WordCamp\Groups\Frontend\Defaults\get_event_venue_post_id;
use function WordCamp\Groups\Frontend\Event_Date_Format\build_choices;
use function WordCamp\Groups\Frontend\Event_Date_Format\get_date_format;
use function WordCamp\Groups\Frontend\Event_Date_Format\get_date_formats;
use function WordCamp\Groups\Frontend\Event_Date_Format\get_time_format;
use function WordCamp\Groups\Frontend\Event_Date_Format\get_time_formats;
use function WordCamp\Groups\Frontend\Event_Date_Format\set_date_format;
use function WordCamp\Groups\Frontend\Event_Date_Format\set_time_format;
use function WordCamp\Groups\Frontend\Event_Hosts\get_default_form_value as get_default_hosts;
use function WordCamp\Groups\Frontend\Event_Hosts\get_form_value as get_event_hosts_form_value;
use function WordCamp\Groups\Frontend\Event_Hosts\set_event_hosts;
use function WordCamp\Groups\Frontend\Event_Speakers\get_form_value as get_event_speakers_form_value;
use function WordCamp\Groups\Frontend\Event_Speakers\set_event_speakers;
use function WordCamp\Groups\Frontend\Event_Directions\get_event_directions;
use function WordCamp\Groups\Frontend\Event_Directions\maybe_save as maybe_save_directions;
use function WordCamp\Groups\Frontend\Event_Resources\empty_resources;
use function WordCamp\Groups\Frontend\Event_Resources\get_form_value as get_event_resources_form_value;
use function WordCamp\Groups\Frontend\Event_Resources\maybe_save as maybe_save_resources;
use function WordCamp\Groups\Frontend\Event_Resources\resolve_date as resolve_event_date;
use function WordCamp\Groups\Frontend\Event_Language\get_event_language;
use function WordCamp\Groups\Frontend\Event_Language\get_options as get_language_options;
use function WordCamp\Groups\Frontend\Event_Language\set_event_language;
use function WordCamp\Groups\Frontend\Event_Topics\get_event_topics;
use function WordCamp\Groups\Frontend\Event_Topics\get_suggestions as get_topic_suggestions;
use function WordCamp\Groups\Frontend\Event_Topics\set_event_topics;
use function WordCamp\Groups\Frontend\Event_Timezone\canonicalize as canonicalize_timezone;
use function WordCamp\Groups\Frontend\Event_Timezone\get_choices as get_timezone_choices;
use function WordCamp\Groups\Frontend\Event_Timezone\get_event_timezone;
use function WordCamp\Groups\Frontend\Group_Location\clear_location;
use function WordCamp\Groups\Frontend\Group_Location\get_country_options;
use function WordCamp\Groups\Frontend\Group_Location\get_location;
use function WordCamp\Groups\Frontend\Group_Location\normalize_location;
use function WordCamp\Groups\Frontend\Group_Location\save_location;
use function WordCamp\Groups\Frontend\Site_Language\get_options as get_site_language_options;
use function WordCamp\Groups\Frontend\Site_Language\get_site_language;
use function WordCamp\Groups\Frontend\Site_Language\save_site_language;
use function WordCamp\Groups\Frontend\Site_Language\validate_locale as validate_site_language;
use function WordCamp\Groups\Frontend\RSVP_Questions\get_missing_required;
use function WordCamp\Groups\Frontend\RSVP_Questions\get_questions;
use function WordCamp\Groups\Frontend\RSVP_Questions\get_user_answers;
use function WordCamp\Groups\Frontend\RSVP_Questions\merge_answers;
use function WordCamp\Groups\Frontend\RSVP_Questions\sanitize_answers;
use function WordCamp\Groups\Frontend\RSVP_Questions\save_answers;
use function WordCamp\Groups\Frontend\RSVP_Questions\save_questions;
use function WordCamp\Groups\Frontend\My_Events\get_entry_url;

const NAMESPACE_V1 = 'wporg-groups/v1';

/**
 * The group's cover image, as an attachment ID.
 *
 * Its own option rather than the Home page's featured image, because group
 * sites are provisioned without a static Home page. The `groups-site` theme
 * draws the hero image from it.
 */
const COVER_IMAGE_OPTION = 'wporg_groups_cover_image';

/**
 * Set once organizers set or remove the site icon from the settings screen.
 *
 * The Meetup import only fills in an icon while this is unset, so a removed
 * icon stays removed.
 */
const SITE_ICON_CHOSEN_OPTION = 'wporg_groups_site_icon_chosen';

/**
 * Post meta holding a draft's times and timezone while it has no date.
 *
 * GatherPress stores an event's times only as full datetimes, and fills in
 * a default one for an event saved without. So a draft saved before its
 * date is picked, like a copy (#2398), keeps them here.
 */
const UNDATED_SCHEDULE_META = '_wporg_groups_undated_schedule';

/**
 * Hook the REST routes into rest_api_init.
 */
function bootstrap(): void {
	add_action( 'rest_api_init', __NAMESPACE__ . '\register_routes' );
	add_filter( 'rest_gatherpress_event_query', __NAMESPACE__ . '\apply_requested_event_list_type', 20, 2 );
}

/**
 * Register all routes for this namespace.
 */
function register_routes(): void {
	register_rest_route(
		NAMESPACE_V1,
		'/event-form-data',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\get_event_form_data',
			'permission_callback' => __NAMESPACE__ . '\event_form_data_permissions_check',
			'args'                => array(
				'event_id'    => array(
					'type'              => 'integer',
					'required'          => false,
					'sanitize_callback' => 'absint',
				),
				'template_id' => array(
					'type'              => 'integer',
					'required'          => false,
					'sanitize_callback' => 'absint',
				),
				// With `template_id`, fill the form as a copy (#2398).
				'copy'        => array(
					'type'     => 'boolean',
					'required' => false,
				),
				// With `event_id`, the date of a series the form was opened from.
				'recurrence_id' => array(
					'type'              => 'string',
					'required'          => false,
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);

	register_rest_route(
		NAMESPACE_V1,
		'/event-templates',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\list_event_templates',
			'permission_callback' => __NAMESPACE__ . '\event_templates_permissions_check',
		)
	);

	register_rest_route(
		NAMESPACE_V1,
		'/event',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\create_event',
			'permission_callback' => __NAMESPACE__ . '\create_event_permissions_check',
			'args'                => event_args_schema(),
		)
	);

	register_rest_route(
		NAMESPACE_V1,
		'/event/(?P<id>\d+)',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\update_event',
			'permission_callback' => __NAMESPACE__ . '\publish_existing_event_permissions_check',
			'args'                => array(
				'id' => array(
					'type'              => 'integer',
					'required'          => true,
					'sanitize_callback' => 'absint',
					'validate_callback' => static function ( $param ) {
						return Event::POST_TYPE === get_post_type( (int) $param );
					},
				),
			) + event_args_schema(),
		)
	);

	register_rest_route(
		NAMESPACE_V1,
		'/event/(?P<id>\d+)/rsvp',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\save_rsvp',
			'permission_callback' => __NAMESPACE__ . '\rsvp_permissions_check',
			'args'                => array(
				'id'            => array(
					'type'              => 'integer',
					'required'          => true,
					'sanitize_callback' => 'absint',
				),
				'status'        => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_key',
					'validate_callback' => static function ( $param ) {
						return in_array( $param, array( 'attending', 'not_attending' ), true );
					},
				),
				'answers'       => array(
					'type'     => 'object',
					'required' => false,
					'default'  => array(),
				),
				'guests'        => array(
					'type'              => 'integer',
					'required'          => false,
					'sanitize_callback' => 'absint',
				),
				'recurrence_id' => array(
					'type'              => 'string',
					'required'          => false,
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);

	// ----- Drafts ---------------------------------------------------------
	//
	// Drafts are gatherpress_event posts with post_status='draft'. They're
	// group-scoped (any organizer on this site can see them) and use the
	// same payload schema as the main /event endpoint, except that
	// validation is permissive — autosave needs to be able to save a
	// half-filled form without rejecting it.

	register_rest_route(
		NAMESPACE_V1,
		'/drafts',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\list_drafts',
			'permission_callback' => __NAMESPACE__ . '\manage_events_permissions_check',
		)
	);

	register_rest_route(
		NAMESPACE_V1,
		'/draft',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\save_draft',
			'permission_callback' => __NAMESPACE__ . '\save_draft_permissions_check',
			'args'                => draft_args_schema(),
		)
	);

	register_rest_route(
		NAMESPACE_V1,
		'/draft/(?P<id>\d+)',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\save_draft',
			'permission_callback' => __NAMESPACE__ . '\save_draft_permissions_check',
			'args'                => array(
				'id' => array(
					'type'              => 'integer',
					'required'          => true,
					'sanitize_callback' => 'absint',
					'validate_callback' => static function ( $param ) {
						$post = get_post( (int) $param );
						return $post && Event::POST_TYPE === $post->post_type && 'draft' === $post->post_status;
					},
				),
			) + draft_args_schema(),
		)
	);

	register_rest_route(
		NAMESPACE_V1,
		'/draft/(?P<id>\d+)/publish',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\publish_draft',
			'permission_callback' => __NAMESPACE__ . '\publish_existing_event_permissions_check',
			'args'                => array(
				'id' => array(
					'type'              => 'integer',
					'required'          => true,
					'sanitize_callback' => 'absint',
					'validate_callback' => static function ( $param ) {
						$post = get_post( (int) $param );
						return $post && Event::POST_TYPE === $post->post_type && 'draft' === $post->post_status;
					},
				),
			) + event_args_schema(),
		)
	);

	// ----- Group info -----------------------------------------------------
	//
	// Organizers cannot use core's /wp/v2/settings endpoint because it requires
	// `manage_options`. Expose only the fields managed by this UI behind the
	// group-settings capability instead.

	register_rest_route(
		NAMESPACE_V1,
		'/group-info',
		array(
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => __NAMESPACE__ . '\get_group_info',
				'permission_callback' => __NAMESPACE__ . '\manage_group_settings_permissions_check',
			),
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => __NAMESPACE__ . '\update_group_info',
				'permission_callback' => __NAMESPACE__ . '\manage_group_settings_permissions_check',
				'args'                => array(
					'title'       => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'description' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'location'    => array(
						'required'          => false,
						'validate_callback' => static function ( $location ) {
							return null === $location || is_array( $location );
						},
					),
					// Both default to '', which clears the group's choice and
					// hands the templates and GatherPress their own formats
					// back. An unrecognized format clears it too rather than
					// failing the save of the rest of the form -- the value is
					// a `wp_date()` argument, so the allowlist is load-bearing.
					'date_format' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => static fn( $format ): string => sanitize_group_date_format( $format ),
					),
					'time_format' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => static fn( $format ): string => sanitize_group_time_format( $format ),
					),
					// The logo's attachment ID. 0 removes the logo.
					'site_logo'   => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 0,
					),
					// The cover image the hero shows beside the group's name. 0 removes it.
					'cover_image' => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 0,
					),
					// Core's site icon: the browser tab and home screen icon. 0 removes it.
					'site_icon'   => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 0,
					),
					'site_language' => array(
						'type'              => 'string',
						'required'          => false,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => static function ( $value ) {
							if ( ! is_string( $value ) ) {
								return new WP_Error(
									'wporg_groups_invalid_site_language',
									__( 'Choose a valid site language.', 'wordcamporg' ),
									array( 'status' => 400 )
								);
							}

							return sanitize_text_field( $value );
						},
					),
				),
			),
		)
	);
}

/**
 * Capability check for the group-info routes.
 */
function manage_group_settings_permissions_check(): bool {
	return current_user_can_manage_group_settings();
}

/**
 * Return the editable group details and location options.
 */
function get_group_info(): WP_REST_Response {
	return new WP_REST_Response(
		array(
			// Stored HTML-escaped; the form shows and sends them as typed.
			'title'         => html_entity_decode( get_option( 'blogname', '' ), ENT_QUOTES, 'UTF-8' ),
			'description'   => html_entity_decode( get_option( 'blogdescription', '' ), ENT_QUOTES, 'UTF-8' ),
			'location'      => get_location(),
			'countries'     => get_country_options(),
			'siteLanguage'  => get_site_language(),
			'siteLanguages' => get_site_language_options(),
			'dateFormat'    => get_date_format(),
			'timeFormat'    => get_time_format(),
			// Each choice ships with the example it renders, so the form can
			// offer "Tuesday, September 29" instead of `l, F j`. That is the
			// whole point of the setting (#2033).
			'dateChoices'   => build_choices( get_date_formats() ),
			'timeChoices'   => build_choices( get_time_formats() ),
			'logo'          => get_group_logo(),
			'cover'         => image_choice( get_cover_image_id() ),
			'icon'          => image_choice( (int) get_option( 'site_icon' ) ),
		)
	);
}

/**
 * An image, in the shape the settings form's image picker uses.
 *
 * An image that was deleted from the media library counts as none, so the
 * form offers to choose another.
 *
 * @param int $attachment_id Attachment ID, or 0.
 * @return array{id: int, url: string}
 */
function image_choice( int $attachment_id ): array {
	$url = $attachment_id ? wp_get_attachment_image_url( $attachment_id, 'medium' ) : false;

	return array(
		'id'  => $url ? $attachment_id : 0,
		'url' => (string) $url,
	);
}

/**
 * The image the front page hero shows as the group's cover, or 0 for none.
 *
 * Until organizers choose a cover or remove it, a site that was given a
 * static front page in wp-admin keeps that page's featured image, which is
 * what the hero showed before covers. Once they've chosen, the option holds
 * their choice, 0 included. The settings tab and the `groups-site` theme
 * both read this, so the field always shows what the hero shows.
 */
function get_cover_image_id(): int {
	$cover = get_option( COVER_IMAGE_OPTION );

	if ( false !== $cover ) {
		return (int) $cover;
	}

	if ( 'page' !== get_option( 'show_on_front' ) ) {
		return 0;
	}

	return (int) get_post_thumbnail_id( (int) get_option( 'page_on_front' ) );
}

/**
 * The group's logo, in the shape the settings form's image picker uses.
 *
 * Read the way core's Site Logo block reads it, so a logo set in the Site
 * Editor shows up here too.
 *
 * @return array{id: int, url: string}
 */
function get_group_logo(): array {
	return image_choice( (int) get_theme_mod( 'custom_logo' ) );
}

/**
 * Check a submitted site icon.
 *
 * Browsers and phones show the icon square, and core asks for at least
 * 512 × 512 pixels so it stays sharp on a home screen. The media library
 * picker can't crop, so anything else is refused rather than squashed.
 *
 * @param int $attachment_id Attachment ID.
 * @return true|WP_Error
 */
function validate_site_icon( int $attachment_id ) {
	$meta   = wp_get_attachment_metadata( $attachment_id );
	$width  = (int) ( $meta['width'] ?? 0 );
	$height = (int) ( $meta['height'] ?? 0 );

	if ( ! wp_attachment_is_image( $attachment_id ) || $width !== $height || $width < 512 ) {
		return new WP_Error(
			'wporg_groups_invalid_site_icon',
			__( 'The site icon must be a square image, at least 512 × 512 pixels.', 'wordcamporg' ),
			array( 'status' => 400 )
		);
	}

	return true;
}

/**
 * Normalize a submitted group date format. See `Event_Date_Format\sanitize_format()`.
 *
 * @param mixed $format Submitted format.
 */
function sanitize_group_date_format( $format ): string {
	return \WordCamp\Groups\Frontend\Event_Date_Format\sanitize_format( $format, get_date_formats() );
}

/**
 * Normalize a submitted group time format. See `Event_Date_Format\sanitize_format()`.
 *
 * @param mixed $format Submitted format.
 */
function sanitize_group_time_format( $format ): string {
	return \WordCamp\Groups\Frontend\Event_Date_Format\sanitize_format( $format, get_time_formats() );
}

/**
 * Only fields present in the request are written.
 *
 * @return WP_Error|WP_REST_Response
 */
function update_group_info( WP_REST_Request $request ) {
	$title             = $request->get_param( 'title' );
	$description       = $request->get_param( 'description' );
	$has_location      = $request->has_param( 'location' );
	$has_site_language = $request->has_param( 'site_language' );
	$location          = null;
	$site_language     = null;

	// An empty group name is not recoverable from this UI: the next load
	// returns the blank value, so there is nothing left to restore it from.
	// Checked after sanitization, because `sanitize_text_field()` can empty
	// an input that was not empty when it was sent.
	if ( null !== $title && '' === trim( $title ) ) {
		return new WP_Error( 'wporg_groups_empty_group_name', 'Group name is required.', array( 'status' => 400 ) );
	}

	if ( $has_location ) {
		$location = $request->get_param( 'location' );

		if ( null !== $location ) {
			$location = normalize_location( $location );

			if ( is_wp_error( $location ) ) {
				return $location;
			}
		}
	}

	if ( $has_site_language ) {
		$raw_site_language = $request->get_param( 'site_language' );

		if ( ! is_string( $raw_site_language ) ) {
			return new WP_Error(
				'wporg_groups_invalid_site_language',
				__( 'Choose a valid site language.', 'wordcamporg' ),
				array( 'status' => 400 )
			);
		}

		$site_language = validate_site_language( $raw_site_language );

		if ( is_wp_error( $site_language ) ) {
			return $site_language;
		}
	}

	$has_site_logo = $request->has_param( 'site_logo' );
	$site_logo     = (int) $request->get_param( 'site_logo' );

	if ( $has_site_logo && $site_logo && ! wp_attachment_is_image( $site_logo ) ) {
		return new WP_Error(
			'wporg_groups_invalid_site_logo',
			__( 'Choose an image from the media library for the logo.', 'wordcamporg' ),
			array( 'status' => 400 )
		);
	}

	$has_cover_image = $request->has_param( 'cover_image' );
	$cover_image     = (int) $request->get_param( 'cover_image' );

	if ( $has_cover_image && $cover_image && ! wp_attachment_is_image( $cover_image ) ) {
		return new WP_Error(
			'wporg_groups_invalid_cover_image',
			__( 'Choose an image from the media library for the cover image.', 'wordcamporg' ),
			array( 'status' => 400 )
		);
	}

	$has_site_icon = $request->has_param( 'site_icon' );
	$site_icon     = (int) $request->get_param( 'site_icon' );

	if ( $has_site_icon && $site_icon ) {
		$valid_icon = validate_site_icon( $site_icon );

		if ( is_wp_error( $valid_icon ) ) {
			return $valid_icon;
		}
	}

	if ( null !== $title ) {
		update_option( 'blogname', $title );
	}

	if ( null !== $description ) {
		update_option( 'blogdescription', $description );
	}

	if ( $has_site_language ) {
		save_site_language( $site_language );
	}

	if ( $has_site_logo ) {
		// Core's own option, which its Site Logo block and the Site Editor use.
		if ( $site_logo ) {
			update_option( 'site_logo', $site_logo );
		} else {
			delete_option( 'site_logo' );
		}
	}

	if ( $has_cover_image ) {
		if ( $cover_image ) {
			update_option( COVER_IMAGE_OPTION, $cover_image );
		} else {
			// Kept as 0 rather than deleted, so a static front page's
			// featured image doesn't come back. See `get_cover_image_id()`.
			update_option( COVER_IMAGE_OPTION, 0 );
		}
	}

	if ( $has_site_icon ) {
		if ( $site_icon ) {
			update_option( 'site_icon', $site_icon );
		} else {
			delete_option( 'site_icon' );
		}

		// Set or removed here, the icon is the organizers' choice from now on.
		update_option( SITE_ICON_CHOSEN_OPTION, true );
	}

	if ( $request->has_param( 'date_format' ) ) {
		set_date_format( (string) $request->get_param( 'date_format' ) );
	}

	if ( $request->has_param( 'time_format' ) ) {
		set_time_format( (string) $request->get_param( 'time_format' ) );
	}

	if ( $has_location ) {
		if ( null === $location ) {
			clear_location();
		} else {
			save_location( $location );
		}
	}

	return get_group_info();
}

/**
 * Capability check for routes that only need the site-level organizer gate.
 *
 * The REST request is authenticated via cookies + nonce (the JS app sends
 * the standard `X-WP-Nonce` header through `wp.apiFetch`), so by the time
 * this callback fires WordPress already knows who the user is.
 */
function manage_events_permissions_check(): bool {
	return current_user_can_manage_events();
}

/**
 * Capability check for reading form defaults, an existing event, or a
 * template for a new one.
 *
 * A template only needs to be an event the user can read, not edit: any
 * organizer in the group can start from any published event (#1892). The
 * result is a new event, so it needs the same capability as creating one.
 */
function event_form_data_permissions_check( WP_REST_Request $request ): bool {
	if ( ! current_user_can_manage_events() ) {
		return false;
	}

	$event_id    = (int) $request->get_param( 'event_id' );
	$template_id = (int) $request->get_param( 'template_id' );

	if ( $event_id > 0 && $template_id > 0 ) {
		return false;
	}

	if ( $event_id > 0 ) {
		return current_user_can_edit_event( $event_id );
	}

	if ( $template_id > 0 ) {
		return current_user_can_create_event() && is_event_template( $template_id );
	}

	return current_user_can_create_event();
}

/**
 * Capability check for listing the events a new one can start from.
 */
function event_templates_permissions_check(): bool {
	return current_user_can_manage_events() && current_user_can_create_event();
}

/**
 * Whether an event can be used as a template for a new one.
 *
 * Only published events: a draft is someone's unfinished work, and the
 * modal already offers the user's own drafts separately. A password-protected
 * event only once its password is entered, or to someone who can edit it,
 * since `read_post` doesn't check the password.
 */
function is_event_template( int $event_id ): bool {
	$post = get_post( $event_id );

	return $post
		&& Event::POST_TYPE === $post->post_type
		&& 'publish' === $post->post_status
		&& current_user_can( 'read_post', $event_id )
		&& ( ! post_password_required( $post ) || current_user_can( 'edit_post', $event_id ) );
}

/**
 * Whether the current user can copy an event into a new one (#2398).
 *
 * A copy starts a new event, so it's offered on any event that could be a
 * template, including one the user can't edit.
 */
function current_user_can_copy_event( int $event_id ): bool {
	return current_user_can_manage_events()
		&& current_user_can_create_event()
		&& is_event_template( $event_id );
}

/**
 * Capability check for creating and immediately publishing an event.
 */
function create_event_permissions_check(): bool {
	return current_user_can_manage_events()
		&& current_user_can_create_event()
		&& current_user_can_publish_event();
}

/**
 * Capability check for saving an event draft.
 */
function save_draft_permissions_check( WP_REST_Request $request ): bool {
	if ( ! current_user_can_manage_events() ) {
		return false;
	}

	$draft_id = (int) $request->get_param( 'id' );
	if ( $draft_id > 0 ) {
		return current_user_can_edit_event( $draft_id );
	}

	return current_user_can_create_event();
}

/**
 * Capability check for updating an existing event into a published state.
 */
function publish_existing_event_permissions_check( WP_REST_Request $request ): bool {
	$event_id = (int) $request->get_param( 'id' );

	return current_user_can_manage_events()
		&& $event_id > 0
		&& current_user_can_edit_event( $event_id )
		&& current_user_can_publish_event( $event_id );
}

/**
 * Capability check for the RSVP route — mirrors the gate GatherPress's own
 * RSVP endpoint applies.
 */
function rsvp_permissions_check( WP_REST_Request $request ): bool {
	return is_user_logged_in() && Event::can_read_rsvps( (int) $request->get_param( 'id' ) );
}

/**
 * POST /event/{id}/rsvp
 *
 * RSVP the current user, storing their answers to the event's custom
 * registration questions on the same request.
 *
 * This exists rather than posting answers to GatherPress's RSVP endpoint and
 * then storing them in a follow-up call, because a required question has to be
 * able to *block* the RSVP. Splitting it in two would leave an RSVP recorded
 * with the answers rejected — exactly the "the RSVP data is wrong" failure the
 * feature is meant to prevent.
 *
 * @return WP_Error|WP_REST_Response
 */
function save_rsvp( WP_REST_Request $request ) {
	$event_id = (int) $request->get_param( 'id' );
	$status   = (string) $request->get_param( 'status' );
	$post     = get_post( $event_id );

	if ( ! $post || Event::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
		return new WP_Error( 'wporg_groups_invalid_event', 'Invalid event ID', array( 'status' => 404 ) );
	}

	// Lets an occurrence-aware integration (e.g. recurring events) resolve and
	// validate which occurrence this RSVP targets before the comment is saved,
	// so it can be mapped to that occurrence rather than left unscoped.
	$context_error = apply_filters( 'wporg_groups_frontend_before_rsvp', null, $event_id, $request );
	if ( is_wp_error( $context_error ) ) {
		return $context_error;
	}

	// The join below fails for a banned person, but the RSVP would still be saved.
	$ban_error = Member_Bans\check_rsvp( get_current_user_id(), $status );
	if ( is_wp_error( $ban_error ) ) {
		return $ban_error;
	}

	$event = new Event( $event_id );
	$rsvp  = new Rsvp( $event_id );

	// The gate is whether RSVP is switched on for this event — without it
	// `Rsvp::save()` is a no-op that would otherwise look like success.
	if ( ! $rsvp->is_enabled() ) {
		return new WP_Error( 'wporg_groups_rsvp_unavailable', 'Registration is not available for this event.', array( 'status' => 400 ) );
	}

	// GatherPress closes RSVPs to a canceled event in its own route; this one bypasses that.
	if ( ( new Event_Status( $event_id ) )->is_canceled() ) {
		return new WP_Error( 'wporg_groups_event_canceled', 'This event has been canceled.', array( 'status' => 400 ) );
	}

	if ( $event->has_event_past() ) {
		return new WP_Error( 'wporg_groups_event_past', 'This event has already happened.', array( 'status' => 400 ) );
	}

	$user_id         = get_current_user_id();
	$existing_rsvp   = $rsvp->get( $user_id );
	$existing_status = $existing_rsvp['status'] ?? '';
	$existing_guests = 'attending' === $existing_status ? (int) ( $existing_rsvp['guests'] ?? 0 ) : 0;
	$guest_limit     = max( 0, (int) get_post_meta( $event_id, 'gatherpress_guest_limit', true ) );
	$has_guests      = $request->has_param( 'guests' );

	// Guests only apply while attending. Clamp to `gatherpress_guest_limit`
	// before calling `Rsvp::save()`, because GatherPress checks capacity with
	// the raw guest count before capping it. Omitting `guests` keeps the
	// stored count; lowering `gatherpress_guest_limit` leaves existing guests
	// counted until the attendee edits their RSVP.
	if ( 'attending' !== $status ) {
		$guests = 0;
	} elseif ( $has_guests ) {
		$requested_guests = absint( $request->get_param( 'guests' ) );
		// Keep a previously allowed count when it isn't being changed, even if
		// the organizer lowered the guest limit since.
		$guests = ( 'attending' === $existing_status && $requested_guests === $existing_guests )
			? $existing_guests
			: min( $requested_guests, $guest_limit );
	} else {
		$guests = $existing_guests;
	}

	$window_error = RSVP_Window\check_rsvp( $event_id, $status, $user_id, $has_guests ? $guests : null );
	if ( is_wp_error( $window_error ) ) {
		return $window_error;
	}

	$questions = get_questions( $event_id );

	// Only the questions this request actually submitted are applied on top of
	// what's already stored, so a stale form can't blank out answers it never
	// rendered. Required questions are checked against that merged result.
	$submitted = sanitize_answers( $questions, $request->get_param( 'answers' ) );
	$answers   = merge_answers( get_user_answers( $event_id, $user_id ), $submitted );

	if ( 'attending' === $status ) {
		$missing = get_missing_required( $questions, $answers );

		if ( $missing ) {
			return new WP_Error(
				'wporg_groups_missing_answers',
				sprintf(
					/* translators: %s: comma-separated list of question labels. */
					__( 'Please answer: %s', 'wordcamporg' ),
					implode( ', ', $missing )
				),
				array( 'status' => 400 )
			);
		}
	}

	// Group sites are open to join, and RSVPing is the point at which someone
	// becomes a member — same as GatherPress's own endpoint and our
	// /members/join route.
	if ( ! is_user_member_of_blog( $user_id ) ) {
		Member_Joined\with_source(
			Member_Joined\SOURCE_RSVP,
			static function () use ( $user_id ) {
				return add_user_to_blog( get_current_blog_id(), $user_id, 'subscriber' );
			}
		);
	}

	$capacity = (int) get_post_meta( $event_id, 'gatherpress_capacity', true );

	// When an existing attendee asks for more guests than remaining seats,
	// GatherPress silently keeps their previous guest count. Reject before
	// saving so the UI does not report success.
	if ( 'attending' === $status && 'attending' === $existing_status && $guests > $existing_guests && $capacity > 0 ) {
		$attending_count = (int) ( $rsvp->responses()['attending']['count'] ?? 0 );
		$spots_left      = max( 0, $capacity - $attending_count );

		if ( $guests - $existing_guests > $spots_left ) {
			return guests_capacity_error( $spots_left );
		}
	}

	$record     = $rsvp->save( $user_id, $status, 0, $guests );
	$comment_id = (int) ( $record['comment_id'] ?? 0 );

	if ( ! $comment_id ) {
		return new WP_Error(
			'wporg_groups_rsvp_failed',
			'Your attendance could not be saved.',
			array( 'status' => 500 )
		);
	}

	if (
		'attending' === $status &&
		'attending' === $existing_status &&
		'attending' === ( $record['status'] ?? '' ) &&
		$guests > $existing_guests &&
		(int) ( $record['guests'] ?? 0 ) < $guests &&
		$capacity > 0
	) {
		$attending_count = (int) ( $rsvp->responses()['attending']['count'] ?? 0 );
		$spots_left      = max( 0, $capacity - $attending_count );

		return guests_capacity_error( $spots_left );
	}

	// Answers belong to an attendance, not to a declined invitation — a
	// cancelled RSVP drops them. Keyed off the *requested* status, not the
	// saved one: a full event downgrades `attending` to `waiting_list`, and
	// `check_waiting_list()` later promotes the RSVP without ever restoring
	// answers deleted here.
	save_answers( $comment_id, 'attending' === $status ? $answers : array() );

	return new WP_REST_Response(
		array(
			'success'           => true,
			'status'            => $record['status'] ?? 'no_status',
			'guests'            => (int) ( $record['guests'] ?? 0 ),
			'responses'         => $rsvp->responses(),
			// Empty for everyone the link isn't for, on exactly the terms the
			// online-event block renders it with. Sent so an RSVP made without
			// a reload can reveal or withdraw the meeting link in place (#2094).
			'online_event_link' => $event->maybe_get_online_event_link(),
		)
	);
}

/**
 * Build an error when an existing attendee asks for more guests than the
 * remaining event capacity allows.
 *
 * @param int $spots_left Remaining spots on the event.
 * @return WP_Error
 */
function guests_capacity_error( int $spots_left ): WP_Error {
	$message = $spots_left > 0
		? sprintf(
			/* translators: %s: number of spots left. */
			_n(
				'There is only room for %s more guest.',
				'There is only room for %s more guests.',
				$spots_left,
				'wordcamporg'
			),
			number_format_i18n( $spots_left )
		)
		: __( 'There is no room for more guests.', 'wordcamporg' );

	return new WP_Error( 'wporg_groups_guests_limit_reached', $message, array( 'status' => 400 ) );
}

/**
 * Whether the current user can create a GatherPress event on this site.
 */
function current_user_can_create_event(): bool {
	$post_type_object = get_post_type_object( Event::POST_TYPE );
	$capability       = $post_type_object->cap->create_posts ?? 'edit_posts';

	return current_user_can( $capability );
}

/**
 * Whether the current user can edit a specific GatherPress event.
 */
function current_user_can_edit_event( int $event_id ): bool {
	$post = get_post( $event_id );

	return $post
		&& Event::POST_TYPE === $post->post_type
		&& current_user_can( 'edit_post', $event_id );
}

/**
 * Whether the current user can publish GatherPress events.
 */
function current_user_can_publish_event( int $event_id = 0 ): bool {
	if ( $event_id > 0 ) {
		return current_user_can( 'publish_post', $event_id );
	}

	$post_type_object = get_post_type_object( Event::POST_TYPE );
	$capability       = $post_type_object->cap->publish_posts ?? 'publish_posts';

	return current_user_can( $capability );
}

/**
 * Whether the current user may use an attachment as an event's featured
 * image. Mirrors core's own visibility rules for attachments (public/
 * inherited attachments readable by anyone, private ones only by their
 * owner or users with `read_private_posts`) so a group organizer can't
 * point their event at another user's private/unattached media just by
 * guessing its ID.
 */
function current_user_can_use_attachment( int $attachment_id ): bool {
	return 'attachment' === get_post_type( $attachment_id )
		&& current_user_can( 'read_post', $attachment_id );
}

/**
 * Permissive arg schema for draft save — title is optional, time formats
 * are checked-but-not-required so the JS can autosave a half-filled form.
 */
function draft_args_schema(): array {
	$schema                           = event_args_schema();
	$schema['title']['required']      = false;
	$schema['date']['required']       = false;
	$schema['time_start']['required'] = false;
	$schema['time_end']['required']   = false;

	// A copy (#2398) has no date until the organizer picks one, and its
	// draft is saved without one in the meantime; see `save_draft()`.
	$validate_date                       = $schema['date']['validate_callback'];
	$schema['date']['validate_callback'] = static fn( $param ) => '' === $param || $validate_date( $param );

	return $schema;
}

/**
 * Argument schema shared between POST /event and POST /event/{id}.
 */
function event_args_schema(): array {
	$args = array(
		'title'             => array(
			'type'              => 'string',
			'required'          => true,
			'sanitize_callback' => 'sanitize_text_field',
		),
		'description'       => array(
			// Serialised block markup. `wp_kses_post()` sanitizes the HTML,
			// but it knows nothing about block names -- the allowed-block set
			// is enforced separately, in `build_post_content()`.
			'type'     => 'string',
			'required' => false,
			'default'  => '',
		),
		'date'              => array(
			'type'              => 'string',
			'required'          => true,
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => static function ( $param ) {
				return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $param );
			},
		),
		'time_start'        => array(
			'type'              => 'string',
			'required'          => true,
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => static function ( $param ) {
				return (bool) preg_match( '/^\d{2}:\d{2}$/', (string) $param );
			},
		),
		'time_end'          => array(
			'type'              => 'string',
			'required'          => true,
			'sanitize_callback' => 'sanitize_text_field',
			'validate_callback' => static function ( $param ) {
				return (bool) preg_match( '/^\d{2}:\d{2}$/', (string) $param );
			},
		),
		'venue_id'          => array(
			'type'              => 'integer',
			'required'          => false,
			'default'           => 0,
			'sanitize_callback' => 'absint',
		),
		'is_online'         => array(
			'type'              => 'boolean',
			'required'          => false,
			'default'           => false,
			'sanitize_callback' => 'rest_sanitize_boolean',
		),
		'online_event_link' => array(
			'type'              => 'string',
			'required'          => false,
			'default'           => '',
			'sanitize_callback' => 'esc_url_raw',
		),
		'new_venue_name'    => array(
			'type'              => 'string',
			'required'          => false,
			'default'           => '',
			'sanitize_callback' => 'sanitize_text_field',
		),
		'new_venue_address' => array(
			'type'              => 'string',
			'required'          => false,
			'default'           => '',
			'sanitize_callback' => 'sanitize_text_field',
		),
		'featured_image_id' => array(
			'type'              => 'integer',
			'required'          => false,
			'default'           => 0,
			'sanitize_callback' => 'absint',
		),
		// The timezone the event is scheduled in. Unrecognized values
		// sanitize to '', which the write paths read as "use the site's own
		// zone" -- the behaviour every event had before there was a control
		// for this.
		'timezone'          => array(
			'type'              => 'string',
			'required'          => false,
			'default'           => '',
			'sanitize_callback' => 'WordCamp\\Groups\\Frontend\\Event_Timezone\\sanitize',
		),
		// The language the event is run in, as a CLDR language subtag.
		// `sanitize_language_code()` drops anything unrecognized to '', so a
		// stale or malformed code clears the field rather than rejecting the
		// save of everything else on the form.
		'language'          => array(
			'type'              => 'string',
			'required'          => false,
			'default'           => '',
			'sanitize_callback' => 'WordCamp\\Groups\\Frontend\\Event_Language\\sanitize_code',
		),
		// The "How to find us" note under the venue (#2505). No `default`,
		// like the topics: an absent parameter leaves the note alone.
		// `sanitize()` keeps it plain text and caps its length.
		'directions'        => array(
			'type'              => 'string',
			'required'          => false,
			'sanitize_callback' => 'WordCamp\\Groups\\Frontend\\Event_Directions\\sanitize',
		),
		// Photos, recording and slides links and a recap for after the event
		// (#2502). No `default`, like the note above: an absent parameter
		// leaves them alone. `sanitize()` keeps only http(s) links and plain text.
		'resources'         => array(
			'type'              => 'object',
			'required'          => false,
			'sanitize_callback' => 'WordCamp\\Groups\\Frontend\\Event_Resources\\sanitize',
		),
		// The date of a series the form was opened from. The resources above
		// are saved for that date, and the response links back to it; every
		// other field is the whole series'.
		'recurrence_id'     => array(
			'type'              => 'string',
			'required'          => false,
			'sanitize_callback' => 'sanitize_text_field',
		),
		// Topic names, free-form. No `default`, for the same reason the
		// questions below have none: an absent parameter leaves the event's
		// topics alone. `set_event_topics()` trims, dedupes and caps them.
		'topics'            => array(
			'type'     => 'array',
			'required' => false,
			'items'    => array( 'type' => 'string' ),
		),
		// Host user IDs. No `default`, like the topics: an absent parameter
		// leaves the hosts alone. `set_event_hosts()` keeps group members only.
		'hosts'             => array(
			'type'     => 'array',
			'required' => false,
			'items'    => array( 'type' => 'integer' ),
		),
		// Speaker user IDs, the same way as the hosts: an absent parameter
		// leaves them alone, and `set_event_speakers()` keeps members only.
		'speakers'          => array(
			'type'     => 'array',
			'required' => false,
			'items'    => array( 'type' => 'integer' ),
			// Well above `MAX_SPEAKERS`, so a longer list from before the cap
			// is trimmed rather than rejected, but bounds the member lookups.
			'maxItems' => 100,
		),
		// The attendee limit, 0 for none. No `default`, like the topics: an
		// absent parameter leaves the limit alone.
		'capacity'          => array(
			'type'              => 'integer',
			'required'          => false,
			'minimum'           => 0,
			'sanitize_callback' => 'absint',
		),
		// The most guests each attendee may bring, 0 for none (#2394). No
		// `default`, like the capacity: an absent parameter leaves it alone.
		'guest_limit'       => array(
			'type'              => 'integer',
			'required'          => false,
			'minimum'           => 0,
			'sanitize_callback' => 'absint',
		),
		// When RSVPs open and close, in seconds before the start (#2397).
		// Null clears the setting; an absent parameter leaves it alone.
		'rsvp_opens_before'  => array(
			'type'     => array( 'integer', 'null' ),
			'required' => false,
			'minimum'  => 0,
			'maximum'  => RSVP_Window\MAX_BEFORE,
		),
		'rsvp_closes_before' => array(
			'type'     => array( 'integer', 'null' ),
			'required' => false,
			'minimum'  => 0,
			'maximum'  => RSVP_Window\MAX_BEFORE,
		),
		// Custom registration questions. Deliberately has no `default` — an
		// absent parameter means "leave the existing questions alone", which
		// an empty-array default would turn into "delete them all".
		'rsvp_questions'    => array(
			'type'     => 'array',
			'required' => false,
			'items'    => array(
				'type'       => 'object',
				'properties' => array(
					'id'       => array( 'type' => 'string' ),
					'label'    => array( 'type' => 'string' ),
					'required' => array( 'type' => 'boolean' ),
				),
			),
		),
	);

	/**
	 * Filters the arguments accepted by the frontend event endpoints.
	 *
	 * @param array $args REST argument schema.
	 */
	return apply_filters( 'wporg_groups_frontend_event_args_schema', $args );
}

/**
 * Write the event's custom registration questions, if the request carried any.
 *
 * @param int             $event_id Saved event post ID.
 * @param WP_REST_Request $request  The create/update/draft request.
 */
function maybe_save_rsvp_questions( int $event_id, WP_REST_Request $request ): void {
	$questions = $request->get_param( 'rsvp_questions' );

	if ( is_array( $questions ) ) {
		save_questions( $event_id, $questions );
	}
}

/**
 * Write the event's topics, if the request carried any.
 *
 * @param int             $event_id Saved event post ID.
 * @param WP_REST_Request $request  The create/update/draft request.
 */
function maybe_save_topics( int $event_id, WP_REST_Request $request ): void {
	$topics = $request->get_param( 'topics' );

	if ( is_array( $topics ) ) {
		set_event_topics( $event_id, $topics );
	}
}

/**
 * Write the event's hosts, if the request carried any.
 *
 * @param int             $event_id Saved event post ID.
 * @param WP_REST_Request $request  The create/update/draft request.
 */
function maybe_save_hosts( int $event_id, WP_REST_Request $request ): void {
	$hosts = $request->get_param( 'hosts' );

	if ( is_array( $hosts ) ) {
		set_event_hosts( $event_id, $hosts );
	}
}

/**
 * Write the event's speakers, if the request carried any.
 *
 * @param int             $event_id Saved event post ID.
 * @param WP_REST_Request $request  The create/update/draft request.
 */
function maybe_save_speakers( int $event_id, WP_REST_Request $request ): void {
	$speakers = $request->get_param( 'speakers' );

	if ( is_array( $speakers ) ) {
		set_event_speakers( $event_id, $speakers );
	}
}

/**
 * Write the event's attendee limit, if the request carried one (#2254).
 *
 * GatherPress enforces it: an RSVP past the limit goes on the waiting list,
 * and 0 means no limit. Its own waiting-list check runs on `save_post`,
 * before this, against the old limit, so a raised limit promotes people off
 * the waiting list here.
 *
 * @param int             $event_id Saved event post ID.
 * @param WP_REST_Request $request  The create/update/draft request.
 */
function maybe_save_capacity( int $event_id, WP_REST_Request $request ): void {
	$capacity = $request->get_param( 'capacity' );

	if ( null === $capacity ) {
		return;
	}

	update_post_meta( $event_id, 'gatherpress_capacity', absint( $capacity ) );

	// A series takes RSVPs one date at a time, so the limit applies to each
	// date. Without a date in context GatherPress would count every date's
	// attendees against it at once, so check each upcoming date on its own.
	if ( class_exists( Occurrences::class ) && apply_filters( 'wporg_groups_frontend_is_recurring_event', false, $event_id ) ) {
		$previous = Context::get();

		foreach ( Occurrences::all( $event_id ) as $occurrence ) {
			if ( 'cancelled' === $occurrence->status ) {
				continue;
			}

			Context::set( $occurrence );
			( new Rsvp( $event_id ) )->check_waiting_list();
		}

		Context::set( $previous );

		return;
	}

	( new Rsvp( $event_id ) )->check_waiting_list();
}

/**
 * Write the event's guest limit, if the request carried one.
 *
 * @param int             $event_id Saved event post ID.
 * @param WP_REST_Request $request  The create/update/draft request.
 */
function maybe_save_guest_limit( int $event_id, WP_REST_Request $request ): void {
	$guest_limit = $request->get_param( 'guest_limit' );

	if ( null === $guest_limit ) {
		return;
	}

	update_post_meta( $event_id, 'gatherpress_guest_limit', absint( $guest_limit ) );
}

/**
 * Read an existing event's values into the event form's fields.
 *
 * @param int $event_id The event post ID.
 *
 * @return array Form fields; keys the event has no value for are left out.
 */
function get_existing_event_fields( int $event_id ): array {
	$fields = array();

	// Decoded because the stored title is entity-encoded (see `wcorg_sanitize_plain_text()`) and
	// this pre-fills a text input, not HTML. Matches the other two read sites, `list_drafts()`
	// and the venue list below. Re-saving the decoded value encodes it back to the same bytes.
	$fields['title'] = html_entity_decode( (string) get_post_field( 'post_title', $event_id ) );
	// Hand the editor only the description-prose blocks so it doesn't
	// trip on the GatherPress metadata blocks (event-date, venue, RSVP,
	// etc.) it has no way to render. The save path puts the metadata
	// blocks back in `build_post_content()`.
	$fields['description'] = extract_description_blocks( $event_id );

	$start = (string) get_post_meta( $event_id, 'gatherpress_datetime_start', true );
	$end   = (string) get_post_meta( $event_id, 'gatherpress_datetime_end', true );

	if ( preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})/', $start, $m ) ) {
		$fields['date']       = $m[1];
		$fields['time_start'] = $m[2];
	}
	if ( preg_match( '/^\d{4}-\d{2}-\d{2} (\d{2}:\d{2})/', $end, $m ) ) {
		$fields['time_end'] = $m[1];
	}

	// A draft saved without a date keeps it unset, along with its times.
	// This wins over the stored datetimes: GatherPress fills in a default
	// one for an event saved without, at the end of the request. A real
	// date, saved through this form, removes it.
	$undated = get_post_meta( $event_id, UNDATED_SCHEDULE_META, true );
	if ( is_array( $undated ) ) {
		$fields = array_merge( $fields, array( 'date' => '' ), $undated );
	}

	$fields['venue_id']          = get_event_venue_post_id( $event_id );
	$fields['is_online']         = ( new Event( $event_id ) )->is_online();
	$fields['online_event_link'] = (string) get_post_meta(
		$event_id,
		'gatherpress_online_event_link',
		true
	);

	// An event with no usable stored zone reads back as '', which the
	// form shows as the site default rather than as a blank option.
	$stored_timezone = get_event_timezone( $event_id );
	if ( '' !== $stored_timezone && ! isset( $fields['timezone'] ) ) {
		$fields['timezone'] = $stored_timezone;
	}

	// Not defaulted from the group's last event when editing: an existing
	// event with no language set has had that answered already, and
	// prefilling it would turn "unset" into a value the organizer never
	// chose on the next save.
	$fields['language'] = get_event_language( $event_id );

	// Carried into a new event started from this one too, with the venue
	// it describes the way into.
	$fields['directions'] = get_event_directions( $event_id );

	// Carried into a new event started from this one too, like the venue:
	// a group's recurring talk night is usually about the same things.
	$fields['topics'] = get_event_topics( $event_id );

	$fields['hosts'] = get_event_hosts_form_value( $event_id );

	// Carried into a copy, which is the same event on another day, but not
	// into an event started from a template; see `get_template_event_fields()`.
	$fields['speakers'] = get_event_speakers_form_value( $event_id );

	// Carried into a new event started from this one too: a group's venue
	// holds the same number of people next month.
	$fields['capacity'] = (int) get_post_meta( $event_id, 'gatherpress_capacity', true );

	// So is the guest limit (#2394).
	$fields['guest_limit'] = (int) get_post_meta( $event_id, 'gatherpress_guest_limit', true );

	// So is when RSVPs open and close, which is set relative to the start.
	$fields = array_merge( $fields, RSVP_Window\get_settings( $event_id ) );

	$thumb_id = (int) get_post_thumbnail_id( $event_id );
	if ( $thumb_id ) {
		$fields['featured_image_id']  = $thumb_id;
		$fields['featured_image_url'] = (string) wp_get_attachment_image_url( $thumb_id, 'medium' );
	}

	$fields['rsvp_questions'] = get_questions( $event_id );

	return $fields;
}

/**
 * Read a template event's values into the fields for a new event.
 *
 * Everything carries over except when it happens (#1892): the date and
 * start time stay the new-event defaults, and the template contributes only
 * its duration, applied to the default start.
 *
 * @param int   $template_id The event to start from.
 * @param array $defaults    The new-event defaults.
 *
 * @return array Form fields.
 */
function get_template_event_fields( int $template_id, array $defaults ): array {
	$fields = get_copied_event_fields( $template_id );

	$duration = get_event_duration_minutes( $template_id );

	// Hosts don't carry over: a new event is hosted by whoever creates it
	// until they say otherwise, the same as one started from scratch. Nor do
	// speakers: next month's talks are given by someone else.
	unset( $fields['date'], $fields['time_start'], $fields['time_end'], $fields['hosts'], $fields['speakers'] );

	if ( null !== $duration && preg_match( '/^(\d{2}):(\d{2})$/', (string) $defaults['time_start'], $m ) ) {
		$end_minutes        = ( (int) $m[1] * 60 + (int) $m[2] + $duration ) % ( 24 * 60 );
		$fields['time_end'] = sprintf( '%02d:%02d', intdiv( $end_minutes, 60 ), $end_minutes % 60 );
	}

	return $fields;
}

/**
 * Read an event's values into the fields for a copy of it (#2398).
 *
 * Unlike a template, a copy is the same event on another day: the time of
 * day and the hosts carry over too, and only the date is left for the
 * organizer to pick. The series, if any, isn't: a copy is a one-off.
 *
 * @param int $copy_id The event to copy.
 *
 * @return array Form fields.
 */
function get_copied_event_fields( int $copy_id ): array {
	$fields         = get_existing_event_fields( $copy_id );
	$fields['date'] = '';

	// A copy is a new event, so it can only name current members; one who
	// has left the group would be dropped on save, so don't show them.
	$fields['speakers'] = array_values(
		array_filter( $fields['speakers'], static fn( array $speaker ): bool => is_user_member_of_blog( $speaker['id'] ) )
	);

	// The language is a choice its organizer made, so it carries over like
	// the venue does. With none set, the new-event default stands.
	if ( '' === $fields['language'] ) {
		unset( $fields['language'] );
	}

	return $fields;
}

/**
 * An event's length in minutes, or null when its times can't be read.
 *
 * @param int $event_id The event post ID.
 */
function get_event_duration_minutes( int $event_id ): ?int {
	$start = strtotime( (string) get_post_meta( $event_id, 'gatherpress_datetime_start_gmt', true ) . ' UTC' );
	$end   = strtotime( (string) get_post_meta( $event_id, 'gatherpress_datetime_end_gmt', true ) . ' UTC' );

	if ( ! $start || ! $end || $end <= $start ) {
		return null;
	}

	return intdiv( $end - $start, 60 );
}

/**
 * GET /event-templates
 *
 * The group's published events for the create form's "Start from a past
 * event" picker, most recently set up first. Ordered by when they were
 * created rather than when they happen, like `get_most_recent_event_id()`:
 * a few events scheduled far ahead would otherwise push every event the
 * group actually ran off the list. Summaries only: the chosen one is loaded
 * through `GET /event-form-data?template_id=`.
 */
function list_event_templates(): WP_REST_Response {
	$events = get_posts(
		array(
			'post_type'     => Event::POST_TYPE,
			'post_status'   => 'publish',
			'numberposts'   => 30,
			'orderby'       => 'date',
			'order'         => 'DESC',
			'no_found_rows' => true,
		)
	);

	$out = array_map(
		static function ( $post ) {
			return array(
				'id'         => (int) $post->ID,
				'title'      => $post->post_title ? html_entity_decode( $post->post_title ) : '',
				'event_date' => (string) get_post_meta( $post->ID, 'gatherpress_datetime_start', true ),
			);
		},
		array_values( array_filter( $events, static fn( $post ) => is_event_template( (int) $post->ID ) ) )
	);

	return new WP_REST_Response( $out );
}

/**
 * GET /event-form-data
 *
 * Returns one combined payload so the modal only needs a single fetch on
 * open: defaults / existing values for the form, plus the venue list for
 * the dropdown.
 */
function get_event_form_data( WP_REST_Request $request ): WP_REST_Response {
	$event_id    = (int) $request->get_param( 'event_id' );
	$template_id = (int) $request->get_param( 'template_id' );

	$fields = get_default_event_data();

	$is_editing = $event_id > 0 && Event::POST_TYPE === get_post_type( $event_id );

	if ( $is_editing ) {
		$fields = array_merge( $fields, get_existing_event_fields( $event_id ) );
	} elseif ( $template_id > 0 && $request->get_param( 'copy' ) ) {
		$fields = array_merge( $fields, get_copied_event_fields( $template_id ) );
	} elseif ( $template_id > 0 ) {
		$fields = array_merge( $fields, get_template_event_fields( $template_id, $fields ) );
	} else {
		// On create, prefill the description with an empty paragraph block so
		// the inline editor opens with a usable starting point rather than a
		// completely blank canvas.
		$fields['description'] = "<!-- wp:paragraph -->\n<p></p>\n<!-- /wp:paragraph -->";
	}

	// Always include the keys so the JS code can read them without
	// `undefined` checks.
	$fields['featured_image_id']  = $fields['featured_image_id'] ?? 0;
	$fields['featured_image_url'] = $fields['featured_image_url'] ?? '';
	$fields['rsvp_questions']     = $fields['rsvp_questions'] ?? array();
	$fields['topics']             = $fields['topics'] ?? array();
	$fields['directions']         = $fields['directions'] ?? '';
	$fields['hosts']              = $fields['hosts'] ?? get_default_hosts();
	$fields['speakers']           = $fields['speakers'] ?? array();

	// Only when editing: the photos, recording and recap belong to the event
	// that happened, so a copy or a template starts without them.
	$fields['resources'] = $is_editing
		? get_event_resources_form_value( $event_id, (string) $request->get_param( 'recurrence_id' ) )
		: empty_resources();

	/**
	 * Filters the fields returned to the frontend event form.
	 *
	 * @param array $fields     Event form fields.
	 * @param int   $event_id   Requested event ID, or zero when creating.
	 * @param bool  $is_editing Whether an existing event is being edited.
	 */
	$fields = apply_filters( 'wporg_groups_frontend_event_form_fields', $fields, $event_id, $is_editing );

	$venues = array_map(
		static function ( $post ) {
			return array(
				'id'   => (int) $post->ID,
				'name' => html_entity_decode( get_the_title( $post ) ),
			);
		},
		get_posts(
			array(
				'post_type'     => Venue::POST_TYPE,
				'post_status'   => 'publish',
				'numberposts'   => 200,
				'orderby'       => 'title',
				'order'         => 'ASC',
				'no_found_rows' => true,
			)
		)
	);

	return new WP_REST_Response(
		array(
			'is_editing' => $is_editing,
			// A draft opened for editing is still published by its next
			// save, so the form offers what it offers a new event.
			'is_published' => $is_editing && 'publish' === get_post_status( $event_id ),
			'event_id'   => $is_editing ? $event_id : 0,
			'fields'     => $fields,
			'venues'     => $venues,
			// Grouped the way core's own timezone control groups them, so the
			// select reads as "Australia > Brisbane" rather than as one flat
			// list of 400-odd identifiers. Shipped with the rest of the form
			// payload rather than as its own request: the list is static per
			// locale, and the modal already opens on a single fetch.
			'timezones'  => get_timezone_choices(),
			// Shipped with the rest of the form payload rather than as its own
			// request: the list is static per locale, and the modal already
			// opens on a single fetch.
			'languages'  => array_map(
				static fn( string $code, string $name ): array => array(
					'code' => $code,
					'name' => $name,
				),
				array_keys( get_language_options() ),
				array_values( get_language_options() )
			),
			// The topics the group already uses, so organizers pick an
			// existing one rather than coining a near-duplicate.
			'topics'     => get_topic_suggestions(),
		)
	);
}

/**
 * GET /drafts — list every gatherpress_event currently in draft status.
 *
 * Returns lightweight summaries (id, title, last-modified, scheduled date)
 * so the modal's draft picker can render a list without one fetch per draft.
 */
function list_drafts(): WP_REST_Response {
	$drafts = get_posts(
		array(
			'post_type'     => Event::POST_TYPE,
			'post_status'   => 'draft',
			'numberposts'   => 50,
			'orderby'       => 'modified',
			'order'         => 'DESC',
			'no_found_rows' => true,
		)
	);

	$drafts = array_values(
		array_filter(
			$drafts,
			static function ( $post ) {
				return current_user_can_edit_event( (int) $post->ID );
			}
		)
	);

	$out = array_map(
		static function ( $post ) {
			return array(
				'id'           => (int) $post->ID,
				'title'        => $post->post_title ? html_entity_decode( $post->post_title ) : '',
				'modified_gmt' => $post->post_modified_gmt,
				'event_date'   => (string) get_post_meta( $post->ID, 'gatherpress_datetime_start', true ),
			);
		},
		$drafts
	);

	return new WP_REST_Response( $out );
}

/**
 * POST /draft           — create a new draft (autosave)
 * POST /draft/{id}      — update an existing draft (autosave)
 *
 * Both routes share this callback. Validation is intentionally loose so a
 * partially-filled form (e.g. just a title) can still be saved.
 */
function save_draft( WP_REST_Request $request ): WP_REST_Response {
	$draft_id = (int) $request->get_param( 'id' );

	$window_error = RSVP_Window\validate_settings( $draft_id, $request );
	if ( is_wp_error( $window_error ) ) {
		return rest_convert_error_to_response( $window_error );
	}

	$title       = trim( (string) $request->get_param( 'title' ) );
	$description = (string) $request->get_param( 'description' );
	$date        = (string) $request->get_param( 'date' );
	$time_start  = (string) $request->get_param( 'time_start' );
	$time_end    = (string) $request->get_param( 'time_end' );

	$post_args = array(
		'post_type'    => Event::POST_TYPE,
		'post_status'  => 'draft',
		// `sanitize_text_field()` is not enough on its own here. See `wcorg_sanitize_plain_text()`.
		'post_title'   => '' === $title ? __( '(Untitled draft)', 'wordcamporg' ) : wcorg_sanitize_plain_text( $title ),
		'post_content' => wp_kses_post( wp_unslash( $description ) ),
	);

	if ( $draft_id > 0 ) {
		$post_args['ID'] = $draft_id;
		$saved_id        = wp_update_post( $post_args, true );
	} else {
		$saved_id = wp_insert_post( $post_args, true );
	}

	if ( is_wp_error( $saved_id ) || ! $saved_id ) {
		return new WP_REST_Response(
			array( 'error' => 'Could not save draft.' ),
			500
		);
	}
	$saved_id = (int) $saved_id;

	// Datetimes — only persist if both ends are set; otherwise leave the
	// custom table row alone (it'll be created when the draft is published).
	if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date )
		&& preg_match( '/^\d{2}:\d{2}$/', $time_start )
		&& preg_match( '/^\d{2}:\d{2}$/', $time_end )
	) {
		clear_all_day( $saved_id );
		delete_post_meta( $saved_id, UNDATED_SCHEDULE_META );

		$event = new Event( $saved_id );
		$event->save_datetimes(
			array(
				'post_id'        => $saved_id,
				'datetime_start' => sprintf( '%s %s:00', $date, $time_start ),
				'datetime_end'   => sprintf( '%s %s:00', resolve_event_end_date( $date, $time_start, $time_end ), $time_end ),
				'timezone'       => storable_timezone( (string) $request->get_param( 'timezone' ) ),
			)
		);
		sync_block_editor_datetime( $saved_id );
	} elseif ( '' === $date
		&& preg_match( '/^\d{2}:\d{2}$/', $time_start )
		&& preg_match( '/^\d{2}:\d{2}$/', $time_end )
	) {
		update_post_meta(
			$saved_id,
			UNDATED_SCHEDULE_META,
			array(
				'time_start' => $time_start,
				'time_end'   => $time_end,
				'timezone'   => storable_timezone( (string) $request->get_param( 'timezone' ) ),
			)
		);
	}

	// Physical and online venues — same path as the publish flow.
	$venue_id = resolve_venue_id(
		array(
			'venue_id'          => (int) $request->get_param( 'venue_id' ),
			'new_venue_name'    => (string) $request->get_param( 'new_venue_name' ),
			'new_venue_address' => (string) $request->get_param( 'new_venue_address' ),
		)
	);
	sync_event_venue(
		$saved_id,
		$venue_id,
		(bool) $request->get_param( 'is_online' ),
		(string) $request->get_param( 'online_event_link' )
	);

	set_event_language( $saved_id, (string) $request->get_param( 'language' ) );
	maybe_save_topics( $saved_id, $request );
	maybe_save_directions( $saved_id, $request );
	maybe_save_resources( $saved_id, $request );
	maybe_save_hosts( $saved_id, $request );
	maybe_save_speakers( $saved_id, $request );
	maybe_save_capacity( $saved_id, $request );
	maybe_save_guest_limit( $saved_id, $request );
	RSVP_Window\save_settings( $saved_id, $request );

	// Featured image.
	$featured_image_id = (int) $request->get_param( 'featured_image_id' );
	if ( $featured_image_id > 0 && current_user_can_use_attachment( $featured_image_id ) ) {
		set_post_thumbnail( $saved_id, $featured_image_id );
	}

	/**
	 * Fires after a frontend event draft has been saved.
	 *
	 * @param int             $saved_id Saved draft ID.
	 * @param WP_REST_Request $request  REST request.
	 */
	do_action( 'wporg_groups_frontend_event_draft_saved', $saved_id, $request );

	maybe_save_rsvp_questions( $saved_id, $request );

	return new WP_REST_Response(
		array(
			'id'           => $saved_id,
			'title'        => get_the_title( $saved_id ),
			'saved_at_gmt' => current_time( 'mysql', true ),
		)
	);
}

/**
 * POST /draft/{id}/publish — promote a draft to a published event.
 *
 * The body has the same shape as POST /event so the user can edit any
 * field one last time before publishing without having to re-save the
 * draft first.
 */
function publish_draft( WP_REST_Request $request ) {
	$draft_id = (int) $request->get_param( 'id' );
	if ( $draft_id <= 0 ) {
		return new WP_Error( 'wporg_groups_invalid_draft', 'Invalid draft ID', array( 'status' => 404 ) );
	}
	return persist_event( $draft_id, $request );
}

/**
 * POST /event — create a new gatherpress_event.
 */
function create_event( WP_REST_Request $request ) {
	return persist_event( 0, $request );
}

/**
 * POST /event/{id} — update an existing gatherpress_event.
 */
function update_event( WP_REST_Request $request ) {
	$event_id = (int) $request->get_param( 'id' );
	if ( $event_id <= 0 ) {
		return new WP_Error( 'wporg_groups_invalid_event', 'Invalid event ID', array( 'status' => 404 ) );
	}
	return persist_event( $event_id, $request );
}

/**
 * Drop GatherPress's "All day" flag before the form saves an event's times.
 *
 * Since 0.36.0, `Event::save_datetimes()` snaps the start and end to 00:00:00
 * and 23:59:59 whenever `gatherpress_is_all_day` is set. The form has no
 * all-day field and always submits explicit times, so an event once ticked
 * "All day" in wp-admin would otherwise ignore every time typed here.
 *
 * @param int $event_id Event post ID.
 */
function clear_all_day( int $event_id ): void {
	delete_post_meta( $event_id, 'gatherpress_is_all_day' );
}

/**
 * Copy the schedule the form just saved into `gatherpress_datetime`.
 *
 * The block editor keeps an event's schedule in that meta, and GatherPress
 * rebuilds the schedule from it on every save. Left stale, it would put the
 * old date back the next time the event is saved anywhere else. An event
 * without it is left alone, since GatherPress then reads the fields
 * `Event::save_datetimes()` writes.
 *
 * @param int $event_id Event post ID.
 */
function sync_block_editor_datetime( int $event_id ): void {
	if ( empty( get_post_meta( $event_id, 'gatherpress_datetime', true ) ) ) {
		return;
	}

	$datetime = ( new Event( $event_id ) )->get_datetime();

	update_post_meta(
		$event_id,
		'gatherpress_datetime',
		wp_slash(
			wp_json_encode(
				array(
					'dateTimeStart' => $datetime['datetime_start'],
					'dateTimeEnd'   => $datetime['datetime_end'],
					'timezone'      => $datetime['timezone'],
				)
			)
		)
	);
}

/**
 * The spelling of a timezone that is safe to write to the events table.
 *
 * The form's control offers the values core's own `wp_timezone_choice()`
 * builds, and those spell a manual offset `UTC+10`. GatherPress's
 * `Event::save_datetimes()` normalizes that spelling only for the
 * `DateTimeZone` it computes the GMT columns with, and writes
 * `$fields['timezone']` through to `$wpdb->insert()` **raw** -- so `UTC+10`
 * is what lands in `gatherpress_events.timezone` and in the
 * `gatherpress_timezone` meta.
 *
 * `new DateTimeZone( 'UTC+10' )` throws: PHP accepts `+10:00`, not core's
 * display spelling. Every later read that builds a `DateTimeZone` from the
 * stored value therefore threw, and the one that matters catches and
 * returns null -- `Occurrences::master_datetime()`, which is what
 * `project()` needs before it can write a single occurrence row. A recurring
 * series saved with a manual offset got a 200 and no dates: no occurrence
 * selector, per-occurrence RSVP refused, "My upcoming events" showing only
 * the seed date, and cron re-projection failing silently forever (#2021).
 *
 * So canonicalize on the way in. `canonicalize()` maps core's spelling onto
 * the one the events table already uses elsewhere (`+10:00`, and `UTC` at
 * zero), and `get_stored_spellings()` maps it back onto the choice when the
 * form reads the event for editing, so the control still preselects.
 *
 * @param string $timezone Submitted timezone, in any spelling.
 * @return string A timezone `DateTimeZone` accepts.
 */
function storable_timezone( string $timezone ): string {
	return canonicalize_timezone( '' !== $timezone ? $timezone : wp_timezone_string() );
}

/**
 * Resolve the calendar date an event's end time falls on.
 *
 * The form only collects one date plus separate start/end times, so an
 * end time earlier than the start time means the event crosses midnight
 * — e.g. 22:00 to 01:00 ends the day after `$date`. `persist_event()`
 * rejects `time_start === time_end` as a zero-length event before
 * calling this; `save_draft()` allows it through (drafts are saved
 * permissively), in which case it is treated as a full 24-hour rollover
 * rather than a same-day, zero-length span.
 */
function resolve_event_end_date( string $date, string $time_start, string $time_end ): string {
	if ( $time_end > $time_start ) {
		return $date;
	}

	return gmdate( 'Y-m-d', strtotime( $date . ' +1 day' ) );
}

/**
 * Shared create/update path. Persists post + datetimes + venue assignment
 * and returns the saved event's id and permalink so the JS app can
 * navigate to it.
 */
function persist_event( int $event_id, WP_REST_Request $request ) {
	$schedule_editable = 0 === $event_id || 'publish' !== get_post_status( $event_id );
	$fields            = array(
		'title'             => (string) $request->get_param( 'title' ),
		'description'       => (string) $request->get_param( 'description' ),
		'date'              => (string) $request->get_param( 'date' ),
		'time_start'        => (string) $request->get_param( 'time_start' ),
		'time_end'          => (string) $request->get_param( 'time_end' ),
		'venue_id'          => (int) $request->get_param( 'venue_id' ),
		'is_online'         => (bool) $request->get_param( 'is_online' ),
		'online_event_link' => (string) $request->get_param( 'online_event_link' ),
		'new_venue_name'    => (string) $request->get_param( 'new_venue_name' ),
		'new_venue_address' => (string) $request->get_param( 'new_venue_address' ),
		'featured_image_id' => (int) $request->get_param( 'featured_image_id' ),
		'timezone'          => (string) $request->get_param( 'timezone' ),
		'language'          => (string) $request->get_param( 'language' ),
	);

	/**
	 * Filters frontend event request validation before anything is persisted.
	 *
	 * Extensions may return a WP_Error to reject their request fields.
	 *
	 * @param null|WP_Error   $error    Validation error, if any.
	 * @param WP_REST_Request $request  REST request.
	 * @param int             $event_id Existing event ID, or zero when creating.
	 */
	$validation_error = apply_filters( 'wporg_groups_frontend_validate_event_request', null, $request, $event_id );
	if ( is_wp_error( $validation_error ) ) {
		return $validation_error;
	}

	$window_error = RSVP_Window\validate_settings( $event_id, $request );
	if ( is_wp_error( $window_error ) ) {
		return $window_error;
	}

	if ( '' === trim( $fields['title'] ) ) {
		return new WP_Error( 'wporg_groups_missing_title', 'Title is required.', array( 'status' => 400 ) );
	}
	if ( ( 0 === $event_id || 'publish' !== get_post_status( $event_id ) ) && $fields['date'] < wp_date( 'Y-m-d' ) ) {
		return new WP_Error(
			'wporg_groups_past_event_date',
			__( 'Event date cannot be in the past.', 'wordcamporg' ),
			array( 'status' => 400 )
		);
	}
	if ( $fields['time_start'] === $fields['time_end'] ) {
		return new WP_Error( 'wporg_groups_bad_time_range', 'End time must be after start time.', array( 'status' => 400 ) );
	}

	$post_args = array(
		'post_type'    => Event::POST_TYPE,
		'post_status'  => 'publish',
		// The `title` arg's `sanitize_text_field()` is not enough on its own here. See
		// `wcorg_sanitize_plain_text()`. Applied at the write site rather than in the schema, so other
		// consumers of `$fields` still see the raw value.
		'post_title'   => wcorg_sanitize_plain_text( $fields['title'] ),
		'post_content' => build_post_content( $event_id, $fields['description'] ),
	);

	if ( $event_id > 0 ) {
		$post_args['ID'] = $event_id;
		$saved_id        = wp_update_post( $post_args, true );
	} else {
		$saved_id = wp_insert_post( $post_args, true );
	}

	if ( is_wp_error( $saved_id ) ) {
		return $saved_id;
	}
	$saved_id = (int) $saved_id;

	// Datetimes — pass through GatherPress's own writer. The submitted times
	// are wall-clock times in the chosen zone, not UTC, so the zone only
	// decides how they are stored and read back, never what the organizer
	// typed. An unrecognized or absent zone sanitizes to '' and falls back to
	// the site's own, which is what every event got before this was settable.
	$timezone = storable_timezone( $fields['timezone'] );
	$start    = sprintf( '%s %s:00', $fields['date'], $fields['time_start'] );
	$end      = sprintf( '%s %s:00', resolve_event_end_date( $fields['date'], $fields['time_start'], $fields['time_end'] ), $fields['time_end'] );

	clear_all_day( $saved_id );
	delete_post_meta( $saved_id, UNDATED_SCHEDULE_META );

	$event = new Event( $saved_id );
	$event->save_datetimes(
		array(
			'post_id'        => $saved_id,
			'datetime_start' => $start,
			'datetime_end'   => $end,
			'timezone'       => $timezone,
		)
	);
	sync_block_editor_datetime( $saved_id );

	// Physical and online venues.
	$venue_id = resolve_venue_id( $fields );
	sync_event_venue( $saved_id, $venue_id, $fields['is_online'], $fields['online_event_link'] );

	set_event_language( $saved_id, $fields['language'] );
	maybe_save_topics( $saved_id, $request );
	maybe_save_directions( $saved_id, $request );
	maybe_save_resources( $saved_id, $request );
	maybe_save_hosts( $saved_id, $request );
	maybe_save_speakers( $saved_id, $request );
	maybe_save_capacity( $saved_id, $request );
	maybe_save_guest_limit( $saved_id, $request );
	RSVP_Window\save_settings( $saved_id, $request );

	// Featured image — only if the current user is actually allowed to see
	// it (public/inherited attachments, or their own private uploads).
	if ( $fields['featured_image_id'] > 0 && current_user_can_use_attachment( $fields['featured_image_id'] ) ) {
		set_post_thumbnail( $saved_id, $fields['featured_image_id'] );
	} elseif ( 0 === $fields['featured_image_id'] && $event_id > 0 ) {
		// Explicit clear on edit.
		delete_post_thumbnail( $saved_id );
	}

	/**
	 * Fires after a frontend event has been published and its core fields saved.
	 *
	 * @param int             $saved_id          Saved event ID.
	 * @param WP_REST_Request $request           REST request.
	 * @param bool            $schedule_editable Whether the schedule was editable before this save.
	 */
	do_action( 'wporg_groups_frontend_event_saved', $saved_id, $request, $schedule_editable );

	maybe_save_rsvp_questions( $saved_id, $request );

	// Back to the date the form was opened from: a series' own URL shows its
	// next date, where what was just added to a past one isn't.
	$date = (string) resolve_event_date( $saved_id, (string) $request->get_param( 'recurrence_id' ) );

	return new WP_REST_Response(
		array(
			'id'        => $saved_id,
			'permalink' => get_entry_url( $saved_id, $date ),
			'title'     => get_the_title( $saved_id ),
		)
	);
}

/**
 * Build the new `post_content` for an event.
 *
 * On **create**, we trust the JS editor's serialised block markup verbatim.
 * On **edit**, we replace only the leading description blocks (paragraphs,
 * headings, lists, images) and leave any GatherPress metadata blocks
 * (event-date, venue, RSVP, etc.) intact so we don't clobber the seeded
 * event-rendering blocks the user might have customised in wp-admin.
 */
function build_post_content( int $event_id, string $description ): string {
	/*
	 * `wp_kses_post()` is the HTML gate; this is the block gate. They are not
	 * the same thing: kses knows nothing about block names, so it passes a
	 * `<!-- wp:embed -->` delimiter through untouched as the HTML comment it
	 * is. The editor's `allowedBlockTypes` only ever constrained what the UI
	 * would *insert*, so anything POSTing this route directly could store a
	 * block the editor cannot render -- and then `extract_description_blocks()`
	 * hid it on load while this function re-appended it on save, leaving an
	 * organizer with a block they could neither see nor remove (#2042).
	 *
	 * Filtering here closes both halves, and keeps the two allowlists honest:
	 * what the server accepts is exactly what the editor can show.
	 */
	$description = serialize_blocks(
		filter_to_description_blocks( parse_blocks( wp_kses_post( wp_unslash( $description ) ) ) )
	);

	if ( $event_id <= 0 ) {
		return $description;
	}

	$existing = (string) get_post_field( 'post_content', $event_id );
	$blocks   = parse_blocks( $existing );

	$kept = array_filter(
		$blocks,
		static function ( $block ) {
			return ! in_array( $block['blockName'], DESCRIPTION_BLOCK_NAMES, true );
		}
	);

	return $description . "\n\n" . serialize_blocks( array_values( $kept ) );
}

/**
 * Find a venue post ID for the submission, creating one inline if needed.
 *
 * The address is stored via the `gatherpress_address` post meta (not
 * `post_content`) so GatherPress's own async geocode handler — hooked on
 * `added_post_meta`/`updated_post_meta` for that key — picks it up and
 * populates `gatherpress_latitude`/`gatherpress_longitude`. Writing the
 * address straight into `post_content` bypasses that pipeline entirely and
 * leaves the venue with no coordinates, breaking map rendering.
 */
function resolve_venue_id( array $fields ): int {
	if ( $fields['venue_id'] > 0 && Venue::POST_TYPE === get_post_type( $fields['venue_id'] ) ) {
		return $fields['venue_id'];
	}

	if ( '' === $fields['new_venue_name'] ) {
		return 0;
	}

	$venue_post_id = wp_insert_post(
		array(
			'post_type'   => Venue::POST_TYPE,
			'post_status' => 'publish',
			// `sanitize_text_field()` is not enough on its own here. See `wcorg_sanitize_plain_text()`.
			'post_title'  => wcorg_sanitize_plain_text( $fields['new_venue_name'] ),
		),
		true
	);

	if ( is_wp_error( $venue_post_id ) || ! $venue_post_id ) {
		return 0;
	}

	if ( '' !== $fields['new_venue_address'] ) {
		update_post_meta( $venue_post_id, 'gatherpress_address', $fields['new_venue_address'] );
	}

	return (int) $venue_post_id;
}

/**
 * Synchronize an event's physical venue and online state.
 *
 * GatherPress models hybrid events by assigning both a physical venue's
 * shadow term and the `online-event` sentinel term. Replacing the full term
 * set here also clears a previously selected physical venue when an event is
 * changed to online-only; `Event::set_online()` then adds the sentinel back
 * and owns the meeting link that goes with it.
 *
 * @param int    $event_id          Event post ID.
 * @param int    $venue_post_id     Physical venue post ID, or zero for none.
 * @param bool   $is_online         Whether the event is online.
 * @param string $online_event_link Online meeting URL.
 */
function sync_event_venue( int $event_id, int $venue_post_id, bool $is_online, string $online_event_link ): void {
	$taxonomy = Venue_Setup::get_instance()->taxonomy_for_event_post_type( Event::POST_TYPE );
	$term_ids = array();

	if ( $venue_post_id > 0 ) {
		$venue = new Venue( $venue_post_id );
		$term  = $venue->get_term();

		if ( $term ) {
			$term_ids[] = (int) $term->term_id;
		}
	}

	wp_set_object_terms( $event_id, $term_ids, $taxonomy, false );

	( new Event( $event_id ) )->set_online( $is_online, $online_event_link );

	// `set_online()` keeps a saved link when handed an empty one, but here an
	// empty link means the organizer cleared the field.
	if ( $is_online && '' === $online_event_link ) {
		delete_post_meta( $event_id, 'gatherpress_online_event_link' );
	}
}

/**
 * Let the settings tab choose which slice of the event list it is asking for.
 *
 * GatherPress scopes an events query to upcoming dates by attaching
 * `Event\Query::adjust_sorting_for_upcoming_events()` to `posts_clauses`, and
 * the core REST collection this tab reads inherits it. That left the tab
 * permanently reporting "No past events." and hiding every draft whose date
 * had passed (#1977). The clause is real:
 *
 *     AND COALESCE( gpre_occ_query.datetime_end_gmt, …datetime_end_gmt ) >= NOW()
 *
 * Detaching the filter here would not hold, because GatherPress reattaches it
 * from `pre_get_posts`, which runs later. Set the list type its switch reads
 * instead: 'past' flips the comparison, and anything outside 'upcoming' and
 * 'past' takes the `default:` branch where GatherPress detaches both clause
 * filters itself.
 *
 * Opt-in, so nothing else querying this collection changes. Registered at
 * priority 20, not the default 10: GatherPress sets this same arg from its own
 * callback on this filter, and at equal priority it is registered later and
 * would overwrite this.
 *
 * @param array            $args    Query args destined for WP_Query.
 * @param \WP_REST_Request $request The REST request being served.
 *
 * @return array The args, with the list type applied when one was asked for.
 */
function apply_requested_event_list_type( array $args, $request ): array {
	$requested = (string) $request->get_param( 'wporg_groups_event_list' );

	if ( ! in_array( $requested, array( 'all', 'upcoming', 'past' ), true ) ) {
		return $args;
	}

	$args['gatherpress_event_query'] = $requested;

	return $args;
}
