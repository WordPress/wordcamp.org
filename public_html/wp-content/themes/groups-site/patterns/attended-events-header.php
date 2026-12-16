<?php
/**
 * Title: Attended events - header
 * Slug: groups-site/attended-events-header
 * Categories: groups-site
 * Inserter: no
 *
 * The title at the top of a member's list of the events they attended.
 *
 * @package WordCamp\Groups\Site
 */

namespace WordCamp\Groups\Site\Patterns\AttendedEventsHeader;

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:heading {"level":1} -->
<h1 class="wp-block-heading"><?php esc_html_e( 'Events I attended', 'wordcamporg' ); ?></h1>
<!-- /wp:heading -->
