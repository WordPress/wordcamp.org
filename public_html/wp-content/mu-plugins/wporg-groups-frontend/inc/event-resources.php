<?php
/**
 * Photos, recording, slides and a recap for a past event (#2502).
 *
 * After a meetup, the event page is where people look for what happened:
 * the photo album, the recording, the slides. Organizers paste those links,
 * and a short recap, into the event form; the event page shows them in a
 * "From this event" section once the event has ended.
 *
 * Links only, with no uploads: an album or a WordPress.tv video lives where
 * it already is, so there's nothing to store or moderate here. Uploading
 * photos to the event itself is in `event-photos.php` (#2469).
 *
 * Each date of a recurring series has its own: last month's photos don't
 * belong on this month's page. They're keyed by recurrence ID, like the
 * check-in scopes, with `''` for a plain event.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Event_Resources;

use GatherPress\Core\Event\Event;
use WordPressdotorg\GatherPress_Recurring_Events\Occurrences;
use WP_REST_Request;

defined( 'WPINC' ) || die();

/**
 * Post meta holding the links and the recap, as one array per date: keyed by
 * recurrence ID, or `''` for a plain event.
 *
 * Underscore-prefixed so it stays out of the Custom Fields box: the
 * front-end form is the write path, and it sanitizes.
 */
const META_KEY = '_event_resources';

/**
 * The links an organizer can add, in the order they're shown.
 */
const LINK_KEYS = array( 'album', 'recording', 'slides' );

/**
 * Longest recap kept, in characters: a short paragraph or two.
 */
const MAX_RECAP_LENGTH = 1000;

/**
 * Longest link kept, in characters. Album and video links with tracking
 * parameters run long, but not this long.
 */
const MAX_URL_LENGTH = 2000;

/** Registers the meta. */
function bootstrap(): void {
	add_action( 'init', __NAMESPACE__ . '\register_meta' );
}

/**
 * Register the meta, so it is sanitized on every write.
 *
 * Kept out of REST, like the "How to find us" note: the front-end form reads
 * and writes it through its own routes, and leaving it off the event's REST
 * item means a password-protected event can't give it away there.
 */
function register_meta(): void {
	register_post_meta(
		Event::POST_TYPE,
		META_KEY,
		array(
			'type'              => 'object',
			'single'            => true,
			'default'           => array(),
			'show_in_rest'      => false,
			'sanitize_callback' => __NAMESPACE__ . '\sanitize_dates',
			'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
				return current_user_can( 'edit_post', (int) $post_id );
			},
		)
	);
}

/**
 * The fields with nothing in them, so readers never have to check for keys.
 *
 * @return array{album: string, recording: string, slides: string, recap: string}
 */
function empty_resources(): array {
	return array(
		'album'     => '',
		'recording' => '',
		'slides'    => '',
		'recap'     => '',
	);
}

/**
 * Keep a submitted link only if it's a plain http(s) URL.
 *
 * Anything else (a `javascript:` link, a bare word, a mailto) is dropped to
 * '' rather than rejecting the save of everything else on the form.
 *
 * @param mixed $url Submitted link.
 */
function sanitize_url( $url ): string {
	if ( ! is_string( $url ) ) {
		return '';
	}

	$url = trim( $url );

	if ( '' === $url || mb_strlen( $url ) > MAX_URL_LENGTH || ! preg_match( '#^https?://#i', $url ) ) {
		return '';
	}

	$clean = esc_url_raw( $url, array( 'http', 'https' ) );

	// A host is all it needs to be a link: no DNS lookup on save.
	return '' !== (string) wp_parse_url( $clean, PHP_URL_HOST ) ? $clean : '';
}

/**
 * Reduce a submitted recap to plain text, keeping its line breaks.
 *
 * Runs of blank lines collapse to one. Anything shaped like a tag stays, since
 * a recap may well be about the `<details>` element: it's stored as typed and
 * escaped wherever it's printed.
 *
 * @param mixed $text Submitted recap.
 */
