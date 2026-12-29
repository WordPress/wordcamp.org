<?php
/**
 * Event check-in: recording who actually came.
 *
 * GatherPress only knows RSVP intent (attending, waiting list, not attending),
 * so an RSVP'd no-show and someone who was there look the same, and nobody
 * can record a walk-in who never RSVP'd. This lets whoever can edit an event
 * check attendees in at the door or afterwards, and add walk-ins by their
 * WordPress.org username (#2130).
 *
 * Storage:
 *
 *   - **Check-ins** are GatherPress's own `Check_In` flag on the RSVP
 *     comment, so the wp-admin RSVPs screen and this page show and change
 *     the same thing (#2213). GatherPress drops the flag with the RSVP, and
 *     `clear_on_rsvp_left()` drops it when the RSVP changes to not
 *     attending, as the person then leaves the list and can't be unticked.
 *   - **Which dates use check-in** lives in one `wporg_groups_check_in_scopes`
 *     post meta on the event: the recurrence ids (or `''` for a plain event)
 *     with at least one check-in. Consumers deciding what "attended" means
 *     need to know whether the organizer checked anyone in at all, and this
 *     answers that without reading every attendee's meta.
 *   - **Walk-ins without an account** live in one
 *     `wporg_groups_walk_ins_without_account` post meta on the event: a
 *     count per date, keyed like the scopes above. Only a number, never a
 *     name, so nothing is kept about people who never signed up (#2138).
 *
 * A walk-in gets an ordinary RSVP, made on their behalf, which is then
 * checked in. They are not added to the group: joining, and the group email
 * that comes with it, stays their own choice.
 *
 * Namespace: `wporg-groups/v1`
 *
 *   GET  /event/{id}/check-in
 *        The attendees and waiting list, with who is checked in.
 *
 *   POST /event/{id}/check-in/{comment_id}
 *        Check one RSVP in, or undo it.
 *
 *   POST /event/{id}/check-in/all
 *        Check in everyone who RSVP'd attending, so at a big event the
 *        organizer only unticks the few who didn't come (#2468).
 *
 *   POST /event/{id}/walk-in
 *        Add someone by username and check them in.
 *
 *   POST /event/{id}/walk-in-count
 *        Set how many walk-ins without an account came.
 *
 * Every route takes an optional `recurrence_id`, resolved through the same
 * `wporg_groups_frontend_before_rsvp` filter as the RSVP route, so a series'
 * dates each have their own list. All of them return the updated list.
 *
 * The two called over and over at the door, the single check-in and the
 * walk-in count, can return `build_changes()` instead: pass `compact` to get
 * who is on the list and who is checked in, by RSVP ID, without rebuilding
 * every attendee's row.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Check_In;

defined( 'WPINC' ) || die();

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp\Flag\Check_In as Check_In_Flag;
use GatherPress\Core\Rsvp\Flag\No_Show as No_Show_Flag;
use GatherPress\Core\Rsvp\Flag\Setup as Flag_Setup;
use GatherPress\Core\Rsvp\Query;
use GatherPress\Core\Rsvp\Response\Status as Rsvp_Status;
use GatherPress\Core\Rsvp\Rsvp;
use GatherPress\Core\Rsvp\Storage;
use WP_Comment;
use WP_Comment_Query;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use const WordCamp\Groups\Frontend\REST\NAMESPACE_V1;

use function WordCamp\Groups\Frontend\Capabilities\current_user_can_manage_events;
use function WordCamp\Groups\Frontend\My_Events\get_comment_recurrence_ids;
use function WordCamp\Groups\Frontend\REST\current_user_can_edit_event;

const SCOPES_META   = 'wporg_groups_check_in_scopes';
const WALK_INS_META = 'wporg_groups_walk_ins_without_account';

/**
 * Upper bound for walk-ins without an account on one date. Far above any
 * meetup, low enough that a typo can't make the export meaningless.
 */
const MAX_WALK_INS = 9999;

/**
 * How long before the start check-in opens, in minutes. Early enough for an
 * organizer at the door as people arrive, late enough that nobody can mark a
 * future event as attended.
 */
const OPENS_BEFORE_START = 60;

/**
 * Hook the REST routes.
 */
