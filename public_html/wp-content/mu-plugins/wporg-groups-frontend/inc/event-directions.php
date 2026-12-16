<?php
/**
 * The "How to find us" note under an event's venue (#2505).
 *
 * The map gets people to a campus or an office park, not to the room: which
 * gate, building or floor, where to park, who to call at the door. That
 * changes from event to event even at the same venue, so it is stored on the
 * event rather than on the venue post.
 *
 * Shown wherever the venue is: under it on the event page, and in the
 * emails that go to attendees (the RSVP confirmation, and GatherPress's
 * reminder and waiting-list promotion).
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Event_Directions;

use GatherPress\Core\Event\Email;
use GatherPress\Core\Event\Event;
use WP_Block;
use WP_REST_Request;

use function WordCamp\Groups\Frontend\Defaults\get_event_venue_post_id;
use function WordCamp\Groups\Frontend\Event_Email\current_event_id;
use function WordCamp\Groups\Frontend\Event_Flyer\is_flyer_request;

defined( 'WPINC' ) || die();

/**
 * Post meta holding the note, as plain text.
 *
 * Underscore-prefixed so it stays out of the Custom Fields box: the
 * front-end form is the write path, and it sanitizes.
 */
const META_KEY = '_event_directions';

/**
 * Longest note kept, in characters.
 *
 * Room for a gate, a building, a floor, parking and a phone number, and
 * short enough to sit under the venue without pushing the rest of the
 * event card off the screen.
 */
const MAX_LENGTH = 500;

/**
 * The marker comment GatherPress's `event-email.php` template puts before
 * the venue line. The note goes in after that line.
 */
const VENUE_MARKER = '<!-- Venue -->';

/** Registers the meta, the event page output and the email output. */
function bootstrap(): void {
	add_action( 'init', __NAMESPACE__ . '\register_meta' );

	// After the venue's own description and access notes (priority 20 in
	// `gatherpress-groups-tweaks.php`), and well after the password gate at 5.
	add_filter( 'render_block_gatherpress/venue', __NAMESPACE__ . '\append_to_venue_block', 25, 3 );

	add_filter( 'gatherpress_email_recipients', __NAMESPACE__ . '\remember_mail_type', 10, 2 );

	// Ahead of `Event_Email\fix_event_email_markup()` at 10, which forgets
	// the event the email is about once it has read it.
	add_filter( 'wp_mail', __NAMESPACE__ . '\add_to_attendee_email', 9 );
}

/**
 * Register the meta, so it is sanitized on every write.
 *
 * Kept out of REST: the front-end form reads and writes it through its own
 * routes, and leaving it off the event's REST item means a password-protected
 * event can't give it away there.
 */
function register_meta(): void {
	register_post_meta(
		Event::POST_TYPE,
		META_KEY,
		array(
			'type'              => 'string',
			'single'            => true,
			'default'           => '',
			'show_in_rest'      => false,
			'sanitize_callback' => __NAMESPACE__ . '\sanitize',
			'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
				return current_user_can( 'edit_post', (int) $post_id );
			},
		)
	);
}

/**
 * Reduce a submitted note to plain text, keeping its line breaks.
 *
 * Only real tags go, so "Parking <2h free, >2h paid" and
 * "Call Ana <ana@example.org>" keep their text. Nothing is decoded: the note
 * is stored as typed and escaped wherever it is printed, which also keeps
 * this safe to run more than once (the route's schema, `set_event_directions()`
 * and the meta's own callback all do).
 *
 * Runs of blank lines collapse to one, so a note can have paragraphs but
 * not push the rest of the card down with empty space.
 *
 * @param mixed $text Submitted note.
 * @return string
 */
