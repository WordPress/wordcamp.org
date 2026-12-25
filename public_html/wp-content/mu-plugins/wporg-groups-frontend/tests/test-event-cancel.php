<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Event\Email;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Mailer;
use GatherPress\Core\Rsvp\Rsvp;
use WP_REST_Request;
use WP_REST_Response;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * Coverage for canceling and restoring an event from the front end (#2471).
 *
 * Route authorization across every role is in Test_Groups_REST_Authorization;
 * this covers what the route does once allowed, and the organizer link.
 *
 * @group groups
 */
class Test_Groups_Event_Cancel extends Groups_TestCase {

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

		_set_cron_array( array() );
	}

	/**
	 * Create an event owned by the author.
	 *
	 * @param string $starts      `strtotime()` offset for the start; it runs two hours.
	 * @param string $post_status Post status.
	 */
	private function create_event( string $starts = '+7 days', string $post_status = 'publish' ): int {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => $post_status,
				'post_author' => $this->author_id,
				'post_title'  => 'Monthly meetup',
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
	 * @param int    $event_id Event post ID.
	 * @param string $status   RSVP status.
	 * @return int User ID.
	 */
	private function rsvp( int $event_id, string $status = 'attending' ): int {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		( new Rsvp( $event_id ) )->save( $user_id, $status );

		return $user_id;
	}

	/**
	 * Dispatch a status change.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $status   `canceled` or `scheduled`.
	 * @param string $message  Optional note to attendees.
	 */
	private function set_status( int $event_id, string $status, string $message = '' ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/status" );
		$params  = array( 'status' => $status );

		if ( '' !== $message ) {
			$params['message'] = $message;
		}

		$request->set_body_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * The event email jobs queued on cron.
	 *
	 * @return array[] Each job's payload.
	 */
	private function queued_event_emails(): array {
		$payloads = array();

		foreach ( _get_cron_array() as $hooks ) {
			foreach ( $hooks[ Mailer::JOB_HOOK ] ?? array() as $job ) {
				if ( Email::EVENT_TYPE === ( $job['args'][0] ?? '' ) ) {
					$payloads[] = $job['args'][1];
				}
			}
		}

		return $payloads;
	}

	/**
	 * Canceling sets GatherPress's own status, and queues one email to the
	 * attendees and the waiting list, with the organizer's note.
	 */
	public function test_cancel_sets_the_status_and_emails_attendees() {
		$event_id = $this->create_event();
		$this->rsvp( $event_id );
		$this->rsvp( $event_id, 'waiting_list' );
		$this->rsvp( $event_id, 'not_attending' );

		$response = $this->set_status( $event_id, 'canceled', 'The venue flooded. See you next month!' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 2, $response->get_data()['emailed'] );
		$this->assertTrue( ( new Event_Status( $event_id ) )->is_canceled() );

		$emails = $this->queued_event_emails();
		$this->assertCount( 1, $emails );
		$this->assertSame( 'Canceled: Monthly meetup', $emails[0]['subject'] );
		$this->assertTrue( $emails[0]['send']['attending'] );
		$this->assertTrue( $emails[0]['send']['waiting_list'] );
		$this->assertEmpty( $emails[0]['send']['not_attending'] ?? false );
		$this->assertEmpty( $emails[0]['send']['all'] ?? false );
		$this->assertStringContainsString( 'The venue flooded. See you next month!', $emails[0]['message'] );
		$this->assertStringContainsString( home_url( '/' ), $emails[0]['message'] );
	}

	/**
	 * The queued email reaches the attendee and the waiting list, and not
	 * someone who already said they aren't coming.
	 */
	public function test_cancel_email_reaches_attending_and_waiting_list_only() {
		$event_id      = $this->create_event();
		$attending     = $this->rsvp( $event_id );
		$waiting       = $this->rsvp( $event_id, 'waiting_list' );
		$not_attending = $this->rsvp( $event_id, 'not_attending' );

		$this->set_status( $event_id, 'canceled' );

		$sent = array();
		$grab = static function ( $short_circuit, $atts ) use ( &$sent ) {
			$sent[] = $atts['to'];

			return true;
		};

		add_filter( 'pre_wp_mail', $grab, 10, 2 );
		Mailer::get_instance()->process_job( Email::EVENT_TYPE, $this->queued_event_emails()[0] );
		remove_filter( 'pre_wp_mail', $grab, 10 );

		$this->assertContains( get_userdata( $attending )->user_email, $sent );
		$this->assertContains( get_userdata( $waiting )->user_email, $sent );
		$this->assertNotContains( get_userdata( $not_attending )->user_email, $sent );
	}

	/**
	 * With nobody to tell, canceling queues no email.
	 */
	public function test_cancel_without_rsvps_sends_nothing() {
		$event_id = $this->create_event();

		$response = $this->set_status( $event_id, 'canceled' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $response->get_data()['emailed'] );
		$this->assertSame( array(), $this->queued_event_emails() );
	}

	/**
	 * Once canceled, the event takes no new RSVPs.
	 */
	public function test_canceled_event_refuses_rsvps() {
		$event_id = $this->create_event();
		$this->set_status( $event_id, 'canceled' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$request = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/rsvp" );
		$request->set_body_params( array( 'status' => 'attending' ) );

		$this->assertSame( 400, rest_do_request( $request )->get_status() );
	}

	/**
	 * Restoring puts the event back on, without emailing anyone.
	 */
	public function test_restore_reschedules_without_email() {
		$event_id = $this->create_event();
		$this->rsvp( $event_id );
		$this->set_status( $event_id, 'canceled' );
		_set_cron_array( array() );

		$response = $this->set_status( $event_id, 'scheduled' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( ( new Event_Status( $event_id ) )->is_canceled() );
		$this->assertSame( array(), $this->queued_event_emails() );
	}

	/**
	 * Asking for the state the event is already in is refused, so a double
	 * submit doesn't email everyone twice.
	 */
	public function test_cancel_twice_is_refused() {
		$event_id = $this->create_event();
		$this->rsvp( $event_id );
		$this->set_status( $event_id, 'canceled' );

		$this->assertSame( 409, $this->set_status( $event_id, 'canceled' )->get_status() );
		$this->assertCount( 1, $this->queued_event_emails() );
	}

	/**
	 * An event that has started, or isn't published, can't be canceled here.
	 */
	public function test_only_upcoming_published_events() {
		$started = $this->create_event( '-30 minutes' );
		$draft   = $this->create_event( '+7 days', 'draft' );

		$this->assertSame( 400, $this->set_status( $started, 'canceled' )->get_status() );
		$this->assertSame( 400, $this->set_status( $draft, 'canceled' )->get_status() );
		$this->assertFalse( ( new Event_Status( $started ) )->is_canceled() );
	}

	/**
	 * A date of a recurring series is left to the series editor for now.
	 */
	public function test_recurring_series_is_refused() {
		$event_id  = $this->create_event();
		$recurring = static fn( $is_recurring, $id ) => $id === $event_id ? true : $is_recurring;
		add_filter( 'wporg_groups_frontend_is_recurring_event', $recurring, 20, 2 );

		$response = $this->set_status( $event_id, 'canceled' );

		remove_filter( 'wporg_groups_frontend_is_recurring_event', $recurring, 20 );
		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * The organizer tools offer "Cancel this event" on an upcoming event,
	 * "Restore this event" once it's canceled, and neither once it started.
	 */
	public function test_organizer_link() {
		$upcoming = $this->create_event();
		$started  = $this->create_event( '-30 minutes' );

		$render = function ( int $event_id ): string {
			$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
			wp_set_current_user( $this->author_id );

			return do_blocks( '<!-- wp:wporg/event-manage /-->' );
		};

		$this->assertStringContainsString( 'data-wporg-groups-modal="cancel"', $render( $upcoming ) );

		( new Event_Status( $upcoming ) )->set( 'canceled' );
		$output = $render( $upcoming );
		$this->assertStringContainsString( 'data-wporg-groups-modal="restore"', $output );
		$this->assertStringNotContainsString( 'data-wporg-groups-modal="cancel"', $output );

		$output = $render( $started );
		$this->assertStringNotContainsString( 'data-wporg-groups-modal="cancel"', $output );
		$this->assertStringNotContainsString( 'data-wporg-groups-modal="restore"', $output );
	}
}