function bootstrap(): void {
	add_action( 'rest_api_init', __NAMESPACE__ . '\register_routes' );
	add_action( 'gatherpress_rsvp_flag_added', __NAMESPACE__ . '\on_flag_changed', 10, 2 );
	add_action( 'gatherpress_rsvp_flag_removed', __NAMESPACE__ . '\on_flag_changed', 10, 2 );
	add_action( 'set_object_terms', __NAMESPACE__ . '\clear_on_rsvp_left', 10, 4 );
}

/**
 * Undo the check-in of an RSVP that changes to anything but attending or the
 * waiting list.
 *
 * Someone checked in who then RSVPs not attending drops off the check-in
 * list, so nobody could untick them, and they'd still count as attended.
 * The waiting list keeps its check-ins: a walk-in let in from it came.
 *
 * Hooked to `set_object_terms`, the one point every RSVP save passes
 * through, as in `RSVP_Confirmation`.
 *
 * @param int    $object_id Comment ID the terms were set on.
 * @param array  $terms     Terms passed to `wp_set_object_terms()`.
 * @param array  $tt_ids    Term taxonomy IDs now assigned.
 * @param string $taxonomy  Taxonomy the terms belong to.
 */
function clear_on_rsvp_left( $object_id, $terms, $tt_ids, $taxonomy ): void {
	if ( Rsvp_Status::TAXONOMY !== $taxonomy || ! is_checked_in( (int) $object_id ) ) {
		return;
	}

	$statuses = $tt_ids ? get_terms(
		array(
			'taxonomy'         => Rsvp_Status::TAXONOMY,
			'term_taxonomy_id' => array_map( 'intval', (array) $tt_ids ),
			'fields'           => 'slugs',
			'hide_empty'       => false,
		)
	) : array();

	if ( ! is_wp_error( $statuses ) && array_intersect( (array) $statuses, array( Rsvp_Status::ATTENDING->value, Rsvp_Status::WAITING_LIST->value ) ) ) {
		return;
	}

	$comment = get_comment( (int) $object_id );

	if ( $comment instanceof WP_Comment ) {
		set_checked_in( $comment, false );
	}
}

/**
 * Keep the event's record of which dates use check-in in step with every
 * check-in, including the ones made from the wp-admin RSVPs screen.
 *
 * @param int    $comment_id RSVP comment ID.
 * @param string $flag       Flag slug.
 */
function on_flag_changed( int $comment_id, string $flag ): void {
	$comment = get_comment( $comment_id );

	if ( Check_In_Flag::SLUG !== $flag || ! $comment instanceof WP_Comment ) {
		return;
	}

	$scope = get_comment_recurrence_ids( array( $comment_id ) )[ $comment_id ] ?? '';

	sync_scope( (int) $comment->comment_post_ID, $scope );
}

/**
 * Register the check-in routes.
 */
function register_routes(): void {
	$id_arg = array(
		'type'              => 'integer',
		'required'          => true,
		'sanitize_callback' => 'absint',
	);

	$recurrence_arg = array(
		'type'              => 'string',
		'required'          => false,
		'sanitize_callback' => 'sanitize_text_field',
	);

	// Opt-in, so a page loaded before this existed still gets the full list.
	$compact_arg = array(
		'type'    => 'boolean',
		'default' => false,
	);

	register_rest_route(
		NAMESPACE_V1,
		'/event/(?P<id>\d+)/check-in',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\get_check_in_list',
			'permission_callback' => __NAMESPACE__ . '\permissions_check',
			'args'                => array(
				'id'            => $id_arg,
				'recurrence_id' => $recurrence_arg,
			),
		)
	);

	register_rest_route(
		NAMESPACE_V1,
		'/event/(?P<id>\d+)/check-in/(?P<comment_id>\d+)',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\update_check_in',
			'permission_callback' => __NAMESPACE__ . '\permissions_check',
			'args'                => array(
				'id'            => $id_arg,
				'comment_id'    => $id_arg,
				'checked_in'    => array(
					'type'     => 'boolean',
					'required' => true,
				),
				'compact'       => $compact_arg,
				'recurrence_id' => $recurrence_arg,
			),
		)
	);

	register_rest_route(
		NAMESPACE_V1,
		'/event/(?P<id>\d+)/check-in/all',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\check_in_everyone',
			'permission_callback' => __NAMESPACE__ . '\permissions_check',
			'args'                => array(
				'id'            => $id_arg,
				'recurrence_id' => $recurrence_arg,
			),
		)
	);

	register_rest_route(
		NAMESPACE_V1,
		'/event/(?P<id>\d+)/walk-in',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\add_walk_in',
			'permission_callback' => __NAMESPACE__ . '\permissions_check',
			'args'                => array(
				'id'            => $id_arg,
				'login'         => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
				),
				'recurrence_id' => $recurrence_arg,
			),
		)
	);

	register_rest_route(
		NAMESPACE_V1,
		'/event/(?P<id>\d+)/walk-in-count',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\update_walk_in_count',
			'permission_callback' => __NAMESPACE__ . '\permissions_check',
			'args'                => array(
				'id'            => $id_arg,
				// The total, not a change to it, so a retried request can't
				// count the same people twice.
				'count'         => array(
					'type'     => 'integer',
					'required' => true,
					'minimum'  => 0,
					'maximum'  => MAX_WALK_INS,
				),
				'compact'       => $compact_arg,
				'recurrence_id' => $recurrence_arg,
			),
		)
	);
}

