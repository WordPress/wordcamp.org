<?php
/**
 * Cancel an event from the front end (#2471).
 *
 * Organizers could only cancel in wp-admin, by setting GatherPress's event
 * status there, and nobody who had RSVPed was told unless the organizer
 * also messaged them. This adds:
 *
 *   POST /wporg-groups/v1/event/{id}/status
 *
 * with `status` set to `canceled`, or `scheduled` to restore the event, and
 * an optional `message` for attendees. Cancelling sets GatherPress's own
 * status, so the RSVP block, the RSVP routes, calendar feeds, reminders and
 * the attendance counts all treat the event as canceled, exactly as when
 * it's done in wp-admin. It then emails everyone attending or on the
 * waiting list, through the same GatherPress email as "Message attendees".
 *
 * Only an upcoming one-off event can be canceled or restored here: once it
 * has started there's nothing left to cancel. A date of a recurring series
 * isn't covered yet; those are cancelled per date in the series editor until
 * recurring events move into GatherPress (#2480).
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Event_Cancel;

use GatherPress\Core\Event\Email;
use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp\Rsvp;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function WordCamp\Groups\Frontend\Capabilities\current_user_can_manage_events;
use function WordCamp\Groups\Frontend\REST\current_user_can_edit_event;

use const WordCamp\Groups\Frontend\REST\NAMESPACE_V1;

defined( 'WPINC' ) || die();

const STATUS_CANCELED  = 'canceled';
const STATUS_SCHEDULED = 'scheduled';

/**
 * Hook the REST route.
 */
function bootstrap(): void {
	add_action( 'rest_api_init', __NAMESPACE__ . '\register_routes' );
}

/**
 * Register the route.
 */
function register_routes(): void {
	register_rest_route(
		NAMESPACE_V1,
		'/event/(?P<id>\d+)/status',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\update_status',
			'permission_callback' => __NAMESPACE__ . '\permissions_check',
			'args'                => array(
				'id'      => array(
					'type'              => 'integer',
					'required'          => true,
					'sanitize_callback' => 'absint',
				),
				'status'  => array(
					'type'     => 'string',
					'required' => true,
					'enum'     => array( STATUS_CANCELED, STATUS_SCHEDULED ),
				),
				'message' => array(
					'type'              => 'string',
					'required'          => false,
					'default'           => '',
					'sanitize_callback' => 'WordCamp\Groups\Frontend\Event_Email\sanitize_message',
				),
			),
		)
	);
}

/**
 * The same gate as the other per-event organizer tools: an Event Organizer
 * can cancel their own events, an Organizer anyone's.
 *
 * @param WP_REST_Request $request REST request.
 */
function permissions_check( WP_REST_Request $request ): bool {
	return current_user_can_manage_events()
		&& current_user_can_edit_event( (int) $request->get_param( 'id' ) );
}

/**
 * Whether an event can be canceled or restored from the front end: a
 * published one-off event that hasn't started yet.
 *
 * @param int $event_id Event post ID.
 */
function can_change_status( int $event_id ): bool {
	if ( Event::POST_TYPE !== get_post_type( $event_id ) || 'publish' !== get_post_status( $event_id ) ) {
		return false;
	}

	// The recurring events integration answers this for a series.
	if ( apply_filters( 'wporg_groups_frontend_is_recurring_event', false, $event_id ) ) {
		return false;
	}

	return ! ( new Event( $event_id ) )->has_event_started();
}

/**
 * POST /event/{id}/status
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function update_status( WP_REST_Request $request ) {
	$event_id = (int) $request->get_param( 'id' );
	$cancel   = STATUS_CANCELED === $request->get_param( 'status' );

	if ( ! can_change_status( $event_id ) ) {
		return new WP_Error(
			'wporg_groups_event_status_locked',
			__( 'Only an upcoming event can be canceled or restored here.', 'wordcamporg' ),
			array( 'status' => 400 )
		);
	}

	$event_status = new Event_Status( $event_id );

	if ( $cancel === $event_status->is_canceled() ) {
		return new WP_Error(
			'wporg_groups_event_status_unchanged',
			$cancel
				? __( 'This event is already canceled.', 'wordcamporg' )
				: __( 'This event isn’t canceled.', 'wordcamporg' ),
			array( 'status' => 409 )
		);
	}

	if ( ! $event_status->set( $cancel ? STATUS_CANCELED : STATUS_SCHEDULED ) ) {
		return new WP_Error(
			'wporg_groups_event_status_failed',
			__( 'The event could not be updated. Please try again.', 'wordcamporg' ),
			array( 'status' => 500 )
		);
	}

	$emailed = $cancel ? email_attendees( $event_id, (string) $request->get_param( 'message' ) ) : 0;

	return new WP_REST_Response(
		array(
			'success'  => true,
			'canceled' => $cancel,
			'emailed'  => $emailed,
		)
	);
}

/**
 * Email everyone attending or on the waiting list that the event is canceled.
 *
 * Goes to every RSVP, whatever their group email setting, since it's about
 * plans they made, the same as GatherPress's "Message attendees".
 *
 * @param int    $event_id Event post ID.
 * @param string $message  The organizer's note, or `''`.
 * @return int How many RSVPs the email was queued for.
 */
function email_attendees( int $event_id, string $message ): int {
	$responses = ( new Rsvp( $event_id ) )->responses();
	$count     = count( $responses['attending']['records'] ?? array() )
		+ count( $responses['waiting_list']['records'] ?? array() );

	if ( ! $count ) {
		return 0;
	}

	$queued = Email::get_instance()->send_emails(
		$event_id,
		array(
			'attending'    => true,
			'waiting_list' => true,
		),
		get_email_message( $message ),
		sprintf(
			/* translators: %s: Event title. */
			__( 'Canceled: %s', 'wordcamporg' ),
			wp_strip_all_tags( get_the_title( $event_id ) )
		)
	);

	return $queued ? $count : 0;
}

/**
 * The body of the cancellation email: the organizer's note, if any, then a
 * pointer to the group's other events.
 *
 * @param string $message The organizer's note, or `''`.
 */
function get_email_message( string $message ): string {
	$lines = array( __( 'This event has been canceled.', 'wordcamporg' ) );

	if ( '' !== $message ) {
		$lines[] = $message;
	}

	$lines[] = sprintf(
		/* translators: %s: URL of the group's home page. */
		__( 'See the group’s upcoming events: %s', 'wordcamporg' ),
		home_url( '/' )
	);

	return implode( "\n\n", $lines );
}
