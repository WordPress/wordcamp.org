<?php
/**
 * Server-side rendering for the wporg/event-resources block.
 *
 * The "From this event" section of a past event (#2502): links to the photo
 * album, the recording and the slides, and the organizer's recap. Renders
 * nothing before the event ends, behind its password, or when the organizer
 * hasn't added anything. See `inc/event-resources.php`.
 *
 * @package WordCamp\Groups\Frontend
 */

use function WordCamp\Groups\Frontend\Event_Resources\get_resource_links;
use function WordCamp\Groups\Frontend\Event_Resources\get_resources_to_show;

$event_post_id = $block->context['postId'] ?? get_the_ID();

if ( ! $event_post_id ) {
	$event_post_id = get_queried_object_id();
}

$resources = get_resources_to_show( (int) $event_post_id );

if ( null === $resources ) {
	return;
}

$event_post_id = (int) $event_post_id;
$heading_id    = 'wporg-event-resources-heading-' . $event_post_id;
$links         = get_resource_links( $resources );

$wrapper_attributes = get_block_wrapper_attributes(
	array(
		'class'           => 'wporg-event-resources',
		'aria-labelledby' => $heading_id,
	)
);
?>
<section <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
	<h2 class="wporg-event-resources__heading has-heading-4-font-size" id="<?php echo esc_attr( $heading_id ); ?>"><?php esc_html_e( 'From this event', 'wordcamporg' ); ?></h2>

	<?php if ( $links ) : ?>
		<ul class="wporg-event-resources__links">
			<?php foreach ( $links as $key => $resource_link ) : ?>
				<?php
				$link_label = sprintf(
					/* translators: %s: what the link leads to: Photos, Recording or Slides. */
					__( '%s (opens in a new tab)', 'wordcamporg' ),
					$resource_link['label']
				);
				?>
				<li>
					<a class="wporg-event-resources__link wporg-event-resources__link--<?php echo esc_attr( $key ); ?>" href="<?php echo esc_url( $resource_link['url'] ); ?>" target="_blank" rel="noopener noreferrer" aria-label="<?php echo esc_attr( $link_label ); ?>"><?php echo esc_html( $resource_link['label'] ); ?></a>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<?php if ( '' !== $resources['recap'] ) : ?>
		<p class="wporg-event-resources__recap"><?php echo nl2br( esc_html( $resources['recap'] ), false ); ?></p>
	<?php endif; ?>
</section>
