<?php
/**
 * Emails an organizer when someone else gives them a lower role (#2699).
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Role_Change_Email;

use WordCamp\Groups\Frontend\Contact;

use function WordCamp\Groups\Frontend\Capabilities\get_role_tier_label;
use function WordCamp\Groups\Frontend\RSVP_Confirmation\plain_text;

use const WordCamp\Groups\Frontend\Capabilities\ORGANIZER_ROLES;

defined( 'WPINC' ) || die();

/**
 * Register hooks.
 */
function bootstrap(): void {
	add_action( 'wporg_groups_member_role_changed', __NAMESPACE__ . '\notify_demoted_organizer', 10, 4 );
}

/**
 * Tell an organizer that another organizer lowered their role.
 *
 * @param int    $site_id  Group site ID.
 * @param int    $user_id  The person whose role changed.
 * @param string $old_role Their previous role.
 * @param string $new_role Their new role.
 */
function notify_demoted_organizer( int $site_id, int $user_id, string $old_role, string $new_role ): void {
	$was_demoted = in_array( $old_role, ORGANIZER_ROLES, true ) && ! in_array( $new_role, ORGANIZER_ROLES, true );

	if ( ! $was_demoted || get_current_user_id() === $user_id ) {
		return;
	}

	$user        = get_userdata( $user_id );
	$group       = plain_text( get_bloginfo( 'name' ) );
	$contact_url = Contact\get_page_url();
	$switched    = switch_to_user_locale( $user_id );

	$lines = array(
		sprintf(
			/* translators: 1: group name, 2: role name, e.g. "Member". */
			__( 'Another organizer changed your role in the WordPress group "%1$s" from Organizer to %2$s.', 'wordcamporg' ),
			$group,
			get_role_tier_label( $new_role )
		),
		'',
		/* translators: %s: URL of the group's contact page, or its home page. */
		sprintf( __( 'If you have questions, contact the group\'s organizers: %s', 'wordcamporg' ), $contact_url ? $contact_url : home_url( '/' ) ),
		/* translators: %s: email address. */
		sprintf( __( 'You can also contact the WordPress Community Team: %s', 'wordcamporg' ), EMAIL_CENTRAL_SUPPORT ),
	);

	$sent = wp_mail(
		array( $user->user_email ),
		/* translators: %s: group name. */
		sprintf( __( '[%s] Your role has changed', 'wordcamporg' ), $group ),
		implode( "\n", $lines ),
		array( 'Content-Type: text/plain; charset=UTF-8' )
	);

	if ( $switched ) {
		restore_previous_locale();
	}

	if ( ! $sent ) {
		trigger_error(
			sprintf(
				'Failed to email user %1$d about their role change on group site %2$d.',
				$user_id, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Not HTML output; relayed to Slack by this repo's error handler.
				$site_id // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ditto.
			),
			E_USER_WARNING
		);
	}
}
