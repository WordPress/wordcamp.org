<?php
/**
 * Title: Subscribe to calendar
 * Slug: groups-site/calendar-subscribe
 * Categories: groups-site
 * Inserter: no
 *
 * Links that subscribe a visitor's calendar to the group's upcoming events, in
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
 * Calendar, Outlook). Google Calendar doesn't answer that scheme, so it gets a
 * link of its own that asks to add the feed. Google doesn't document that
 * link. Any other web calendar takes the feed's address, which the copy button
 * hands over; a link to it would only download a one-off copy.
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
$google_url = 'https://www.google.com/calendar/render?cid=' . rawurlencode( $webcal_url );

/* translators: %s: the address of the group's calendar feed. */
$failed_text = sprintf( __( 'Couldn&rsquo;t copy the address. It&rsquo;s %s', 'wordcamporg' ), $feed_url );
?>
<!-- wp:group {"className":"groups-site-calendar-subscribe","style":{"spacing":{"blockGap":"var:preset|spacing|10"}}} -->
<div class="wp-block-group groups-site-calendar-subscribe">
	<!-- wp:heading {"className":"groups-site-calendar-subscribe__heading"} -->
	<h2 class="wp-block-heading groups-site-calendar-subscribe__heading"><?php esc_html_e( 'Subscribe to calendar', 'wordcamporg' ); ?></h2>
	<!-- /wp:heading -->

	<!-- wp:html -->
	<ul class="groups-site-calendar-subscribe__links">
		<li><a href="<?php echo esc_url( $google_url ); ?>" rel="nofollow"><?php esc_html_e( 'Add to Google Calendar', 'wordcamporg' ); ?>&nbsp;<span aria-hidden="true">↗</span></a></li>
		<li><a href="<?php echo esc_url( $webcal_url ); ?>"><?php esc_html_e( 'Open in your calendar app', 'wordcamporg' ); ?></a></li>
		<?php // Shown by calendar-subscribe.js: without JavaScript it couldn't copy anything. ?>
		<li class="groups-site-calendar-subscribe__copy" data-url="<?php echo esc_url( $feed_url ); ?>" data-copied="<?php esc_attr_e( 'Copied. Paste it where your calendar asks for a URL.', 'wordcamporg' ); ?>" data-failed="<?php echo esc_attr( $failed_text ); ?>" hidden><button type="button"><?php esc_html_e( 'Copy feed address', 'wordcamporg' ); ?></button></li>
	</ul>
	<div class="groups-site-calendar-subscribe__status" role="status"></div>
	<!-- /wp:html -->
</div>
<!-- /wp:group -->
