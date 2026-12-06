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
 * photos to the event itself is #2469.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Event_Resources;

use GatherPress\Core\Event\Event;
use WP_REST_Request;

defined( 'WPINC' ) || die();

/**
 * Post meta holding the links and the recap, as one array.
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
			'sanitize_callback' => __NAMESPACE__ . '\sanitize',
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
 * The same rules as the "How to find us" note: real tags go, text that only
 * looks like a tag stays, runs of blank lines collapse to one, and nothing is
 * decoded, so it's stored as typed and escaped wherever it's printed.
 *
 * @param mixed $text Submitted recap.
 */
function sanitize_recap( $text ): string {
	if ( ! is_scalar( $text ) ) {
		return '';
	}

	// Cut it down before the patterns run; tags can only make it shorter.
	$text = mb_substr( (string) $text, 0, MAX_RECAP_LENGTH * 4 );
	$text = str_replace( array( "\r\n", "\r" ), "\n", $text );

	$text = preg_replace( '#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $text ) ?? '';
	$text = preg_replace( '#</?[a-z][a-z0-9-]*(?:\s[^>]*)?/?>#i', '', $text ) ?? '';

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
 * and the meta's own callback all do.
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
 * An event's resources, with every key present.
 *
 * @param int $event_id Event post ID.
 * @return array{album: string, recording: string, slides: string, recap: string}
 */
function get_event_resources( int $event_id ): array {
	$stored = get_post_meta( $event_id, META_KEY, true );

	return sanitize( is_array( $stored ) ? $stored : array() );
}

/**
 * Write an event's resources, clearing the meta when they're all empty.
 *
 * @param int   $event_id  Event post ID.
 * @param mixed $resources Submitted resources.
 */
function set_event_resources( int $event_id, $resources ): void {
	$resources = sanitize( $resources );

	if ( is_empty( $resources ) ) {
		delete_post_meta( $event_id, META_KEY );
		return;
	}

	// `update_post_meta()` unslashes, which would eat a typed backslash.
	update_post_meta( $event_id, META_KEY, wp_slash( $resources ) );
}

/**
 * Write the resources, if the request carried them.
 *
 * An absent parameter leaves them alone, like the "How to find us" note: a
 * client that doesn't know about the field shouldn't wipe it on save.
 *
 * @param int             $event_id Saved event post ID.
 * @param WP_REST_Request $request  The create/update/draft request.
 */
function maybe_save( int $event_id, WP_REST_Request $request ): void {
	$resources = $request->get_param( 'resources' );

	if ( is_array( $resources ) ) {
		set_event_resources( $event_id, $resources );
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
 * either, the same as the rest of the page.
 *
 * @param int $event_id Event post ID.
 * @return array{album: string, recording: string, slides: string, recap: string}|null
 */
function get_resources_to_show( int $event_id ): ?array {
	if ( ! $event_id || Event::POST_TYPE !== get_post_type( $event_id ) || post_password_required( $event_id ) ) {
		return null;
	}

	$resources = get_event_resources( $event_id );

	if ( is_empty( $resources ) || ! ( new Event( $event_id ) )->has_event_past() ) {
		return null;
	}

	return $resources;
}
