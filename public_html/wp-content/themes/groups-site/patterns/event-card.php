<?php
/**
 * Title: Event card
 * Slug: groups-site/event-card
 * Categories: groups-site
 * Inserter: no
 *
 * The single event card used inside `gatherpress-event-query` query loops -
 * the front page's "Upcoming events" section and the events archive both
 * reference this pattern from their `wp:post-template`, so the card is
 * defined once. Card-level polish (equal heights, bottom-pinned meta,
 * placeholder media, past-view muting) lives in `custom.css` under the
 * query-loop section.
 *
 * @package WordCamp\Groups\Site
 */

namespace WordCamp\Groups\Site\Patterns\EventCard;

defined( 'ABSPATH' ) || exit;

// GatherPress's label defaults live in `block.json`, which WordPress doesn't translate.
$rsvp_count_attributes = array(
	'fontSize'      => 'small',
	'textColor'     => 'charcoal-4',
	'style'         => array(
		'typography' => array(
			'fontWeight' => '600',
		),
	),
	/* translators: %d: Number of people attending the event, always 1. Keep the %d placeholder. */
	'singularLabel' => __( '%d attendee', 'wordcamporg' ),
	/* translators: %d: Number of people attending the event, 0 or 2 and up. Keep the %d placeholder. */
	'pluralLabel'   => __( '%d attendees', 'wordcamporg' ),
);
?>
<!-- wp:group {"style":{"spacing":{"blockGap":"0"},"border":{"width":"1px","color":"var:preset|color|light-grey-1","radius":"4px"}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group has-border-color" style="border-color:var(--wp--preset--color--light-grey-1);border-width:1px;border-radius:4px">
	<!-- wp:post-featured-image {"isLink":true,"aspectRatio":"16/9","style":{"border":{"radius":{"topLeft":"3px","topRight":"3px","bottomLeft":"0px","bottomRight":"0px"}}}} /-->
	<!-- wp:group {"style":{"spacing":{"padding":{"top":"24px","right":"24px","bottom":"24px","left":"24px"},"blockGap":"var:preset|spacing|10"}},"layout":{"type":"constrained"}} -->
	<div class="wp-block-group" style="padding-top:24px;padding-right:24px;padding-bottom:24px;padding-left:24px">
		<!-- wp:gatherpress/event-date {"displayType":"start","startDateFormat":"M j, Y · g:i A","showTimezone":"yes","className":"has-group-datetime-format","fontSize":"small","textColor":"blueberry-1","style":{"typography":{"fontWeight":"600","textTransform":"uppercase","letterSpacing":"0.04em"}}} /-->
		<!-- wp:post-title {"level":3,"isLink":true,"fontSize":"heading-6","style":{"spacing":{"margin":{"top":"0"}},"typography":{"lineHeight":"1.2"}}} /-->
		<!-- wp:post-excerpt {"moreText":"","excerptLength":25,"fontSize":"small","textColor":"charcoal-3"} /-->
		<!-- wp:group {"className":"groups-site-card-meta","style":{"spacing":{"blockGap":"4px"}},"layout":{"type":"constrained"}} -->
		<div class="wp-block-group groups-site-card-meta">
			<!-- wp:groups-site/event-cancelled /-->
			<!-- wp:groups-site/event-my-status /-->
			<!-- wp:gatherpress/rsvp-count <?php echo serialize_block_attributes( $rsvp_count_attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- serialize_block_attributes() escapes what could end the block comment. ?> /-->
			<!-- wp:groups-site/event-format /-->
			<!-- wp:gatherpress/venue -->
				<!-- wp:post-title {"level":0,"fontSize":"small","fontFamily":"inter","textColor":"charcoal-4","style":{"spacing":{"margin":{"top":"0","bottom":"0"}},"typography":{"fontWeight":"400","lineHeight":"1.55"}}} /-->
			<!-- /wp:gatherpress/venue -->
		</div>
		<!-- /wp:group -->
	</div>
	<!-- /wp:group -->
</div>
<!-- /wp:group -->
