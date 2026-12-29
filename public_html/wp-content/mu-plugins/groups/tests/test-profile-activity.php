<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Event\Event;
use WordCamp\Groups\Profile_Activity;
use WP_REST_Request;

defined( 'WPINC' ) || die();

require_once dirname( __DIR__, 2 ) . '/wporg-groups-frontend/tests/class-groups-testcase.php';

/**
 * @group groups
 */
class Test_Groups_Profile_Activity extends Groups_TestCase {
	/**
	 * Request bodies sent to Profiles.
	 *
	 * @var array[]
	 */
	protected $requests = array();

	/**
	 * Status code Profiles answers with.
	 *
	 * @var int
	 */
	protected $status = 200;

	/**
	 * Answer Profiles requests locally, on a group that isn't a testing group.
	 */
	protected function setUp(): void {
		parent::setUp();

		add_filter( 'pre_http_request', array( $this, 'answer_profiles' ), 10, 3 );
		add_filter( 'wporg_groups_frontend_self_serve_roles_enabled', '__return_false' );
	}

	/**
	 * Drop any queued jobs.
	 */
	protected function tearDown(): void {
		wp_unschedule_hook( Profile_Activity\SYNC_HOOK );
		wp_unschedule_hook( Profile_Activity\END_SYNC_HOOK );
		wp_unschedule_hook( Profile_Activity\RETRACT_HOOK );

		parent::tearDown();
	}

