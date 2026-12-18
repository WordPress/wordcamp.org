<?php
/**
 * Automatic event notifications.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Notifications;

use const WordCamp\Groups\Frontend\Event_Email\BUTTON_MARKER_PATTERN;

defined( 'WPINC' ) || die();

const PUBLISH_NOTIFICATION_SCHEDULED_META = '_wporg_groups_event_publish_notification_scheduled';

/**
 * The GatherPress user meta key this file scopes per group.
 *
 * GatherPress stores event-update opt-in as a single, network-wide user
 * meta value (`wp_usermeta` isn't per-site), so toggling it on one group's
 * site changes it on every group the member belongs to. The filters below
 * redirect reads/writes of this key to a key namespaced by blog ID instead,
 * so the preference can differ per group.
 */
const GATHERPRESS_OPT_IN_META_KEY = 'gatherpress_event_updates_opt_in';

/**
 * A marker comment GatherPress's own `event-email.php` template always emits.
 *
 * The tailoring filter below is added around one `send_emails()` call, and
 * anything else that sends mail inside that window -- another plugin acting
 * on a hook GatherPress fires per recipient, say -- must come out untouched.
 * Matching the template is what makes that true.
 */
const TEMPLATE_MARKER = '<!-- Event Title -->';

/**
 * Register notification hooks.
 */
function bootstrap(): void {
	add_action( 'transition_post_status', __NAMESPACE__ . '\schedule_new_event_notification', 10, 3 );
	add_filter( 'get_user_metadata', __NAMESPACE__ . '\scope_opt_in_read_to_current_group', 10, 4 );
	add_filter( 'update_user_metadata', __NAMESPACE__ . '\scope_opt_in_write_to_current_group', 10, 4 );
	add_filter( 'gatherpress_email_recipient_consent', __NAMESPACE__ . '\reminders_follow_group_preference', 10, 3 );
	add_filter( 'gettext_gatherpress', __NAMESPACE__ . '\rename_email_rsvp_text', 10, 2 );
	add_filter( 'gettext_with_context_gatherpress', __NAMESPACE__ . '\rename_email_rsvp_subject', 10, 3 );
}

/**
 * Say "attend" rather than "RSVP" in GatherPress's event emails.
 *
 * @param string $translation Translated text.
 * @param string $text        Original text.
 * @return string
 */
function rename_email_rsvp_text( $translation, $text ) {
	switch ( $text ) {
		case 'RSVP Now':
			return __( 'Attend', 'wordcamporg' );
		case 'View or change your RSVP':
			return __( 'View or change your attendance', 'wordcamporg' );
		case 'A spot has opened up and your RSVP for %s is now confirmed.':
			/* translators: %s: Event title. */
			return __( 'A spot has opened up, so you are now attending %s.', 'wordcamporg' );
	}

	return $translation;
}

/**
 * Say "attend" rather than "RSVP" in GatherPress's waiting list promotion subject.
 *
 * @param string $translation Translated text.
 * @param string $text        Original text.
 * @param string $context     Context.
 * @return string
 */
function rename_email_rsvp_subject( $translation, $text, $context ) {
	if ( 'Your RSVP for %s is confirmed' === $text && 'Waiting list promotion email subject' === $context ) {
		/* translators: %s: Event title. */
		return __( 'You are now attending %s', 'wordcamporg' );
	}

	return $translation;
}

/**
 * Only send event reminders to members who get this group's event emails.
 *
 * GatherPress checks reminders against its own network-wide reminder opt-in,
 * which members can only change on their wp-admin profile. The group's
 * "Email me" toggle sets the event-updates opt-in instead (scoped per group
 * above), so without this a member who turned a group's emails off still got
 * reminders for its events (#2479). Both opt-ins must be on, except for a
 * member the Meetup import added, until they choose for themselves.
 *
 * @param bool   $consent   Whether GatherPress would send.
 * @param array  $recipient Recipient row: `is_user`, `user_id`, `email`, ...
 * @param string $context   Mail path, e.g. `reminder`.
 * @return bool
 */
function reminders_follow_group_preference( $consent, $recipient, $context ) {
	if ( ! $consent || \GatherPress\Core\Mailer::CONTEXT_REMINDER !== $context || empty( $recipient['is_user'] ) ) {
		return $consent;
	}

	$user_id = (int) $recipient['user_id'];

	// The Meetup import turns an imported member's event emails off for them
	// (`ensure_member()`), so the group doesn't start mailing people who never
	// asked. That says nothing about reminders for an event they RSVPed to
	// themselves, so only the member's own choice stops those.
	if ( ! has_own_opt_in_choice( $user_id ) && is_imported_member( $user_id ) ) {
		return $consent;
	}

	return \GatherPress\Core\User::get_instance()->has_event_updates_opt_in( $user_id );
}

