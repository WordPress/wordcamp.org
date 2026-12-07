<?php
/**
 * Sharing an event (#2504).
 *
 * Most meetup promotion happens in chat groups and on social networks, where
 * the flyer (#2133) and the short link (#2259) still leave the visitor to
 * copy a link and write the message around it themselves. The info card's
 * `wporg/event-share` block offers one-tap links to WhatsApp, LinkedIn and X
 * instead, with the title, date and short link already written, and the
 * device's own share sheet where the browser has one.
 *
 * The links are plain links to each network's share address: no network
 * script is loaded, so nothing is sent to them until the visitor clicks.
 *
 * The link preview those networks show comes from Jetpack's Open Graph tags,
 * whose description for an event is the start of its description, without
 * the date. Filtered here so the preview says when, and where, first.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Event_Share;

use GatherPress\Core\Event\Event;
use function WordCamp\Groups\Frontend\Event_Flyer\get_short_url;

defined( 'WPINC' ) || die();

/**
 * The most characters the preview's description runs to.
 *
 * The description is cut by words first, which doesn't shorten text written
 * without spaces (Japanese, Chinese, Thai). Jetpack's own cut, at 197, runs
 * before this filter.
 */
const PREVIEW_LENGTH = 200;

/** Registers the preview filter. */
function bootstrap(): void {
	// After `jetpack-tweaks/sharing.php` (12), which only adds the card type.
	add_filter( 'jetpack_open_graph_tags', __NAMESPACE__ . '\describe_event_preview', 20 );
}

/**
 * Text, with entities decoded, for places that escape it themselves.
 *
 * @param string $text Text that may hold HTML entities.
 */
