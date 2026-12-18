<?php

namespace WordCamp\Groups\Tests;

use WP_REST_Request;

use function WordCamp\Groups\Frontend\Notifications\pending_notification_queue;
use function WordCamp\Groups\Frontend\Notifications\schedule_new_event_notification;
use function WordCamp\Groups\Frontend\Notifications\send_pending_new_event_notifications;
use function WordCamp\Groups\Frontend\Notifications\recipient_is_event_author;
use function WordCamp\Groups\Frontend\Notifications\strip_rsvp_button;
use function WordCamp\Groups\Frontend\Notifications\tailor_publish_notification;
use function WordCamp\Groups\Frontend\REST\publish_draft;
use const WordCamp\Groups\Frontend\Notifications\PUBLISH_NOTIFICATION_SCHEDULED_META;
use const WordCamp\Groups\Frontend\Notifications\GATHERPRESS_OPT_IN_META_KEY;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * @group groups
 *
 * Covers `schedule_new_event_notification()` (#1829): sending GatherPress's
 * "all members" email exactly once, synchronously, the first time an event
 * is published.
 */
class Test_Groups_Notifications extends Groups_TestCase {

	/**
	 * Emails captured during the current test, via `pre_wp_mail`.
	 *
	 * @var array[]
	 */
	protected $sent_mail = array();

	/**
	 * Intercept outgoing mail, and re-add the real hook this class's own
	 * `Groups_TestCase::setUp()` removes for every other test in the suite
	 * (see the comment there).
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->sent_mail = array();

		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
		add_action( 'transition_post_status', 'WordCamp\Groups\Frontend\Notifications\schedule_new_event_notification', 10, 3 );
	}

	/**
	 * Remove the mail interceptor and the hook re-added above. Draining the
	 * request-static queue keeps events enqueued here from leaking into the
	 * next test (or into PHPUnit's own real shutdown).
	 */
	protected function tearDown(): void {
		pending_notification_queue( null, true );
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
		remove_action( 'transition_post_status', 'WordCamp\Groups\Frontend\Notifications\schedule_new_event_notification', 10 );

		parent::tearDown();
	}

	/**
	 * Record mail instead of sending it.
	 *
	 * @param null|bool $short_circuit Whether to short-circuit `wp_mail()`.
	 * @param array     $atts          `wp_mail()` arguments.
	 * @return bool
	 */
	public function capture_mail( $short_circuit, $atts ) {
		$this->sent_mail[] = $atts;

		return true;
	}

	/**
	 * Whether the "all members" notification has been sent for the given event.
	 *
	 * `send_pending_new_event_notifications()` sends synchronously (no cron
	 * hand-off — see its own docblock),
	 * so the post meta flag it sets on success is the authoritative signal,
	 * same as before.
	 */
	private function notification_was_sent( int $event_id ): bool {
		return '1' === get_post_meta( $event_id, PUBLISH_NOTIFICATION_SCHEDULED_META, true );
	}

	/**
	 * An event with saved datetimes, so the drain's dateless guard passes.
	 * Creating it as `publish` enqueues it through the real hook.
	 *
	 * @param string $status Post status.
	 * @return int
	 */
	private function create_dated_event( string $status = 'publish', string $title = '' ): int {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => $status,
			) + ( '' !== $title ? array( 'post_title' => $title ) : array() )
		);

		( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => '2031-05-20 10:00:00',
				'datetime_end'   => '2031-05-20 12:00:00',
				'timezone'       => 'UTC',
			)
		);

		return $event_id;
	}

	/**
	 * A group member the drain will email (no opt-in meta: the default is opted-in),
	 * so mail-count assertions don't depend on incidental fixture-site users.
	 *
	 * @return int
	 */
	private function create_member(): int {
		$user_id = self::factory()->user->create();
		add_user_to_blog( get_current_blog_id(), $user_id, 'subscriber' );

		return $user_id;
	}

	/**
	 * A first-time `draft` -> `publish` transition on an event queues the
	 * "all members" email; nothing sends inside the publish request itself,
	 * and the shutdown drain then sends and marks it as sent.
	 */
	public function test_sends_notification_on_first_publish() {
		$this->create_member();
		$event_id = $this->create_dated_event( 'draft' );

		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_status' => 'publish',
			)
		);

		$this->assertEmpty( $this->sent_mail, 'Nothing may send inside the publish request itself.' );
		$this->assertFalse( $this->notification_was_sent( $event_id ) );

		send_pending_new_event_notifications();

		$this->assertTrue( $this->notification_was_sent( $event_id ) );
		$this->assertNotEmpty( $this->sent_mail );
	}

	/**
	 * Publishing a password-protected event emails nobody.
	 */
	public function test_protected_event_publish_sends_no_email() {
		$this->create_member();
		$event_id = $this->create_dated_event( 'draft' );

		wp_update_post(
			array(
				'ID'            => $event_id,
				'post_password' => 'secret',
				'post_status'   => 'publish',
			)
		);
		send_pending_new_event_notifications();

		$this->assertEmpty( $this->sent_mail );
		$this->assertFalse( $this->notification_was_sent( $event_id ) );
	}

	/**
	 * The "already published" guard: an edit that keeps `post_status` at
	 * `publish` (`$old_status` is also `publish`) must not send again.
	 *
	 * Created as `draft`, not `publish` -- the factory's own insert would
	 * otherwise fire the real `transition_post_status` hook as `new` ->
	 * `publish`, which itself sends the notification and defeats the
	 * point of this test (it's about the function's own `$old_status`
	 * guard, exercised directly, not the real hook).
	 */
	public function test_does_not_resend_when_already_published() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'draft',
			)
		);

		schedule_new_event_notification( 'publish', 'publish', get_post( $event_id ) );
		send_pending_new_event_notifications();

		$this->assertFalse( $this->notification_was_sent( $event_id ) );
		$this->assertEmpty( $this->sent_mail );
	}

	/**
	 * Publishing a non-event post type (this hook fires for every post,
	 * network-wide) must be a no-op.
	 */
	public function test_ignores_non_event_post_types() {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'post',
				'post_status' => 'draft',
			)
		);

		schedule_new_event_notification( 'publish', 'draft', get_post( $post_id ) );
		send_pending_new_event_notifications();

		$this->assertFalse( $this->notification_was_sent( $post_id ) );
		$this->assertEmpty( $this->sent_mail );
	}

	/**
	 * The meta-flag guard on its own, independent of `$old_status`: even a
	 * draft-to-publish transition must not send a second time if the meta
	 * is already set (e.g. a previous publish already sent it, then the
	 * event was unpublished and republished).
	 */
	public function test_does_not_resend_when_meta_already_set() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'draft',
			)
		);
		update_post_meta( $event_id, PUBLISH_NOTIFICATION_SCHEDULED_META, 1 );

		schedule_new_event_notification( 'publish', 'draft', get_post( $event_id ) );
		send_pending_new_event_notifications();

		$this->assertEmpty( $this->sent_mail );
	}

	/**
	 * End-to-end through the real `transition_post_status` hook (not a
	 * direct function call): publishing sends exactly one notification, and
	 * a later edit that keeps the event published does not send a second
	 * one. Mirrors the PR's own manual test plan (step 4).
	 */
	public function test_publish_then_edit_via_real_hook_does_not_duplicate() {
		$this->create_member();
		$event_id = $this->create_dated_event( 'draft' );

		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_status' => 'publish',
			)
		);
		send_pending_new_event_notifications();

		$this->assertTrue( $this->notification_was_sent( $event_id ), 'Publishing should send the notification.' );
		$count_after_publish = count( $this->sent_mail );
		$this->assertGreaterThan( 0, $count_after_publish );

		wp_update_post(
			array(
				'ID'           => $event_id,
				'post_status'  => 'publish',
				'post_excerpt' => 'Edited without changing publish state.',
			)
		);
		send_pending_new_event_notifications();

		$this->assertSame(
			$count_after_publish,
			count( $this->sent_mail ),
			'Editing an already-published event must not send another notification.'
		);
	}

	/**
	 * Every batch GatherPress would queue on WP-Cron is sent in the drain
	 * instead, since core's single cron option can lose a job to a
	 * concurrent write (see `send_pending_new_event_notifications()`).
	 */
	public function test_sends_every_batch_without_wp_cron() {
		$members = array( $this->create_member(), $this->create_member(), $this->create_member() );
		$this->create_dated_event();

		$one_per_batch = static fn() => 1;
		add_filter( 'gatherpress_email_batch_size', $one_per_batch );
		send_pending_new_event_notifications();
		remove_filter( 'gatherpress_email_batch_size', $one_per_batch );

		$recipients = array_column( $this->sent_mail, 'to' );
		foreach ( $members as $member_id ) {
			$this->assertContains( get_userdata( $member_id )->user_email, $recipients );
		}

		$jobs = array_filter( array_column( _get_cron_array(), \GatherPress\Core\Mailer::JOB_HOOK ) );
		$this->assertSame( array(), $jobs, 'The notification must be sent synchronously, not handed off to wp-cron.' );
	}

	/**
	 * An event that reaches the drain without saved datetimes must be
	 * skipped with a warning rather than emailed dateless -- and the meta
	 * flag must stay unset so the failure is not recorded as a send.
	 *
	 * Uses a temporary `set_error_handler()` rather than PHPUnit's
	 * warning-to-exception conversion: this repo's own error handler
	 * (`0-error-handling.php`) is registered ahead of PHPUnit's and handles
	 * `trigger_error()` itself, so nothing reaches PHPUnit as a catchable
	 * exception to assert against.
	 */
	public function test_dateless_event_is_skipped_with_warning() {
		$this->create_member();
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
			)
		);

		$captured = null;
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Intentional, test-only: capturing the warning under test, not debug code.
			static function ( $errno, $errstr ) use ( &$captured ) {
				$captured = array( $errno, $errstr );
				return true;
			}
		);

		try {
			send_pending_new_event_notifications();
		} finally {
			restore_error_handler();
		}

		$this->assertNotNull( $captured, 'send_pending_new_event_notifications() should have triggered a warning.' );
		$this->assertSame( E_USER_WARNING, $captured[0] );
		$this->assertStringContainsString( (string) $event_id, $captured[1] );

		$this->assertEmpty( $this->sent_mail );
		$this->assertSame( '', get_post_meta( $event_id, PUBLISH_NOTIFICATION_SCHEDULED_META, true ) );
	}

	/**
	 * The regression this file exists for (#1862 follow-up): the email must
	 * render the data the publish request persisted, not whatever the draft
	 * held when `transition_post_status` fired inside `wp_insert_post()`.
	 * Publishes through the real REST path (`publish_draft()` ->
	 * `persist_event()`) with a draft that carries stale datetime meta.
	 */
	public function test_rest_publish_sends_the_persisted_data() {
		$this->create_member();
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$draft_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'draft',
			)
		);
		( new \GatherPress\Core\Event\Event( $draft_id ) )->save_datetimes(
			array(
				'post_id'        => $draft_id,
				'datetime_start' => '2030-01-01 10:00:00',
				'datetime_end'   => '2030-01-01 12:00:00',
				'timezone'       => 'UTC',
			)
		);

		$request = new WP_REST_Request( 'POST', '/wporg-groups/v1/draft/publish' );
		$request->set_param( 'id', $draft_id );
		$request->set_param( 'title', 'Persisted Data Event' );
		$request->set_param( 'date', '2031-05-20' );
		$request->set_param( 'time_start', '10:00' );
		$request->set_param( 'time_end', '12:00' );
		$request->set_param( 'new_venue_name', 'Persisted Venue' );
		$request->set_param( 'new_venue_address', '1 Persisted St' );

		$response = publish_draft( $request );
		$this->assertNotWPError( $response );
		$this->assertEmpty( $this->sent_mail, 'Nothing may send inside the publish request itself.' );

		send_pending_new_event_notifications();

		$this->assertTrue( $this->notification_was_sent( $draft_id ) );
		$this->assertNotEmpty( $this->sent_mail );

		$body = $this->sent_mail[0]['message'];
		$this->assertStringContainsString( 'May 20, 2031', $body );
		$this->assertStringContainsString( 'Persisted Venue', $body );
		$this->assertStringNotContainsString( 'January 1, 2030', $body );
	}

	/**
	 * One drain sends everything queued in the request, exactly once.
	 */
	public function test_drain_consumes_the_queue() {
		$this->create_member();
		$first_id  = $this->create_dated_event();
		$second_id = $this->create_dated_event();

		send_pending_new_event_notifications();

		$this->assertTrue( $this->notification_was_sent( $first_id ) );
		$this->assertTrue( $this->notification_was_sent( $second_id ) );
		$count_after_drain = count( $this->sent_mail );
		$this->assertGreaterThan( 0, $count_after_drain );

		send_pending_new_event_notifications();

		$this->assertSame( $count_after_drain, count( $this->sent_mail ) );
	}

	/**
	 * Event-updates opt-in is scoped per group: each group site keeps an
	 * independent value, because GatherPress's own
	 * `gatherpress_event_updates_opt_in` user meta is network-wide (not
	 * per-site) and would otherwise leak a member's choice on one group to
	 * every other group they belong to.
	 */
	public function test_opt_in_preference_is_isolated_per_group() {
		$user_id = self::factory()->user->create();

		update_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, 1 );
		$this->assertSame( '1', get_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, true ) );

		$other_group_id = self::factory()->blog->create(
			array(
				'domain'     => 'events.wordpress.test',
				'path'       => '/group/other-group/',
				'network_id' => GROUPS_NETWORK_ID,
			)
		);

		switch_to_blog( $other_group_id );
		\GatherPress\Core\Setup::get_instance()->check_plugin_version();

		update_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, 0 );
		$this->assertSame(
			'0',
			get_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, true ),
			"The other group must not inherit the first group's opt-in."
		);

		restore_current_blog();

		$this->assertSame(
			'1',
			get_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, true ),
			"Switching back must not have lost the first group's opt-in."
		);

		wp_delete_site( $other_group_id );
	}

	/**
	 * Until a member makes an explicit choice on a given group's site, the
	 * preference falls back to any pre-existing network-wide value, so
	 * moving to per-group storage doesn't silently reset existing opt-outs.
	 */
	public function test_opt_in_falls_back_to_legacy_global_value_when_unset_for_this_group() {
		$user_id = self::factory()->user->create();

		// `add_user_meta()` bypasses the `update_user_metadata` redirect --
		// it fires a different, unhooked filter -- so this seeds the real
		// legacy network-wide meta key directly, as if it were written
		// before per-group scoping existed.
		add_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, '0' );

		$this->assertSame( '0', get_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, true ) );
		$this->assertFalse( \GatherPress\Core\User::get_instance()->has_event_updates_opt_in( $user_id ) );
	}

	/**
	 * A group-specific override, once made, takes priority over the legacy
	 * network-wide value for that group -- read through GatherPress's own
	 * `has_event_updates_opt_in()`, the actual integration point that
	 * decides whether an email goes out.
	 */
	public function test_opt_in_override_takes_priority_over_legacy_value_through_gatherpress_core() {
		$user_id = self::factory()->user->create();

		add_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, '1' );
		update_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, 0 );

		$this->assertFalse( \GatherPress\Core\User::get_instance()->has_event_updates_opt_in( $user_id ) );
	}

	/**
	 * Send one email through GatherPress's mailer, so its consent check runs.
	 *
	 * @param int    $user_id Recipient.
	 * @param string $context Mail path.
	 * @return bool Whether it was delivered.
	 */
	private function send_through_mailer( int $user_id, string $context ): bool {
		$user = get_userdata( $user_id );

		return \GatherPress\Core\Mailer::get_instance()->send(
			array(
				'is_user'    => true,
				'user_id'    => $user_id,
				'comment_id' => 0,
				'email'      => $user->user_email,
				'name'       => $user->display_name,
			),
			static fn() => array(
				'subject' => 'Reminder',
				'body'    => 'Body',
			),
			$context
		);
	}

	/**
	 * A member who turned a group's event emails off gets no reminders from it (#2479).
	 */
	public function test_reminders_follow_the_group_email_preference() {
		$user_id = self::factory()->user->create();

		$this->assertTrue( $this->send_through_mailer( $user_id, 'reminder' ), 'Members with the default preference get reminders.' );

		update_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, 0 );

		$this->assertFalse( $this->send_through_mailer( $user_id, 'reminder' ), "Turning the group's emails off must stop reminders." );
		$this->assertTrue( $this->send_through_mailer( $user_id, 'rsvp' ), 'RSVP emails are not affected.' );

		update_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, 1 );

		$this->assertTrue( $this->send_through_mailer( $user_id, 'reminder' ) );
	}

	/**
	 * The Meetup import's "off" doesn't stop reminders; the member's own choice does.
	 */
	public function test_imported_members_keep_reminders_until_they_choose() {
		$user_id = self::factory()->user->create();

		// What `ensure_member()` writes for a member it adds.
		update_user_meta( $user_id, \WordCamp\Groups\Frontend\Member_Joined\meta_key( \WordCamp\Groups\Frontend\Member_Joined\JOINED_META ), time() );
		update_user_meta( $user_id, \WordCamp\Groups\Frontend\Member_Joined\meta_key( \WordCamp\Groups\Frontend\Member_Joined\SOURCE_META ), \WordCamp\Groups\Frontend\Member_Joined\SOURCE_IMPORT );
		update_user_meta( $user_id, \WordCamp\Groups\Frontend\Notifications\get_scoped_opt_in_meta_key(), '0' );

		$this->assertFalse( \GatherPress\Core\User::get_instance()->has_event_updates_opt_in( $user_id ), 'The import leaves event updates off.' );
		$this->assertTrue( $this->send_through_mailer( $user_id, 'reminder' ), 'An imported member still gets reminders for events they RSVPed to.' );

		update_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, 1 );
		update_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, 0 );

		$this->assertFalse( $this->send_through_mailer( $user_id, 'reminder' ), 'Their own "off" stops reminders.' );
	}

	/**
	 * A member who joined any other way and has the import's "off" value still has it honored.
	 */
	public function test_only_imported_members_get_the_exception() {
		$user_id = self::factory()->user->create();

		update_user_meta( $user_id, \WordCamp\Groups\Frontend\Member_Joined\meta_key( \WordCamp\Groups\Frontend\Member_Joined\JOINED_META ), time() );
		update_user_meta( $user_id, \WordCamp\Groups\Frontend\Member_Joined\meta_key( \WordCamp\Groups\Frontend\Member_Joined\SOURCE_META ), \WordCamp\Groups\Frontend\Member_Joined\SOURCE_JOIN );
		update_user_meta( $user_id, \WordCamp\Groups\Frontend\Notifications\get_scoped_opt_in_meta_key(), '0' );

		$this->assertFalse( $this->send_through_mailer( $user_id, 'reminder' ) );
	}

	/**
	 * GatherPress's own reminder opt-out still applies.
	 */
	public function test_reminder_opt_out_on_the_profile_still_applies() {
		$user_id = self::factory()->user->create();

		update_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, 1 );
		update_user_meta( $user_id, 'gatherpress_event_reminders_opt_in', '0' );

		$this->assertFalse( $this->send_through_mailer( $user_id, 'reminder' ) );
	}

	/**
	 * The preference is per group: opting out of one group doesn't stop another group's reminders.
	 */
	public function test_reminder_preference_is_per_group() {
		$user_id        = self::factory()->user->create();
		$other_group_id = self::factory()->blog->create(
			array(
				'domain'     => 'events.wordpress.test',
				'path'       => '/group/other-group/',
				'network_id' => GROUPS_NETWORK_ID,
			)
		);

		update_user_meta( $user_id, GATHERPRESS_OPT_IN_META_KEY, 0 );

		switch_to_blog( $other_group_id );
		\GatherPress\Core\Setup::get_instance()->check_plugin_version();
		$other_group_sends = $this->send_through_mailer( $user_id, 'reminder' );
		restore_current_blog();

		$this->assertTrue( $other_group_sends );
		$this->assertFalse( $this->send_through_mailer( $user_id, 'reminder' ) );

		wp_delete_site( $other_group_id );
	}

	/**
	 * Find the captured mail addressed to a given address.
	 *
	 * @param string $email Recipient address.
	 * @return array|null
	 */
	private function mail_to( string $email ): ?array {
		foreach ( $this->sent_mail as $mail ) {
			$to = is_array( $mail['to'] ) ? $mail['to'] : array( $mail['to'] );

			if ( in_array( $email, array_map( 'trim', $to ), true ) ) {
				return $mail;
			}
		}

		return null;
	}

	/**
	 * #2074: the organizer who published the event is on the recipient list
	 * because they are a member of their own group, and their copy should
	 * say what happened and drop the "RSVP Now" button -- they do not need
	 * a call to action for the event they just created.
	 */
	public function test_author_copy_says_published_and_has_no_rsvp_button() {
		$author_id = $this->create_member();
		$event_id  = $this->create_dated_event( 'draft' );

		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_author' => $author_id,
				'post_status' => 'publish',
			)
		);
		send_pending_new_event_notifications();

		$mail = $this->mail_to( get_userdata( $author_id )->user_email );

		$this->assertNotNull( $mail, 'The event author should receive the notification.' );
		$this->assertSame(
			sprintf( 'Your event has been published: %s', get_the_title( $event_id ) ),
			$mail['subject']
		);
		$this->assertDoesNotMatchRegularExpression( '#>\s*Attend\s*</a>#', $mail['message'] );
		$this->assertStringContainsString(
			get_the_title( $event_id ),
			$mail['message'],
			'Stripping the button must not take the rest of the email with it.'
		);
	}

	/**
	 * #2074: every other member gets a subject naming the group, and keeps
	 * the RSVP button -- for them it is the point of the email.
	 */
	public function test_member_copy_names_the_group_and_keeps_the_rsvp_button() {
		$author_id = $this->create_member();
		$member_id = $this->create_member();
		$event_id  = $this->create_dated_event( 'draft' );

		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_author' => $author_id,
				'post_status' => 'publish',
			)
		);
		send_pending_new_event_notifications();

		$mail = $this->mail_to( get_userdata( $member_id )->user_email );

		$this->assertNotNull( $mail, 'A group member should receive the notification.' );
		$this->assertSame(
			sprintf( 'New event in %1$s: %2$s', get_bloginfo( 'name' ), get_the_title( $event_id ) ),
			$mail['subject']
		);
		$this->assertMatchesRegularExpression( '#>\s*Attend\s*</a>#', $mail['message'] );
		$this->assertStringNotContainsString( 'RSVP Now', $mail['message'] );
	}

	/**
	 * #2074: no subject arrives carrying HTML entities.
	 *
	 * GatherPress decodes the subject it builds; this filter then replaces it,
	 * and the two values it builds the replacement from are both encoded --
	 * `get_the_title()` comes through `wptexturize()`, so an apostrophe is
	 * `&#8217;`, and `blogname` is stored `esc_html()`'d, so one there is
	 * `&#039;`. Nothing downstream decodes either: `wp_mail()` does not touch
	 * the subject. So every member of any group whose name has an apostrophe
	 * -- which is a great many of them -- read the entity literally.
	 *
	 * Asserted against the literal string rather than against the same
	 * `get_the_title()` / `get_bloginfo()` calls the code makes: doing it that
	 * way is what let this through, because both sides carried the same
	 * encoding and compared equal.
	 */
	public function test_subjects_carry_no_html_entities() {
		update_option( 'blogname', 'O\'Brien & Sons "WP" Meetup' );

		$author_id = $this->create_member();
		$member_id = $this->create_member();
		$event_id  = $this->create_dated_event( 'draft', 'Let\'s talk "blocks" & themes' );

		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_author' => $author_id,
				'post_status' => 'publish',
			)
		);
		send_pending_new_event_notifications();

		$member_mail = $this->mail_to( get_userdata( $member_id )->user_email );
		$author_mail = $this->mail_to( get_userdata( $author_id )->user_email );

		$this->assertNotNull( $member_mail );
		$this->assertNotNull( $author_mail );

		/*
		 * Curly in the title, straight in the group name, and that is right:
		 * `the_title` runs `wptexturize()` and `blogname` is not filtered, so
		 * the decode gives back the character each one was encoded from.
		 */
		$this->assertSame(
			'New event in O\'Brien & Sons "WP" Meetup: Let’s talk “blocks” & themes',
			$member_mail['subject']
		);
		$this->assertSame(
			'Your event has been published: Let’s talk “blocks” & themes',
			$author_mail['subject']
		);

		foreach ( array( $member_mail, $author_mail ) as $mail ) {
			$this->assertStringNotContainsString( '&#', $mail['subject'] );
			$this->assertStringNotContainsString( '&amp;', $mail['subject'] );
			$this->assertStringNotContainsString( '&quot;', $mail['subject'] );
		}
	}

	/**
	 * The filter is scoped to the one send it wraps: an unrelated
	 * `wp_mail()` afterwards must come out untouched.
	 */
	public function test_tailoring_does_not_leak_past_the_send() {
		$this->create_member();
		$event_id = $this->create_dated_event( 'draft' );

		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_status' => 'publish',
			)
		);
		send_pending_new_event_notifications();

		$this->sent_mail = array();
		wp_mail( 'someone@example.org', 'Untouched subject', 'Untouched body' );

		$this->assertCount( 1, $this->sent_mail );
		$this->assertSame( 'Untouched subject', $this->sent_mail[0]['subject'] );
		$this->assertSame( 'Untouched body', $this->sent_mail[0]['message'] );
	}

	/**
	 * `wp_mail()` accepts an array, a comma-joined list and `Name <address>`
	 * forms. GatherPress passes a bare address today, but the author match
	 * must not depend on that.
	 */
	public function test_author_match_handles_every_recipient_form() {
		$author_id = $this->create_member();
		$event_id  = $this->create_dated_event( 'draft' );
		wp_update_post( array(
			'ID' => $event_id, 'post_author' => $author_id,
		) );

		$email = get_userdata( $author_id )->user_email;

		foreach ( array( $email, strtoupper( $email ), " $email ", "Someone <$email>", "other@example.org,$email", array( $email ) ) as $to ) {
			$this->assertTrue(
				recipient_is_event_author( $to, $event_id ),
				'Should match: ' . wp_json_encode( $to )
			);
		}

		$this->assertFalse( recipient_is_event_author( 'nobody@example.org', $event_id ) );
		$this->assertFalse( recipient_is_event_author( '', $event_id ) );
	}

	/**
	 * A body that carries no RSVP button (a GatherPress template change,
	 * say) is returned unchanged rather than mangled.
	 */
	public function test_strip_rsvp_button_leaves_an_unrecognized_body_alone() {
		$body = '<html><body><h1>An event</h1></body></html>';

		$this->assertSame( $body, strip_rsvp_button( $body ) );
	}

	/**
	 * If GatherPress ever nests a `div` inside the button's wrapper, the
	 * strip has to decline rather than stop at the inner `</div>` and leave
	 * a dangling closing tag: a button that stays is the old email, a
	 * dangling tag is a broken one.
	 */
	public function test_strip_rsvp_button_declines_a_nested_wrapper() {
		$body = '<p>Before</p><!-- RSVP Button --><div><div><a href="#">RSVP Now</a></div></div><p>After</p>';

		$this->assertSame( $body, strip_rsvp_button( $body ) );
	}

	/**
	 * The filter is added around one `send_emails()` call, so anything else
	 * that sends mail inside that window has to come out untouched -- the
	 * scoping is what bounds it in time, and matching GatherPress's own
	 * template is what bounds it to the right email.
	 */
	public function test_tailoring_leaves_a_non_event_email_alone() {
		$author_id = $this->create_member();
		$event_id  = $this->create_dated_event( 'draft' );
		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_author' => $author_id,
			)
		);

		$atts = array(
			'to'      => get_userdata( $author_id )->user_email,
			'subject' => 'Your password has been changed',
			'message' => 'Someone changed the password on your account.',
		);

		$this->assertSame( $atts, tailor_publish_notification( $atts, $event_id ) );
	}
}
