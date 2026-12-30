<?php
/**
 * Title: Next event card
 * Slug: groups-site/next-event-card
 * Categories: groups-site
 * Inserter: no
 *
 * The front page's featured event. Unlike `groups-site/event-card`, the whole
 * card isn't a link, because it holds the RSVP controls.
 *
 * @package WordCamp\Groups\Site
 */

namespace WordCamp\Groups\Site\Patterns\NextEventCard;

defined( 'ABSPATH' ) || exit;
?>
<!-- wp:group {"className":"groups-site-next-event-card","layout":{"type":"default"}} -->
<div class="wp-block-group groups-site-next-event-card">
	<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"16/9"} /-->
	<!-- wp:group {"className":"groups-site-next-event-card__body","style":{"spacing":{"padding":{"top":"24px","right":"24px","bottom":"24px","left":"24px"},"blockGap":"var:preset|spacing|10"}},"layout":{"type":"default"}} -->
	<div class="wp-block-group groups-site-next-event-card__body" style="padding-top:24px;padding-right:24px;padding-bottom:24px;padding-left:24px">
		<!-- wp:gatherpress/event-date {"displayType":"start","startDateFormat":"M j, Y · g:i A","showTimezone":"yes","className":"has-group-datetime-format","fontSize":"small","textColor":"blueberry-1","style":{"typography":{"fontWeight":"600","textTransform":"uppercase","letterSpacing":"0.04em"}}} /-->
		<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"heading-4","style":{"spacing":{"margin":{"top":"0"}},"typography":{"lineHeight":"1.2"}}} /-->
		<!-- wp:post-excerpt {"moreText":"","excerptLength":35,"fontSize":"small","textColor":"charcoal-3"} /-->
		<!-- wp:group {"className":"groups-site-card-meta","style":{"spacing":{"blockGap":"4px"}},"layout":{"type":"default"}} -->
		<div class="wp-block-group groups-site-card-meta">
			<!-- wp:groups-site/event-format /-->
			<!-- wp:gatherpress/venue -->
				<!-- wp:post-title {"level":0,"fontSize":"small","fontFamily":"inter","textColor":"charcoal-4","style":{"spacing":{"margin":{"top":"0","bottom":"0"}},"typography":{"fontWeight":"400","lineHeight":"1.55"}}} /-->
			<!-- /wp:gatherpress/venue -->
		</div>
		<!-- /wp:group -->
		<!-- wp:wporg/event-rsvp {"lock":{"move":true,"remove":true}} /-->
	</div>
	<!-- /wp:group -->
</div>
<!-- /wp:group -->
