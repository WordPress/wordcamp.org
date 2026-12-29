<?php

namespace WordCamp\Groups\Tests;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Rsvp\Flag\Check_In as Check_In_Flag;
use GatherPress\Core\Rsvp\Flag\No_Show as No_Show_Flag;
use GatherPress\Core\Rsvp\Response\Status as Rsvp_Status;
use GatherPress\Core\Rsvp\Rsvp;
use WordPressdotorg\GatherPress_Recurring_Events\Context;
use WordPressdotorg\GatherPress_Recurring_Events\Database as Recurring_Events_Database;
use WordPressdotorg\GatherPress_Recurring_Events\Occurrences;
use WordPressdotorg\GatherPress_Recurring_Events\Rule;
use WP_REST_Request;

use function WordCamp\Groups\Frontend\Check_In\build_changes;
use function WordCamp\Groups\Frontend\Check_In\build_list;
use function WordCamp\Groups\Frontend\Check_In\event_has_check_ins;
use function WordCamp\Groups\Frontend\Check_In\get_walk_in_count;
use function WordCamp\Groups\Frontend\Check_In\is_checked_in;
use function WordCamp\Groups\Frontend\Check_In\is_on_list;
use function WordCamp\Groups\Frontend\Export\collect_export_data;
use function WordCamp\Groups\Frontend\My_Events\get_past_events;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * Coverage for event check-in and walk-ins (#2130), and for the two places
 * that read attendance from it: "Events I attended" and the export.
 *
 * Route authorization across every role is in Test_Groups_REST_Authorization;
 * this covers what the routes do once allowed.
 *
 * @group groups
 */
class Test_Groups_Check_In extends Groups_TestCase {

	/**
	 * The Event Organizer (author) who owns the events below.
	 *
	 * @var int
	 */
	private $author_id = 0;

	/**
	 * Register the routes against this test's server and act as the author.
	 */
	protected function setUp(): void {
		parent::setUp();

		global $wp_rest_server;
		$wp_rest_server = new \WP_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );

		$this->author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $this->author_id );
	}

	/**
	 * Create a published event owned by the author.
	 *
	 * @param string $starts `strtotime()` offset for the start; it runs two hours.
	 */
	private function create_event( string $starts = '-1 day' ): int {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_author' => $this->author_id,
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
	 * RSVP a new member to an event.
	 *
	 * @return array{0: int, 1: int} User ID and RSVP comment ID.
	 */
	private function rsvp( int $event_id, string $status = 'attending' ): array {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$record  = ( new Rsvp( $event_id ) )->save( $user_id, $status );

		return array( $user_id, (int) $record['comment_id'] );
	}

	/**
	 * Dispatch a check-in toggle.
	 */
	private function toggle( int $event_id, int $comment_id, bool $checked_in ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/check-in/{$comment_id}" );
		$request->set_body_params( array( 'checked_in' => $checked_in ) );

		return rest_do_request( $request );
	}

	/**
	 * Dispatch a walk-in.
	 */
	private function walk_in( int $event_id, string $login ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/walk-in" );
		$request->set_body_params( array( 'login' => $login ) );

		return rest_do_request( $request );
	}

	/**
	 * Dispatch a walk-in count.
	 *
	 * @param int        $event_id      Event post ID.
	 * @param int|string $count         New total.
	 * @param string     $recurrence_id Date of a series, or `''`.
	 */
	private function walk_in_count( int $event_id, $count, string $recurrence_id = '' ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/walk-in-count" );
		$params  = array( 'count' => $count );

		if ( '' !== $recurrence_id ) {
			$params['recurrence_id'] = $recurrence_id;
		}

		$request->set_body_params( $params );
		$response = rest_do_request( $request );
		Context::set( null );

		return $response;
	}

	/**
	 * An Event Organizer checks an attendee in on their own event, and the
	 * list reflects it.
	 */
	public function test_check_in_on_own_event() {
		$event_id                   = $this->create_event();
		list( , $comment_id )       = $this->rsvp( $event_id );
		list( , $other_comment_id ) = $this->rsvp( $event_id );

		$response = $this->toggle( $event_id, $comment_id, true );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( is_checked_in( $comment_id ) );
		$this->assertFalse( is_checked_in( $other_comment_id ) );
		$this->assertTrue( event_has_check_ins( $event_id ) );

		$data = $response->get_data();
		$this->assertSame( 1, $data['checkedInCount'] );
		$this->assertCount( 2, $data['attendees'] );
		$this->assertTrue( $data['isOpen'] );
	}

	/**
	 * A check-in from this page is GatherPress's own flag, so the wp-admin
	 * RSVPs screen shows it too (#2213).
	 */
	public function test_check_in_is_the_gatherpress_flag() {
		$event_id             = $this->create_event();
		list( , $comment_id ) = $this->rsvp( $event_id );

		$this->toggle( $event_id, $comment_id, true );

		$this->assertTrue( ( new Check_In_Flag( $comment_id ) )->has() );
		$this->assertSame( 1, Check_In_Flag::count( $event_id ) );

		$this->toggle( $event_id, $comment_id, false );

		$this->assertFalse( ( new Check_In_Flag( $comment_id ) )->has() );
	}

	/**
	 * A check-in made in wp-admin shows on this page and counts as the date
	 * using check-in, and undoing it there switches "attended" back.
	 */
	public function test_check_in_from_wp_admin_is_picked_up() {
		$event_id             = $this->create_event();
		list( , $comment_id ) = $this->rsvp( $event_id );
		list( , $no_show )    = $this->rsvp( $event_id );

		( new Check_In_Flag( $comment_id ) )->add();

		$this->assertTrue( is_checked_in( $comment_id ) );
		$this->assertTrue( event_has_check_ins( $event_id ) );

		$request = new WP_REST_Request( 'GET', "/wporg-groups/v1/event/{$event_id}/check-in" );
		$data    = rest_do_request( $request )->get_data();
		$checked = wp_list_pluck( $data['attendees'], 'checkedIn', 'commentId' );

		$this->assertSame( 1, $data['checkedInCount'] );
		$this->assertTrue( $checked[ $comment_id ] );
		$this->assertFalse( $checked[ $no_show ] );

		( new Check_In_Flag( $comment_id ) )->remove();

		$this->assertFalse( event_has_check_ins( $event_id ) );
	}

	/**
	 * Undoing the last check-in clears the record that the event used
	 * check-in, so "attended" falls back to RSVPs again.
	 */
	public function test_undo_clears_the_event_flag() {
		$event_id             = $this->create_event();
		list( , $comment_id ) = $this->rsvp( $event_id );

		$this->toggle( $event_id, $comment_id, true );
		$response = $this->toggle( $event_id, $comment_id, false );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( is_checked_in( $comment_id ) );
		$this->assertFalse( event_has_check_ins( $event_id ) );
		$this->assertSame( 0, $response->get_data()['checkedInCount'] );
	}

	/**
	 * The permission check is against the event in the URL, so an RSVP from
	 * a different event must be refused, not checked in.
	 */
	public function test_rsvp_from_another_event_is_refused() {
		$event_id = $this->create_event();

		// Owned by someone else, so the author couldn't check it in directly.
		$other_event_id       = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_author' => self::factory()->user->create( array( 'role' => 'editor' ) ),
			)
		);
		list( , $comment_id ) = $this->rsvp( $other_event_id );

		$response = $this->toggle( $event_id, $comment_id, true );

		$this->assertSame( 404, $response->get_status() );
		$this->assertFalse( is_checked_in( $comment_id ) );
	}

	/**
	 * A comment that isn't an RSVP is refused too.
	 */
	public function test_non_rsvp_comment_is_refused() {
		$event_id   = $this->create_event();
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $event_id ) );

		$this->assertSame( 404, $this->toggle( $event_id, $comment_id, true )->get_status() );
	}

	/**
	 * Someone who said they weren't coming isn't on the list, so they can't
	 * be checked in: that would switch the date to check-in and drop every
	 * yes RSVP from "Events I attended". A walk-in is how they're added.
	 */
	public function test_not_attending_rsvp_is_refused() {
		$event_id                  = $this->create_event();
		list( , $comment_id )      = $this->rsvp( $event_id, 'not_attending' );
		list( $yes_id, $yes_rsvp ) = $this->rsvp( $event_id );

		$this->assertSame( 404, $this->toggle( $event_id, $comment_id, true )->get_status() );
		$this->assertFalse( is_checked_in( $comment_id ) );
		$this->assertFalse( event_has_check_ins( $event_id ) );
		$this->assertContains( $event_id, wp_list_pluck( get_past_events( $yes_id ), 'event_id' ) );
		$this->assertFalse( is_checked_in( $yes_rsvp ) );
	}

	/**
	 * An unapproved RSVP isn't on the list either.
	 */
	public function test_unapproved_rsvp_is_refused() {
		$event_id             = $this->create_event();
		list( , $comment_id ) = $this->rsvp( $event_id );
		wp_set_comment_status( $comment_id, 'hold' );

		$this->assertSame( 404, $this->toggle( $event_id, $comment_id, true )->get_status() );
		$this->assertFalse( is_checked_in( $comment_id ) );
	}

	/**
	 * Create a weekly series owned by the author, with dates at -8d, -1d and
	 * +6d, and one attending RSVP on the first and last of them.
	 *
	 * @return array{0: int, 1: object, 2: int, 3: object, 4: int} Event ID, past
	 *         occurrence and its RSVP, future occurrence and its RSVP.
	 */
	private function create_series(): array {
		Recurring_Events_Database::maybe_install();

		$start    = ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->modify( '-8 days' )->setTime( 10, 0 );
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'draft',
				'post_author' => $this->author_id,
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

		update_post_meta( $event_id, Rule::META_PREFIX . 'frequency', 'weekly' );
		update_post_meta( $event_id, Rule::META_PREFIX . 'interval', 1 );
		update_post_meta( $event_id, Rule::META_PREFIX . 'weekdays', array( strtoupper( substr( $start->format( 'D' ), 0, 2 ) ) ) );
		update_post_meta( $event_id, Rule::META_PREFIX . 'end_type', 'count' );
		update_post_meta( $event_id, Rule::META_PREFIX . 'count', 3 );
		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_status' => 'publish',
			)
		);

		// Dates at -8d, -1d and +6d.
		$past   = Occurrences::get( $event_id, Rule::recurrence_id( $start ) );
		$future = Occurrences::get( $event_id, Rule::recurrence_id( $start->modify( '+14 days' ) ) );
		$this->assertNotNull( $past );
		$this->assertNotNull( $future );

		list( , $past_rsvp )   = $this->rsvp( $event_id );
		list( , $future_rsvp ) = $this->rsvp( $event_id );
		Recurring_Events_Database::map_comment( $past_rsvp, $event_id, $past->recurrence_id );
		Recurring_Events_Database::map_comment( $future_rsvp, $event_id, $future->recurrence_id );

		return array( $event_id, $past, $past_rsvp, $future, $future_rsvp );
	}

	/**
	 * On a series, the date in the request decides whether check-in is open,
	 * so an RSVP for a different date must be refused. Otherwise a past date
	 * would open check-in for a future one.
	 */
	public function test_rsvp_for_another_date_is_refused() {
		list( $event_id, $past, $past_rsvp, , $future_rsvp ) = $this->create_series();

		$request = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/check-in/{$future_rsvp}" );
		$request->set_body_params(
			array(
				'checked_in'    => true,
				'recurrence_id' => $past->recurrence_id,
			)
		);
		$response = rest_do_request( $request );
		Context::set( null );

		$this->assertSame( 404, $response->get_status() );
		$this->assertFalse( is_checked_in( $future_rsvp ) );

		// The same request for the RSVP on that date goes through.
		$request = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/check-in/{$past_rsvp}" );
		$request->set_body_params(
			array(
				'checked_in'    => true,
				'recurrence_id' => $past->recurrence_id,
			)
		);
		$response = rest_do_request( $request );
		Context::set( null );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( event_has_check_ins( $event_id, $past->recurrence_id ) );
	}

	/**
	 * A series request with no date at all is refused too. Without a date its
	 * list would hold every date's RSVPs and the open gate would read the
	 * series start, so a future date's RSVP could be checked in.
	 */
	public function test_series_request_without_a_date_is_refused() {
		list( $event_id, , , $future, $future_rsvp ) = $this->create_series();
		$walk_in_login                               = get_userdata( self::factory()->user->create() )->user_login;

		$list = rest_do_request( new WP_REST_Request( 'GET', "/wporg-groups/v1/event/{$event_id}/check-in" ) );

		$this->assertSame( 400, $list->get_status() );
		$this->assertSame( 'wporg_groups_recurrence_required', $list->get_data()['code'] );
		$this->assertSame( 400, $this->toggle( $event_id, $future_rsvp, true )->get_status() );
		$this->assertSame( 400, $this->walk_in( $event_id, $walk_in_login )->get_status() );

		$this->assertFalse( is_checked_in( $future_rsvp ) );
		$this->assertFalse( event_has_check_ins( $event_id, $future->recurrence_id ) );
		$this->assertEmpty(
			get_comments(
				array(
					'post_id' => $event_id,
					'user_id' => get_user_by( 'login', $walk_in_login )->ID,
				)
			)
		);
	}

	/**
	 * The one-RSVP check has to refuse exactly what the list leaves out, for
	 * the organizer's own reader and for one who sees GatherPress's cached
	 * responses.
	 */
	public function test_single_rsvp_check_agrees_with_the_list() {
		$event_id       = $this->create_event();
		$other_event_id = $this->create_event();
		$expected       = array();

		$expected['attending']     = array( $this->rsvp( $event_id )[1], true );
		$expected['waiting list']  = array( $this->rsvp( $event_id, 'waiting_list' )[1], true );
		$expected['not attending'] = array( $this->rsvp( $event_id, 'not_attending' )[1], false );
		$expected['another event'] = array( $this->rsvp( $other_event_id )[1], false );
		$expected['a comment']     = array( self::factory()->comment->create( array( 'comment_post_ID' => $event_id ) ), false );
		$expected['no such ID']    = array( 999999999, false );

		foreach ( array( 'hold', 'spam', 'trash' ) as $status ) {
			$comment_id = $this->rsvp( $event_id )[1];
			wp_set_comment_status( $comment_id, $status );
			$expected[ $status ] = array( $comment_id, false );
		}

		// Someone removed from the group.
		list( $removed_id, $removed_rsvp ) = $this->rsvp( $event_id );
		remove_user_from_blog( $removed_id, get_current_blog_id() );
		$expected['removed member'] = array( $removed_rsvp, null );

		// An RSVP that outlived the account.
		list( , $orphan_rsvp ) = $this->rsvp( $event_id );
		global $wpdb;
		$wpdb->update( $wpdb->comments, array( 'user_id' => 999999999 ), array( 'comment_ID' => $orphan_rsvp ) );
		clean_comment_cache( $orphan_rsvp );
		$expected['deleted account'] = array( $orphan_rsvp, false );

		list( , $anonymous_rsvp ) = $this->rsvp( $event_id );
		update_comment_meta( $anonymous_rsvp, 'gatherpress_rsvp_anonymous', 1 );
		$expected['anonymous'] = array( $anonymous_rsvp, true );

		// RSVPs without an account: by email, and with nobody behind them.
		foreach ( array( 'guest@example.org', '' ) as $email ) {
			$comment_id = wp_insert_comment(
				array(
					'comment_post_ID'      => $event_id,
					'comment_type'         => Rsvp::COMMENT_TYPE,
					'comment_author_email' => $email,
					'comment_approved'     => 1,
				)
			);
			wp_set_object_terms( $comment_id, 'attending', Rsvp_Status::TAXONOMY );
			$expected[ "email '$email'" ] = array( $comment_id, '' !== $email );
		}

		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'  => $event_id,
				'comment_type'     => Rsvp::COMMENT_TYPE,
				'comment_approved' => 1,
				'user_id'          => self::factory()->user->create(),
			)
		);
		$expected['no status'] = array( $comment_id, false );

		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );

		foreach ( array( $this->author_id, $editor_id ) as $reader_id ) {
			wp_set_current_user( $reader_id );
			$listed = wp_list_pluck( build_list( new Event( $event_id ), $event_id )['attendees'], 'commentId' );

			foreach ( $expected as $case => list( $comment_id, $should_list ) ) {
				$this->assertSame( in_array( $comment_id, $listed, true ), is_on_list( $event_id, $comment_id ), $case );

				if ( null !== $should_list ) {
					$this->assertSame( $should_list, is_on_list( $event_id, $comment_id ), $case );
				}
			}
		}

		$this->assertCount( count( $listed ), array_unique( $listed ) );
	}

	/**
	 * The same on a series, where the list is one date's.
	 */
	public function test_single_rsvp_check_agrees_with_the_list_per_date() {
		list( $event_id, $past, $past_rsvp, $future, $future_rsvp ) = $this->create_series();

		foreach ( array( $past, $future ) as $occurrence ) {
			Context::set( Occurrences::get( $event_id, $occurrence->recurrence_id ) );
			$listed = wp_list_pluck( build_list( new Event( $event_id ), $event_id )['attendees'], 'commentId' );

			foreach ( array( $past_rsvp, $future_rsvp ) as $comment_id ) {
				$this->assertSame( in_array( $comment_id, $listed, true ), is_on_list( $event_id, $comment_id ) );
			}

			$this->assertCount( 1, $listed );
			$this->assertSame( $listed, build_changes( new Event( $event_id ), $event_id )['attending'] );
			Context::set( null );
		}
	}

	/**
	 * Dispatch a toggle that asks for the compact response.
	 */
	private function toggle_compact( int $event_id, int $comment_id, bool $checked_in ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/check-in/{$comment_id}" );
		$request->set_body_params(
			array(
				'checked_in' => $checked_in,
				'compact'    => true,
			)
		);

		return rest_do_request( $request );
	}

	/**
	 * The compact response says the same as the full list, including what
	 * another organizer changed since the page loaded.
	 */
	public function test_compact_response_matches_the_list() {
		$event_id            = $this->create_event();
		list( , $mine )      = $this->rsvp( $event_id );
		list( , $theirs )    = $this->rsvp( $event_id );
		list( , $no_show )   = $this->rsvp( $event_id );
		list( , $waiting )   = $this->rsvp( $event_id, 'waiting_list' );
		list( , $declined )  = $this->rsvp( $event_id, 'not_attending' );
		list( , $untouched ) = $this->rsvp( $event_id );

		( new Check_In_Flag( $theirs ) )->add();
		( new Check_In_Flag( $waiting ) )->add();
		( new No_Show_Flag( $no_show ) )->add();
		$this->walk_in_count( $event_id, 3 );

		$response = $this->toggle_compact( $event_id, $mine, true );
		$changes  = $response->get_data();
		$list     = build_list( new Event( $event_id ), $event_id );
		$ids      = static fn( array $where ): array => array_values( wp_list_pluck( wp_list_filter( $list['attendees'], $where ), 'commentId' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'attendees', $changes );
		$this->assertEqualsCanonicalizing( $ids( array( 'status' => 'attending' ) ), $changes['attending'] );
		$this->assertEqualsCanonicalizing( $ids( array( 'status' => 'waiting_list' ) ), $changes['waitingList'] );
		$this->assertEqualsCanonicalizing( $ids( array( 'checkedIn' => true ) ), $changes['checkedIn'] );
		$this->assertEqualsCanonicalizing( array( $mine, $theirs, $waiting ), $changes['checkedIn'] );
		$this->assertSame( array( $no_show ), $changes['noShow'] );
		$this->assertNotContains( $declined, array_merge( $changes['attending'], $changes['waitingList'] ) );
		$this->assertContains( $untouched, $changes['attending'] );
		$this->assertSame( 3, $changes['walkInsWithoutAccount'] );
		$this->assertTrue( $changes['isOpen'] );

		$changes = $this->toggle_compact( $event_id, $mine, false )->get_data();
		$this->assertEqualsCanonicalizing( array( $theirs, $waiting ), $changes['checkedIn'] );
	}

	/**
	 * Refusals are the same whichever response was asked for.
	 */
	public function test_compact_request_is_refused_the_same() {
		$event_id             = $this->create_event();
		list( , $comment_id ) = $this->rsvp( $event_id, 'not_attending' );

		$this->assertSame( 404, $this->toggle_compact( $event_id, $comment_id, true )->get_status() );
		$this->assertFalse( is_checked_in( $comment_id ) );
	}

	/**
	 * A tap costs the same number of queries at any size of event.
	 */
	public function test_compact_check_in_does_not_read_every_attendee() {
		global $wpdb;

		$queries = array();

		// The first check-in on a site also creates the flag's term.
		$event_id = $this->create_event();
		$this->toggle( $event_id, $this->rsvp( $event_id )[1], true );

		foreach ( array( 3, 15 ) as $size ) {
			$event_id = $this->create_event();

			for ( $i = 0; $i < $size; $i++ ) {
				list( , $comment_id ) = $this->rsvp( $event_id );
			}

			wp_cache_flush();
			wp_set_current_user( $this->author_id );
			$before = $wpdb->num_queries;
			$this->assertSame( 200, $this->toggle_compact( $event_id, $comment_id, true )->get_status() );
			$queries[] = $wpdb->num_queries - $before;
		}

		$this->assertSame( $queries[0], $queries[1] );
	}

	/**
	 * Dispatch "Check in everyone".
	 *
	 * @param int    $event_id      Event post ID.
	 * @param string $recurrence_id Date of a series, or `''`.
	 */
	private function check_in_everyone( int $event_id, string $recurrence_id = '' ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/check-in/all" );

		if ( '' !== $recurrence_id ) {
			$request->set_body_params( array( 'recurrence_id' => $recurrence_id ) );
		}

		$response = rest_do_request( $request );
		Context::set( null );

		return $response;
	}

	/**
	 * "Check in everyone" checks in every attending RSVP (#2468), leaves the
	 * waiting list and anyone who declined alone, and keeps check-ins that
	 * were already there.
	 */
	public function test_check_in_everyone() {
		$event_id            = $this->create_event();
		list( , $already )   = $this->rsvp( $event_id );
		list( , $attending ) = $this->rsvp( $event_id );
		list( , $declined )  = $this->rsvp( $event_id, 'not_attending' );
		list( , $waiting )   = $this->rsvp( $event_id );
		wp_set_object_terms( $waiting, 'waiting_list', '_gatherpress_rsvp_status' );

		$this->toggle( $event_id, $already, true );

		$response = $this->check_in_everyone( $event_id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( is_checked_in( $already ) );
		$this->assertTrue( is_checked_in( $attending ) );
		$this->assertFalse( is_checked_in( $declined ) );
		$this->assertFalse( is_checked_in( $waiting ) );
		$this->assertTrue( event_has_check_ins( $event_id ) );
		$this->assertSame( 2, $response->get_data()['checkedInCount'] );
		$this->assertSame( 1, $response->get_data()['checkedInNow'] );

		// Someone who didn't come can then be unticked as usual.
		$this->assertSame( 1, $this->toggle( $event_id, $attending, false )->get_data()['checkedInCount'] );
	}

	/**
	 * Someone checked in who then RSVPs not attending, as the event's own
	 * RSVP route lets them while check-in is open, is no longer checked in:
	 * they leave the list, so nobody could untick them.
	 */
	public function test_rsvp_not_attending_clears_the_check_in() {
		$event_id                    = $this->create_event( '+30 minutes' );
		list( $member, $comment_id ) = $this->rsvp( $event_id );
		list( , $stays )             = $this->rsvp( $event_id );

		$this->check_in_everyone( $event_id );
		$this->assertTrue( is_checked_in( $comment_id ) );

		wp_set_current_user( $member );
		$request = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/rsvp" );
		$request->set_body_params( array( 'status' => 'not_attending' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'not_attending', ( new Rsvp( $event_id ) )->get( $member )['status'] );
		$this->assertFalse( is_checked_in( $comment_id ) );
		$this->assertTrue( is_checked_in( $stays ) );
	}

	/**
	 * Moving to the waiting list, or saving the same status again, keeps the
	 * check-in: a walk-in let in from the waiting list came.
	 */
	public function test_waiting_list_keeps_the_check_in() {
		$event_id                    = $this->create_event();
		list( $member, $comment_id ) = $this->rsvp( $event_id );
		$this->toggle( $event_id, $comment_id, true );

		( new Rsvp( $event_id ) )->save( $member, 'attending' );
		$this->assertTrue( is_checked_in( $comment_id ) );

		wp_set_object_terms( $comment_id, 'waiting_list', '_gatherpress_rsvp_status' );
		$this->assertTrue( is_checked_in( $comment_id ) );

		( new Rsvp( $event_id ) )->save( $member, 'not_attending' );
		$this->assertFalse( is_checked_in( $comment_id ) );
		$this->assertFalse( event_has_check_ins( $event_id ) );
	}

	/**
	 * Someone marked as a no-show in wp-admin is left alone: a check-in
	 * would delete the mark, as GatherPress keeps one state per RSVP. The
	 * list says who they are, and they can still be checked in by hand.
	 */
	public function test_check_in_everyone_leaves_no_shows_alone() {
		$event_id            = $this->create_event();
		list( , $attending ) = $this->rsvp( $event_id );
		list( , $no_show )   = $this->rsvp( $event_id );
		( new No_Show_Flag( $no_show ) )->add();

		$response = $this->check_in_everyone( $event_id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( is_checked_in( $attending ) );
		$this->assertFalse( is_checked_in( $no_show ) );
		$this->assertTrue( ( new No_Show_Flag( $no_show ) )->has() );
		$this->assertSame( 1, $response->get_data()['checkedInNow'] );

		$no_show_rows = array_values(
			array_filter(
				$response->get_data()['attendees'],
				static fn( array $attendee ): bool => $attendee['noShow']
			)
		);
		$this->assertSame( array( $no_show ), wp_list_pluck( $no_show_rows, 'commentId' ) );

		$this->toggle( $event_id, $no_show, true );

		$this->assertTrue( is_checked_in( $no_show ) );
	}

	/**
	 * Before check-in opens, "Check in everyone" changes nothing.
	 */
	public function test_check_in_everyone_waits_for_check_in_to_open() {
		$event_id             = $this->create_event( '+3 days' );
		list( , $comment_id ) = $this->rsvp( $event_id );

		$this->assertSame( 400, $this->check_in_everyone( $event_id )->get_status() );
		$this->assertFalse( is_checked_in( $comment_id ) );
	}

	/**
	 * On a series, "Check in everyone" only touches the date in the request.
	 */
	public function test_check_in_everyone_is_per_date() {
		list( $event_id, $past, $past_rsvp, , $future_rsvp ) = $this->create_series();

		$this->assertSame( 400, $this->check_in_everyone( $event_id )->get_status() );
		$this->assertFalse( is_checked_in( $past_rsvp ) );

		$this->assertSame( 200, $this->check_in_everyone( $event_id, $past->recurrence_id )->get_status() );
		$this->assertTrue( is_checked_in( $past_rsvp ) );
		$this->assertFalse( is_checked_in( $future_rsvp ) );

		// The record of which dates took attendance is synced once, for that date.
		$this->assertTrue( event_has_check_ins( $event_id, $past->recurrence_id ) );
		$this->assertFalse( event_has_check_ins( $event_id ) );
	}

	/**
	 * Before check-in opens, the list can be read but nothing can change.
	 */
	public function test_future_event_is_not_open() {
		$event_id             = $this->create_event( '+3 days' );
		list( , $comment_id ) = $this->rsvp( $event_id );
		$walk_in_login        = get_userdata( self::factory()->user->create() )->user_login;

		$list = rest_do_request( new WP_REST_Request( 'GET', "/wporg-groups/v1/event/{$event_id}/check-in" ) );
		$this->assertSame( 200, $list->get_status() );
		$this->assertFalse( $list->get_data()['isOpen'] );

		$this->assertSame( 400, $this->toggle( $event_id, $comment_id, true )->get_status() );
		$this->assertSame( 400, $this->walk_in( $event_id, $walk_in_login )->get_status() );
		$this->assertFalse( is_checked_in( $comment_id ) );
	}

	/**
	 * Check-in opens an hour before the start, for organizers at the door.
	 */
	public function test_opens_an_hour_before_the_start() {
		$event_id             = $this->create_event( '+30 minutes' );
		list( , $comment_id ) = $this->rsvp( $event_id );

		$this->assertSame( 200, $this->toggle( $event_id, $comment_id, true )->get_status() );
	}

	/**
	 * With RSVP switched off, check-in refuses the event outright: no list,
	 * and no walk-in RSVP saved behind the setting's back.
	 */
	public function test_rsvp_disabled_event_is_refused() {
		$event_id             = $this->create_event();
		list( , $comment_id ) = $this->rsvp( $event_id );
		$walk_in_id           = self::factory()->user->create();

		// `pre_option_*`, like the RSVP route's test: the groups tweaks
		// short-circuit the stored settings, so the mode is injected there.
		$disable_rsvp = static function ( $value ) {
			$value              = is_array( $value ) ? $value : array();
			$value['rsvp_mode'] = 'disabled';

			return $value;
		};
		add_filter( 'pre_option_gatherpress_settings', $disable_rsvp, 20 );

		try {
			$list    = rest_do_request( new WP_REST_Request( 'GET', "/wporg-groups/v1/event/{$event_id}/check-in" ) );
			$toggle  = $this->toggle( $event_id, $comment_id, true );
			$walk_in = $this->walk_in( $event_id, get_userdata( $walk_in_id )->user_login );
		} finally {
			remove_filter( 'pre_option_gatherpress_settings', $disable_rsvp, 20 );
		}

		foreach ( array( $list, $toggle, $walk_in ) as $response ) {
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'wporg_groups_rsvp_unavailable', $response->get_data()['code'] );
		}
		$this->assertFalse( is_checked_in( $comment_id ) );
		$this->assertSame( 'no_status', ( new Rsvp( $event_id ) )->get( $walk_in_id )['status'] ?? 'no_status' );
	}

	/**
	 * A walk-in found by username gets an RSVP and is checked in, without
	 * being made a member of the group.
	 */
	public function test_walk_in_by_username() {
		$event_id = $this->create_event();
		$user_id  = self::factory()->user->create( array( 'display_name' => 'Walk In' ) );
		remove_user_from_blog( $user_id, get_current_blog_id() );

		$response = $this->walk_in( $event_id, get_userdata( $user_id )->user_login );

		$this->assertSame( 200, $response->get_status() );

		$record = ( new Rsvp( $event_id ) )->get( $user_id );
		$this->assertSame( 'attending', $record['status'] );
		$this->assertTrue( is_checked_in( (int) $record['comment_id'] ) );
		$this->assertSame( (int) $record['comment_id'], $response->get_data()['added'] );
		$this->assertSame( 'Walk In is checked in.', $response->get_data()['message'] );
		$this->assertFalse( is_user_member_of_blog( $user_id, get_current_blog_id() ) );
	}

	/**
	 * Not by email: the list shows the username, so an email lookup would
	 * reveal which account is behind an address.
	 */
	public function test_walk_in_by_email_is_refused() {
		$event_id = $this->create_event();
		$user_id  = self::factory()->user->create( array( 'user_email' => 'walkin@example.org' ) );

		$response = $this->walk_in( $event_id, 'walkin@example.org' );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'wporg_groups_walk_in_not_found', $response->get_data()['code'] );
		$this->assertNull( ( new Rsvp( $event_id ) )->get( $user_id )['comment_id'] ?? null );
	}

	/**
	 * Only exact matches: the field is not a way to search accounts.
	 */
	public function test_walk_in_needs_an_exact_match() {
		$event_id = $this->create_event();
		self::factory()->user->create( array( 'user_login' => 'walkinperson' ) );

		$response = $this->walk_in( $event_id, 'walkin' );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'wporg_groups_walk_in_not_found', $response->get_data()['code'] );
	}

	/**
	 * Someone already attending keeps their RSVP and is just checked in.
	 */
	public function test_walk_in_who_already_rsvpd() {
		$event_id                     = $this->create_event();
		list( $user_id, $comment_id ) = $this->rsvp( $event_id );

		$response = $this->walk_in( $event_id, get_userdata( $user_id )->user_login );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $comment_id, $response->get_data()['added'] );
		$this->assertTrue( is_checked_in( $comment_id ) );
		$this->assertCount( 1, $response->get_data()['attendees'] );
	}

	/**
	 * Someone who said they weren't coming but turned up is switched to
	 * attending.
	 */
	public function test_walk_in_who_declined() {
		$event_id         = $this->create_event();
		list( $user_id, ) = $this->rsvp( $event_id, 'not_attending' );

		$this->walk_in( $event_id, get_userdata( $user_id )->user_login );

		$record = ( new Rsvp( $event_id ) )->get( $user_id );
		$this->assertSame( 'attending', $record['status'] );
		$this->assertTrue( is_checked_in( (int) $record['comment_id'] ) );
	}

	/**
	 * GatherPress refuses an RSVP from someone whose earlier one is in the
	 * trash, unless an organizer makes it. Checking in a walk-in is that.
	 */
	public function test_walk_in_whose_rsvp_was_trashed() {
		$event_id                     = $this->create_event();
		list( $user_id, $comment_id ) = $this->rsvp( $event_id );
		wp_trash_comment( $comment_id );

		$response = $this->walk_in( $event_id, get_userdata( $user_id )->user_login );

		$this->assertSame( 200, $response->get_status() );

		$record = ( new Rsvp( $event_id ) )->get( $user_id );
		$this->assertSame( 'attending', $record['status'] );
		$this->assertTrue( is_checked_in( (int) $record['comment_id'] ) );
	}

	/**
	 * A full event puts the walk-in on the waiting list, and they are still
	 * checked in: check-in, not status, records that they came.
	 */
	public function test_walk_in_at_capacity_is_still_checked_in() {
		$event_id = $this->create_event();
		update_post_meta( $event_id, 'gatherpress_capacity', 1 );
		$this->rsvp( $event_id );

		$user_id  = self::factory()->user->create();
		$response = $this->walk_in( $event_id, get_userdata( $user_id )->user_login );

		$record = ( new Rsvp( $event_id ) )->get( $user_id );
		$this->assertSame( 'waiting_list', $record['status'] );
		$this->assertTrue( is_checked_in( (int) $record['comment_id'] ) );
		$this->assertSame( 1, $response->get_data()['checkedInCount'] );
	}

	/**
	 * Walk-ins get no RSVP confirmation email: it would arrive after the
	 * event, for an RSVP they didn't make.
	 */
	public function test_walk_in_sends_no_confirmation() {
		$sent = array();
		$trap = static function ( $short_circuit, $atts ) use ( &$sent ) {
			$sent[] = $atts;
			return true;
		};

		add_filter( 'pre_wp_mail', $trap, 10, 2 );
		add_action( 'set_object_terms', 'WordCamp\Groups\Frontend\RSVP_Confirmation\send_confirmation', 10, 6 );

		$event_id = $this->create_event();
		$this->walk_in( $event_id, get_userdata( self::factory()->user->create() )->user_login );

		remove_filter( 'pre_wp_mail', $trap, 10 );
		remove_action( 'set_object_terms', 'WordCamp\Groups\Frontend\RSVP_Confirmation\send_confirmation', 10 );

		$this->assertSame( array(), $sent );
	}

	/**
	 * On an event with check-ins, "Events I attended" follows them: a no-show
	 * drops out, and a checked-in walk-in on the waiting list counts.
	 */
	public function test_attended_follows_check_ins() {
		$event_id = $this->create_event();

		// Without a limit GatherPress promotes the waiting list straight away.
		update_post_meta( $event_id, 'gatherpress_capacity', 2 );

		list( $came_id, $came_comment )           = $this->rsvp( $event_id );
		list( $no_show_id, )                      = $this->rsvp( $event_id );
		list( $waitlisted_id, $waitlist_comment ) = $this->rsvp( $event_id, 'waiting_list' );

		$this->assertSame( 'waiting_list', ( new Rsvp( $event_id ) )->get( $waitlisted_id )['status'] );

		$this->toggle( $event_id, $came_comment, true );
		$this->toggle( $event_id, $waitlist_comment, true );

		$this->assertSame( array( $event_id ), array_column( get_past_events( $came_id ), 'event_id' ) );
		$this->assertSame( array( $event_id ), array_column( get_past_events( $waitlisted_id ), 'event_id' ) );
		$this->assertSame( array(), get_past_events( $no_show_id ) );
	}

	/**
	 * On an event nobody was checked in on, an attending RSVP still counts,
	 * and a waiting-list one still doesn't.
	 */
	public function test_attended_falls_back_to_rsvps() {
		$event_id = $this->create_event();
		update_post_meta( $event_id, 'gatherpress_capacity', 1 );

		list( $attendee_id, )   = $this->rsvp( $event_id );
		list( $waitlisted_id, ) = $this->rsvp( $event_id, 'waiting_list' );

		$this->assertSame( array( $event_id ), array_column( get_past_events( $attendee_id ), 'event_id' ) );
		$this->assertSame( array(), get_past_events( $waitlisted_id ) );
	}

	/**
	 * The export says yes or no per RSVP on an event with check-ins, and
	 * leaves it unknown on one without.
	 */
	public function test_export_reports_check_ins() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$checked_event          = $this->create_event( '-2 days' );
		list( , $came_comment ) = $this->rsvp( $checked_event );
		$this->rsvp( $checked_event );
		$unchecked_event = $this->create_event( '-1 day' );
		$this->rsvp( $unchecked_event );

		$this->toggle( $checked_event, $came_comment, true );

		$events = array_column( collect_export_data()['events'], null, 'id' );

		$this->assertSame( 1, $events[ $checked_event ]['counts']['checked_in'] );
		$this->assertEqualsCanonicalizing( array( true, false ), array_column( $events[ $checked_event ]['rsvps'], 'checked_in' ) );

		$this->assertNull( $events[ $unchecked_event ]['counts']['checked_in'] );
		$this->assertSame( array( null ), array_column( $events[ $unchecked_event ]['rsvps'], 'checked_in' ) );
	}

	/**
	 * The count can answer with the compact response too.
	 */
	public function test_compact_walk_in_count() {
		$event_id             = $this->create_event();
		list( , $comment_id ) = $this->rsvp( $event_id );

		$request = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/walk-in-count" );
		$request->set_body_params(
			array(
				'count'   => 2,
				'compact' => true,
			)
		);
		$data = rest_do_request( $request )->get_data();

		$this->assertArrayNotHasKey( 'attendees', $data );
		$this->assertSame( array( $comment_id ), $data['attending'] );
		$this->assertSame( 2, $data['walkInsWithoutAccount'] );
	}

	/**
	 * Walk-ins without an account are kept as a number on the event, which
	 * the list reports alongside the RSVPs (#2138).
	 */
	public function test_walk_in_count_is_recorded() {
		$event_id = $this->create_event();
		$this->rsvp( $event_id );

		$response = $this->walk_in_count( $event_id, 3 );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 3, get_walk_in_count( $event_id ) );
		$this->assertSame( 3, $response->get_data()['walkInsWithoutAccount'] );
		$this->assertSame( 0, $response->get_data()['checkedInCount'] );

		$list = rest_do_request( new WP_REST_Request( 'GET', "/wporg-groups/v1/event/{$event_id}/check-in" ) );
		$this->assertSame( 3, $list->get_data()['walkInsWithoutAccount'] );
	}

	/**
	 * The request sets the total, so repeating it doesn't add more people,
	 * and setting zero clears it.
	 */
	public function test_walk_in_count_sets_the_total() {
		$event_id = $this->create_event();

		$this->walk_in_count( $event_id, 2 );
		$this->walk_in_count( $event_id, 2 );
		$this->assertSame( 2, get_walk_in_count( $event_id ) );

		$this->walk_in_count( $event_id, 0 );
		$this->assertSame( 0, get_walk_in_count( $event_id ) );
		$this->assertSame( '', get_post_meta( $event_id, 'wporg_groups_walk_ins_without_account', true ) );
	}

	/**
	 * Negative, oversized and non-numeric counts are refused.
	 */
	public function test_walk_in_count_rejects_bad_values() {
		$event_id = $this->create_event();
		$this->walk_in_count( $event_id, 4 );

		foreach ( array( -1, 10000, 'lots' ) as $bad ) {
			$this->assertSame( 400, $this->walk_in_count( $event_id, $bad )->get_status(), "Accepted {$bad}." );
		}

		$this->assertSame( 4, get_walk_in_count( $event_id ) );
	}

	/**
	 * A count alone doesn't switch the event to check-in: nobody's RSVP was
	 * marked, so "Events I attended" keeps following RSVPs.
	 */
	public function test_walk_in_count_leaves_attended_alone() {
		$event_id             = $this->create_event();
		list( $attendee_id, ) = $this->rsvp( $event_id );

		$this->walk_in_count( $event_id, 5 );

		$this->assertFalse( event_has_check_ins( $event_id ) );
		$this->assertSame( array( $event_id ), array_column( get_past_events( $attendee_id ), 'event_id' ) );
	}

	/**
	 * Same open gate as the rest of check-in.
	 */
	public function test_walk_in_count_waits_for_check_in_to_open() {
		$event_id = $this->create_event( '+3 days' );

		$this->assertSame( 400, $this->walk_in_count( $event_id, 1 )->get_status() );
		$this->assertSame( 0, get_walk_in_count( $event_id ) );
	}

	/**
	 * Each date of a series has its own count, and a series request needs
	 * a date.
	 */
	public function test_walk_in_count_is_per_date() {
		list( $event_id, $past, , $future ) = $this->create_series();

		$this->assertSame( 400, $this->walk_in_count( $event_id, 2 )->get_status() );
		$this->assertSame( 200, $this->walk_in_count( $event_id, 2, $past->recurrence_id )->get_status() );

		$this->assertSame( 2, get_walk_in_count( $event_id, $past->recurrence_id ) );
		$this->assertSame( 0, get_walk_in_count( $event_id, $future->recurrence_id ) );
		$this->assertSame( 0, get_walk_in_count( $event_id ) );

		// The future date isn't open yet.
		$this->assertSame( 400, $this->walk_in_count( $event_id, 1, $future->recurrence_id )->get_status() );
	}

	/**
	 * The export reports the count per event, alongside the check-ins,
	 * without changing the per-person check-in columns.
	 */
	public function test_export_reports_walk_ins_without_account() {
		$counted_event = $this->create_event( '-2 days' );
		$this->rsvp( $counted_event );
		$this->walk_in_count( $counted_event, 3 );
		$plain_event = $this->create_event( '-1 day' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$events = array_column( collect_export_data()['events'], null, 'id' );

		$this->assertSame( 3, $events[ $counted_event ]['counts']['walk_ins'] );
		$this->assertNull( $events[ $counted_event ]['counts']['checked_in'] );
		$this->assertSame( 0, $events[ $plain_event ]['counts']['walk_ins'] );
	}

	/**
	 * On a series the count lands on its own date's row, and the series
	 * total is the sum of its dates.
	 */
	public function test_export_reports_walk_ins_per_date() {
		list( $event_id, $past ) = $this->create_series();
		$this->walk_in_count( $event_id, 2, $past->recurrence_id );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$event       = array_column( collect_export_data()['events'], null, 'id' )[ $event_id ];
		$occurrences = array_column( $event['occurrences'], null, 'recurrence_id' );

		$this->assertSame( 2, $occurrences[ $past->recurrence_id ]['counts']['walk_ins'] );
		$this->assertSame( 2, array_sum( array_column( array_column( $event['occurrences'], 'counts' ), 'walk_ins' ) ) );
		$this->assertSame( 2, $event['counts']['walk_ins'] );
	}
}
