<?php
/**
 * The email telling members a Meetup import added them to a group (#2591).
 *
 * Imported members start with event emails off, so they hear nothing until
 * they turn them on. Once an import that adds members finishes, its page
 * previews this email in the group's language, with a button to send it.
 *
 * @package WordCamp\Groups
 */

namespace WordCamp\Groups\Meetup_Import\Welcome_Email;

use WordCamp\Groups\Action_Log;
use WordCamp\Groups\Frontend\Site_Language;
use WordCamp\Groups\Meetup_Import;
use WordCamp\Groups\Messaging;

use function WordCamp\Groups\Ownership_Transfer\Notifications\group_name;

defined( 'WPINC' ) || die();

/** `admin_post_` action for both buttons, and its nonce. */
const SEND_ACTION = 'wporg_meetup_import_welcome_email';

/** Group site option: when the email was sent, and by whom. */
const SENT_OPTION = 'wporg_meetup_welcome_email_sent';

const TRANSLATE_URL = 'https://translate.wordpress.org/projects/meta/wordcamp/';

add_action( 'admin_post_' . SEND_ACTION, __NAMESPACE__ . '\handle_send' );

/**
 * Whether a job is finished, on an active group whose members an import has brought in.
 */
function is_available( array $job ): bool {
	return 'done' === ( $job['status'] ?? '' )
		&& true === Meetup_Import\validate_target_site( (int) $job['site_id'] )
		&& get_blog_option( $job['site_id'], Meetup_Import\MEMBERS_OPTION );
}

/**
 * The email's text in an installed language, with placeholders.
 *
 * @return string[]
 */
function get_template( string $locale ): array {
	$switched = switch_to_locale( $locale );

	$template = array(
		/* translators: Email subject. %s: Group name. */
		'subject'       => __( '%s has moved: turn on notifications to stay in the loop', 'wordcamporg' ),
		/* translators: %s: Group name. */
		'intro'         => __( 'Welcome to our new home! A few weeks ago, we messaged members through Meetup.com to say %s is moving to events.wordpress.org, and that we\'d bring along any group members whose Meetup.com email matches a WordPress.org account. Yours does, so we\'ve added you to the new group to help you stay connected.', 'wordcamporg' ),
		/* translators: A link to the group follows on the next line. */
		'preferences'   => __( 'This is a one-time message inviting you to set your notification and group preferences using your WordPress.org login:', 'wordcamporg' ),
		'notifications' => __( 'Email notifications are off by default, so sign in with your WordPress.org account and turn them on to hear about new events. Or, if you\'d rather not be a member, you can leave the group from the same page.', 'wordcamporg' ),
		/* translators: A link to the Meetup.com group follows on the next line. */
		'leave_meetup'  => __( 'Once your preferences are set, we recommend leaving the Meetup.com group so you don\'t get duplicate notifications during the transition:', 'wordcamporg' ),
		/* translators: A link to the group follows on the next line. */
		'next_event'    => __( 'Hoping to see you at our next event! All details are on the new site, so please sign up for events here going forward:', 'wordcamporg' ),
	);

	if ( $switched ) {
		restore_previous_locale();
	}

	return $template;
}

/**
 * Build a group's email in its site's language.
 *
 * @return array{subject: string, body: string, locale: string, is_translated: bool}
 */
function build( array $job ): array {
	$site_id      = (int) $job['site_id'];
	$locale       = (string) get_blog_option( $site_id, 'WPLANG' ) ?: Site_Language\DEFAULT_LOCALE;
	$is_english   = 'en' === strtok( $locale, '_' );
	$is_installed = in_array( $locale, Site_Language\get_installed_locales(), true );
	$english      = get_template( Site_Language\DEFAULT_LOCALE );
	$template     = $is_installed ? get_template( $locale ) : $english;

	$name       = group_name( $site_id );
	$group_url  = get_home_url( $site_id, '/' );
	$meetup_url = 'https://www.meetup.com/' . $job['urlname'] . '/';

	return array(
		'subject'       => sprintf( $template['subject'], $name ),
		'body'          => implode(
			"\n\n",
			array(
				sprintf( $template['intro'], $name ),
				$template['preferences'] . "\n" . $group_url,
				$template['notifications'],
				$template['leave_meetup'] . "\n" . $meetup_url,
				$template['next_event'] . "\n" . $group_url,
			)
		),
		'locale'        => $locale,
		// A string that reads the same as the English has no translation.
		'is_translated' => $is_english || ( $is_installed && ! array_intersect_assoc( $template, $english ) ),
	);
}

/**
 * Handle "Send" and "Mark as already sent".
 */
