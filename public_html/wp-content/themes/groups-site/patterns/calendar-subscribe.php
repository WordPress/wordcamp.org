<?php
/**
 * Title: Subscribe to calendar
 * Slug: groups-site/calendar-subscribe
 * Categories: groups-site
 * Inserter: no
 *
 * A "Subscribe to calendar" disclosure for the group's upcoming events, in
 * the group home's sidebar and on the events archive (#2503). "Add to
 * calendar" on an event page copies one event; a subscription keeps following
 * the group, so new and changed events show up in the member's calendar on
 * their own.
 *
 * The feed is GatherPress's iCal feed of the event archive. Each group is its
 * own site, so it only lists this group's events: the upcoming, published
 * ones, without password-protected events.
 *
 * The `webcal://` link hands the feed to the visitor's calendar app (Apple
 * Calendar, Outlook). Google Calendar and other web calendars don't answer
 * that scheme, so the plain address is shown too, in a read-only field to
 * copy into their "From URL" option. It's a read-only textarea, not an
 * input: an organizer's Site Editor save runs the template through kses,
 * which drops an `<input>`. Pasting it is what subscribes; clicking
 * an `https` link to the feed would only download a one-off copy, so it isn't
 * linked.
 *
 * @package WordCamp\Groups\Site
 */

namespace WordCamp\Groups\Site\Patterns\CalendarSubscribe;

defined( 'ABSPATH' ) || exit;

// GatherPress adds `?type=past` on the past events view. The iCal feed only
// lists upcoming events whatever it says, so leave it off the address.
$feed_url = remove_query_arg( 'type', (string) get_post_type_archive_feed_link( 'gatherpress_event', 'ical' ) );

// No event archive, so no feed to subscribe to.
if ( ! $feed_url ) {
	return;
}

$webcal_url = preg_replace( '#^https?://#i', 'webcal://', $feed_url );
?>
<!-- wp:details {"className":"groups-site-calendar-subscribe","fontSize":"small"} -->
<details class="wp-block-details groups-site-calendar-subscribe has-small-font-size"><summary><?php esc_html_e( 'Subscribe to calendar', 'wordcamporg' ); ?></summary>
	<!-- wp:paragraph -->
	<p><?php esc_html_e( 'Follow this group&rsquo;s upcoming events in your calendar. New and changed events show up there on their own.', 'wordcamporg' ); ?></p>
	<!-- /wp:paragraph -->

	<!-- wp:paragraph -->
	<p><a href="<?php echo esc_url( $webcal_url ); ?>"><?php esc_html_e( 'Open in your calendar app', 'wordcamporg' ); ?></a></p>
	<!-- /wp:paragraph -->

	<!-- wp:html -->
	<label for="groups-site-calendar-subscribe-url"><?php esc_html_e( 'For Google Calendar or another web calendar, add a calendar &ldquo;From URL&rdquo; and paste this address:', 'wordcamporg' ); ?></label>
	<textarea id="groups-site-calendar-subscribe-url" class="groups-site-calendar-subscribe__url" rows="3" readonly><?php echo esc_textarea( $feed_url ); ?></textarea>
	<!-- /wp:html -->
</details>
<!-- /wp:details -->
