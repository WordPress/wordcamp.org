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
 * date counts for nobody.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Attendance_Record;

defined( 'WPINC' ) || die();

use GatherPress\Core\Event\Status as Event_Status;
use WordCamp\Groups\Frontend\Check_In;
use WordCamp\Groups\Frontend\My_Events;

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

	$cancelled = array();

	foreach ( $candidates as $candidate ) {
		$event_id = $candidate['event_id'];

		if ( ! isset( $past[ $event_id . '|' . $candidate['recurrence_id'] ] ) ) {
			continue;
		}

		// A cancelled date of a series is already gone from `$past`; a
		// cancelled plain event isn't, as its date still passes.
		$cancelled[ $event_id ] ??= ( new Event_Status( $event_id ) )->is_canceled();

		if ( $cancelled[ $event_id ] ) {
			continue;
		}

		if ( Check_In\is_checked_in( $candidate['comment_id'] ) ) {
			++$counts[ $candidate['user_id'] ]['attended'];
		} elseif ( 'attending' === $candidate['status'] ) {
			++$counts[ $candidate['user_id'] ]['noShows'];
		}
	}

	return $counts;
}
