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
 * Three kinds of RSVP that weren't checked in still aren't no-shows:
 *
 *   - one made after its date had ended. Nobody was expecting that person
 *     on the day. This is how an import of a past Meetup event arrives: the
 *     import keeps Meetup's "attended" as a check-in and "going" as
 *     attending, but leaves out Meetup's own no-shows, so "going" there says
 *     nothing about who missed it. RSVPs an import brings in before the date,
 *     and every RSVP to a series' dates (the import brings in none), were
 *     there on the day like any other, so their no-shows count;
 *   - the organizer's own RSVP made on publishing (`Organizer_RSVP`), whoever
 *     published;
 *   - the event's author's and hosts': they ran the event whether or not
 *     they checked themselves in.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Attendance_Record;

defined( 'WPINC' ) || die();

use GatherPress\Core\Event\Status as Event_Status;
use WordCamp\Groups\Frontend\Check_In;
use WordCamp\Groups\Frontend\Event_Hosts;
use WordCamp\Groups\Frontend\My_Events;

use const WordCamp\Groups\Frontend\Organizer_RSVP\AUTO_RSVP_META;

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

	$ended = get_date_ends( $candidates );

	Check_In\prime_check_ins( array_column( $candidates, 'comment_id' ) );

	$skipped = array();
	$exempt  = array();

	foreach ( $candidates as $candidate ) {
		$event_id = $candidate['event_id'];

		$ended_at = $ended[ $event_id . '|' . $candidate['recurrence_id'] ] ?? null;

		if ( null === $ended_at ) {
			continue;
		}

		// A cancelled date of a series is already gone from `$ended`; a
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

		$exempt[ $event_id ] ??= get_event_organizers( $event_id );

		if ( in_array( $candidate['user_id'], $exempt[ $event_id ], true ) ) {
			continue;
		}

		$comment = get_comment( $candidate['comment_id'] );

		if ( ! $comment || $comment->comment_date_gmt >= $ended_at || get_comment_meta( $candidate['comment_id'], AUTO_RSVP_META, true ) ) {
			continue;
		}

		++$counts[ $candidate['user_id'] ]['noShows'];
	}

	return $counts;
}

/**
 * When each of the candidates' dates ended, for the dates that have.
 *
 * The same dates as `My_Events\filter_to_past()`, cancelled series dates left
 * out, with their end, which it doesn't give.
 *
 * @param array<int, array{event_id: int, recurrence_id: string}> $candidates RSVP candidates.
 *
 * @return array<string, string> GMT `Y-m-d H:i:s`, keyed by `event_id|recurrence_id`.
 */
function get_date_ends( array $candidates ): array {
	$event_ids   = array_values( array_unique( array_column( $candidates, 'event_id' ) ) );
	$series      = My_Events\get_series_datetimes( $event_ids );
	$occurrences = My_Events\get_past_occurrences( $event_ids );
	$now         = current_time( 'mysql', true );
	$ends        = array();

	foreach ( $candidates as $candidate ) {
		$event_id      = $candidate['event_id'];
		$recurrence_id = $candidate['recurrence_id'];

		if ( '' !== $recurrence_id ) {
			$end = $occurrences[ $event_id ][ $recurrence_id ]->datetime_end_gmt ?? null;
		} else {
			// A plain event, or an RSVP older than the recurring-events
			// extension, which goes by the series' first date as in
			// `My_Events\filter_to_past()`.
			$end = $series[ $event_id ]->datetime_end_gmt ?? null;
			$end = null !== $end && $end < $now ? $end : null;
		}

		if ( null !== $end ) {
			$ends[ $event_id . '|' . $recurrence_id ] = (string) $end;
		}
	}

	return $ends;
}

/**
 * The user IDs of an event's author and hosts.
 *
 * @param int $event_id Event post ID.
 *
 * @return int[]
 */
function get_event_organizers( int $event_id ): array {
	$user_ids   = wp_list_pluck( Event_Hosts\get_event_hosts( $event_id ), 'ID' );
	$user_ids[] = get_post_field( 'post_author', $event_id );

	return array_values( array_unique( array_map( 'intval', $user_ids ) ) );
}
