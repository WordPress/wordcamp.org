<?php

namespace WordCamp\Groups\Tests;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp\Rsvp;
use WordPressdotorg\GatherPress_Recurring_Events\Database as Recurring_Events_Database;
use WordPressdotorg\GatherPress_Recurring_Events\Occurrences;
use WordPressdotorg\GatherPress_Recurring_Events\Rule;
use WP_REST_Request;

use function WordCamp\Groups\Frontend\Attendance_Record\get_counts;
use function WordCamp\Groups\Frontend\Check_In\set_checked_in;
use function WordCamp\Groups\Frontend\Event_Hosts\set_event_hosts;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * Members' attended and no-show counts (#2468), and who sees them.
 *
 * @group groups
 */
class Test_Groups_Attendance_Record extends Groups_TestCase {

	/**
	 * The Organizer (editor) who owns the events below.
	 *
	 * @var int
	 */
	private $organizer_id = 0;

	/**
	 * Register the routes against this test's server and act as the organizer.
	 */
	protected function setUp(): void {
		parent::setUp();

		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$this->organizer_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $this->organizer_id );
	}

	/**
	 * A published event, two hours long.
	 *
	 * @param string $starts `strtotime()` offset for the start.
	 */
	private function create_event( string $starts = '-1 day' ): int {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_author' => $this->organizer_id,
			)
		);

		( new Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( $starts ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( $starts . ' +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		return $event_id;
	}

	/**
	 * A member of the group.
	 */
	private function member(): int {
		return self::factory()->user->create( array( 'role' => 'subscriber' ) );
	}

	/**
	 * RSVP a member to an event, as they would have before it: a month ago,
	 * ahead of every date here.
	 *
	 * @param int    $event_id Event post ID.
	 * @param int    $user_id  Member user ID.
	 * @param string $status   RSVP status.
	 * @param string $made     `strtotime()` time the RSVP was made.
	 *
	 * @return int The RSVP comment ID.
	 */
	private function rsvp( int $event_id, int $user_id, string $status = 'attending', string $made = '-30 days' ): int {
		$comment_id = (int) ( new Rsvp( $event_id ) )->save( $user_id, $status )['comment_id'];
		$made_at    = gmdate( 'Y-m-d H:i:s', strtotime( $made ) );

		wp_update_comment(
			array(
				'comment_ID'       => $comment_id,
				'comment_date'     => $made_at,
				'comment_date_gmt' => $made_at,
			)
		);

		return $comment_id;
	}

	/**
	 * Move an RSVP to the waiting list. GatherPress only keeps one there when
	 * the event is full, so set the status directly.
	 */
	private function put_on_waiting_list( int $comment_id ): void {
		wp_set_object_terms( $comment_id, 'waiting_list', '_gatherpress_rsvp_status' );
	}

	/**
	 * Check an RSVP in.
	 */
	private function check_in( int $comment_id ): void {
		set_checked_in( get_comment( $comment_id ), true );
	}

	/**
	 * The counts for one member.
	 *
	 * @return array{attended: int, noShows: int}
	 */
	private function counts_for( int $user_id ): array {
		return get_counts( array( $user_id ) )[ $user_id ];
	}

	/**
	 * On a date that took attendance, checked in is attended, and an
	 * attending RSVP that wasn't checked in is a no-show.
	 */
	public function test_attended_and_no_show() {
		$event_id = $this->create_event();
		$came     = $this->member();
		$stayed   = $this->member();

		$this->check_in( $this->rsvp( $event_id, $came ) );
		$this->rsvp( $event_id, $stayed );

		$counts = get_counts( array( $came, $stayed ) );

		$this->assertSame(
			array(
				'attended' => 1,
				'noShows'  => 0,
			),
			$counts[ $came ]
		);
		$this->assertSame(
			array(
				'attended' => 0,
				'noShows'  => 1,
			),
			$counts[ $stayed ]
		);
	}

	/**
	 * A date where nobody was checked in counts for nobody, either way.
	 */
	public function test_date_without_check_ins_counts_for_nobody() {
		$event_id = $this->create_event();
		$user_id  = $this->member();
		$this->rsvp( $event_id, $user_id );

		$this->assertSame(
			array(
				'attended' => 0,
				'noShows'  => 0,
			),
			$this->counts_for( $user_id )
		);
	}

	/**
	 * Someone who changed their RSVP to not attending isn't a no-show, and
	 * nor is someone left on the waiting list.
	 */
	public function test_not_attending_and_waiting_list_are_not_no_shows() {
		$event_id = $this->create_event();
		$this->check_in( $this->rsvp( $event_id, $this->member() ) );

		$declined = $this->member();
		$this->rsvp( $event_id, $declined );
		$this->rsvp( $event_id, $declined, 'not_attending' );

		$waiting = $this->member();
		$this->put_on_waiting_list( $this->rsvp( $event_id, $waiting ) );

		$counts = get_counts( array( $declined, $waiting ) );

		$this->assertSame( 0, $counts[ $declined ]['noShows'] );
		$this->assertSame( 0, $counts[ $waiting ]['noShows'] );
	}

	/**
	 * Someone let in from the waiting list and checked in attended.
	 */
	public function test_checked_in_from_the_waiting_list_attended() {
		$event_id = $this->create_event();
		$user_id  = $this->member();

		$comment_id = $this->rsvp( $event_id, $user_id );
		$this->put_on_waiting_list( $comment_id );
		$this->check_in( $comment_id );

		$this->assertSame( 1, $this->counts_for( $user_id )['attended'] );
	}

	/**
	 * A date still under way doesn't count yet, so late arrivals aren't
	 * no-shows while check-in is going on.
	 */
	public function test_event_under_way_does_not_count_yet() {
		$event_id = $this->create_event( '-1 hour' );
		$this->check_in( $this->rsvp( $event_id, $this->member() ) );

		$late = $this->member();
		$this->rsvp( $event_id, $late );

		$this->assertSame( 0, $this->counts_for( $late )['noShows'] );
	}

	/**
	 * A cancelled event didn't happen, so it counts for nobody.
	 */
	public function test_cancelled_event_counts_for_nobody() {
		$event_id = $this->create_event();
		$came     = $this->member();
		$stayed   = $this->member();

		$this->check_in( $this->rsvp( $event_id, $came ) );
		$this->rsvp( $event_id, $stayed );
		( new Event_Status( $event_id ) )->set( 'canceled' );

		$counts = get_counts( array( $came, $stayed ) );

		$this->assertSame( 0, $counts[ $came ]['attended'] );
		$this->assertSame( 0, $counts[ $stayed ]['noShows'] );
	}

	/**
	 * An event that isn't published counts for nobody, as on "Events you've
	 * attended".
	 */
	public function test_unpublished_event_counts_for_nobody() {
		$event_id = $this->create_event();
		$came     = $this->member();
		$stayed   = $this->member();

		$this->check_in( $this->rsvp( $event_id, $came ) );
		$this->rsvp( $event_id, $stayed );
		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_status' => 'draft',
			)
		);

		$counts = get_counts( array( $came, $stayed ) );

		$this->assertSame( 0, $counts[ $came ]['attended'] );
		$this->assertSame( 0, $counts[ $stayed ]['noShows'] );
	}

	/**
	 * The event's author and hosts ran it, so an RSVP of theirs that wasn't
	 * checked in isn't a no-show, though a check-in still counts.
	 */
	public function test_author_and_hosts_are_not_no_shows() {
		$event_id = $this->create_event();
		$host     = $this->member();
		$stayed   = $this->member();
		set_event_hosts( $event_id, array( $host ) );

		$this->check_in( $this->rsvp( $event_id, $stayed ) );
		$this->rsvp( $event_id, $this->organizer_id );
		$this->rsvp( $event_id, $host );

		$counts = get_counts( array( $this->organizer_id, $host ) );

		$this->assertSame( 0, $counts[ $this->organizer_id ]['noShows'] );
		$this->assertSame( 0, $counts[ $host ]['noShows'] );

		$this->check_in( $this->rsvp( $event_id, $host ) );

		$this->assertSame( 1, $this->counts_for( $host )['attended'] );
	}

	/**
	 * An RSVP made after its date ended, as an import of a past Meetup event
	 * brings in, counts if checked in but is never a no-show: the import
	 * leaves out Meetup's own no-shows, so "going" there says nothing.
	 */
	public function test_rsvp_made_after_the_date_is_not_a_no_show() {
		$event_id = $this->create_event( '-3 days' );
		$came     = $this->member();
		$going    = $this->member();
		update_post_meta( $event_id, '_wporg_meetup_event_id', '301234567' );

		$this->check_in( $this->rsvp( $event_id, $came, 'attending', 'now' ) );
		$this->rsvp( $event_id, $going, 'attending', 'now' );

		$counts = get_counts( array( $came, $going ) );

		$this->assertSame( 1, $counts[ $came ]['attended'] );
		$this->assertSame( 0, $counts[ $going ]['noShows'] );
	}

	/**
	 * An event imported from Meetup before it happened took its RSVPs, and
	 * its attendance, on the site, so its no-shows count like any other.
	 */
	public function test_meetup_event_imported_ahead_counts_no_shows() {
		$event_id = $this->create_event( '-3 days' );
		$came     = $this->member();
		$stayed   = $this->member();
		update_post_meta( $event_id, '_wporg_meetup_event_id', '301234567' );

		$this->check_in( $this->rsvp( $event_id, $came, 'attending', '-10 days' ) );
		$this->rsvp( $event_id, $stayed, 'attending', '-10 days' );

		$this->assertSame( 1, $this->counts_for( $stayed )['noShows'] );
	}

	/**
	 * The RSVP made for the organizer on publishing is never a no-show, even
	 * when the organizer who published isn't the event's author or a host.
	 */
	public function test_organizer_rsvp_on_publish_is_not_a_no_show() {
		$event_id  = $this->create_event();
		$publisher = $this->member();
		$came      = $this->member();

		$this->check_in( $this->rsvp( $event_id, $came ) );
		update_comment_meta( $this->rsvp( $event_id, $publisher ), '_wporg_groups_organizer_rsvp', 1 );

		$this->assertSame( 0, $this->counts_for( $publisher )['noShows'] );
	}

	/**
	 * Each date of a series counts on its own: check-ins on one date don't
	 * make the RSVPs of another date into no-shows. The series came from
	 * Meetup, whose import brings in no RSVPs for a series, so every RSVP
	 * here was made on the site and its no-shows count.
	 */
	public function test_each_date_of_a_series_counts_on_its_own() {
		Recurring_Events_Database::maybe_install();

		$start    = ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->modify( '-15 days' )->setTime( 10, 0 );
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'draft',
				'post_author' => $this->organizer_id,
			)
		);

		( new Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => $start->format( 'Y-m-d H:i:s' ),
				'datetime_end'   => $start->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ),
				'timezone'       => 'UTC',
			)
		);

		update_post_meta( $event_id, '_wporg_meetup_event_id', '301234568' );
		update_post_meta( $event_id, Rule::META_PREFIX . 'frequency', 'weekly' );
		update_post_meta( $event_id, Rule::META_PREFIX . 'interval', 1 );
		update_post_meta( $event_id, Rule::META_PREFIX . 'weekdays', array( strtoupper( substr( $start->format( 'D' ), 0, 2 ) ) ) );
		update_post_meta( $event_id, Rule::META_PREFIX . 'end_type', 'count' );
		update_post_meta( $event_id, Rule::META_PREFIX . 'count', 2 );
		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_status' => 'publish',
			)
		);

		// Dates at -15d and -8d, both over.
		$first  = Occurrences::get( $event_id, Rule::recurrence_id( $start ) );
		$second = Occurrences::get( $event_id, Rule::recurrence_id( $start->modify( '+7 days' ) ) );
		$this->assertNotNull( $first );
		$this->assertNotNull( $second );

		// The first date took attendance: one came, one didn't.
		$came        = $this->member();
		$stayed      = $this->member();
		$came_rsvp   = $this->rsvp( $event_id, $came );
		$stayed_rsvp = $this->rsvp( $event_id, $stayed );
		Recurring_Events_Database::map_comment( $came_rsvp, $event_id, $first->recurrence_id );
		Recurring_Events_Database::map_comment( $stayed_rsvp, $event_id, $first->recurrence_id );
		$this->check_in( $came_rsvp );

		// The second date didn't.
		$later      = $this->member();
		$later_rsvp = $this->rsvp( $event_id, $later );
		Recurring_Events_Database::map_comment( $later_rsvp, $event_id, $second->recurrence_id );

		$counts = get_counts( array( $came, $stayed, $later ) );

		$this->assertSame( 1, $counts[ $came ]['attended'] );
		$this->assertSame( 1, $counts[ $stayed ]['noShows'] );
		$this->assertSame(
			array(
				'attended' => 0,
				'noShows'  => 0,
			),
			$counts[ $later ]
		);
	}

	/**
	 * Organizers get each member's counts in the members list.
	 */
	public function test_members_list_has_counts_for_organizers() {
		$event_id = $this->create_event();
		$user_id  = $this->member();
		$this->check_in( $this->rsvp( $event_id, $user_id ) );

		$member = $this->member_in_list( $user_id );

		$this->assertSame(
			array(
				'attended' => 1,
				'noShows'  => 0,
			),
			$member['attendance'] ?? null
		);
	}

	/**
	 * Members and other logged-in visitors don't see anyone's counts.
	 */
	public function test_members_list_has_no_counts_for_members() {
		$event_id = $this->create_event();
		$user_id  = $this->member();
		$this->rsvp( $event_id, $user_id );

		wp_set_current_user( $this->member() );

		$this->assertArrayNotHasKey( 'attendance', $this->member_in_list( $user_id ) );
	}

	/**
	 * Event Organizers (authors) can't open the Members tab, so they don't
	 * get anyone's counts from the members list either.
	 */
	public function test_members_list_has_no_counts_for_event_organizers() {
		$event_id = $this->create_event();
		$user_id  = $this->member();
		$this->check_in( $this->rsvp( $event_id, $user_id ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$this->assertArrayNotHasKey( 'attendance', $this->member_in_list( $user_id ) );
	}

	/**
	 * The counts come only when asked for, so the Hosts and Speakers pickers,
	 * which read the same list, don't pay for them.
	 */
	public function test_members_list_has_no_counts_unless_asked() {
		$event_id = $this->create_event();
		$user_id  = $this->member();
		$this->check_in( $this->rsvp( $event_id, $user_id ) );

		$this->assertArrayNotHasKey( 'attendance', $this->member_in_list( $user_id, false ) );
	}

	/**
	 * A member's entry in the first page of the members list, as the current user sees it.
	 *
	 * @param int  $user_id    Member to find.
	 * @param bool $attendance Whether to ask for the attendance record, as the Members tab does.
	 */
	private function member_in_list( int $user_id, bool $attendance = true ): array {
		$request = new WP_REST_Request( 'GET', '/wporg-groups/v1/members' );
		$request->set_param( 'per_page', 100 );

		if ( $attendance ) {
			$request->set_param( 'attendance', true );
		}

		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		foreach ( $response->get_data() as $member ) {
			if ( (int) $member['id'] === $user_id ) {
				return $member;
			}
		}

		$this->fail( 'The member is not in the list.' );
	}
}
