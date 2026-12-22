<?php
/**
 * Contacting a group's organizers (#2660).
 *
 * The `wporg/group-contact` block shows the group's chat links and a contact
 * form. A submitted message is saved as a private post, then emailed to the
 * organizers chosen in wp-admin → Contact → Settings (see `contact-admin.php`).
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Contact;

use Akismet;
use WordCamp\Groups\Lead_Organizer;
use WordCamp\Utilities\Form_Spam_Prevention;
use WP_Error;
use WP_Post;
use WP_User;

use function WordCamp\Groups\Frontend\RSVP_Confirmation\plain_text;

defined( 'WPINC' ) || die();

/** A saved message: the title is the sender's name, the excerpt their email. */
const POST_TYPE = 'wporg_contact';

/** Set on a trashed message that is spam, so core's trash cleanup deletes it. */
const SPAM_META = '_wporg_contact_spam';

const LINKS_OPTION      = 'wporg_groups_contact_links';
const RECIPIENTS_OPTION = 'wporg_groups_contact_recipients';

/** Stored in place of a user ID, so the choice follows an ownership transfer. */
const LEAD = 'lead';

const MAX_LINKS          = 10;
const MAX_RECIPIENTS     = 5;
const MAX_NAME_LENGTH    = 100;
const MAX_MESSAGE_LENGTH = 5000;

const BLOCK     = 'wporg/group-contact';
const PAGE_SLUG = 'contact';
const FORM_ID   = 'contact-form';
const SENT_ARG  = 'contact-sent';

/**
 * Bootstrap the feature.
 */
function bootstrap(): void {
	add_action( 'init', __NAMESPACE__ . '\register_message_post_type' );
	add_action( 'template_redirect', __NAMESPACE__ . '\handle_form_submission' );
	add_filter( 'wp_untrash_post_status', __NAMESPACE__ . '\restore_as_private', 10, 2 );
}

/**
 * Register the saved messages. Only organizers can reach them, by any route.
 */
function register_message_post_type(): void {
	register_post_type(
		POST_TYPE,
		array(
			'label'        => __( 'Contact messages', 'wordcamporg' ),
			'public'       => false,
			'can_export'   => false,
			'supports'     => false,
			'map_meta_cap' => true,
			// Core's defaults already keep other people's and private posts to organizers.
			'capabilities' => array_fill_keys( array( 'edit_posts', 'publish_posts', 'delete_posts' ), Admin\CAPABILITY ),
		)
	);
}

/**
 * Restore a message from the trash as private, not as a draft.
 *
 * @param string $status  Status core would restore the post with.
 * @param int    $post_id Post ID.
 */
function restore_as_private( $status, $post_id ) {
	return POST_TYPE === get_post_type( $post_id ) ? 'private' : $status;
}

/**
 * Create the group's Contact page, unless a page already has its slug.
 *
 * @return int|WP_Error Page ID.
 */
function create_page( int $author_id ) {
	$existing = get_page_by_path( PAGE_SLUG );

	if ( $existing ) {
		return $existing->ID;
	}

	return wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_title'   => __( 'Contact', 'wordcamporg' ),
			'post_name'    => PAGE_SLUG,
			'post_status'  => 'publish',
			'post_author'  => $author_id,
			'post_content' => sprintf(
				'<!-- wp:columns {"style":{"spacing":{"blockGap":{"top":"var:preset|spacing|50","left":"var:preset|spacing|50"}}}} -->
				<div class="wp-block-columns"><!-- wp:column -->
				<div class="wp-block-column"><!-- wp:paragraph -->
				<p>%1$s</p>
				<!-- /wp:paragraph -->

				<!-- wp:%2$s /--></div>
				<!-- /wp:column -->

				<!-- wp:column {"width":"312px"} -->
				<div class="wp-block-column" style="flex-basis:312px"><!-- wp:%2$s {"variant":"links"} /--></div>
				<!-- /wp:column --></div>
				<!-- /wp:columns -->',
				esc_html__( 'Have a question about the group or an upcoming event? Send us a message.', 'wordcamporg' ),
				BLOCK
			),
		),
		true
	);
}