	/**
	 * Record a Profiles request and answer it with `$this->status`.
	 *
	 * @param false|array $pre  Short-circuit value.
	 * @param array       $args Request arguments.
	 * @param string      $url  Request URL.
	 * @return false|array
	 */
	public function answer_profiles( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, 'https://profiles.wordpress.org/' ) ) {
			return $pre;
		}

		$this->requests[] = $args['body'];

		return array(
			'headers'  => array(),
			'body'     => 200 === $this->status ? '1' : '-1 nope',
			'response' => array( 'code' => $this->status ),
			'cookies'  => array(),
		);
	}

	/**
	 * Run the queued sync and retract jobs, as cron would once they're due.
	 * Retries, an hour out, and end jobs of upcoming events are left alone.
	 */
	protected function run_cron(): void {
		foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
			if ( $timestamp > time() + Profile_Activity\SYNC_DELAY ) {
				continue;
			}

			foreach ( array( Profile_Activity\SYNC_HOOK, Profile_Activity\END_SYNC_HOOK, Profile_Activity\RETRACT_HOOK ) as $hook ) {
				foreach ( $hooks[ $hook ] ?? array() as $job ) {
					wp_unschedule_event( $timestamp, $hook, $job['args'] );
					do_action_ref_array( $hook, $job['args'] );
				}
			}
		}
	}

	/**
	 * Publish an event with the given speakers.
	 *
	 * @param int[]    $speakers User IDs.
	 * @param int|null $end      When it ends. Defaults to an hour ago.
	 * @param int      $author   Its author, who hosts it unless it names
	 *                           hosts. Nobody by default, so no host is sent.
	 * @return int Event post ID.
	 */
	protected function create_event( array $speakers, ?int $end = null, int $author = 0 ): int {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'Meetup Night',
				'post_author' => $author,
			)
		);

		$this->set_end( $event_id, $end ?? time() - HOUR_IN_SECONDS );
		update_post_meta( $event_id, Profile_Activity\SPEAKERS_META, $speakers );

		return $event_id;
	}

	/**
	 * Schedule an event to end at the given time, as an organizer would.
	 *
	 * @param int $event_id Event post ID.
	 * @param int $end      Unix timestamp.
	 */
	protected function set_end( int $event_id, int $end ): void {
		( new Event( $event_id ) )->save_datetimes(
			array(
				'datetime_start' => gmdate( 'Y-m-d H:i:s', $end - HOUR_IN_SECONDS ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', $end ),
				'timezone'       => 'UTC',
			)
		);
	}

	/**
	 * Let an upcoming event end with nothing else changing, as time passing
	 * would, then run its end job the way cron does.
	 *
	 * @param int $event_id Event post ID.
	 */
	protected function end_event( int $event_id ): void {
		$args = array( $event_id );

		$this->assertNotFalse( wp_next_scheduled( Profile_Activity\END_SYNC_HOOK, $args ), 'The end job is queued.' );

		remove_action( 'updated_post_meta', 'WordCamp\Groups\Profile_Activity\on_meta_change' );
		update_post_meta( $event_id, Profile_Activity\END_META, gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) );
		add_action( 'updated_post_meta', 'WordCamp\Groups\Profile_Activity\on_meta_change', 10, 3 );

		wp_clear_scheduled_hook( Profile_Activity\END_SYNC_HOOK, $args );
		do_action_ref_array( Profile_Activity\END_SYNC_HOOK, $args );
	}

	/**
	 * Update an event's fields, then run cron.
	 *
	 * @param int   $event_id Event post ID.
	 * @param array $fields   Post fields.
	 */
	protected function update_event( int $event_id, array $fields ): void {
		wp_update_post( array( 'ID' => $event_id ) + $fields );
		$this->run_cron();
	}

	/**
	 * The `command`/`user` pairs sent since the last call, with the role in
	 * between for anything but speakers: `add 5`, `add host 5`.
	 *
	 * @return string[]
	 */
	protected function sent(): array {
		$sent = array_map(
			static fn( array $body ): string => $body['command'] . ( 'speaker' === $body['role'] ? '' : ' ' . $body['role'] ) . ' ' . $body['user'],
			$this->requests
		);

		$this->requests = array();

		return $sent;
	}

	/**
	 * Publishing an event adds each speaker once, with the event's details.
	 */
	public function test_publishing_adds_each_speaker_once() {
		$speaker  = self::factory()->user->create();
		$event_id = $this->create_event( array( $speaker ) );

		$this->run_cron();

		$this->assertSame(
			array(
				array(
					'action'      => 'wporg_handle_activity',
					'source'      => 'groups',
					'command'     => 'add',
					'role'        => 'speaker',
					'user'        => $speaker,
					'event_id'    => $event_id,
					'group_id'    => get_current_blog_id(),
					'event_title' => 'Meetup Night',
					'url'         => get_permalink( $event_id ),
					'group_name'  => get_bloginfo( 'name' ),
					'group_url'   => home_url( '/' ),
					'recurring'   => 0,
				),
			),
			$this->requests
		);
		$this->assertArrayHasKey( $speaker, Profile_Activity\get_synced( $event_id ) );
		$this->sent();

		Profile_Activity\sync( $event_id );

		$this->assertSame( array(), $this->sent(), 'A sync with nothing changed sends nothing.' );
	}

	/**
	 * The Group Settings form publishes the event, then saves its speakers in
	 * a second request. The sync has to wait for both.
	 */
	public function test_speakers_saved_after_publishing_are_added() {
		$speaker  = self::factory()->user->create();
		$editor   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$event_id = $this->create_event( array() );

		// Core's tearDown() unregisters meta keys after every test.
		\WordCamp\Groups\GatherPress_Tweaks\register_event_speakers_meta();
		wp_set_current_user( $editor );

		$request = new WP_REST_Request( 'POST', '/wp/v2/gatherpress_events/' . $event_id );
		$request->set_body_params( array( 'meta' => array( '_event_speakers' => array( $speaker ) ) ) );
		rest_do_request( $request );

		wp_set_current_user( 0 );

		$queued = wp_next_scheduled( Profile_Activity\SYNC_HOOK, array( $event_id ) );
		$this->assertGreaterThan( time(), $queued, 'The sync is queued for later, not for now.' );

		$this->run_cron();
		$this->assertSame( array( 'add ' . $speaker ), $this->sent() );
	}

	/**
	 * Removing a speaker, renaming, protecting and unpublishing the event each
	 * bring Profiles back in line.
	 */
	public function test_event_changes_update_profile_activity() {
		$first    = self::factory()->user->create();
		$second   = self::factory()->user->create();
		$event_id = $this->create_event( array( $first, $second ) );
		$this->run_cron();
		$this->sent();

		update_post_meta( $event_id, Profile_Activity\SPEAKERS_META, array( $first ) );
		$this->run_cron();
		$this->assertSame( array( 'remove ' . $second ), $this->sent() );

		$this->update_event( $event_id, array( 'post_title' => 'Meetup Night, Renamed' ) );
		$this->assertSame( 'Meetup Night, Renamed', $this->requests[0]['event_title'] );
		$this->assertSame( array( 'add ' . $first ), $this->sent() );

		$this->update_event( $event_id, array( 'post_password' => 'secret' ) );
		$this->assertSame( array( 'remove ' . $first ), $this->sent() );

		$this->update_event( $event_id, array( 'post_password' => '' ) );
		$this->update_event( $event_id, array( 'post_status' => 'draft' ) );
		$this->assertSame( array( 'add ' . $first, 'remove ' . $first ), $this->sent() );
		$this->assertSame( array(), Profile_Activity\get_synced( $event_id ) );
	}

	/**
	 * Only group members are added, but a speaker who leaves the group later
	 * keeps their activity.
	 */
	public function test_only_members_are_added_and_past_speakers_stay() {
		$member     = self::factory()->user->create();
		$non_member = self::factory()->user->create();
		remove_user_from_blog( $non_member, get_current_blog_id() );

		$event_id = $this->create_event( array( $member, $non_member ) );
		$this->run_cron();
		$this->assertSame( array( 'add ' . $member ), $this->sent() );

		remove_user_from_blog( $member, get_current_blog_id() );
		$this->update_event( $event_id, array( 'post_title' => 'Meetup Night, Renamed' ) );

		$this->assertSame( array( 'add ' . $member ), $this->sent() );
		$this->assertSame( array( $member, $non_member ), get_post_meta( $event_id, Profile_Activity\SPEAKERS_META, true ) );
	}

	/**
	 * Groups where anyone can become an organizer send nothing.
	 */
	public function test_groups_with_self_serve_roles_send_nothing() {
		remove_filter( 'wporg_groups_frontend_self_serve_roles_enabled', '__return_false' );

		$speaker = self::factory()->user->create();
		$this->create_event( array( $speaker ) );
		$this->run_cron();

		$this->assertSame( array(), $this->sent() );
	}

	/**
	 * The public testing group sends nothing either, without self-serve roles.
	 */
	public function test_testing_group_sends_nothing() {
		add_filter(
			'get_site',
			static function ( $site ) {
				$site       = clone $site;
				$site->path = '/group/internal-testing-group/';
				return $site;
			}
		);

		$speaker = self::factory()->user->create();
		$this->create_event( array( $speaker ) );
		$this->run_cron();

		$this->assertSame( array(), $this->sent() );
	}

	/**
	 * A failed add is retried in an hour, and stays pending so a later sync
	 * can remove it if Profiles saved it anyway.
	 */
	public function test_failed_adds_are_retried_and_can_be_removed() {
		$speaker = self::factory()->user->create();

		$this->status = 500;
		$event_id     = $this->create_event( array( $speaker ) );
		$this->run_cron();
		$this->sent();

		$retry = wp_next_scheduled( Profile_Activity\SYNC_HOOK, array( $event_id, 2 ) );
		$this->assertGreaterThanOrEqual( time() + HOUR_IN_SECONDS - 5, $retry );

		$this->status = 200;
		$this->update_event( $event_id, array( 'post_password' => 'secret' ) );

		$this->assertSame( array( 'remove ' . $speaker ), $this->sent() );
		$this->assertSame( array(), Profile_Activity\get_synced( $event_id ) );
	}

	/**
	 * A rejected request isn't retried, and the last allowed try gives up.
	 */
	public function test_rejected_and_final_tries_are_not_retried() {
		$speaker  = self::factory()->user->create();
		$event_id = $this->create_event( array( $speaker ) );
		wp_unschedule_hook( Profile_Activity\SYNC_HOOK );

		set_error_handler( static fn(): bool => true, E_USER_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Test-only: silences the expected warnings.

		$this->status = 400;
		Profile_Activity\sync( $event_id );

		$this->status = 500;
		Profile_Activity\sync( $event_id, Profile_Activity\MAX_ATTEMPTS );

		restore_error_handler();

		$this->assertCount( 2, $this->sent() );
		$this->assertFalse( wp_next_scheduled( Profile_Activity\SYNC_HOOK, array( $event_id, 2 ) ) );
		$this->assertFalse( wp_next_scheduled( Profile_Activity\SYNC_HOOK, array( $event_id, Profile_Activity\MAX_ATTEMPTS + 1 ) ) );
	}

	/**
	 * Deleting an event outright removes its profile activity.
	 */
	public function test_deleting_an_event_retracts_its_activity() {
		$speaker  = self::factory()->user->create();
		$event_id = $this->create_event( array( $speaker ) );
		$this->run_cron();
		$this->sent();

		wp_delete_post( $event_id, true );
		$this->run_cron();

		$this->assertSame( array( 'remove ' . $speaker ), $this->sent() );
	}

	/**
	 * An upcoming event sends nothing, and credits its speakers once it ends.
	 */
	public function test_upcoming_events_are_credited_once_they_end() {
		$speaker  = self::factory()->user->create();
		$end      = time() + DAY_IN_SECONDS;
		$event_id = $this->create_event( array( $speaker ), $end );
		$this->run_cron();

		$this->assertSame( array(), $this->sent(), 'Nothing is sent before the event ends.' );
		$this->assertSame( $end, wp_next_scheduled( Profile_Activity\END_SYNC_HOOK, array( $event_id ) ) );

		$this->end_event( $event_id );

		$this->assertSame( array( 'add ' . $speaker ), $this->sent() );
		$this->assertArrayHasKey( $speaker, Profile_Activity\get_synced( $event_id ) );
		$this->assertFalse( wp_next_scheduled( Profile_Activity\END_SYNC_HOOK, array( $event_id ) ) );
	}

	/**
	 * Rescheduling an event moves its end job, and moving it into the past
	 * credits its speakers right away.
	 */
	public function test_rescheduling_moves_the_end_job() {
		$speaker  = self::factory()->user->create();
		$event_id = $this->create_event( array( $speaker ), time() + DAY_IN_SECONDS );
		$this->run_cron();

		$later = time() + 2 * DAY_IN_SECONDS;
		$this->set_end( $event_id, $later );
		$this->run_cron();

		$this->assertSame( array(), $this->sent() );
		$this->assertSame( $later, wp_next_scheduled( Profile_Activity\END_SYNC_HOOK, array( $event_id ) ) );

		$this->set_end( $event_id, time() - HOUR_IN_SECONDS );
		$this->run_cron();

		$this->assertSame( array( 'add ' . $speaker ), $this->sent() );
		$this->assertFalse( wp_next_scheduled( Profile_Activity\END_SYNC_HOOK, array( $event_id ) ) );
	}

	/**
	 * An upcoming event that's unpublished, loses its speakers or is deleted
	 * has no end job left.
	 */
	public function test_end_job_is_dropped_when_there_is_nothing_to_credit() {
		$speaker = self::factory()->user->create();
		$first   = $this->create_event( array( $speaker ), time() + DAY_IN_SECONDS );
		$second  = $this->create_event( array( $speaker ), time() + DAY_IN_SECONDS );
		$third   = $this->create_event( array( $speaker ), time() + DAY_IN_SECONDS );
		$this->run_cron();

		$this->update_event( $first, array( 'post_status' => 'draft' ) );
		update_post_meta( $second, Profile_Activity\SPEAKERS_META, array() );
		$this->run_cron();
		wp_delete_post( $third, true );

		foreach ( array( $first, $second, $third ) as $event_id ) {
			$this->assertFalse( wp_next_scheduled( Profile_Activity\END_SYNC_HOOK, array( $event_id ) ) );
		}

		$this->assertSame( array(), $this->sent() );
	}

	/**
	 * Activity sent before an event ends, as it was before #2481, is taken
	 * back until the event ends, so Profiles dates it after the talk.
	 */
	public function test_activity_sent_before_the_event_ends_is_taken_back_until_then() {
		$speaker  = self::factory()->user->create();
		$event_id = $this->create_event( array( $speaker ), time() + DAY_IN_SECONDS );
		$this->run_cron();

		$post = get_post( $event_id );
		update_post_meta( $event_id, Profile_Activity\ACTIVITY_META, array( $speaker => md5( $post->post_title . get_permalink( $post ) ) ) );

		Profile_Activity\schedule_sync( $event_id );
		$this->run_cron();

		$this->assertSame( array( 'remove ' . $speaker ), $this->sent() );
		$this->assertSame( array(), Profile_Activity\get_synced( $event_id ) );

		$this->end_event( $event_id );

		$this->assertSame( array( 'add ' . $speaker ), $this->sent() );
	}

	/**
	 * A series' speakers are sent flagged as recurring, and an event that
	 * becomes a series is sent again. A published series can't stop being
	 * one: the recurring-events plugin locks its schedule.
	 */
	public function test_series_speakers_are_sent_as_recurring() {
		$speaker  = self::factory()->user->create();
		$event_id = $this->create_event( array( $speaker ) );
		$this->run_cron();

		$this->assertSame( 0, $this->requests[0]['recurring'] );
		$this->sent();

		update_post_meta( $event_id, Profile_Activity\SERIES_META, 'weekly' );
		$this->run_cron();

		$this->assertSame( 1, $this->requests[0]['recurring'] );
		$this->assertSame( array( 'add ' . $speaker ), $this->sent() );

		Profile_Activity\sync( $event_id );

		$this->assertSame( array(), $this->sent(), 'A series with nothing changed sends nothing.' );
	}

	/**
	 * An event's author hosts it, and is credited once it ends, as a host and
	 * separately from its speakers.
	 */
	public function test_the_author_is_credited_as_host_once_the_event_ends() {
		$author   = self::factory()->user->create();
		$speaker  = self::factory()->user->create();
		$event_id = $this->create_event( array( $speaker, $author ), time() + DAY_IN_SECONDS, $author );
		$this->run_cron();

		$this->assertSame( array(), $this->sent(), 'Nothing is sent before the event ends.' );

		$this->end_event( $event_id );

		$this->assertSame( array( 'add ' . $speaker, 'add ' . $author, 'add host ' . $author ), $this->sent() );
		$this->assertSame( array( $author ), array_keys( Profile_Activity\get_synced( $event_id, 'host' ) ) );

		Profile_Activity\sync( $event_id );

		$this->assertSame( array(), $this->sent(), 'A sync with nothing changed sends nothing.' );
	}

	/**
	 * Naming hosts replaces the author, and clearing them brings the author
	 * back, the same as the event page.
	 */
	public function test_named_hosts_replace_the_author() {
		$author   = self::factory()->user->create();
		$host     = self::factory()->user->create();
		$event_id = $this->create_event( array(), null, $author );
		$this->run_cron();
		$this->assertSame( array( 'add host ' . $author ), $this->sent() );

		update_post_meta( $event_id, Profile_Activity\HOSTS_META, array( $host ) );
		$this->run_cron();
		$this->assertSame( array( 'add host ' . $host, 'remove host ' . $author ), $this->sent() );

		delete_post_meta( $event_id, Profile_Activity\HOSTS_META );
		$this->run_cron();
		$this->assertSame( array( 'add host ' . $author, 'remove host ' . $host ), $this->sent() );
	}

	/**
	 * Events imported from Meetup credit no hosts, but still credit the
	 * speakers an organizer adds.
	 */
	public function test_imported_events_credit_no_hosts() {
		$host     = self::factory()->user->create();
		$speaker  = self::factory()->user->create();
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'draft',
				'post_author' => $host,
				'meta_input'  => array(
					Profile_Activity\MEETUP_EVENT_META => '123456',
					Profile_Activity\HOSTS_META        => array( $host ),
				),
			)
		);
		$this->set_end( $event_id, time() - HOUR_IN_SECONDS );
		$this->update_event( $event_id, array( 'post_status' => 'publish' ) );

		$this->assertSame( array(), $this->sent() );

		update_post_meta( $event_id, Profile_Activity\SPEAKERS_META, array( $speaker ) );
		$this->run_cron();

		$this->assertSame( array( 'add ' . $speaker ), $this->sent() );
	}

	/**
	 * Deleting an event retracts its host activity too, and a failed retract
	 * is retried for the same role.
	 */
	public function test_deleting_an_event_retracts_its_host_activity() {
		$host     = self::factory()->user->create();
		$event_id = $this->create_event( array(), null, $host );
		$this->run_cron();
		$this->sent();

		$this->status = 500;
		wp_delete_post( $event_id, true );
		$this->run_cron();

		$this->assertSame( array( 'remove host ' . $host ), $this->sent() );
		$this->assertNotFalse( wp_next_scheduled( Profile_Activity\RETRACT_HOOK, array( $event_id, array( $host ), 2, 'host' ) ) );

		$this->status = 200;
		Profile_Activity\retract( $event_id, array( $host ), 2, 'host' );

		$this->assertSame( array( 'remove host ' . $host ), $this->sent() );
	}
}