/**
 * Capability check shared by every check-in route: the same gate as the
 * other per-event organizer tools, so an Event Organizer can check in their
 * own events and an Organizer can check in anyone's.
 *
 * @param WP_REST_Request $request REST request.
 */
function permissions_check( WP_REST_Request $request ): bool {
	return current_user_can_manage_events()
		&& current_user_can_edit_event( (int) $request->get_param( 'id' ) );
}

/**
 * Whether check-in is open for an event: from shortly before it starts, and
 * with no end, since organizers often catch up on the list afterwards.
 *
 * Reads the active occurrence's dates when a recurring date is in context.
 *
 * @param Event $event The event.
 */
function is_open( Event $event ): bool {
	return $event->has_event_started( -OPENS_BEFORE_START );
}

/**
 * Whether an RSVP is checked in.
 *
 * @param int $comment_id RSVP comment ID.
 */
function is_checked_in( int $comment_id ): bool {
	return ( new Check_In_Flag( $comment_id ) )->has();
}

/**
 * Load the check-ins of many RSVPs in one query, ahead of calling
 * `is_checked_in()` on each.
 *
 * @param int[] $comment_ids RSVP comment IDs.
 */
function prime_check_ins( array $comment_ids ): void {
	$comment_ids = array_filter( array_map( 'intval', $comment_ids ) );

	if ( $comment_ids ) {
		update_object_term_cache( $comment_ids, 'comment' );
	}
}

/**
 * The approved RSVPs of an event, for the date in context if there is one.
 *
 * @param int $event_id Event post ID.
 * @return int[] RSVP comment IDs.
 */
function get_approved_rsvp_ids( int $event_id ): array {
	return array_map(
		'intval',
		Query::get_instance()->get_rsvps(
			array(
				'post_id' => $event_id,
				'status'  => 'approve',
				'fields'  => 'ids',
			)
		)
	);
}

/**
 * Whether an RSVP has a flag, for an ID already known to be an RSVP's.
 *
 * A flag object loads the comment and its author to check that. Going through
 * every RSVP of an event, that is several queries each. After
 * `prime_check_ins()` this is none.
 *
 * @param int    $rsvp_id RSVP comment ID.
 * @param string $flag    Flag slug.
 */
function rsvp_has_flag( int $rsvp_id, string $flag ): bool {
	return in_array( $flag, Flag_Setup::get_instance()->get_flags( $rsvp_id ), true );
}

/**
 * Check an RSVP in, or undo it. `on_flag_changed()` keeps the event's record
 * of which dates use check-in in step.
 *
 * @param WP_Comment $comment    RSVP comment.
 * @param bool       $checked_in Whether they came.
 */
function set_checked_in( WP_Comment $comment, bool $checked_in ): void {
	$flag = new Check_In_Flag( (int) $comment->comment_ID );

	if ( $checked_in ) {
		$flag->add();
	} else {
		$flag->remove();
	}
}

/**
 * Recompute whether one date of an event has any check-ins.
 *
 * Recomputed from the comments rather than counted up and down, so a missed
 * or repeated request can't leave the flag wrong.
 *
 * @param int    $event_id Event post ID.
 * @param string $scope    Recurrence ID, or `''` for a plain event.
 */