/**
 * The per-group user meta key recording that a member set the preference themselves.
 *
 * @param int|null $blog_id Site ID. Defaults to the current site.
 * @return string
 */
function get_scoped_opt_in_choice_meta_key( ?int $blog_id = null ): string {
	return '_wporg_groups_event_updates_choice_' . ( $blog_id ?? get_current_blog_id() );
}

/**
 * Whether the member set this group's email preference themselves.
 *
 * Recorded from when this was added: an import-written "off" has no record.
 *
 * @param int $user_id User ID.
 * @return bool
 */
function has_own_opt_in_choice( int $user_id ): bool {
	return metadata_exists( 'user', $user_id, get_scoped_opt_in_choice_meta_key() );
}

/**
 * Whether the Meetup import added the member to the current group.
 *
 * @param int $user_id User ID.
 * @return bool
 */
function is_imported_member( int $user_id ): bool {
	$join = \WordCamp\Groups\Frontend\Member_Joined\get_join( $user_id );

	return $join && \WordCamp\Groups\Frontend\Member_Joined\SOURCE_IMPORT === $join['source'];
}

/**
 * The per-group user meta key for a given site.
 *
 * @param int|null $blog_id Site ID. Defaults to the current site.
 * @return string
 */
function get_scoped_opt_in_meta_key( ?int $blog_id = null ): string {
	return '_wporg_groups_event_updates_opt_in_' . ( $blog_id ?? get_current_blog_id() );
}

/**
 * Read the event-updates opt-in from this group's own meta, when it's been set.
 *
 * Falls through to GatherPress's own (network-wide) value -- by returning
 * the untouched `$value` so `get_metadata()` proceeds with its normal
 * lookup -- until a member makes an explicit choice on this group's site,
 * so existing opt-outs aren't silently reset to the default.
 *
 * @param mixed  $value    The filtered meta value. A non-null value means an earlier
 *                         `get_user_metadata` callback already short-circuited the read,
 *                         which this filter must not override.
 * @param int    $object_id User ID.
 * @param string $meta_key  Meta key being read.
 * @param bool   $single    Whether to return a single value.
 * @return mixed
 */
function scope_opt_in_read_to_current_group( $value, int $object_id, string $meta_key, bool $single ) {
	if ( GATHERPRESS_OPT_IN_META_KEY !== $meta_key || null !== $value ) {
		return $value;
	}

	$scoped_key = get_scoped_opt_in_meta_key();

	if ( ! metadata_exists( 'user', $object_id, $scoped_key ) ) {
		return $value;
	}

	$scoped_value = get_user_meta( $object_id, $scoped_key, true );

	return $single ? $scoped_value : array( $scoped_value );
}

/**
 * Redirect writes of the opt-in to this group's own meta key.
 *
 * Returning a non-null value here short-circuits `update_metadata()`, so
 * GatherPress's own network-wide meta key is never touched from a group
 * site -- each group keeps an independent value.
 *
 * @param mixed  $check     Whether to short-circuit the write. A non-null value means an
 *                          earlier `update_user_metadata` callback already handled it, and
 *                          this filter must not write again.
 * @param int    $object_id User ID.
 * @param string $meta_key  Meta key being written.
 * @param mixed  $meta_value New value.
 * @return mixed
 */
function scope_opt_in_write_to_current_group( $check, int $object_id, string $meta_key, $meta_value ) {
	if ( GATHERPRESS_OPT_IN_META_KEY !== $meta_key || null !== $check ) {
		return $check;
	}

	// Writes through GatherPress's key are the member's own choice (the
	// sidebar toggle, the profile screen); the Meetup import writes the
	// scoped key directly. See `reminders_follow_group_preference()`.
	update_user_meta( $object_id, get_scoped_opt_in_choice_meta_key(), time() );

	return update_user_meta( $object_id, get_scoped_opt_in_meta_key(), $meta_value );
}

/**
 * Queue the all-members email when an event is first published.
 *
 * Only records the event: `transition_post_status` fires inside
 * `wp_insert_post()`, before the event's datetimes/venue/image are written,
 * so sending here would render an email without them. The send happens on
 * late `shutdown`. An already-published event does not queue another message
 * when it is edited.
 *
 * @param string   $new_status New post status.
 * @param string   $old_status Previous post status.
 * @param \WP_Post $post       Post being transitioned.
 */