/**
 * The Contact page's URL, or an empty string if it isn't published.
 */
function get_page_url(): string {
	$page = get_page_by_path( PAGE_SLUG );

	return $page && 'publish' === $page->post_status ? (string) get_permalink( $page ) : '';
}

/**
 * The group's chat and social links.
 *
 * @return array<int, array{label: string, url: string}>
 */
function get_links(): array {
	return (array) get_option( LINKS_OPTION, array() );
}

/**
 * Clean the links sent by the settings page. One bad link refuses the whole list.
 *
 * @param array $raw Rows with a `label` and a `url`.
 * @return array|WP_Error
 */
function sanitize_links( array $raw ) {
	$links = array();

	foreach ( $raw as $row ) {
		$label = sanitize_text_field( $row['label'] ?? '' );
		$typed = trim( (string) ( $row['url'] ?? '' ) );

		if ( '' === $label && '' === $typed ) {
			continue;
		}

		$url = sanitize_url( $typed, array( 'http', 'https' ) );

		// A mistyped `htps//example.org` comes back as `http://htps//example.org`, so look for a dot too.
		if ( '' === $label || ! str_contains( (string) wp_parse_url( $url, PHP_URL_HOST ), '.' ) ) {
			return new WP_Error(
				'invalid_link',
				__( 'Each link needs a name and a full web address, like https://example.org/.', 'wordcamporg' )
			);
		}

		$links[] = array(
			'label' => mb_substr( $label, 0, MAX_NAME_LENGTH ),
			'url'   => $url,
		);
	}

	return array_slice( $links, 0, MAX_LINKS );
}

/**
 * The group's lead organizer and organizers, by user ID. Administrators are ops accounts.
 *
 * @return array<int, WP_User>
 */
function get_organizers(): array {
	$organizers = get_users(
		array(
			'role__in' => array( Lead_Organizer\ROLE, 'editor' ),
			'orderby'  => 'display_name',
		)
	);

	// The lead first; the sort keeps everyone else in name order.
	usort( $organizers, static fn( $a, $b ) => Lead_Organizer\is_lead( $b ) <=> Lead_Organizer\is_lead( $a ) );

	return array_column( $organizers, null, 'ID' );
}

/**
 * Who gets an email about a new message, by user ID.
 *
 * The chosen people who are still organizers, or else the lead. A group
 * without a lead emails every organizer, so the message reaches someone.
 *
 * @return array<int, WP_User>
 */
function get_recipients(): array {
	$organizers = get_organizers();
	$leads      = array_filter( $organizers, 'WordCamp\Groups\Lead_Organizer\is_lead' );
	$chosen     = (array) get_option( RECIPIENTS_OPTION, array() );

	$recipients = array_filter(
		$organizers,
		static fn( $user ) => in_array( $user->ID, $chosen, true )
			|| ( Lead_Organizer\is_lead( $user ) && in_array( LEAD, $chosen, true ) )
	);

	return $recipients ?: ( $leads ?: $organizers );
}

/**
 * Store who gets the emails.
 *
 * @param int[] $user_ids Chosen organizers. None goes back to the lead.
 * @return true|WP_Error
 */
function save_recipients( array $user_ids ) {
	$chosen = array_intersect_key( get_organizers(), array_flip( $user_ids ) );

	if ( count( $chosen ) > MAX_RECIPIENTS ) {
		return new WP_Error(
			'too_many_recipients',
			sprintf(
				/* translators: %d: the most organizers who can be chosen. */
				__( 'Choose up to %d people to get the emails.', 'wordcamporg' ),
				MAX_RECIPIENTS
			)
		);
	}

	$stored = array_map( static fn( $user ) => Lead_Organizer\is_lead( $user ) ? LEAD : $user->ID, array_values( $chosen ) );

	update_option( RECIPIENTS_OPTION, $stored, false );

	return true;
}

/**
 * The shared spam helper. Its timestamp field isn't used: logged-out pages are cached.
 */
