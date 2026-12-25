<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Rsvp\Rsvp;
use GatherPress\Core\Venue\Venue;
use WP_REST_Request;

use function WordCamp\Groups\Frontend\REST\save_rsvp;
use function WordCamp\Groups\Frontend\REST\sync_event_venue;
use function WordCamp\Groups\Frontend\RSVP_Questions\check_answers;
use function WordCamp\Groups\Frontend\RSVP_Questions\get_questions;
use function WordCamp\Groups\Frontend\RSVP_Questions\get_rsvp_questions;
use function WordCamp\Groups\Frontend\RSVP_Questions\get_user_answers;

use const WordCamp\Groups\Frontend\RSVP_Questions\ATTENDANCE_MODE_ID;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * Choosing "In person" or "Online" when RSVPing to a hybrid event (#2702).
 *
 * @group groups
 */
class Test_Groups_RSVP_Attendance_Mode extends Groups_TestCase {

	/**
	 * Create an upcoming event.
	 */
	private function create_event( bool $has_venue, bool $is_online ): int {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => Event::POST_TYPE,
				'post_status' => 'publish',
			)
		);

		( new Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+30 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+30 days +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		$venue_id = $has_venue ? self::factory()->post->create(
			array(
				'post_type'   => Venue::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Campus Hall ' . uniqid(),
			)
		) : 0;

		sync_event_venue( $event_id, $venue_id, $is_online, $is_online ? 'https://meet.example.test/hybrid' : '' );

		return $event_id;
	}

	/**
	 * Log in as a new member.
	 */
	private function log_in_as( string $role = 'subscriber' ): int {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * RSVP the current user through the block's route.
	 *
	 * @return \WP_Error|\WP_REST_Response
	 */
	private function rsvp( int $event_id, string $status, array $answers = array() ) {
		$request = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/rsvp" );
		$request->set_param( 'id', $event_id );
		$request->set_param( 'status', $status );
		$request->set_param( 'answers', $answers );

		return save_rsvp( $request );
	}

	/**
	 * Render the RSVP block as the current user.
	 */
	private function render( int $event_id ): string {
		global $post;

		$post = get_post( $event_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$output = (string) do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		wp_reset_postdata();

		return $output;
	}

	/**
	 * Only an event with both a venue and an online side asks.
	 */
	public function test_only_hybrid_events_ask() {
		$this->assertSame( array(), get_rsvp_questions( $this->create_event( true, false ) ) );
		$this->assertSame( array(), get_rsvp_questions( $this->create_event( false, true ) ) );

		$hybrid = $this->create_event( true, true );

		$this->assertSame( array( ATTENDANCE_MODE_ID ), wp_list_pluck( get_rsvp_questions( $hybrid ), 'id' ) );
		$this->assertSame( array(), get_questions( $hybrid ), 'The organizer cannot edit the built-in question.' );
	}

	/**
	 * The choice is stored, can be changed, and goes when the RSVP does.
	 */
	public function test_choice_can_be_changed_and_is_dropped_on_cancel() {
		$event_id = $this->create_event( true, true );
		$user_id  = $this->log_in_as();

		$this->assertNotWPError( $this->rsvp( $event_id, 'attending', array( ATTENDANCE_MODE_ID => 'in_person' ) ) );
		$this->assertSame( array( ATTENDANCE_MODE_ID => 'in_person' ), get_user_answers( $event_id, $user_id ) );

		$this->assertNotWPError( $this->rsvp( $event_id, 'attending', array( ATTENDANCE_MODE_ID => 'online' ) ) );
		$this->assertSame( array( ATTENDANCE_MODE_ID => 'online' ), get_user_answers( $event_id, $user_id ) );
		$this->assertStringContainsString( '<option value="online"  selected=\'selected\'>', $this->render( $event_id ) );

		$this->assertNotWPError( $this->rsvp( $event_id, 'not_attending' ) );
		$this->assertSame( array(), get_user_answers( $event_id, $user_id ) );
	}

	/**
	 * Attending needs one of the two answers, on every RSVP route.
	 */
	public function test_missing_or_unknown_choice_is_refused() {
		$event_id = $this->create_event( true, true );
		$this->log_in_as();

		foreach ( array( array(), array( ATTENDANCE_MODE_ID => 'by_carrier_pigeon' ) ) as $answers ) {
			$response = $this->rsvp( $event_id, 'attending', $answers );

			$this->assertWPError( $response );
			$this->assertSame( 'wporg_groups_missing_answers', $response->get_error_code() );
		}

		$this->assertWPError( check_answers( $event_id, 'attending' ) );
		$this->assertTrue( check_answers( $event_id, 'not_attending' ) );
	}

	/**
	 * Organizers see the totals, counting earlier RSVPs that have no answer; attendees don't.
	 */
	public function test_only_organizers_see_the_totals() {
		$event_id = $this->create_event( true, true );

		foreach ( array( 'in_person', 'in_person', 'online' ) as $mode ) {
			$this->log_in_as();
			$this->assertNotWPError( $this->rsvp( $event_id, 'attending', array( ATTENDANCE_MODE_ID => $mode ) ) );
		}

		( new Rsvp( $event_id ) )->save( $this->log_in_as(), 'attending' );

		$this->assertStringNotContainsString( 'wporg-event-rsvp__mode-summary', $this->render( $event_id ) );

		$this->log_in_as( 'editor' );
		$output = $this->render( $event_id );

		$this->assertStringContainsString( '<li>In person: 2</li>', $output );
		$this->assertStringContainsString( '<li>Online: 1</li>', $output );
		$this->assertStringContainsString( '<li>No answer: 1</li>', $output );
		$this->assertMatchesRegularExpression( '#<strong>Attending:</strong>\s*In person#', $output );
	}
}
