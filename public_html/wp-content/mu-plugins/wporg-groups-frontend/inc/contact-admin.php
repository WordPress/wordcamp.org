<?php
/**
 * The wp-admin Contact menu: saved messages, and the settings for who gets
 * emailed and the chat links.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Contact\Admin;

use WordCamp\Groups\Frontend\Contact;
use WordCamp\Groups\Lead_Organizer;
use WP_Error;
use WP_Post;

use function WordCamp\Groups\Frontend\RSVP_Confirmation\plain_text;

defined( 'WPINC' ) || die();

const PAGE          = 'wporg-contact';
const SETTINGS_PAGE = 'wporg-contact-settings';

/** The same organizers who can open the group's Settings. */
const CAPABILITY = 'edit_others_posts';

/**
 * Bootstrap the menu.
 */
function bootstrap(): void {
	add_action( 'admin_menu', __NAMESPACE__ . '\add_pages' );
	add_filter( 'submenu_file', __NAMESPACE__ . '\select_submenu' );
}

/**
 * Add the Contact menu, with its Messages and Settings pages.
 */
function add_pages(): void {
	$messages = add_menu_page(
		__( 'Contact messages', 'wordcamporg' ),
		__( 'Contact', 'wordcamporg' ),
		CAPABILITY,
		PAGE,
		__NAMESPACE__ . '\render_messages_page',
		'dashicons-email',
		26
	);

	// Without this, the first item would be a second "Contact".
	add_submenu_page( PAGE, __( 'Contact messages', 'wordcamporg' ), __( 'Messages', 'wordcamporg' ), CAPABILITY, PAGE );

	$settings = add_submenu_page(
		PAGE,
		__( 'Contact settings', 'wordcamporg' ),
		__( 'Settings', 'wordcamporg' ),
		CAPABILITY,
		SETTINGS_PAGE,
		__NAMESPACE__ . '\render_settings_page'
	);

	add_action( "load-$messages", __NAMESPACE__ . '\handle_message_actions' );
	add_action( "load-$settings", __NAMESPACE__ . '\handle_settings_save' );
}

/**
 * Mark the open page in the menu. GatherPress's own filter clears it on other plugins' pages.
 *
 * @param string|null $submenu_file The submenu item to mark.
 */
function select_submenu( $submenu_file ) {
	global $plugin_page;

	return in_array( $plugin_page, array( PAGE, SETTINGS_PAGE ), true ) ? $plugin_page : $submenu_file;
}

/**
 * The Messages page's URL.
 */
function get_url( array $args = array() ): string {
	return add_query_arg( $args, admin_url( 'admin.php?page=' . PAGE ) );
}

/**
 * The Settings page's URL.
 */
function get_settings_url(): string {
	return admin_url( 'admin.php?page=' . SETTINGS_PAGE );
}

/**
 * The views of the message list, with their query arguments.
 *
 * @return array<string, array{label: string, query: array}>
 */
function get_views(): array {
	return array(
		'inbox' => array(
			'label' => __( 'Messages', 'wordcamporg' ),
			'query' => array( 'post_status' => 'private' ),
		),
		'spam'  => array(
			'label' => __( 'Spam', 'wordcamporg' ),
			'query' => array(
				'post_status' => 'trash',
				'meta_key'    => Contact\SPAM_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One group's messages.
			),
		),
		'trash' => array(
			'label' => __( 'Trash', 'wordcamporg' ),
			'query' => array(
				'post_status'  => 'trash',
				'meta_key'     => Contact\SPAM_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Ditto.
				'meta_compare' => 'NOT EXISTS',
			),
		),
	);
}

/**
 * The view a message is in.
 */
function get_message_view( WP_Post $post ): string {
	if ( 'trash' !== $post->post_status ) {
		return 'inbox';
	}

	return get_post_meta( $post->ID, Contact\SPAM_META, true ) ? 'spam' : 'trash';
}

/**
 * What can be done to a message in each view.
 *
 * @return array<string, string> Labels by action.
 */
