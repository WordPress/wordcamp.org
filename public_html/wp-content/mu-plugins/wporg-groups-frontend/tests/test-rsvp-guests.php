<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Rsvp\Rsvp;
use WP_REST_Request;

use function WordCamp\Groups\Frontend\REST\create_event;
use function WordCamp\Groups\Frontend\REST\get_event_form_data;
use function WordCamp\Groups\Frontend\REST\save_rsvp;
use function WordCamp\Groups\Frontend\REST\update_event;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * Guests on an RSVP (#2394): the event form's guest limit, and the guest
 * count stored on each RSVP.
 *
 * @group groups
 */
class Test_Groups_RSVP_Guests extends Groups_TestCase {

	/**
	 * An organizer, who may create and publish events on this group.
	 *
	 * @var int
	 */
	private $editor_id;

	/**
	 * Creates the organizer each test acts as.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $this->editor_id );
	}

	/**
	 * A minimal valid set of event params, for tests to override from.
	 */
	private function base_event_params(): array {
		return array(
			'title'      => 'Test Event',
			'date'       => current_datetime()->modify( '+1 week' )->format( 'Y-m-d' ),
			'time_start' => '18:00',
			'time_end'   => '20:00',
		);
	}

	/**
	 * Builds an event request run through the route's own schema.
	 */
	private function event_request( array $params, string $route = '/wporg-groups/v1/event' ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params( $params );
		$request->set_attributes( array( 'args' => \WordCamp\Groups\Frontend\REST\event_args_schema() ) );
		$request->sanitize_params();

		return $request;
	}

	/**
	 * Create a published event with the given params.
	 */
	private function create( array $params = array() ): int {
		$response = create_event( $this->event_request( $this->base_event_params() + $params ) );

		return (int) $response->get_data()['id'];
	}

	/**
	 * Build a POST /event/{id}/rsvp request.
	 */
	private function rsvp_request( int $event_id, string $status, int $guests = 0 ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$event_id}/rsvp" );
		$request->set_param( 'id', $event_id );
		$request->set_param( 'status', $status );
		$request->set_param( 'guests', $guests );

		return $request;
	}

	/**
	 * The stored guest limit, as GatherPress reads it.
	 */
	private function guest_limit( int $event_id ): int {
		return (int) get_post_meta( $event_id, 'gatherpress_guest_limit', true );
	}

	/**
	 * The event form stores the guest limit, leaves it alone when absent, and
	 * returns it on edit.
	 */
	public function test_event_form_saves_and_loads_the_guest_limit() {
		$event_id = $this->create( array( 'guest_limit' => 3 ) );

		$this->assertSame( 3, $this->guest_limit( $event_id ) );

		update_event(
			$this->event_request(
				array(
					'id'         => $event_id,
					'title'      => 'Test Event',
					'date'       => current_datetime()->modify( '+1 week' )->format( 'Y-m-d' ),
					'time_start' => '18:00',
					'time_end'   => '20:00',
				),
				"/wporg-groups/v1/event/{$event_id}"
			)
		);

		$this->assertSame( 3, $this->guest_limit( $event_id ), 'An absent field must not clear the limit.' );

		$request = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$request->set_param( 'event_id', $event_id );
		$fields = get_event_form_data( $request )->get_data()['fields'];

		$this->assertSame( 3, $fields['guest_limit'] );

		// A new event allows no guests by default.
		$new_request = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$this->assertSame( 0, get_event_form_data( $new_request )->get_data()['fields']['guest_limit'] );
	}

	/**
	 * Guests are stored on the RSVP, capped at the event's guest limit, and
	 * counted toward the attending count.
	 */
	public function test_guests_are_saved_capped_and_counted() {
		$event_id = $this->create( array( 'guest_limit' => 2 ) );
		$user_id  = self::factory()->user->create();
		wp_set_current_user( $user_id );

		$response = save_rsvp( $this->rsvp_request( $event_id, 'attending', 5 ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 2, $response->get_data()['guests'] );

		$rsvp = new Rsvp( $event_id );
		$this->assertSame( 2, $rsvp->get( $user_id )['guests'] );
		$this->assertSame( 3, $rsvp->responses()['attending']['count'] );
	}

	/**
	 * Guests count toward the event's capacity, putting a later RSVP on the
	 * waiting list.
	 */
	public function test_guests_count_toward_capacity() {
		$event_id = $this->create(
			array(
				'capacity'    => 3,
				'guest_limit' => 2,
			)
		);
		$first    = self::factory()->user->create();
		$second   = self::factory()->user->create();

		wp_set_current_user( $first );
		save_rsvp( $this->rsvp_request( $event_id, 'attending', 2 ) );

		wp_set_current_user( $second );
		save_rsvp( $this->rsvp_request( $event_id, 'attending', 0 ) );

		$rsvp = new Rsvp( $event_id );
		$this->assertSame( 'attending', $rsvp->get( $first )['status'] );
		$this->assertSame( 'waiting_list', $rsvp->get( $second )['status'] );
	}

	/**
	 * Cancelling an RSVP drops the guest count.
	 */
	public function test_not_attending_stores_no_guests() {
		$event_id = $this->create( array( 'guest_limit' => 2 ) );
		$user_id  = self::factory()->user->create();
		wp_set_current_user( $user_id );

		save_rsvp( $this->rsvp_request( $event_id, 'attending', 1 ) );
		$response = save_rsvp( $this->rsvp_request( $event_id, 'not_attending', 2 ) );

		$this->assertSame( 0, $response->get_data()['guests'] );
		$this->assertSame( 0, ( new Rsvp( $event_id ) )->get( $user_id )['guests'] );
	}
}