function sanitize_recap( $text ): string {
	if ( ! is_scalar( $text ) ) {
		return '';
	}

	// Cut it down before the patterns run; they can only make it shorter.
	$text = mb_substr( (string) $text, 0, MAX_RECAP_LENGTH * 4 );
	$text = str_replace( array( "\r\n", "\r" ), "\n", $text );

	// Tabs and other control characters, but not the line breaks.
	$text = preg_replace( '/[^\P{Cc}\n]/u', ' ', $text ) ?? '';
	$text = preg_replace( '/[ \t]+$/m', '', $text ) ?? '';
	$text = preg_replace( "/\n{3,}/", "\n\n", $text ) ?? '';

	return trim( mb_substr( trim( $text ), 0, MAX_RECAP_LENGTH ) );
}

/**
 * Reduce submitted resources to the known fields, each sanitized.
 *
 * Safe to run more than once: the route's schema, `set_event_resources()`
 * and the meta's own callback (through `sanitize_dates()`) all do.
 *
 * @param mixed $value Submitted resources.
 * @return array{album: string, recording: string, slides: string, recap: string}
 */
function sanitize( $value ): array {
	$value     = is_array( $value ) ? $value : array();
	$resources = empty_resources();

	foreach ( LINK_KEYS as $key ) {
		$resources[ $key ] = sanitize_url( $value[ $key ] ?? '' );
	}

	$resources['recap'] = sanitize_recap( $value['recap'] ?? '' );

	return $resources;
}

/**
 * Whether none of the fields has anything in it.
 *
 * @param array $resources Sanitized resources.
 */
function is_empty( array $resources ): bool {
	return '' === implode( '', $resources );
}

/**
 * Sanitize the whole meta: each date's resources, leaving out the empty ones.
 *
 * @param mixed $value Resources keyed by recurrence ID, `''` for a plain event.
 * @return array<string, array{album: string, recording: string, slides: string, recap: string}>
 */
function sanitize_dates( $value ): array {
	$dates = array();

	foreach ( is_array( $value ) ? $value : array() as $recurrence_id => $resources ) {
		$resources = sanitize( $resources );

		if ( preg_match( '/^(?:\d{8}(?:T\d{6})?)?$/', (string) $recurrence_id ) && ! is_empty( $resources ) ) {
			$dates[ $recurrence_id ] = $resources;
		}
	}

	return $dates;
}

/**
 * The date a request's resources belong to.
 *
 * Checked against the series' own dates without putting one in context: the
 * event form saves the series' start, which an active occurrence would mask.
 *
 * @param int    $event_id      Event post ID.
 * @param string $recurrence_id Recurrence ID the request names, if any.
 * @return string|null Recurrence ID, `''` for a plain event, or null for a
 *                     series when the request names none of its dates.
 */
function resolve_date( int $event_id, string $recurrence_id ): ?string {
	if ( ! apply_filters( 'wporg_groups_frontend_is_recurring_event', false, $event_id ) ) {
		return '';
	}

	if ( '' === $recurrence_id || ! class_exists( Occurrences::class ) || ! Occurrences::get( $event_id, $recurrence_id ) ) {
		return null;
	}

	return $recurrence_id;
}

/**
 * The date resources can be added to, if there is one.
 *
 * On a series, only a date that has ended. Its own URL shows the next date,
 * so right after a meetup an organizer going there would otherwise add the
 * photos to a date that hasn't happened yet.
 *
 * @param int    $event_id      Event post ID.
 * @param string $recurrence_id Recurrence ID the request names, if any.
 * @return string|null Recurrence ID, `''` for a plain event, or null for none.
 */
function resolve_editable_date( int $event_id, string $recurrence_id ): ?string {
	$date = resolve_date( $event_id, $recurrence_id );

	if ( ! $date ) {
		return $date;
	}

	return Occurrences::get( $event_id, $date )->datetime_end_gmt < current_time( 'mysql', true ) ? $date : null;
}

/**
 * The resources of an event, or of one date of a series, with every key present.
 *
 * @param int    $event_id      Event post ID.
 * @param string $recurrence_id Recurrence ID, or `''` for a plain event.
 * @return array{album: string, recording: string, slides: string, recap: string}
 */