function get_spam_prevention(): Form_Spam_Prevention {
	return new Form_Spam_Prevention(
		array(
			'prefix'            => 'group-contact-',
			'individual_styles' => true,
		)
	);
}

/**
 * What the visitor typed and why it was refused, for the block to show again.
 *
 * @param array|null $set New state, or null to read it.
 * @return array{values: array<string, string>, errors: WP_Error}
 */
function form_state( ?array $set = null ): array {
	static $state = null;

	$state = $set ?? $state;

	return $state ?? array(
		'values' => array(),
		'errors' => new WP_Error(),
	);
}

/**
 * Handle a form posted to a page or post with the block, then redirect to its confirmation.
 *
 * There is no nonce: the form is public, and its logged-out page is cached.
 */
function handle_form_submission(): void {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- See above.
	if ( ! isset( $_POST['contact_message'] ) || ! is_singular() || ! has_block( BLOCK, get_queried_object_id() ) ) {
		return;
	}

	$values = array();

	foreach ( array( 'name', 'email', 'message' ) as $field ) {
		$value            = wp_unslash( $_POST[ "contact_$field" ] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- `submit_message()` cleans each field.
		$values[ $field ] = is_string( $value ) ? $value : '';
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	$result = submit_message( $values );

	if ( is_wp_error( $result ) ) {
		form_state(
			array(
				'values' => $values,
				'errors' => $result,
			)
		);

		return;
	}

	wp_safe_redirect( add_query_arg( SENT_ARG, '1', get_permalink( get_queried_object_id() ) ) . '#' . FORM_ID );
	exit;
}

/**
 * Check, save and email a message.
 *
 * Spam is saved without an email, and its sender isn't told.
 *
 * @param array{name: string, email: string, message: string} $values What the visitor typed, unslashed.
 * @return true|WP_Error Errors use the field's name as their code, or `form`.
 */
function submit_message( array $values ) {
	$name    = mb_substr( sanitize_text_field( $values['name'] ), 0, MAX_NAME_LENGTH );
	$email   = trim( $values['email'] );
	$message = trim( str_replace( "\r\n", "\n", wp_check_invalid_utf8( $values['message'] ) ) );
	$errors  = new WP_Error();

	if ( '' === $name ) {
		$errors->add( 'name', __( 'Enter your name.', 'wordcamporg' ) );
	}

	if ( ! is_email( $email ) ) {
		$errors->add( 'email', __( 'Enter an email address the organizers can reply to.', 'wordcamporg' ) );
	}

	if ( '' === $message ) {
		$errors->add( 'message', __( 'Write a message.', 'wordcamporg' ) );
	} elseif ( mb_strlen( $message ) > MAX_MESSAGE_LENGTH ) {
		$errors->add(
			'message',
			sprintf(
				/* translators: %s: the most characters a message can have. */
				__( 'Shorten your message to %s characters or fewer.', 'wordcamporg' ),
				number_format_i18n( MAX_MESSAGE_LENGTH )
			)
		);
	}

	if ( $errors->has_errors() ) {
		return $errors;
	}

	$spam_prevention = get_spam_prevention();

	if ( $spam_prevention->is_ip_address_throttled() ) {
		return new WP_Error( 'form', __( 'Too many messages were sent from your network. Try again in an hour.', 'wordcamporg' ) );
	}

	$honeypot = $spam_prevention->validate_field_honeypot();
	$spam_prevention->add_score_to_ip_address( array( $honeypot ) );

	$is_spam = 'fail' === $honeypot || is_akismet_spam( $name, $email, $message );

	// Encoded so kses keeps text like `<3` and `&`. See `get_message_fields()`.
	$post_id = wp_insert_post(
		wp_slash(
			array(
				'post_type'    => POST_TYPE,
				'post_status'  => 'private',
				'post_title'   => htmlspecialchars( $name, ENT_NOQUOTES ),
				'post_excerpt' => htmlspecialchars( $email, ENT_NOQUOTES ),
				'post_content' => htmlspecialchars( $message, ENT_NOQUOTES ),
			)
		)
	);

	if ( ! $post_id ) {
		return new WP_Error( 'form', __( 'Your message could not be sent. Try again.', 'wordcamporg' ) );
	}

	if ( $is_spam ) {
		mark_as_spam( $post_id );
	} else {
		send_notifications( $post_id, $name, $email, $message );
	}

	return true;
}

/**
 * Ask Akismet about a message. Without a key or an answer, it isn't spam.
 */
function is_akismet_spam( string $name, string $email, string $message ): bool {
	if ( ! is_callable( array( Akismet::class, 'comment_check' ) ) ) {
		return false;
	}

	$data = array(
		'comment_type'         => 'contact-form',
		'comment_author'       => $name,
		'comment_author_email' => $email,
		'comment_content'      => $message,
		'permalink'            => get_page_url(),
	);

	if ( 'production' !== get_wordcamp_environment() ) {
		$data['is_test'] = 'true';
	}

	$result = Akismet::comment_check( $data );

	return $result && $result->is_spam;
}

/**
 * Move a message to spam. Core deletes it 30 days later, like anything trashed.
 */
function mark_as_spam( int $post_id ): void {
	update_post_meta( $post_id, SPAM_META, '1' );
	wp_trash_post( $post_id );

	// Core only schedules the cleanup when someone opens wp-admin, which a group may never do.
	if ( ! wp_next_scheduled( 'wp_scheduled_delete' ) ) {
		wp_schedule_event( time(), 'daily', 'wp_scheduled_delete' );
	}
}

/**
 * A saved message as its sender typed it.
 *
 * @return array{name: string, email: string, message: string}
 */
function get_message_fields( WP_Post $post ): array {
	return array(
		'name'    => htmlspecialchars_decode( $post->post_title, ENT_NOQUOTES ),
		'email'   => htmlspecialchars_decode( $post->post_excerpt, ENT_NOQUOTES ),
		'message' => htmlspecialchars_decode( $post->post_content, ENT_NOQUOTES ),
	);
}

/**
 * Email a message to each recipient separately, so nobody's address is shared.
 */
function send_notifications( int $post_id, string $name, string $email, string $message ): void {
	$recipients = get_recipients();
	$group      = plain_text( get_bloginfo( 'name' ) );
	$failed     = 0;

	foreach ( $recipients as $user ) {
		$switched = switch_to_user_locale( $user->ID );

		$lines = array(
			$message,
			'',
			'-- ',
			/* translators: 1: sender's name, 2: sender's email address. */
			sprintf( __( 'From %1$s (%2$s). Reply to this email to answer them.', 'wordcamporg' ), $name, $email ),
		);

		if ( count( $recipients ) > 1 ) {
			$lines[] = sprintf(
				/* translators: 1: group name, 2: list of names. */
				__( 'Sent to these organizers of %1$s: %2$s. Your reply goes only to the sender, so let the others know if you’ve answered.', 'wordcamporg' ),
				$group,
				implode( ', ', wp_list_pluck( $recipients, 'display_name' ) )
			);
		}

		/* translators: %s: wp-admin URL. */
		$lines[] = sprintf( __( 'See all messages in wp-admin: %s', 'wordcamporg' ), Admin\get_url() );

		$sent = wp_mail(
			array( $user->user_email ),
			/* translators: 1: group name, 2: sender's name. */
			sprintf( __( '[%1$s] Message from %2$s', 'wordcamporg' ), $group, $name ),
			implode( "\n", $lines ),
			array( 'Content-Type: text/plain; charset=UTF-8', "Reply-To: $email" )
		);

		$failed += $sent ? 0 : 1;

		if ( $switched ) {
			restore_previous_locale();
		}
	}

	if ( $failed || ! $recipients ) {
		trigger_error(
			sprintf(
				'Contact message %d on site %d was saved, but not emailed to %d of %d recipients.',
				$post_id, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Internal log message, not HTML output.
				get_current_blog_id(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ditto.
				$failed, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ditto.
				count( $recipients ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ditto.
			),
			E_USER_WARNING
		);
	}
}
