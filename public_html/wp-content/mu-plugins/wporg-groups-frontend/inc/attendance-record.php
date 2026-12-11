<?php
/**
 * Members' attendance record: how often each came, and how often they RSVP'd and didn't (#2468).
 *
 * Organizers use it, as on Meetup.com, to plan capacity and to follow up with
 * people who often RSVP and don't turn up. Only organizers see it, in the
 * Members tab.
 *
 * Built on check-in (#2130), which stays optional: only dates where the
 * organizer checked anyone in count, either way. A group that never takes
 * attendance shows no record rather than everyone as a no-show. On a date
 * that took attendance:
 *
 *   - attended: checked in, whatever the RSVP said (a walk-in on the
 *     waiting list who was let in counts);
 *   - no-show: RSVP'd attending and not checked in.
 *
 * Someone who changed their RSVP to not attending before the date isn't a
 * no-show, and nor is someone left on the waiting list. Each date of a
 * series counts on its own, and only dates that have ended, so a date still
 * under way doesn't count its late arrivals as no-shows. A cancelled event or
 * date counts for nobody, and nor does one that isn't published, as on
 * "Events you've attended".
 *
 * Two kinds of RSVP that weren't checked in still aren't no-shows:
 *
 *   - the event's author and hosts: the author is RSVP'd for them when they
 *     publish (`Organizer_Rsvp`), and they ran the event whether or not they
 *     checked themselves in;
 *   - anyone at an event imported from Meetup: the import keeps Meetup's
 *     "attended" as a check-in and "going" as attending, but leaves out
 *     Meetup's own no-shows, so "going" there says nothing about who missed
 *     it. Those events count who attended only.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Attendance_Record;

defined( 'WPINC' ) || die();

use GatherPress\Core\Event\Status as Event_Status;
use WordCamp\Groups\Frontend\Check_In;
use WordCamp\Groups\Frontend\Event_Hosts;
use WordCamp\Groups\Frontend\My_Events;

/**
 * Post meta set on an event imported from Meetup.
 *
 * `WordCamp\Groups\Meetup_Import\EVENT_ID_META`, which lives in a plugin
 * that's only loaded on the Groups network.
 */
const MEETUP_EVENT_ID_META = '_wporg_meetup_event_id';

/**
 * Attended and no-show counts for each of the given members.
 *
 * One query for all of them, so a page of the Members tab costs the same
 * whatever its size.
 *
 * @param int[] $user_ids Member user IDs.
 *
 * @return array<int, array{attended: int, noShows: int}> Keyed by user ID, one entry per member given.
 */
function get_counts( array $user_ids ): array {
	$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
	$counts   = array_fill_keys(
		$user_ids,
		array(
			'attended' => 0,
			'noShows'  => 0,
		)
	);

	$candidates = array_values(
		array_filter(
			My_Events\get_members_attending_candidates( $user_ids ),
			static fn( array $candidate ): bool => Check_In\event_has_check_ins( $candidate['event_id'], $candidate['recurrence_id'] )
		)
	);

	if ( ! $candidates ) {
		return $counts;
	}

	// The dates that have ended and weren't cancelled.
	$past = array();
	foreach ( My_Events\filter_to_past( $candidates ) as $date ) {
		$past[ $date['event_id'] . '|' . $date['recurrence_id'] ] = true;
	}

	Check_In\prime_check_ins( array_column( $candidates, 'comment_id' ) );

	$skipped = array();
	$exempt  = array();

	foreach ( $candidates as $candidate ) {
		$event_id = $candidate['event_id'];

		if ( ! isset( $past[ $event_id . '|' . $candidate['recurrence_id'] ] ) ) {
			continue;
		}

		// A cancelled date of a series is already gone from `$past`; a
		// cancelled plain event isn't, as its date still passes.
		$skipped[ $event_id ] ??= 'publish' !== get_post_status( $event_id )
			|| ( new Event_Status( $event_id ) )->is_canceled();

		if ( $skipped[ $event_id ] ) {
			continue;
		}

		if ( Check_In\is_checked_in( $candidate['comment_id'] ) ) {
			++$counts[ $candidate['user_id'] ]['attended'];
			continue;
		}

		if ( 'attending' !== $candidate['status'] ) {
			continue;
		}

		$exempt[ $event_id ] ??= get_no_show_exempt( $event_id );

		if ( true !== $exempt[ $event_id ] && ! in_array( $candidate['user_id'], $exempt[ $event_id ], true ) ) {
			++$counts[ $candidate['user_id'] ]['noShows'];
		}
	}

	return $counts;
}

/**
 * Who at an event can't be a no-show.
 *
 * @param int $event_id Event post ID.
 *
 * @return int[]|true The user IDs of its author and hosts, or true when nobody
 *                    can be, as for an event imported from Meetup.
 */
function get_no_show_exempt( int $event_id ) {
	if ( '' !== (string) get_post_meta( $event_id, MEETUP_EVENT_ID_META, true ) ) {
		return true;
	}

	$user_ids   = wp_list_pluck( Event_Hosts\get_event_hosts( $event_id ), 'ID' );
	$user_ids[] = get_post_field( 'post_author', $event_id );

	return array_values( array_unique( array_map( 'intval', $user_ids ) ) );
}