function sync_scope( int $event_id, string $scope ): void {
	/*
	 * Filtered here rather than with a `tax_query`: `WP_Comment_Query` keys
	 * its cache on its own query vars only, so a `tax_query` would share a
	 * cache entry with the same query without it, and GatherPress's list of
	 * the event's RSVPs would come back holding only the checked-in ones.
	 */
	$rsvp_ids = get_approved_rsvp_ids( $event_id );

	prime_check_ins( $rsvp_ids );

	$checked_in_ids = array_values(
		array_filter( $rsvp_ids, static fn( int $rsvp_id ): bool => rsvp_has_flag( $rsvp_id, Check_In_Flag::SLUG ) )
	);

	$recurrence_ids = get_comment_recurrence_ids( $checked_in_ids );
	$has_check_ins  = false;

	foreach ( $checked_in_ids as $comment_id ) {
		if ( ( $recurrence_ids[ (int) $comment_id ] ?? '' ) === $scope ) {
			$has_check_ins = true;
			break;
		}
	}

	$scopes = get_check_in_scopes( $event_id );

	if ( $has_check_ins ) {
		$scopes[] = $scope;
	} else {
		$scopes = array_diff( $scopes, array( $scope ) );
	}

	$scopes = array_values( array_unique( $scopes ) );

	if ( $scopes ) {
		update_post_meta( $event_id, SCOPES_META, $scopes );
	} else {
		delete_post_meta( $event_id, SCOPES_META );
	}
}

/**
 * The dates of an event with at least one check-in.
 *
 * @param int $event_id Event post ID.
 * @return string[] Recurrence IDs, with `''` standing for a plain event.
 */
function get_check_in_scopes( int $event_id ): array {
	$scopes = get_post_meta( $event_id, SCOPES_META, true );

	return is_array( $scopes ) ? array_map( 'strval', $scopes ) : array();
}

/**
 * Whether the organizer used check-in for a date of an event. When they did,
 * "attended" means checked in; when they didn't, an RSVP is the best record
 * there is.
 *
 * @param int    $event_id      Event post ID.
 * @param string $recurrence_id Recurrence ID, or `''` for a plain event.
 */
function event_has_check_ins( int $event_id, string $recurrence_id = '' ): bool {
	return in_array( $recurrence_id, get_check_in_scopes( $event_id ), true );
}

/**
 * Narrow a past date's attending RSVPs down to the people who attended.
 *
 * Once an organizer has checked anyone in on the date in context, "attended"
 * means checked in, the same as "Events I attended", so the no-shows aren't
 * credited. Otherwise every attending RSVP counts. The RSVP card, the
 * attendee list and the event cards all go through this, so a past event
 * shows the same number everywhere.
 *
 * A canceled event or date didn't happen, so nobody attended it, the same
 * as in "Events I attended".
 *
 * @param int   $event_id Event post ID.
 * @param array $records  GatherPress `responses()['attending']['records']`.
 * @return array The records that count as attended, in their original order.
 */
function get_attended_records( int $event_id, array $records ): array {
	if ( $records && ( new Event_Status( $event_id ) )->is_canceled() ) {
		return array();
	}

	if ( ! $records || ! event_has_check_ins( $event_id, current_scope( $event_id ) ) ) {
		return $records;
	}

	prime_check_ins( wp_list_pluck( $records, 'commentId' ) );

	return array_values(
		array_filter(
			$records,
			static fn( array $record ): bool => is_checked_in( (int) ( $record['commentId'] ?? 0 ) )
		)
	);
}

/**
 * How many walk-ins without an account came to each date of an event.
 *
 * @param int $event_id Event post ID.
 * @return array<string, int> Counts keyed by recurrence ID, `''` for a plain event.
 */
function get_walk_in_counts( int $event_id ): array {
	$counts = get_post_meta( $event_id, WALK_INS_META, true );

	if ( ! is_array( $counts ) ) {
		return array();
	}

	$clean = array();
	foreach ( $counts as $scope => $count ) {
		$clean[ (string) $scope ] = max( 0, (int) $count );
	}

	return $clean;
}

/**
 * How many walk-ins without an account came to one date of an event.
 *
 * @param int    $event_id      Event post ID.
 * @param string $recurrence_id Recurrence ID, or `''` for a plain event.
 */