function get_actions( string $view ): array {
	$actions = array(
		'inbox' => array(
			'spam'  => __( 'Spam', 'wordcamporg' ),
			'trash' => __( 'Trash', 'wordcamporg' ),
		),
		'spam'  => array(
			'restore' => __( 'Not spam', 'wordcamporg' ),
			'delete'  => __( 'Delete permanently', 'wordcamporg' ),
		),
		'trash' => array(
			'restore' => __( 'Restore', 'wordcamporg' ),
			'delete'  => __( 'Delete permanently', 'wordcamporg' ),
		),
	);

	return $actions[ $view ];
}

/**
 * A saved message, or null if the ID isn't one.
 */
function get_message( int $post_id ): ?WP_Post {
	$post = get_post( $post_id );

	return $post && Contact\POST_TYPE === $post->post_type ? $post : null;
}

/**
 * Apply one action to a message, if it's offered in the message's view.
 */
function apply_action( string $action, int $post_id ): bool {
	$post = get_message( $post_id );

	if ( ! $post || ! isset( get_actions( get_message_view( $post ) )[ $action ] ) ) {
		return false;
	}

	switch ( $action ) {
		case 'spam':
			Contact\mark_as_spam( $post_id );
			break;
		case 'trash':
			wp_trash_post( $post_id );
			break;
		case 'restore':
			delete_post_meta( $post_id, Contact\SPAM_META );
			wp_untrash_post( $post_id );
			break;
		case 'delete':
			wp_delete_post( $post_id, true );
			break;
	}

	return true;
}

/**
 * Save the settings, before the page renders.
 */