function plain_text( string $text ): string {
	return html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * The event's date and time as the event page shows it, or empty if it has none yet.
 *
 * The same line the RSVP confirmation email writes after "When:", so it
 * follows the group's date and time format. On a date of a recurring series
 * it's that date, as the recurring-events plugin filters the event's
 * datetime for the occurrence in context.
 *
 * @param int $event_id Event post ID.
 */
function get_when( int $event_id ): string {
	$when = ( new Event( $event_id ) )->get_display_datetime();

	return Event::DATETIME_PLACEHOLDER === $when ? '' : plain_text( $when );
}

/**
 * The event's title as its organizers wrote it.
 *
 * The stored title, not `get_the_title()`: that adds "Protected: " once the
 * password is entered, and curls apostrophes, so "Coeur d'Alene" would no
 * longer match the group's name.
 *
 * @param int $event_id Event post ID.
 */
function get_title( int $event_id ): string {
	return trim( plain_text( (string) get_post_field( 'post_title', $event_id, 'raw' ) ) );
}

/**
 * The event's title, led by the group's name when the title doesn't already say it.
 *
 * Titles like "Monthly Meetup #12" don't say which group meets, and a message
 * forwarded into a chat group travels without the page around it. The check
 * ignores case and a leading "WordPress", so "Sunshine Coast Meetup" counts as
 * naming "WordPress Sunshine Coast".
 *
 * @param int $event_id Event post ID.
 */
function get_share_title( int $event_id ): string {
	$title = get_title( $event_id );
	$group = trim( plain_text( get_bloginfo( 'name' ) ) );
	$short = trim( (string) preg_replace( '/^WordPress\s+/iu', '', $group ) );

	if ( '' === $group || '' === $short || false !== mb_stripos( $title, $short ) ) {
		return $title;
	}

	return sprintf(
		/* translators: 1: group name, 2: event title. */
		__( '%1$s: %2$s', 'wordcamporg' ),
		$group,
		$title
	);
}

/**
 * The message a share starts with: the event's title (with the group's name), then its date.
 *
 * @param int $event_id Event post ID.
 */
function get_share_text( int $event_id ): string {
	$title = get_share_title( $event_id );
	$when  = get_when( $event_id );

	if ( '' === $when ) {
		return $title;
	}

	return sprintf(
		/* translators: 1: event title, 2: event date and time. */
		__( '%1$s, %2$s', 'wordcamporg' ),
		$title,
		$when
	);
}

/**
 * Each network's share address for the event, in the order the block lists them.
 *
 * WhatsApp and X take the whole message, so they get the short link (#2259),
 * which a long or non-Latin title can't make unwieldy. LinkedIn takes only a
 * URL and writes its preview from the page it lands on, so it gets the
 * permalink, saving its crawler the redirect.
 *
 * The link follows the message after a space, not a line break: `esc_url()`
 * drops an encoded line break, which would run the two together.
 *
 * @param int $event_id Event post ID.
 *
 * @return array<string, array{label: string, url: string}>
 */
function get_share_links( int $event_id ): array {
	$text      = get_share_text( $event_id );
	$short_url = get_short_url( $event_id );

	return array(
		'whatsapp' => array(
			'label' => __( 'WhatsApp', 'wordcamporg' ),
			'url'   => add_query_arg(
				'text',
				rawurlencode( $text . ' ' . $short_url ),
				'https://wa.me/'
			),
		),
		'linkedin' => array(
			'label' => __( 'LinkedIn', 'wordcamporg' ),
			'url'   => add_query_arg(
				'url',
				rawurlencode( (string) get_permalink( $event_id ) ),
				'https://www.linkedin.com/sharing/share-offsite/'
			),
		),
		'x'        => array(
			'label' => __( 'X', 'wordcamporg' ),
			'url'   => add_query_arg(
				array(
					'text' => rawurlencode( $text ),
					'url'  => rawurlencode( $short_url ),
				),
				'https://x.com/intent/post'
			),
		),
	);
}

/**
 * The preview's description for an event: when, where, then what.
 *
 * Built from the event's own text rather than from Jetpack's description,
 * which is already escaped: cut short, it can end partway through an entity
 * (`&amp;#821…`) and show the code in the preview.
 *
 * @param int $event_id Event post ID.
 */
function get_preview_description( int $event_id ): string {
	$parts = array_filter(
		array(
			get_when( $event_id ),
			// Blank for a venue with its own password, which the page hides too.
			plain_text( ( new Event( $event_id ) )->get_public_venue_information()['name'] ?? '' ),
		)
	);

	$lead    = implode( ' · ', $parts );
	$summary = get_summary( $event_id );

	if ( '' === $lead ) {
		$description = $summary;
	} elseif ( '' === $summary ) {
		$description = $lead;
	} else {
		$description = sprintf(
			/* translators: 1: event date, time and venue, 2: the start of the event's description. */
			__( '%1$s. %2$s', 'wordcamporg' ),
			$lead,
			$summary
		);
	}

	return shorten( $description, PREVIEW_LENGTH );
}

/**
 * The start of the event's description, as plain text.
 *
 * The same text as the page's meta description and the events feed: the
 * excerpt if there is one, otherwise only the description blocks, without
 * the GatherPress interface text an event edited in wp-admin carries, and
 * with a space where blocks and line breaks meet.
 *
 * @param int $event_id Event post ID.
 */
function get_summary( int $event_id ): string {
	$post = get_post( $event_id );

	if ( ! $post || ! function_exists( 'WordCamp\Groups\Events_Feed\get_description' ) ) {
		return '';
	}

	return trim( \WordCamp\Groups\Events_Feed\get_description( $post ) );
}

/**
 * Text cut to at most `$length` characters, at a space where there is one near the end.
 *
 * @param string $text   Plain text.
 * @param int    $length Most characters to keep, the ellipsis included.
 */
function shorten( string $text, int $length ): string {
	if ( mb_strlen( $text ) <= $length ) {
		return $text;
	}

	$cut   = mb_substr( $text, 0, $length - 1 );
	$space = mb_strrpos( $cut, ' ' );

	// Back to the last space, unless that would throw away most of the line.
	if ( false !== $space && $space > $length * 0.6 ) {
		$cut = mb_substr( $cut, 0, $space );
	}

	return rtrim( $cut, " \t\n\r\0\x0B.,;:·" ) . '…';
}

/**
 * Put the date and venue at the start of an event page's preview description.
 *
 * Password-protected events keep Jetpack's own description, which doesn't
 * reveal their content.
 *
 * @param array $tags Open Graph and Twitter Card tags, keyed by property.
 *
 * @return array
 */
function describe_event_preview( $tags ) {
	if ( ! is_array( $tags ) || ! is_singular( Event::POST_TYPE ) ) {
		return $tags;
	}

	$event_id = (int) get_queried_object_id();

	if ( ! $event_id || post_password_required( $event_id ) ) {
		return $tags;
	}

	$description = get_preview_description( $event_id );

	if ( '' === $description ) {
		return $tags;
	}

	$tags['og:description'] = $description;

	if ( isset( $tags['twitter:description'] ) ) {
		$tags['twitter:description'] = $description;
	}

	return $tags;
}