function get_walk_in_count( int $event_id, string $recurrence_id = '' ): int {
	return get_walk_in_counts( $event_id )[ $recurrence_id ] ?? 0;
}

/**
 * Record how many walk-ins without an account came to one date.
 *
 * Deliberately left out of the check-in scopes: a count says nothing about
 * which RSVPs came, so it mustn't switch "attended" over to check-ins and
 * turn every RSVP on that date into a no-show.
 *
 * @param int    $event_id      Event post ID.
 * @param string $recurrence_id Recurrence ID, or `''` for a plain event.
 * @param int    $count         Number of people.
 */
function set_walk_in_count( int $event_id, string $recurrence_id, int $count ): void {
	$counts = get_walk_in_counts( $event_id );
	$count  = min( MAX_WALK_INS, max( 0, $count ) );

	if ( $count ) {
		$counts[ $recurrence_id ] = $count;
	} else {
		unset( $counts[ $recurrence_id ] );
	}

	if ( $counts ) {
		update_post_meta( $event_id, WALK_INS_META, $counts );
	} else {
		delete_post_meta( $event_id, WALK_INS_META );
	}
}

/**
 * The date of the event in context, or `''` for a plain event.
 *
 * @param int $event_id Event post ID, after `resolve_event()`.
 */
function current_scope( int $event_id ): string {
	return (string) apply_filters( 'wporg_groups_frontend_current_recurrence_id', '', $event_id );
}

/**
 * Resolve the event a check-in request is for, with its occurrence in context.
 *
 * @param WP_REST_Request $request REST request.
 * @return Event|WP_Error
 */
function resolve_event( WP_REST_Request $request ) {
	$event_id = (int) $request->get_param( 'id' );
	$post     = get_post( $event_id );

	if ( ! $post || Event::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
		return new WP_Error( 'wporg_groups_invalid_event', 'Invalid event ID', array( 'status' => 404 ) );
	}

	// Same hook as the RSVP route: a recurring series resolves which date the
	// list is for, and a walk-in's RSVP is mapped to that date.
	$context_error = apply_filters( 'wporg_groups_frontend_before_rsvp', null, $event_id, $request );
	if ( is_wp_error( $context_error ) ) {
		return $context_error;
	}

	/*
	 * A series is checked in one date at a time. Without a date in context
	 * its list would merge the RSVPs of every date, and the open gate would
	 * read the series start, so an RSVP for a future date could be checked
	 * in. The event page always sends the date it shows.
	 */
	if (
		apply_filters( 'wporg_groups_frontend_is_recurring_event', false, $event_id ) &&
		'' === (string) apply_filters( 'wporg_groups_frontend_current_recurrence_id', '', $event_id )
	) {
		return new WP_Error(
			'wporg_groups_recurrence_required',
			__( 'Pick a date of this series to check people in.', 'wordcamporg' ),
			array( 'status' => 400 )
		);
	}

	$event = new Event( $event_id );

	if ( ! ( new Rsvp( $event_id ) )->is_enabled() ) {
		return new WP_Error( 'wporg_groups_rsvp_unavailable', 'Registration is not available for this event.', array( 'status' => 400 ) );
	}

	return $event;
}

/**
 * Refuse a change to check-ins before check-in opens.
 *
 * @param Event $event The event.
 * @return true|WP_Error
 */
function assert_open( Event $event ) {
	if ( is_open( $event ) ) {
		return true;
	}

	return new WP_Error(
		'wporg_groups_check_in_not_open',
		__( 'Check-in opens an hour before the event starts.', 'wordcamporg' ),
		array( 'status' => 400 )
	);
}

/**
 * The people who can be checked in, and who has been.
 *
 * Attending and waiting list only: someone who said they weren't coming is
 * added back through the walk-in field if they turn up anyway.
 *
 * The event ID is passed alongside the event because GatherPress renamed the
 * property holding its post (`$event` to `$post` in 0.36.0), so reading it
 * would tie this file to one version.
 *
 * @param Event $event    The event, with its occurrence in context.
 * @param int   $event_id Event post ID.
 * @return array{attendees: array, checkedInCount: int, walkInsWithoutAccount: int, isOpen: bool}
 */
