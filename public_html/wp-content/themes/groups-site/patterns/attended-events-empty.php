<?php
/**
 * Title: Attended events - empty
 * Slug: groups-site/attended-events-empty
 * Categories: groups-site
 * Inserter: no
 *
 * Shown on the attended-events page to a member who hasn't been to anything yet.
 *
 * @package WordCamp\Groups\Site
 */

namespace WordCamp\Groups\Site\Patterns\AttendedEventsEmpty;

defined( 'ABSPATH' ) || exit;

$events_url = get_post_type_archive_link( 'gatherpress_event' ) ?: home_url( '/event/' );
?>
<!-- wp:group {"className":"groups-site-events-empty","layout":{"type":"constrained","justifyContent":"left"}} -->
<div class="wp-block-group groups-site-events-empty">
	<!-- wp:paragraph {"className":"groups-site-events-empty__title"} -->
	<p class="groups-site-events-empty__title"><?php esc_html_e( "You haven't attended any events with this group yet.", 'wordcamporg' ); ?></p>
	<!-- /wp:paragraph -->

	<!-- wp:paragraph {"textColor":"charcoal-3","className":"groups-site-events-empty__hint"} -->
	<p class="groups-site-events-empty__hint has-charcoal-3-color has-text-color"><a href="<?php echo esc_url( $events_url ); ?>"><?php esc_html_e( 'See what’s coming up', 'wordcamporg' ); ?></a></p>
	<!-- /wp:paragraph -->
</div>
<!-- /wp:group -->