function get_event_resources( int $event_id, string $recurrence_id = '' ): array {
	$dates = sanitize_dates( get_post_meta( $event_id, META_KEY, true ) );

	return $dates[ $recurrence_id ] ?? empty_resources();
}

/**
 * Write the resources of an event, or of one date of a series, clearing the
 * meta when nothing is left in it.
 *
 * @param int    $event_id      Event post ID.
 * @param mixed  $resources     Submitted resources.
 * @param string $recurrence_id Recurrence ID, or `''` for a plain event.
 */
function set_event_resources( int $event_id, $resources, string $recurrence_id = '' ): void {
	$dates                   = sanitize_dates( get_post_meta( $event_id, META_KEY, true ) );
	$dates[ $recurrence_id ] = $resources;
	$dates                   = sanitize_dates( $dates );

	if ( ! $dates ) {
		delete_post_meta( $event_id, META_KEY );
		return;
	}

	// `update_post_meta()` unslashes, which would eat a typed backslash.
	update_post_meta( $event_id, META_KEY, wp_slash( $dates ) );
}

/**
 * The resources for the event form, or null when it has no date to add them to.
 *
 * The group settings list a series once, without a date, so the form leaves
 * the fields out there; on the page of a date that has ended it has that
 * date's.
 *
 * @param int    $event_id      Event post ID.
 * @param string $recurrence_id Recurrence ID of the date being viewed, if any.
 * @return array{album: string, recording: string, slides: string, recap: string}|null
 */
function get_form_value( int $event_id, string $recurrence_id ): ?array {
	$date = resolve_editable_date( $event_id, $recurrence_id );

	return null === $date ? null : get_event_resources( $event_id, $date );
}

/**
 * Write the resources, if the request carried them.
 *
 * An absent parameter leaves them alone, like the "How to find us" note: a
 * client that doesn't know about the field shouldn't wipe it on save. On a
 * series they're only saved for one of its dates, once that has ended.
 *
 * @param int             $event_id Saved event post ID.
 * @param WP_REST_Request $request  The create/update/draft request.
 */
function maybe_save( int $event_id, WP_REST_Request $request ): void {
	$resources = $request->get_param( 'resources' );
	$date      = resolve_editable_date( $event_id, (string) $request->get_param( 'recurrence_id' ) );

	if ( is_array( $resources ) && null !== $date ) {
		set_event_resources( $event_id, $resources, $date );
	}
}

/**
 * The links to show, labelled, in order, leaving out the empty ones.
 *
 * @param array $resources Sanitized resources.
 * @return array<string, array{label: string, url: string}>
 */
function get_resource_links( array $resources ): array {
	$labels = array(
		'album'     => __( 'Photos', 'wordcamporg' ),
		'recording' => __( 'Recording', 'wordcamporg' ),
		'slides'    => __( 'Slides', 'wordcamporg' ),
	);

	$links = array();

	foreach ( LINK_KEYS as $key ) {
		if ( '' !== ( $resources[ $key ] ?? '' ) ) {
			$links[ $key ] = array(
				'label' => $labels[ $key ],
				'url'   => $resources[ $key ],
			);
		}
	}

	return $links;
}

/**
 * The resources to show on an event's page, or null when there are none to show.
 *
 * Only once the event has ended: before that, an album link or a recap would
 * read as if the event had already happened. Not behind the event's password
 * either, the same as the rest of the page. On a series, both the resources
 * and whether it has ended are those of the date being viewed.
 *
 * @param int $event_id Event post ID.
 * @return array{album: string, recording: string, slides: string, recap: string}|null
 */
function get_resources_to_show( int $event_id ): ?array {
	if ( ! $event_id || Event::POST_TYPE !== get_post_type( $event_id ) || post_password_required( $event_id ) ) {
		return null;
	}

	$date = resolve_date( $event_id, (string) apply_filters( 'wporg_groups_frontend_current_recurrence_id', '', $event_id ) );

	if ( null === $date ) {
		return null;
	}

	$resources = get_event_resources( $event_id, $date );

	if ( is_empty( $resources ) || ! ( new Event( $event_id ) )->has_event_past() ) {
		return null;
	}

	return $resources;
}