function build_list( Event $event, int $event_id ): array {
	$responses = ( new Rsvp( $event_id ) )->responses();
	$records   = array_merge(
		$responses['attending']['records'] ?? array(),
		$responses['waiting_list']['records'] ?? array()
	);

	prime_check_ins( wp_list_pluck( $records, 'commentId' ) );

	$user_ids = array_filter( array_map( 'intval', wp_list_pluck( $records, 'userId' ) ) );
	if ( $user_ids ) {
		cache_users( $user_ids );
	}

	$attendees = array();
	$checked   = 0;

	foreach ( $records as $record ) {
		$comment_id = (int) ( $record['commentId'] ?? 0 );
		if ( ! $comment_id ) {
			continue;
		}

		$user       = get_userdata( (int) ( $record['userId'] ?? 0 ) );
		$checked_in = is_checked_in( $comment_id );
		// Marked as a no-show in wp-admin. GatherPress keeps one check-in
		// state per RSVP, so a check-in would delete the mark.
		$no_show = ! $checked_in && ( new No_Show_Flag( $comment_id ) )->has();

		if ( $checked_in ) {
			++$checked;
		}

		$attendees[] = array(
			'commentId' => $comment_id,
			'name'      => (string) ( $record['name'] ?? '' ),
			'login'     => $user ? $user->user_login : '',
			'photo'     => (string) ( $record['photo'] ?? '' ),
			'status'    => (string) ( $record['status'] ?? '' ),
			'checkedIn' => $checked_in,
			'noShow'    => $no_show,
		);
	}

	usort(
		$attendees,
		static fn( array $a, array $b ): int => strcasecmp( $a['name'], $b['name'] )
	);

	return array(
		'attendees'             => $attendees,
		'checkedInCount'        => $checked,
		'walkInsWithoutAccount' => get_walk_in_count( $event_id, current_scope( $event_id ) ),
		'isOpen'                => is_open( $event ),
	);
}

/**
 * Who is on the check-in list and who is checked in, by RSVP ID only.
 *
 * Enough for a page that already has the list to bring every row up to date,
 * including what other organizers changed meanwhile, and to notice someone it
 * has no row for. Unlike `build_list()`, its cost barely grows with the event.
 *
 * It can name an RSVP the list leaves out: `build_list()` skips one whose
 * account is gone, and finding those means loading every account.
 *
 * @param Event $event    The event, with its occurrence in context.
 * @param int   $event_id Event post ID.
 * @return array{attending: int[], waitingList: int[], checkedIn: int[], noShow: int[], walkInsWithoutAccount: int, isOpen: bool}
 */
function build_changes( Event $event, int $event_id ): array {
	$rsvp_ids = get_approved_rsvp_ids( $event_id );
	$changes  = array(
		'attending'   => array(),
		'waitingList' => array(),
		'checkedIn'   => array(),
		'noShow'      => array(),
	);

	// Loads the statuses along with the flags.
	prime_check_ins( $rsvp_ids );

	foreach ( $rsvp_ids as $rsvp_id ) {
		$terms = get_object_term_cache( $rsvp_id, Rsvp_Status::TAXONOMY );

		switch ( $terms && is_array( $terms ) ? $terms[0]->slug : '' ) {
			case Rsvp_Status::ATTENDING->value:
				$changes['attending'][] = $rsvp_id;
				break;
			case Rsvp_Status::WAITING_LIST->value:
				$changes['waitingList'][] = $rsvp_id;
				break;
			default:
				continue 2;
		}

		if ( rsvp_has_flag( $rsvp_id, Check_In_Flag::SLUG ) ) {
			$changes['checkedIn'][] = $rsvp_id;
		} elseif ( rsvp_has_flag( $rsvp_id, No_Show_Flag::SLUG ) ) {
			$changes['noShow'][] = $rsvp_id;
		}
	}

	$changes['walkInsWithoutAccount'] = get_walk_in_count( $event_id, current_scope( $event_id ) );
	$changes['isOpen']                = is_open( $event );

	return $changes;
}

/**
 * Whether `build_list()` offers an RSVP, without building the list.
 *
 * GatherPress reads the RSVPs the same way as for the list, narrowed to this
 * one, so every rule that keeps an RSVP off the list applies here too: the
 * event, the date in context, approval, and an account that still exists.
 *
 * @param int $event_id   Event post ID, after `resolve_event()`.
 * @param int $comment_id RSVP comment ID.
 */