function schedule_new_event_notification( string $new_status, string $old_status, \WP_Post $post ): void {
	if (
		'publish' !== $new_status ||
		'publish' === $old_status ||
		'gatherpress_event' !== $post->post_type ||
		get_post_meta( $post->ID, PUBLISH_NOTIFICATION_SCHEDULED_META, true )
	) {
		return;
	}

	pending_notification_queue( $post->ID );
	add_action( 'shutdown', __NAMESPACE__ . '\send_pending_new_event_notifications', PHP_INT_MAX );
}

/**
 * Event IDs queued for this request's shutdown send.
 *
 * @param int|null $enqueue_id Event ID to add, if any.
 * @param bool     $drain      When true, empty the queue and return what it held.
 * @return int[]
 */
function pending_notification_queue( ?int $enqueue_id = null, bool $drain = false ): array {
	static $pending = array();

	if ( null !== $enqueue_id ) {
		$pending[ $enqueue_id ] = $enqueue_id;
	}

	$queued = array_values( $pending );

	if ( $drain ) {
		$pending = array();
	}

	return $queued;
}

/**
 * Send the queued first-publish notifications.
 *
 * This intentionally delegates recipient resolution, per-user opt-in checks,
 * email rendering, and delivery to GatherPress's own `Event\Email::send_emails()`
 * (the same method its "Message all members" REST action calls).
 *
 * Runs at PHP_INT_MAX because GatherPress resolves wp-admin datetime meta in
 * its own default-priority `shutdown` callback, and the email must render
 * after that.
 */
function send_pending_new_event_notifications(): void {
	// `all => true` reuses GatherPress's existing "Message all members"
	// path, so every member who opted in to event updates gets it.
	$recipients = array(
		'all'           => true,
		'attending'     => false,
		'waiting_list'  => false,
		'not_attending' => false,
	);

	foreach ( pending_notification_queue( null, true ) as $event_id ) {
		if ( 'publish' !== get_post_status( $event_id ) ) {
			continue;
		}

		// The email carries the event's details, which a password keeps from members.
		if ( '' !== get_post_field( 'post_password', $event_id ) ) {
			continue;
		}

		$datetime = ( new \GatherPress\Core\Event\Event( $event_id ) )->get_datetime();

		if ( empty( $datetime['datetime_start_gmt'] ) ) {
			trigger_error(
				sprintf(
					'Skipped the publish notification for event %d -- it has no start datetime. Members were not notified.',
					$event_id // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Not HTML output; an internal log message this repo's error handler (0-error-handling.php) relays to Slack.
				),
				E_USER_WARNING
			);
			continue;
		}

		// GatherPress queues this mail as WP-Cron batches. Deliberately not
		// left to cron: every `wp_schedule_single_event()` call anywhere on
		// the site does an unsynchronized read-modify-write of core's single
		// cron option, so two events publishing close together (plausible in
		// real usage, and something this repo's own E2E suite reliably
		// triggers under parallel test execution) can silently clobber each
		// other's job until cron runs it. So the batches GatherPress would
		// queue are taken off its enqueue filter and sent here, at the cost
		// of the publish request blocking briefly on sending mail.
		//
		// GatherPress subjects this mail `📅 <event title>`, which doesn't
		// say what happened, and always renders an "RSVP Now" button --
		// redundant for the organizer, who is on the recipient list because
		// they're a member of their own group. Neither is filterable in
		// GatherPress, so tailor the rendered message on its way out, for
		// the duration of this one send only.
		$tailor = static function ( array $atts ) use ( $event_id ): array {
			return tailor_publish_notification( $atts, $event_id );
		};

		$batches = array();
		$capture = static function ( $short_circuit, string $hook, array $args ) use ( &$batches ) {
			if ( \GatherPress\Core\Mailer::JOB_HOOK !== $hook || \GatherPress\Core\Event\Email::EVENT_TYPE !== ( $args[0] ?? '' ) ) {
				return $short_circuit;
			}

			$batches[] = $args;

			return true;
		};

		add_filter( 'gatherpress_email_pre_enqueue_job', $capture, 10, 3 );
		add_filter( 'wp_mail', $tailor );

		try {
			$sent = \GatherPress\Core\Event\Email::get_instance()->send_emails( $event_id, $recipients, '' );

			// Each batch queues the next one, which lands back in `$batches`.
			while ( $batches ) {
				\GatherPress\Core\Mailer::get_instance()->process_job( ...array_shift( $batches ) );
			}
		} finally {
			remove_filter( 'gatherpress_email_pre_enqueue_job', $capture, 10 );
			remove_filter( 'wp_mail', $tailor );
		}

		if ( $sent ) {
			update_post_meta( $event_id, PUBLISH_NOTIFICATION_SCHEDULED_META, 1 );
			continue;
		}

		trigger_error(
			sprintf(
				'Failed to send the publish notification for event %d -- `Email::send_emails()` returned false. Members were not notified.',
				$event_id // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Not HTML output; an internal log message this repo's error handler (0-error-handling.php) relays to Slack.
			),
			E_USER_WARNING
		);
	}
}

