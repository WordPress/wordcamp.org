<?php

namespace WordCamp\Groups\Tests;

use WP_REST_Request;
use WordPressdotorg\GatherPress_Recurring_Events\Context;
use WordPressdotorg\GatherPress_Recurring_Events\Database as Recurring_Events_Database;
use WordPressdotorg\GatherPress_Recurring_Events\Occurrences;
use WordCamp\Groups\Frontend\Members\Members_Controller;

use function WordCamp\Groups\Frontend\Leave_Cleanup\cancel_future_rsvps;
use function WordCamp\Groups\Frontend\Leave_Cleanup\check_waiting_list;
use function WordCamp\Groups\Frontend\Leave_Cleanup\get_rsvp_comments;
use function WordCamp\Groups\Frontend\Leave_Cleanup\is_future_rsvp;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * @group groups
 *
 * Covers #2022: leaving a group gives up the member's seat on dates that
 * haven't happened yet, and leaves their attendance history alone.
 */
class Test_Groups_Leave_Cleanup extends Groups_TestCase {

	/**
	 * @var Members_Controller
	 */
	protected static $controller;

	/**
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		parent::wpSetUpBeforeClass( $factory );
		self::$controller = new Members_Controller();
	}

	/**
	 * An event whose date sits either side of now.
	 *
	 * @param bool $past Whether the event has already finished.
	 * @return int
	 */
	private function create_event( bool $past ): int {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
			)
		);

		$offset = $past ? '-2 days' : '+2 days';

		( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( $offset ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( $offset . ' +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		return $event_id;
	}

	/**
	 * A member of this group site.
	 *
	 * @return int
	 */
	private function create_member(): int {
		$user_id = self::factory()->user->create();
		add_user_to_blog( get_current_blog_id(), $user_id, 'subscriber' );

		return $user_id;
	}

	/**
	 * How many RSVPs GatherPress counts as attending for an event.
	 *
	 * Read through GatherPress's own `responses()` rather than the comment
	 * rows, since that is what the event page and the attendee list render.
	 *
	 * @param int $event_id Event to count.
	 * @return int
	 */
	private function attending_count( int $event_id ): int {
		$rsvp = new \GatherPress\Core\Rsvp\Rsvp( $event_id );

		return (int) ( $rsvp->responses()['attending']['count'] ?? 0 );
	}

	/**
	 * The headline case: a seat on an upcoming date is given back.
	 */
	public function test_cancels_rsvp_to_an_upcoming_event() {
		$user_id  = $this->create_member();
		$event_id = $this->create_event( false );

		( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $user_id, 'attending' );

		$this->assertSame( 1, $this->attending_count( $event_id ), 'Fixture should start with one attendee.' );

		$this->assertSame( 1, cancel_future_rsvps( $user_id ) );
		$this->assertSame( 0, $this->attending_count( $event_id ) );
	}

	/**
	 * Attendance history survives. Leaving a group is not a way to erase
	 * having been somewhere, and #2089's events-attended list reads these.
	 */
	public function test_keeps_rsvp_to_a_past_event() {
		$user_id  = $this->create_member();
		$event_id = $this->create_event( true );

		( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $user_id, 'attending' );

		$this->assertSame( 0, cancel_future_rsvps( $user_id ) );
		$this->assertSame( 1, $this->attending_count( $event_id ) );
	}

	/**
	 * Both at once, so the split is exercised in one pass rather than
	 * inferred from two separate happy paths.
	 */
	public function test_cancels_only_the_future_half() {
		$user_id = $this->create_member();
		$past_id = $this->create_event( true );
		$next_id = $this->create_event( false );

		( new \GatherPress\Core\Rsvp\Rsvp( $past_id ) )->save( $user_id, 'attending' );
		( new \GatherPress\Core\Rsvp\Rsvp( $next_id ) )->save( $user_id, 'attending' );

		$this->assertSame( 1, cancel_future_rsvps( $user_id ) );
		$this->assertSame( 1, $this->attending_count( $past_id ) );
		$this->assertSame( 0, $this->attending_count( $next_id ) );
	}

	/**
	 * A waiting-list place is a seat too: holding one after leaving keeps
	 * somebody else out of the event.
	 */
	public function test_cancels_a_waiting_list_place() {
		$user_id  = $this->create_member();
		$event_id = $this->create_event( false );

		( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $user_id, 'waiting_list' );

		$this->assertNotEmpty( get_rsvp_comments( $user_id ) );
		$this->assertSame( 1, cancel_future_rsvps( $user_id ) );
		$this->assertEmpty( get_rsvp_comments( $user_id ) );
	}

	/**
	 * A freed seat on a full event promotes whoever is next (#2022).
	 *
	 * `Rsvp::process()` runs `check_waiting_list()` after every status change
	 * it handles, but this module releases the seat with
	 * `wp_delete_comment()` -- which is the right call, it is what GatherPress's
	 * own `no_status` path does, but it pulls the row out from underneath
	 * GatherPress rather than going through it. So nothing promoted anyone:
	 * the member left, the seat was empty, and the person waiting for it went
	 * on waiting.
	 */
	public function test_freed_seat_promotes_the_waiting_list() {
		$event_id = $this->create_event( false );
		update_post_meta( $event_id, 'gatherpress_capacity', 1 );

		$leaver_id  = $this->create_member();
		$waiting_id = $this->create_member();

		$rsvp = new \GatherPress\Core\Rsvp\Rsvp( $event_id );
		$rsvp->save( $leaver_id, 'attending' );
		$rsvp->save( $waiting_id, 'attending' );

		// The limit is one, so the second RSVP lands on the waiting list.
		$this->assertSame( 1, $this->attending_count( $event_id ), 'Precondition: the event is full.' );
		$this->assertSame(
			'waiting_list',
			( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->get( $waiting_id )['status'],
			'Precondition: the second member is waiting.'
		);

		$this->assertSame( 1, cancel_future_rsvps( $leaver_id ) );

		$this->assertSame(
			'attending',
			( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->get( $waiting_id )['status'],
			'The seat the leaver gave up should go to whoever was waiting for it.'
		);
		$this->assertSame( 1, $this->attending_count( $event_id ) );
	}

	/**
	 * On a series the limit is per date, so a seat freed on one date goes to
	 * that date's waiting list even when the other dates' attendees add up
	 * past the limit.
	 */
	public function test_freed_seat_promotes_the_waiting_list_of_its_date() {
		$date    = gmdate( 'Y-m-d', strtotime( '+14 days' ) );
		$weekday = strtoupper( substr( gmdate( 'D', strtotime( $date ) ), 0, 2 ) );

		Recurring_Events_Database::maybe_install();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$request = new WP_REST_Request( 'POST', '/wporg-groups/v1/event' );
		$request->set_body_params(
			array(
				'title'      => 'Weekly meetup',
				'date'       => $date,
				'time_start' => '18:00',
				'time_end'   => '20:00',
				'capacity'   => 1,
				'recurrence' => array(
					'frequency' => 'weekly',
					'interval'  => 1,
					'weekdays'  => array( $weekday ),
					'end_type'  => 'count',
					'count'     => 2,
				),
			)
		);
		$request->set_attributes( array( 'args' => \WordCamp\Groups\Frontend\REST\event_args_schema() ) );
		$request->sanitize_params();
		$event_id = (int) \WordCamp\Groups\Frontend\REST\create_event( $request )->get_data()['id'];

		list( $first, $second ) = Occurrences::all( $event_id );

		$stayer_id  = $this->create_member();
		$leaver_id  = $this->create_member();
		$waiting_id = $this->create_member();

		$on = function ( $occurrence, $callback ) use ( $event_id ) {
			Context::set( $occurrence );
			$result = $callback( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) );
			Context::set( null );

			return $result;
		};

		$on( $first, fn( $rsvp ) => $rsvp->save( $stayer_id, 'attending' ) );
		$on( $second, fn( $rsvp ) => $rsvp->save( $leaver_id, 'attending' ) );
		$on( $second, fn( $rsvp ) => $rsvp->save( $waiting_id, 'attending' ) );
		$this->assertSame( 'waiting_list', $on( $second, fn( $rsvp ) => $rsvp->get( $waiting_id )['status'] ), 'Precondition: the second date is full.' );

		$this->assertSame( 1, cancel_future_rsvps( $leaver_id ) );

		$this->assertSame( 'attending', $on( $second, fn( $rsvp ) => $rsvp->get( $waiting_id )['status'] ) );
		$this->assertSame( 'attending', $on( $first, fn( $rsvp ) => $rsvp->get( $stayer_id )['status'] ) );
	}

	/**
	 * A date that can no longer be found is skipped, not checked across the
	 * whole series, which would count every date's attendees against the limit.
	 */
	public function test_missing_date_does_not_check_the_whole_series() {
		$event_id = $this->create_event( false );
		update_post_meta( $event_id, 'gatherpress_capacity', 1 );

		$leaver_id  = $this->create_member();
		$waiting_id = $this->create_member();

		$rsvp = new \GatherPress\Core\Rsvp\Rsvp( $event_id );
		$rsvp->save( $leaver_id, 'attending' );
		$rsvp->save( $waiting_id, 'attending' );
		wp_delete_comment( (int) $rsvp->get( $leaver_id )['comment_id'] );
		\GatherPress\Core\Rsvp\Cache::delete( $event_id );

		check_waiting_list( $event_id, '20991231T180000' );

		$this->assertSame( 'waiting_list', ( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->get( $waiting_id )['status'] );
	}

	/**
	 * Only the departing member's RSVPs go. Everyone else keeps their seat.
	 */
	public function test_leaves_other_members_rsvps_alone() {
		$leaver_id = $this->create_member();
		$stayer_id = $this->create_member();
		$event_id  = $this->create_event( false );

		( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $leaver_id, 'attending' );
		( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $stayer_id, 'attending' );

		$this->assertSame( 2, $this->attending_count( $event_id ) );
		$this->assertSame( 1, cancel_future_rsvps( $leaver_id ) );
		$this->assertSame( 1, $this->attending_count( $event_id ) );
		$this->assertNotEmpty( get_rsvp_comments( $stayer_id ) );
	}

	/**
	 * A member with nothing to give up is not an error, and costs no writes.
	 */
	public function test_member_without_rsvps_is_a_no_op() {
		$this->assertSame( 0, cancel_future_rsvps( $this->create_member() ) );
		$this->assertSame( 0, cancel_future_rsvps( 0 ) );
	}

	/**
	 * End-to-end through the REST handler that the "Leave group" button
	 * calls, rather than the cleanup function on its own.
	 */
	public function test_leave_endpoint_cancels_and_reports() {
		$user_id  = $this->create_member();
		$event_id = $this->create_event( false );

		( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $user_id, 'attending' );

		wp_set_current_user( $user_id );
		$response = self::$controller->leave_group(
			new WP_REST_Request( 'DELETE', '/wporg-groups/v1/members/leave' )
		);
		wp_set_current_user( 0 );

		$data = $response->get_data();

		$this->assertTrue( $data['success'] );
		$this->assertSame( 1, $data['rsvps_cancelled'] );
		$this->assertSame( 0, $this->attending_count( $event_id ) );
		$this->assertFalse( is_user_member_of_blog( $user_id, get_current_blog_id() ) );
	}

	/**
	 * The occurrence rule, unit-tested directly: an RSVP pinned to a date
	 * is upcoming only while that date is still in the upcoming set. A
	 * cancelled or finished occurrence is not a seat to give back.
	 */
	public function test_mapped_rsvp_follows_its_occurrence() {
		$series      = array( 7 => (object) array( 'datetime_end_gmt' => '2000-01-01 00:00:00' ) );
		$occurrences = array( 7 => array( '20991231T180000' => (object) array( 'recurrence_id' => '20991231T180000' ) ) );
		$now         = '2026-09-21 00:00:00';

		$this->assertTrue( is_future_rsvp( 7, '20991231T180000', $series, $occurrences, $now ) );
		$this->assertFalse( is_future_rsvp( 7, '20200101T180000', $series, $occurrences, $now ) );
	}

	/**
	 * An unmapped RSVP is the event's own date, and must not borrow the
	 * series' next occurrence the way the my-events block's
	 * `filter_to_upcoming()` deliberately does -- that would read an RSVP
	 * to a finished date as upcoming and delete attendance history.
	 */
	public function test_unmapped_rsvp_uses_the_events_own_date() {
		$occurrences = array( 7 => array( '20991231T180000' => (object) array( 'recurrence_id' => '20991231T180000' ) ) );
		$now         = '2026-09-21 00:00:00';

		$finished = array( 7 => (object) array( 'datetime_end_gmt' => '2000-01-01 00:00:00' ) );
		$this->assertFalse( is_future_rsvp( 7, '', $finished, $occurrences, $now ) );

		$ahead = array( 7 => (object) array( 'datetime_end_gmt' => '2099-01-01 00:00:00' ) );
		$this->assertTrue( is_future_rsvp( 7, '', $ahead, $occurrences, $now ) );

		$this->assertFalse( is_future_rsvp( 7, '', array(), $occurrences, $now ) );
	}
}
