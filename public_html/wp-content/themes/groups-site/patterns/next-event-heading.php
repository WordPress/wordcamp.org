<?php
/**
 * Title: Next event heading
 * Slug: groups-site/next-event-heading
 * Categories: groups-site
 * Inserter: no
 *
 * @package WordCamp\Groups\Site
 */

namespace WordCamp\Groups\Site\Patterns\NextEventHeading;

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:heading {"level":2,"fontSize":"heading-3","style":{"spacing":{"margin":{"top":"0","bottom":"var:preset|spacing|30"}}}} -->
<h2 class="wp-block-heading has-heading-3-font-size" style="margin-top:0;margin-bottom:var(--wp--preset--spacing--30)"><?php esc_html_e( 'Next event', 'wordcamporg' ); ?></h2>
<!-- /wp:heading -->