/**
 * Rewrite one outgoing publish-notification email for its recipient.
 *
 * The organizer who just published the event gets a subject that says so,
 * and no RSVP button -- they don't need a call to action for their own
 * event. Everyone else gets a subject naming the group, and keeps the
 * button, which for them is the point of the mail.
 *
 * @param array $atts     `wp_mail()` arguments.
 * @param int   $event_id Event being announced.
 * @return array
 */
function tailor_publish_notification( array $atts, int $event_id ): array {
	if ( ! str_contains( (string) ( $atts['message'] ?? '' ), TEMPLATE_MARKER ) ) {
		return $atts;
	}

	$title = subject_text( get_the_title( $event_id ) );

	if ( recipient_is_event_author( $atts['to'] ?? '', $event_id ) ) {
		$atts['subject'] = sprintf(
			/* translators: %s: event title. */
			__( 'Your event has been published: %s', 'wordcamporg' ),
			$title
		);
		$atts['message'] = strip_rsvp_button( (string) ( $atts['message'] ?? '' ) );

		return $atts;
	}

	$atts['subject'] = sprintf(
		/* translators: 1: group name, 2: event title. */
		__( 'New event in %1$s: %2$s', 'wordcamporg' ),
		subject_text( get_bloginfo( 'name' ) ),
		$title
	);

	return $atts;
}

/**
 * Decode the entities WordPress hands text over with, for a mail subject.
 *
 * An event title comes back through `the_title`, which runs `wptexturize()`
 * and `convert_chars()`, so an apostrophe arrives as `&#8217;`; `blogname` is
 * stored `esc_html()`'d, so one arrives there as `&#039;`. Nothing downstream
 * decodes either -- `wp_mail()` does not touch the subject, and GatherPress's
 * own decode (`Mailer::deliver()`) has already run by the time
 * this filter replaces the subject it produced. So the entities would reach
 * every recipient literally: "New event in O&#039;Brien WP Meetup" (#2074).
 *
 * The same reasoning, and the same call, as `RSVP_Confirmation\plain_text()`.
 *
 * @param string $text Text as WordPress hands it over.
 */
function subject_text( string $text ): string {
	return html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * Whether a `wp_mail()` recipient is the author of the event.
 *
 * `$to` is whatever GatherPress passed -- a bare address today, but
 * `wp_mail()` also accepts a comma-joined list, an array, and
 * `Name <address>` forms, so normalize all of them before comparing.
 *
 * @param string|string[] $to       `wp_mail()` recipient(s).
 * @param int             $event_id Event being announced.
 * @return bool
 */
function recipient_is_event_author( $to, int $event_id ): bool {
	$author = get_userdata( (int) get_post_field( 'post_author', $event_id ) );

	if ( ! $author || ! $author->user_email ) {
		return false;
	}

	$addresses = is_array( $to ) ? $to : explode( ',', (string) $to );

	foreach ( $addresses as $address ) {
		$parsed = array();

		// `Name <address>`, the other form `wp_mail()` accepts.
		if ( preg_match( '/<([^>]+)>/', $address, $parsed ) ) {
			$address = $parsed[1];
		}

		if ( 0 === strcasecmp( trim( $address ), $author->user_email ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Remove the RSVP button from a rendered event email.
 *
 * Anchored on the marker comment GatherPress's own `event-email.php`
 * template puts directly above the button's wrapper. If that template ever
 * changes shape the match simply fails and the button stays, which is the
 * pre-existing behavior rather than a broken email.
 *
 * The wrapper's contents deliberately may not themselves contain a `div`:
 * without that, a nested one would end the match early and leave a dangling
 * `</div>` behind, which is a broken email rather than the old one.
 *
 * @param string $message Rendered email body.
 * @return string
 */
function strip_rsvp_button( string $message ): string {
	$stripped = preg_replace( '#' . BUTTON_MARKER_PATTERN . '\s*<div\b[^>]*>(?:(?!</?div\b).)*?</div>#s', '', $message, 1 );

	return null === $stripped ? $message : $stripped;
}