function handle_send(): void {
	if ( ! Messaging\current_user_can_message_members() ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to message all members of a group.', 'wordcamporg' ), 403 );
	}

	check_admin_referer( SEND_ACTION );

	$site_id   = isset( $_POST['site_id'] ) ? absint( wp_unslash( $_POST['site_id'] ) ) : 0;
	$mark_only = isset( $_POST['mark_sent'] );
	$job       = Meetup_Import\get_job( $site_id );

	if ( ! is_available( $job ) ) {
		Meetup_Import\redirect_with_notice( 'email_unavailable', $site_id );
	}

	$email = $mark_only ? array() : build( $job );

	if ( $email && ! $email['is_translated'] ) {
		Meetup_Import\redirect_with_notice( 'email_untranslated', $site_id );
	}

	// Recorded before queueing, so a double click can't send it twice. `add_option()`
	// isn't atomic, so the lock keeps out a request arriving at the same moment.
	$lock_key = "welcome_email_$site_id";
	$recorded = wp_cache_add( $lock_key, 1, Messaging\LOCK_GROUP, Messaging\LOCK_TIMEOUT ) && add_blog_option(
		$site_id,
		SENT_OPTION,
		array(
			'time'    => time(),
			'user_id' => get_current_user_id(),
		)
	);

	if ( ! $recorded ) {
		Meetup_Import\redirect_with_notice( 'email_already_sent', $site_id );
	}

	if ( $mark_only ) {
		Meetup_Import\redirect_with_notice( 'email_marked', $site_id );
	}

	if ( ! Messaging\queue_message( $email['subject'], $email['body'], Messaging\AUDIENCE_IMPORTED, array( $site_id ) ) ) {
		delete_blog_option( $site_id, SENT_OPTION );
		wp_cache_delete( $lock_key, Messaging\LOCK_GROUP );
		Meetup_Import\redirect_with_notice( 'email_queue_busy', $site_id );
	}

	Action_Log\record(
		'message_queued',
		$site_id,
		array(
			'audience'    => Messaging\AUDIENCE_IMPORTED,
			'scope'       => Messaging\SCOPE_SELECTED,
			'group_count' => 1,
			'group_ids'   => array( $site_id ),
			'subject'     => $email['subject'],
		)
	);

	Meetup_Import\redirect_with_notice( 'email_queued', $site_id );
}

/**
 * The email's section of a finished import's page: a preview and its buttons, or when it was sent.
 */
function render_section( array $job ): void {
	if ( ! is_available( $job ) || ! Messaging\current_user_can_message_members() ) {
		return;
	}

	$site_id = (int) $job['site_id'];
	$sent    = get_blog_option( $site_id, SENT_OPTION );
	?>
	<h3><?php esc_html_e( 'Welcome email', 'wordcamporg' ); ?></h3>
	<?php

	if ( $sent ) {
		?>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: Date and time, 2: User name. */
					__( 'Recorded as sent on %1$s UTC by %2$s. It can only be sent once per group.', 'wordcamporg' ),
					gmdate( 'Y-m-d H:i', (int) $sent['time'] ),
					Action_Log\format_user( (int) $sent['user_id'] )
				)
			);
			?>
		</p>
		<?php
		return;
	}

	$recipients = count( Messaging\get_site_recipients( $site_id, Messaging\AUDIENCE_IMPORTED, 0 ) );

	if ( ! $recipients ) {
		?>
		<p><?php esc_html_e( 'The import added no members to this group, so there is nobody to email.', 'wordcamporg' ); ?></p>
		<?php
		return;
	}

	$email    = build( $job );
	$language = Site_Language\DEFAULT_LOCALE === $email['locale']
		? Site_Language\DEFAULT_LABEL
		: Site_Language\get_locale_names( array( $email['locale'] ) )[ $email['locale'] ];
	?>
	<p>
		<?php esc_html_e( 'Tells the members the import added that they are in the group, and how to turn on event emails or leave.', 'wordcamporg' ); ?>
		<?php
		echo wp_kses_post(
			sprintf(
				/* translators: 1: Language name, 2: URL of the site's settings. */
				__( 'It\'s in the site\'s language, <strong>%1$s</strong>. If that\'s wrong, <a href="%2$s">change the site\'s language</a> first.', 'wordcamporg' ),
				esc_html( $language ),
				esc_url( get_admin_url( $site_id, 'options-general.php' ) )
			)
		);
		?>
	</p>

	<?php if ( ! $email['is_translated'] ) : ?>
		<div class="notice notice-warning inline"><p>
			<?php
			echo wp_kses_post(
				sprintf(
					/* translators: 1: Language name, 2: URL of the translation project. */
					__( 'This email can\'t be sent yet, because it isn\'t fully translated into %1$s. <a href="%2$s">Translate the parts that are still in English</a>, then come back once the translation is live.', 'wordcamporg' ),
					esc_html( $language ),
					esc_url( TRANSLATE_URL )
				)
			);
			?>
		</p></div>
	<?php endif; ?>

	<div class="card" style="max-width:700px;" lang="<?php echo esc_attr( str_replace( '_', '-', $email['locale'] ) ); ?>" dir="auto">
		<p><strong><?php echo esc_html( $email['subject'] ); ?></strong></p>
		<p style="white-space:pre-line;overflow-wrap:anywhere;"><?php echo esc_html( $email['body'] ); ?></p>
	</div>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="<?php echo esc_attr( SEND_ACTION ); ?>" />
		<input type="hidden" name="site_id" value="<?php echo esc_attr( $site_id ); ?>" />
		<?php wp_nonce_field( SEND_ACTION ); ?>
		<p>
			<?php
			submit_button(
				sprintf(
					/* translators: %s: Number of members. */
					_n( 'Send to %s member', 'Send to %s members', $recipients, 'wordcamporg' ),
					number_format_i18n( $recipients )
				),
				'primary',
				'send',
				false,
				$email['is_translated'] ? array() : array( 'disabled' => 'disabled' )
			);
			?>
			<?php submit_button( __( 'Mark as already sent', 'wordcamporg' ), 'secondary', 'mark_sent', false ); ?>
		</p>
	</form>
	<?php
}
