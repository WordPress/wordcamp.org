<?php
/**
 * Server-side rendering for the wporg/event-share block.
 *
 * A row of the info card (#2504): links that open WhatsApp, LinkedIn or X
 * with the event's title, date and link already written, and a button for
 * the device's own share sheet. See `inc/event-share.php`.
 *
 * @package WordCamp\Groups\Frontend
 */

use function WordCamp\Groups\Frontend\Event_Flyer\get_short_url;
use function WordCamp\Groups\Frontend\Event_Share\get_share_links;
use function WordCamp\Groups\Frontend\Event_Share\get_share_text;
use function WordCamp\Groups\Frontend\Event_Share\plain_text;

$event_post_id = $block->context['postId'] ?? get_the_ID();

if ( ! $event_post_id ) {
	$event_post_id = get_queried_object_id();
}

// Behind the password gate the title is all a visitor has seen, and the
// event's date isn't theirs to pass on.
if ( ! $event_post_id || ! get_permalink( $event_post_id ) || post_password_required( $event_post_id ) ) {
	return;
}

$event_post_id = (int) $event_post_id;
$label_id      = wp_unique_id( 'wporg-event-share-label-' );

$wrapper_attributes = get_block_wrapper_attributes(
	array(
		'class' => 'wporg-event-share',
	)
);
?>
<div <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
	<span class="wporg-event-share__label" id="<?php echo esc_attr( $label_id ); ?>"><?php esc_html_e( 'Share on', 'wordcamporg' ); ?></span>
	<ul class="wporg-event-share__links" aria-labelledby="<?php echo esc_attr( $label_id ); ?>">
		<?php foreach ( get_share_links( $event_post_id ) as $network => $share_link ) : ?>
			<?php
			$link_label = sprintf(
				/* translators: %s: name of a social network or chat app. */
				__( 'Share on %s (opens in a new tab)', 'wordcamporg' ),
				$share_link['label']
			);
			?>
			<li>
				<a class="wporg-event-share__link wporg-event-share__link--<?php echo esc_attr( $network ); ?>" href="<?php echo esc_url( $share_link['url'] ); ?>" target="_blank" rel="noopener noreferrer" aria-label="<?php echo esc_attr( $link_label ); ?>"><?php echo esc_html( $share_link['label'] ); ?></a>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php
	/*
	 * Rendered hidden and shown by `view.js` only where the browser has a
	 * share sheet (`navigator.share`), which is most phones: there it reaches
	 * every app the visitor has, not just the three above.
	 */
	?>
	<button
		type="button"
		class="wporg-event-share__more"
		data-title="<?php echo esc_attr( plain_text( get_the_title( $event_post_id ) ) ); ?>"
		data-text="<?php echo esc_attr( get_share_text( $event_post_id ) ); ?>"
		data-url="<?php echo esc_url( get_short_url( $event_post_id ) ); ?>"
		hidden
	><?php esc_html_e( 'Other apps', 'wordcamporg' ); ?></button>
</div>