function is_on_list( int $event_id, int $comment_id ): bool {
	$narrow = static function ( WP_Comment_Query $query ) use ( $comment_id ): void {
		$query->query_vars['comment__in'] = array( $comment_id );
	};

	add_action( 'pre_get_comments', $narrow );
	try {
		$states = ( new Storage( $event_id ) )->all();
	} finally {
		// Left behind, it would narrow every later comment query too.
		remove_action( 'pre_get_comments', $narrow );
	}

	foreach ( $states as $state ) {
		if ( (int) $state->comment->comment_ID === $comment_id ) {
			return in_array( $state->data->status, array( Rsvp_Status::ATTENDING, Rsvp_Status::WAITING_LIST ), true );
		}
	}

	return false;
}

/**
 * The response to a change: the updated list, or only what changed when the
 * request asked for that.
 *
 * @param WP_REST_Request $request  REST request.
 * @param Event           $event    The event, with its occurrence in context.
 * @param int             $event_id Event post ID.
 */
function respond( WP_REST_Request $request, Event $event, int $event_id ): WP_REST_Response {
	return new WP_REST_Response(
		$request->get_param( 'compact' ) ? build_changes( $event, $event_id ) : build_list( $event, $event_id )
	);
}

/**
 * GET /event/{id}/check-in
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function get_check_in_list( WP_REST_Request $request ) {
	$event = resolve_event( $request );
	if ( is_wp_error( $event ) ) {
		return $event;
	}

	return new WP_REST_Response( build_list( $event, (int) $request->get_param( 'id' ) ) );
}

/**
 * POST /event/{id}/check-in/{comment_id}
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function update_check_in( WP_REST_Request $request ) {
	$event = resolve_event( $request );
	if ( is_wp_error( $event ) ) {
		return $event;
	}

	$open = assert_open( $event );
	if ( is_wp_error( $open ) ) {
		return $open;
	}

	$event_id   = (int) $request->get_param( 'id' );
	$comment_id = (int) $request->get_param( 'comment_id' );
	$comment    = get_comment( $comment_id );

	/*
	 * Only an RSVP the list offers can be checked in: attending or waiting
	 * list, on this event, for the date in context. Anything else is refused.
	 *
	 *   - An RSVP on another event: the permission check was against the
	 *     event in the URL, so an Event Organizer could otherwise flag RSVPs
	 *     on events they can't edit.
	 *   - An RSVP for another date of the series: the open gate reads the
	 *     date in the request, so a past date would open check-in for a
	 *     future one.
	 *   - A "not attending" RSVP: it would switch the date to check-in,
	 *     dropping everyone who RSVP'd yes from "Events I attended".
	 */
	if ( ! $comment instanceof WP_Comment || ! is_on_list( $event_id, $comment_id ) ) {
		return new WP_Error( 'wporg_groups_invalid_rsvp', 'This person is not on the attendee list.', array( 'status' => 404 ) );
	}

	set_checked_in( $comment, (bool) $request->get_param( 'checked_in' ) );

	return respond( $request, $event, $event_id );
}

