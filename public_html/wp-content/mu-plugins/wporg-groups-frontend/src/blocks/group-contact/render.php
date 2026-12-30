<?php
/**
 * Server-side rendering for the wporg/group-contact block.
 *
 * `form` is the contact form and `links` the card of chat links beside it on the
 * Contact page. `card` is the group home's sidebar version: the chat links and a
 * link to the Contact page.
 *
 * @package WordCamp\Groups\Frontend
 */

use WordCamp\Groups\Frontend\Contact;

$wporg_variant  = $attributes['variant'] ?? 'form';
$wporg_is_card  = 'card' === $wporg_variant;
$wporg_page_url = Contact\get_page_url();
$wporg_links    = Contact\get_links();

if ( 'form' !== $wporg_variant && ! $wporg_links && ! ( $wporg_is_card && $wporg_page_url ) ) {
	return;
}

$wporg_state  = Contact\form_state();
$wporg_errors = $wporg_state['errors'];
$wporg_user   = wp_get_current_user();
$wporg_values = wp_parse_args(
	$wporg_state['values'],
	array(
		'name'    => $wporg_user->display_name,
		'email'   => $wporg_user->user_email,
		'message' => '',
	)
);
$wporg_fields = array(
	'name'    => array( __( 'Your name', 'wordcamporg' ), 'text', 'name', Contact\MAX_NAME_LENGTH ),
	'email'   => array( __( 'Your email address', 'wordcamporg' ), 'email', 'email', 254 ),
	'message' => array( __( 'Message', 'wordcamporg' ), 'textarea', 'off', Contact\MAX_MESSAGE_LENGTH ),
);

$wporg_wrapper = get_block_wrapper_attributes( array( 'class' => 'wporg-group-contact is-' . $wporg_variant ) );
?>
<div <?php echo $wporg_wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by core. ?>>
	<?php if ( 'form' === $wporg_variant ) : ?>
		<section id="<?php echo esc_attr( Contact\FORM_ID ); ?>" class="wporg-group-contact__form-section" aria-label="<?php esc_attr_e( 'Send a message', 'wordcamporg' ); ?>">
			<?php if ( isset( $_GET[ Contact\SENT_ARG ] ) && ! $wporg_errors->has_errors() ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a notice. ?>
				<p class="wporg-group-contact__notice is-success" role="status"><?php esc_html_e( 'Message sent. An organizer will reply.', 'wordcamporg' ); ?></p>
			<?php else : ?>
				<?php if ( $wporg_errors->has_errors() ) : ?>
					<p class="wporg-group-contact__notice is-error" role="alert">
						<?php echo esc_html( $wporg_errors->get_error_message( 'form' ) ?: __( 'Your message wasn’t sent. Check the fields below.', 'wordcamporg' ) ); ?>
					</p>
				<?php endif; ?>

				<form class="wporg-group-contact__form" method="post" action="<?php echo esc_url( get_permalink() . '#' . Contact\FORM_ID ); ?>">
					<?php
					foreach ( $wporg_fields as $wporg_field => list( $wporg_label, $wporg_type, $wporg_autocomplete, $wporg_max_length ) ) :
						$wporg_id    = 'wporg-group-contact-' . $wporg_field;
						$wporg_error = $wporg_errors->get_error_message( $wporg_field );
						$wporg_value = 'textarea' === $wporg_type ? esc_textarea( $wporg_values[ $wporg_field ] ) : esc_attr( $wporg_values[ $wporg_field ] );
						// Core's content filters change these. Zero-padded, because core turns `&#91;` back into a bracket.
						$wporg_value = str_replace( array( '[', ']', 'Wordpress' ), array( '&#091;', '&#093;', '&#087;ordpress' ), $wporg_value );
						$wporg_attrs = sprintf(
							'id="%1$s" name="contact_%2$s" autocomplete="%3$s" maxlength="%4$d" required%5$s',
							esc_attr( $wporg_id ),
							esc_attr( $wporg_field ),
							esc_attr( $wporg_autocomplete ),
							$wporg_max_length,
							$wporg_error ? sprintf( ' aria-invalid="true" aria-describedby="%s-error"', esc_attr( $wporg_id ) ) : ''
						);
						?>
						<div class="wporg-group-contact__field">
							<label for="<?php echo esc_attr( $wporg_id ); ?>"><?php echo esc_html( $wporg_label ); ?></label>
							<?php if ( 'textarea' === $wporg_type ) : ?>
								<textarea rows="7" <?php echo $wporg_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?>><?php echo $wporg_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?></textarea>
							<?php else : ?>
								<input type="<?php echo esc_attr( $wporg_type ); ?>" value="<?php echo $wporg_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?>" <?php echo $wporg_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above. ?>>
							<?php endif; ?>
							<?php if ( $wporg_error ) : ?>
								<p class="wporg-group-contact__error" id="<?php echo esc_attr( $wporg_id ); ?>-error"><?php echo esc_html( $wporg_error ); ?></p>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>

					<?php Contact\get_spam_prevention()->render_field_honeypot(); ?>

					<p class="wporg-group-contact__note"><?php esc_html_e( 'Your name, email address and message are saved for this group’s organizers to read.', 'wordcamporg' ); ?></p>
					<div class="wp-block-button">
						<button type="submit" class="wp-block-button__link wp-element-button"><?php esc_html_e( 'Send message', 'wordcamporg' ); ?></button>
					</div>
				</form>
			<?php endif; ?>
		</section>
	<?php else : ?>
		<div class="wporg-group-contact__panel">
			<h2 class="wporg-group-contact__heading">
				<?php echo esc_html( $wporg_is_card ? __( 'Contact', 'wordcamporg' ) : __( 'Join the conversation', 'wordcamporg' ) ); ?>
			</h2>
			<?php if ( ! $wporg_is_card ) : ?>
				<p><?php esc_html_e( 'Have a quick question, or want to get to know other members? Find the group here:', 'wordcamporg' ); ?></p>
			<?php endif; ?>
			<?php if ( $wporg_links ) : ?>
				<ul class="wporg-group-contact__links">
					<?php foreach ( $wporg_links as $wporg_link ) : ?>
						<li><a href="<?php echo esc_url( $wporg_link['url'] ); ?>" rel="nofollow"><?php echo esc_html( $wporg_link['label'] ); ?>&nbsp;<span aria-hidden="true">↗</span></a></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( $wporg_is_card && $wporg_page_url ) : ?>
				<p><a href="<?php echo esc_url( $wporg_page_url ); ?>"><?php esc_html_e( 'Contact the organizers', 'wordcamporg' ); ?>&nbsp;<span aria-hidden="true">→</span></a></p>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</div>
