<?php
/**
 * Server-side rendering for the wporg/event-photos block.
 *
 * The photos of a past event (#2469), each linking to its full-size file, with
 * a remove button for those who may manage them.
 * Renders nothing before the event ends, behind its password, or when there
 * are no photos. See `inc/event-photos.php`.
 *
 * @package WordCamp\Groups\Frontend
 */

use function WordCamp\Groups\Frontend\Event_Photos\current_user_can_manage_photos;
use function WordCamp\Groups\Frontend\Event_Photos\get_photos_to_show;

use const WordCamp\Groups\Frontend\REST\NAMESPACE_V1;

$event_post_id = $block->context['postId'] ?? get_the_ID();

if ( ! $event_post_id ) {
	$event_post_id = get_queried_object_id();
}

$event_post_id = (int) $event_post_id;
$photo_ids     = get_photos_to_show( $event_post_id );

if ( ! $photo_ids ) {
	return;
}

$heading_id  = 'wporg-event-photos-heading-' . $event_post_id;
$event_title = wp_strip_all_tags( get_the_title( $event_post_id ) );

$can_remove = current_user_can_manage_photos( $event_post_id );
$attributes = array(
	'class'           => 'wporg-event-photos',
	'aria-labelledby' => $heading_id,
);

// Only those who can remove photos get the script's context, and a nonce.
if ( $can_remove ) {
	$attributes['data-wp-interactive'] = 'wporg/event-photos';
	$attributes['data-wp-context']     = wp_json_encode(
		array(
			'restNonce'    => wp_create_nonce( 'wp_rest' ),
			'confirm'      => __( 'Remove this photo? It will be deleted for good.', 'wordcamporg' ),
			'error'        => __( 'The photo could not be removed. Please try again.', 'wordcamporg' ),
			'errorMessage' => '',
		)
	);
}

$wrapper_attributes = get_block_wrapper_attributes( $attributes );
?>
<section <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
	<h2 class="wporg-event-photos__heading has-heading-4-font-size" id="<?php echo esc_attr( $heading_id ); ?>"><?php esc_html_e( 'Photos', 'wordcamporg' ); ?></h2>

	<ul class="wporg-event-photos__grid">
		<?php foreach ( $photo_ids as $index => $photo_id ) : ?>
			<?php
			// The image is the link's only content, so its alt text names the link too.
			$alt = trim( (string) get_post_meta( $photo_id, '_wp_attachment_image_alt', true ) );

			if ( '' === $alt ) {
				$alt = sprintf(
					/* translators: 1: Photo number. 2: Number of photos. 3: Event title. */
					__( 'Photo %1$d of %2$d from %3$s', 'wordcamporg' ),
					$index + 1,
					count( $photo_ids ),
					$event_title
				);
			}
			?>
			<li>
				<a class="wporg-event-photos__link" href="<?php echo esc_url( wp_get_attachment_url( $photo_id ) ); ?>">
					<?php
					echo wp_get_attachment_image(
						$photo_id,
						'medium_large',
						false,
						array(
							'class'   => 'wporg-event-photos__image',
							'alt'     => $alt,
							'loading' => 'lazy',
							'sizes'   => '(max-width: 599px) 50vw, 240px',
						)
					);
					?>
				</a>
				<?php if ( $can_remove ) : ?>
					<?php
					$route        = '/' . NAMESPACE_V1 . "/event/{$event_post_id}/photos/{$photo_id}";
					$item_context = array(
						'api'     => rest_url( $route ),
						'route'   => $route,
						'loading' => false,
					);
					$button_label = sprintf(
						/* translators: 1: Photo number. 2: Number of photos. */
						__( 'Remove photo %1$d of %2$d', 'wordcamporg' ),
						$index + 1,
						count( $photo_ids )
					);
					?>
					<button
						type="button"
						class="wporg-event-photos__remove"
						aria-label="<?php echo esc_attr( $button_label ); ?>"
						data-wp-context="<?php echo esc_attr( wp_json_encode( $item_context ) ); ?>"
						data-wp-on--click="actions.remove"
						data-wp-bind--disabled="context.loading"
						data-wp-bind--aria-busy="context.loading"
					><?php esc_html_e( 'Remove', 'wordcamporg' ); ?></button>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>

	<?php if ( $can_remove ) : ?>
		<p class="wporg-event-photos__error" role="alert" data-wp-text="context.errorMessage"></p>
	<?php endif; ?>
</section>