function sanitize( $text ): string {
	if ( ! is_scalar( $text ) ) {
		return '';
	}

	// Cut it down before the patterns run; tags can only make it shorter.
	$text = mb_substr( (string) $text, 0, MAX_LENGTH * 4 );
	$text = str_replace( array( "\r\n", "\r" ), "\n", $text );

	$text = preg_replace( '#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $text ) ?? '';
	$text = preg_replace( '#</?[a-z][a-z0-9-]*(?:\s[^>]*)?/?>#i', '', $text ) ?? '';

	// Tabs and other control characters, but not the line breaks.
	$text = preg_replace( '/[^\P{Cc}\n]/u', ' ', $text ) ?? '';
	$text = preg_replace( '/[ \t]+$/m', '', $text ) ?? '';
	$text = preg_replace( "/\n{3,}/", "\n\n", $text ) ?? '';

	return trim( mb_substr( trim( $text ), 0, MAX_LENGTH ) );
}

/**
 * An event's note, or '' when it has none.
 *
 * @param int $event_id Event post ID.
 */
function get_event_directions( int $event_id ): string {
	return (string) get_post_meta( $event_id, META_KEY, true );
}

/**
 * Write an event's note, clearing the meta when it is empty.
 *
 * @param int    $event_id Event post ID.
 * @param string $text     The note, or '' to clear.
 */
function set_event_directions( int $event_id, string $text ): void {
	$text = sanitize( $text );

	if ( '' === $text ) {
		delete_post_meta( $event_id, META_KEY );
		return;
	}

	// `update_post_meta()` unslashes, which would eat a typed backslash.
	update_post_meta( $event_id, META_KEY, wp_slash( $text ) );
}

/**
 * Write the note, if the request carried one.
 *
 * An absent parameter leaves the note alone, like the topics: a client that
 * doesn't know about the field shouldn't wipe it on save.
 *
 * @param int             $event_id Saved event post ID.
 * @param WP_REST_Request $request  The create/update/draft request.
 */
function maybe_save( int $event_id, WP_REST_Request $request ): void {
	$text = $request->get_param( 'directions' );

	if ( is_string( $text ) ) {
		set_event_directions( $event_id, $text );
	}
}

/**
 * The note as HTML: escaped, with its line breaks kept.
 *
 * @param string $text The note.
 */
function to_html( string $text ): string {
	return nl2br( esc_html( $text ), false );
}

/**
 * Show the note under the venue on the event's own page.
 *
 * Follows the venue: nothing is added when the venue block rendered nothing,
 * which is how the password gate at priority 5 withholds it, or when the
 * event has no venue post, as for an online-only event. The password is
 * checked here too, so the note doesn't depend on that filter's priority.
 *
 * Only the viewed event, as with the venue's description: the "More events"
 * cards render venue blocks too. Not on the printed flyer either, which is
 * one sheet and links back to the event page.
 *
 * @param string        $content  Rendered venue block.
 * @param array         $block    Parsed block (unused).
 * @param WP_Block|null $instance Block instance, carrying the `postId` context.
 * @return string
 */
function append_to_venue_block( string $content, array $block = array(), ?WP_Block $instance = null ): string {
	if ( '' === trim( $content ) ) {
		return $content;
	}

	$event_id = (int) ( $instance?->context['postId'] ?? get_the_ID() );

	if (
		! $event_id
		|| ! is_singular( Event::POST_TYPE )
		|| get_queried_object_id() !== $event_id
		|| is_flyer_request()
		|| post_password_required( $event_id )
		|| ! get_event_venue_post_id( $event_id )
	) {
		return $content;
	}

	$text = get_event_directions( $event_id );

	if ( '' === $text ) {
		return $content;
	}

	return $content . sprintf(
		'<div class="wporg-event-directions"><p class="wporg-event-directions__label">%1$s</p><p>%2$s</p></div>',
		esc_html__( 'How to find us', 'wordcamporg' ),
		to_html( $text )
	);
}

/**
 * The GatherPress mail type being sent, or '' outside a send.
 *
 * @param string|null $type Mail type to note, or null to read.
 */
function current_mail_type( ?string $type = null ): string {
	static $current = '';

	if ( null !== $type ) {
		$current = $type;
	}

	return $current;
}

/**
 * Note which kind of GatherPress email the next batch is.
 *
 * `wp_mail` only sees the rendered body, which looks the same for an update
 * sent to every member as for a reminder sent to attendees. GatherPress
 * applies this filter to every batch, right before it renders and sends it.
 *
 * @param array  $recipients Recipients of the batch.
 * @param string $type       The mail type.
 * @return array Unchanged recipients.
 */
function remember_mail_type( $recipients, $type ) {
	current_mail_type( (string) $type );

	return $recipients;
}

/**
 * Add the note under the venue in GatherPress's emails to attendees.
 *
 * The reminder, and the promotion off the waiting list, which is that
 * attendee's confirmation. Not the updates an organizer sends to every
 * member: those go to people who may never have been shown the venue.
 *
 * Goes in only where the template printed a venue line for a venue post, so
 * it follows the venue the way it does on the page. Both kinds of email go only to
 * attendees, who got onto the list past any password the event has.
 *
 * @param array $atts `wp_mail()` arguments.
 * @return array
 */
function add_to_attendee_email( array $atts ): array {
	$message = $atts['message'] ?? '';

	if ( ! is_string( $message ) || ! str_contains( $message, VENUE_MARKER ) ) {
		return $atts;
	}

	if ( ! in_array( current_mail_type(), array( Email::REMINDER_TYPE, Email::PROMOTION_TYPE ), true ) ) {
		return $atts;
	}

	$event_id = current_event_id();
	$text     = $event_id && get_event_venue_post_id( $event_id ) ? get_event_directions( $event_id ) : '';

	if ( '' === $text ) {
		return $atts;
	}

	$note = sprintf(
		'<p style="text-align: center;"><strong>%1$s</strong><br>%2$s</p>',
		esc_html__( 'How to find us:', 'wordcamporg' ),
		to_html( $text )
	);

	$fixed = preg_replace_callback(
		'#' . preg_quote( VENUE_MARKER, '#' ) . '\s*<p\b[^>]*>.*?</p>#s',
		static fn( array $matches ): string => $matches[0] . "\n" . $note,
		$message,
		1
	);

	if ( null !== $fixed ) {
		$atts['message'] = $fixed;
	}

	return $atts;
}