function handle_settings_save(): void {
	if ( ! isset( $_POST['contact_settings'] ) ) {
		return;
	}

	check_admin_referer( SETTINGS_PAGE );
	$result = save_settings( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is cleaned where it's saved.

	if ( is_wp_error( $result ) ) {
		add_settings_error( SETTINGS_PAGE, $result->get_error_code(), $result->get_error_message() );
		return;
	}

	wp_safe_redirect( add_query_arg( 'updated', '1', get_settings_url() ) );
	exit;
}

/**
 * Apply message actions, before the page renders.
 */
function handle_message_actions(): void {
	require_once __DIR__ . '/class-contact-messages-table.php';

	$table  = new Messages_Table();
	$action = $table->current_action();
	$ids    = array_map( 'absint', (array) wp_unslash( $_GET['message_id'] ?? array() ) );

	if ( ! $action || ! $ids ) {
		return;
	}

	check_admin_referer( 'bulk-messages' );

	$count = count( array_filter( $ids, static fn( $id ) => apply_action( $action, $id ) ) );

	wp_safe_redirect(
		get_url(
			array(
				'view'    => $table->view,
				'updated' => $count,
			)
		)
	);
	exit;
}

/**
 * Save both settings, or neither.
 *
 * @param array $data The posted form, unslashed.
 * @return true|WP_Error
 */
function save_settings( array $data ) {
	$links = Contact\sanitize_links( array_filter( (array) ( $data['links'] ?? array() ), 'is_array' ) );

	if ( is_wp_error( $links ) ) {
		return $links;
	}

	$saved = Contact\save_recipients( array_map( 'absint', (array) ( $data['recipients'] ?? array() ) ) );

	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	update_option( Contact\LINKS_OPTION, $links );

	return true;
}

/**
 * The Messages page: one message, or the list.
 */
function render_messages_page(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks what to show.
	$message = is_numeric( $_GET['message_id'] ?? '' ) ? get_message( absint( $_GET['message_id'] ) ) : null;

	echo '<div class="wrap">';

	if ( $message ) {
		render_message( $message );
	} else {
		render_list();
	}

	echo '</div>';
}

/**
 * The notice after something was saved or changed.
 */
function render_success_notice( string $text ): void {
	wp_admin_notice(
		esc_html( $text ),
		array(
			'type'        => 'success',
			'dismissible' => true,
		)
	);
}

/**
 * The message list.
 */
function render_list(): void {
	$table = new Messages_Table();
	$table->prepare_items();
	$page_url = Contact\get_page_url();
	?>
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Contact messages', 'wordcamporg' ); ?></h1>
	<?php if ( $page_url ) : ?>
		<a class="page-title-action" href="<?php echo esc_url( $page_url ); ?>"><?php esc_html_e( 'View Contact page', 'wordcamporg' ); ?></a>
	<?php endif; ?>
	<hr class="wp-header-end">
	<?php
	$updated = absint( $_GET['updated'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a notice.

	if ( $updated ) {
		/* translators: %s: number of messages. */
		render_success_notice( sprintf( _n( '%s message updated.', '%s messages updated.', $updated, 'wordcamporg' ), number_format_i18n( $updated ) ) );
	}

	if ( ! $page_url ) {
		wp_admin_notice(
			sprintf(
				/* translators: %s: the page address, like /contact/. */
				esc_html__( 'Your group has no published page at %s, so visitors don’t see a Contact link.', 'wordcamporg' ),
				'<code>/' . Contact\PAGE_SLUG . '/</code>'
			),
			array( 'type' => 'warning' )
		);
	}
	?>
	<p><?php esc_html_e( 'Messages sent from your Contact page. Every organizer of this group can read them here. Spam and trash are deleted after 30 days.', 'wordcamporg' ); ?></p>
	<?php $table->views(); ?>
	<form method="get">
		<input type="hidden" name="page" value="<?php echo esc_attr( PAGE ); ?>">
		<input type="hidden" name="view" value="<?php echo esc_attr( $table->view ); ?>">
		<?php
		$table->search_box( __( 'Search messages', 'wordcamporg' ), 'contact-messages' );
		$table->display();
		?>
	</form>
	<?php
}

/**
 * One message.
 */
function render_message( WP_Post $post ): void {
	$view   = get_message_view( $post );
	$fields = Contact\get_message_fields( $post );
	?>
	<h1>
		<?php
		/* translators: %s: sender's name. */
		echo esc_html( sprintf( __( 'Message from %s', 'wordcamporg' ), $fields['name'] ) );
		?>
	</h1>
	<p><a href="<?php echo esc_url( get_url( array( 'view' => $view ) ) ); ?>"><?php esc_html_e( '← Back to messages', 'wordcamporg' ); ?></a></p>
	<div class="card">
		<p>
			<strong><?php echo esc_html( $fields['name'] ); ?></strong>
			&lt;<?php echo esc_html( $fields['email'] ); ?>&gt;<br>
			<?php echo esc_html( get_message_date( $post ) ); ?>
		</p>
		<p style="overflow-wrap: anywhere"><?php echo nl2br( esc_html( $fields['message'] ) ); ?></p>
	</div>
	<p>
		<?php if ( 'inbox' === $view ) : ?>
			<a class="button button-primary" href="<?php echo esc_url( get_reply_url( $fields['email'] ) ); ?>"><?php esc_html_e( 'Reply by email', 'wordcamporg' ); ?></a>
		<?php endif; ?>
		<?php foreach ( get_actions( $view ) as $action => $label ) : ?>
			<a class="button" href="<?php echo esc_url( get_action_url( $action, $post ) ); ?>"><?php echo esc_html( $label ); ?></a>
		<?php endforeach; ?>
	</p>
	<?php
}

/**
 * When a message was sent, in the site's date and time format.
 */
function get_message_date( WP_Post $post ): string {
	return get_the_date( '', $post ) . ' ' . get_the_time( '', $post );
}

/**
 * A `mailto:` link that starts a reply.
 */
function get_reply_url( string $email ): string {
	/* translators: %s: group name. */
	$subject = sprintf( __( 'Re: Your message to %s', 'wordcamporg' ), plain_text( get_bloginfo( 'name' ) ) );

	return 'mailto:' . rawurlencode( $email ) . '?subject=' . rawurlencode( $subject );
}

/**
 * The link that applies an action to a message.
 */
function get_action_url( string $action, WP_Post $post ): string {
	return wp_nonce_url(
		get_url(
			array(
				'view'    => get_message_view( $post ),
				'action'  => $action,
				'message_id' => $post->ID,
			)
		),
		'bulk-messages'
	);
}

/**
 * The Settings page.
 */
function render_settings_page(): void {
	$organizers = Contact\get_organizers();
	$recipients = array_keys( Contact\get_recipients() );
	$links      = Contact\get_links();
	$errors     = get_settings_errors( SETTINGS_PAGE );

	// Every organizer of a group without a lead, which is more than can be saved.
	if ( count( $recipients ) > Contact\MAX_RECIPIENTS ) {
		$recipients = array();
	}

	// After an error, show what was typed.
	if ( $errors ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked in `handle_settings_save()`; escaped below.
		$recipients = array_map( 'absint', (array) ( $_POST['recipients'] ?? array() ) );
		$links      = array_filter( (array) wp_unslash( $_POST['links'] ?? array() ), 'is_array' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}

	$links = array_values( $links ) ?: array( array() );
	?>
	<div class="wrap">
	<h1><?php esc_html_e( 'Contact settings', 'wordcamporg' ); ?></h1>
	<?php
	if ( $errors ) {
		wp_admin_notice(
			esc_html( __( 'Settings not saved.', 'wordcamporg' ) . ' ' . $errors[0]['message'] ),
			array( 'type' => 'error' )
		);
	} elseif ( isset( $_GET['updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a notice.
		render_success_notice( __( 'Settings saved.', 'wordcamporg' ) );
	}
	?>
	<form method="post" action="<?php echo esc_url( get_settings_url() ); ?>">
		<?php wp_nonce_field( SETTINGS_PAGE ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Who gets the emails', 'wordcamporg' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Who gets the emails', 'wordcamporg' ); ?></legend>
						<?php foreach ( $organizers as $user ) : ?>
							<label>
								<input type="checkbox" name="recipients[]" value="<?php echo esc_attr( $user->ID ); ?>" <?php checked( in_array( $user->ID, $recipients, true ) ); ?>>
								<?php echo esc_html( $user->display_name ); ?>
								<?php if ( Lead_Organizer\is_lead( $user ) ) : ?>
									(<?php esc_html_e( 'Lead Organizer', 'wordcamporg' ); ?>)
								<?php endif; ?>
							</label><br>
						<?php endforeach; ?>
						<p class="description">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: the most organizers who can be chosen. */
									__( 'Choose up to %d. If nobody is chosen, the lead organizer gets them.', 'wordcamporg' ),
									Contact\MAX_RECIPIENTS
								)
							);
							?>
						</p>
					</fieldset>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Chat and social links', 'wordcamporg' ); ?></th>
				<td>
					<div id="contact-links">
						<?php foreach ( $links as $index => $link ) : ?>
							<?php render_link_row( (string) $index, (array) $link ); ?>
						<?php endforeach; ?>
					</div>
					<template id="contact-link-template"><?php render_link_row( '__index__', array() ); ?></template>
					<p><button type="button" class="button" id="contact-add-link"><?php esc_html_e( 'Add link', 'wordcamporg' ); ?></button></p>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %d: the most links a group can have. */
								__( 'Where people can talk with your group, like Slack or WhatsApp. Shown on your home page and Contact page. Up to %d. Clear both fields to remove a link.', 'wordcamporg' ),
								Contact\MAX_LINKS
							)
						);
						?>
					</p>
				</td>
			</tr>
		</table>
		<?php submit_button( __( 'Save settings', 'wordcamporg' ), 'primary', 'contact_settings' ); ?>
	</form>
	</div>
	<?php
	wp_print_inline_script_tag(
		sprintf(
			"( function () {
				const list = document.getElementById( 'contact-links' );
				const button = document.getElementById( 'contact-add-link' );
				const template = document.getElementById( 'contact-link-template' );
				const update = () => { button.hidden = list.children.length >= %d; };
				button.addEventListener( 'click', () => {
					list.insertAdjacentHTML( 'beforeend', template.innerHTML.replaceAll( '__index__', list.children.length ) );
					list.lastElementChild.querySelector( 'input' ).focus();
					update();
				} );
				update();
			} )();",
			Contact\MAX_LINKS
		)
	);
}

/**
 * One link's name and address fields.
 */
function render_link_row( string $index, array $link ): void {
	?>
	<p>
		<input type="text" name="links[<?php echo esc_attr( $index ); ?>][label]" value="<?php echo esc_attr( $link['label'] ?? '' ); ?>" maxlength="<?php echo esc_attr( Contact\MAX_NAME_LENGTH ); ?>" placeholder="Slack" aria-label="<?php esc_attr_e( 'Link name', 'wordcamporg' ); ?>">
		<input type="url" class="regular-text" name="links[<?php echo esc_attr( $index ); ?>][url]" value="<?php echo esc_attr( $link['url'] ?? '' ); ?>" placeholder="https://" aria-label="<?php esc_attr_e( 'Web address', 'wordcamporg' ); ?>">
	</p>
	<?php
}