/**
 * POST /event/{id}/check-in/all
 *
 * Checks in every attending RSVP on the list that isn't checked in yet.
 * The waiting list is left alone: those people weren't expected to come,
 * so ticking them all would record them as attended unless the organizer
 * unticked each one. They are still checked in one by one.
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function check_in_everyone( WP_REST_Request $request ) {
	$event = resolve_event( $request );
	if ( is_wp_error( $event ) ) {
		return $event;
	}

	$open = assert_open( $event );
	if ( is_wp_error( $open ) ) {
		return $open;
	}

	$event_id    = (int) $request->get_param( 'id' );
	$checked_ids = array();

	// The record of which dates use check-in is synced once at the end, not
	// once per person, which would reread every RSVP each time.
	$synced = remove_action( 'gatherpress_rsvp_flag_added', __NAMESPACE__ . '\on_flag_changed', 10 );

	foreach ( build_list( $event, $event_id )['attendees'] as $attendee ) {
		// Someone marked as a no-show is left for the organizer to check in
		// by hand, if they did come after all.
		if ( $attendee['checkedIn'] || $attendee['noShow'] || 'attending' !== $attendee['status'] ) {
			continue;
		}

		$comment = get_comment( $attendee['commentId'] );
		if ( $comment instanceof WP_Comment ) {
			set_checked_in( $comment, true );
			$checked_ids[] = (int) $comment->comment_ID;
		}
	}

	if ( $synced ) {
		add_action( 'gatherpress_rsvp_flag_added', __NAMESPACE__ . '\on_flag_changed', 10, 2 );

		// Each date that got a check-in; a plain event's RSVPs have no
		// recurrence ID, and stand for `''`.
		$scopes = get_comment_recurrence_ids( $checked_ids ) + array_fill_keys( $checked_ids, '' );

		foreach ( array_unique( $scopes ) as $scope ) {
			sync_scope( $event_id, (string) $scope );
		}
	}

	$response = build_list( $event, $event_id );

	// How many this request checked in, as counted here: working it out in
	// the browser would count other organizers' check-ins meanwhile too.
	$response['checkedInNow'] = count( $checked_ids );

	return new WP_REST_Response( $response );
}

/**
 * Look up a walk-in's account by exact username.
 *
 * Exact matches only, never a search, so the field can't be used to browse
 * WordPress.org accounts. Not by email either: the list shows each
 * attendee's username, so an email lookup would tell an Event Organizer
 * which account is behind any address they typed in.
 *
 * @param string $login Username.
 * @return \WP_User|false
 */
function find_walk_in_user( string $login ) {
	$login = trim( $login );

	if ( '' === $login ) {
		return false;
	}

	return get_user_by( 'login', $login );
}

/**
 * POST /event/{id}/walk-in
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function add_walk_in( WP_REST_Request $request ) {
	$event = resolve_event( $request );
	if ( is_wp_error( $event ) ) {
		return $event;
	}

	$open = assert_open( $event );
	if ( is_wp_error( $open ) ) {
		return $open;
	}

	$user = find_walk_in_user( (string) $request->get_param( 'login' ) );

	if ( ! $user ) {
		return new WP_Error(
			'wporg_groups_walk_in_not_found',
			__( 'No WordPress.org account has that username.', 'wordcamporg' ),
			array( 'status' => 404 )
		);
	}

	$event_id = (int) $request->get_param( 'id' );
	$rsvp     = new Rsvp( $event_id );
	$existing = $rsvp->get( $user->ID );
	$status   = (string) ( $existing['status'] ?? '' );

	// Someone already attending or on the waiting list keeps their RSVP as it
	// is; anyone else who turned up gets one. A full event may still put them
	// on the waiting list, which doesn't matter here: they are checked in,
	// and check-in is what records that they came. Saved as an organizer, so
	// someone a moderator took off the list earlier can be let in at the door.
	if ( ! in_array( $status, array( 'attending', 'waiting_list' ), true ) ) {
		$existing = $rsvp->as_organizer()->save( $user->ID, 'attending' );
	}

	$comment = get_comment( (int) ( $existing['comment_id'] ?? 0 ) );

	if ( ! $comment instanceof WP_Comment ) {
		return new WP_Error(
			'wporg_groups_walk_in_failed',
			__( 'The walk-in could not be added.', 'wordcamporg' ),
			array( 'status' => 500 )
		);
	}

	set_checked_in( $comment, true );

	$response            = build_list( $event, $event_id );
	$response['added']   = (int) $comment->comment_ID;
	$response['message'] = sprintf(
		/* translators: %s: attendee's display name. */
		__( '%s is checked in.', 'wordcamporg' ),
		$user->display_name
	);

	return new WP_REST_Response( $response );
}

/**
 * POST /event/{id}/walk-in-count
 *
 * @param WP_REST_Request $request REST request.
 * @return WP_REST_Response|WP_Error
 */
function update_walk_in_count( WP_REST_Request $request ) {
	$event = resolve_event( $request );
	if ( is_wp_error( $event ) ) {
		return $event;
	}

	$open = assert_open( $event );
	if ( is_wp_error( $open ) ) {
		return $open;
	}

	$event_id = (int) $request->get_param( 'id' );

	set_walk_in_count( $event_id, current_scope( $event_id ), (int) $request->get_param( 'count' ) );

	return respond( $request, $event, $event_id );
}
