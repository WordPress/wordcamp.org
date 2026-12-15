<?php
/**
 * Resolves the dates a member counts as "mine" for the my-events block.
 *
 * Extracted from the block's `render.php` so the definition of "my events"
 * is testable on its own, and so the template is left with rendering.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\My_Events;

defined( 'WPINC' ) || die();

use WordCamp\Groups\Frontend\Check_In;

/**
 * Upcoming dates for a member, soonest first.
 *
 * "Mine" means either of two things, and an organizer is usually both:
 *
 * - dates the member has RSVP'd to, as attending or on the waiting list,
 * - events the member authored, which on a group site means the ones they
 *   organize.
 *
 * Authorship is unioned in rather than written into the RSVP data, so
 * "attending" keeps meaning that the person said they are coming. That
 * distinction matters because the RSVP data feeds attendee counts, and
 * an organizer who creates an event they will not personally attend is a
 * normal thing on a group with several organizers.
 *
 * A date, not an event, because a recurring series is one post with many
 * dates (#2056). An RSVP belongs to the occurrence it was made on, so that
 * is the date the member is shown, and two RSVPs to the same series are two
 * entries. Anything without an occurrence — every non-recurring event —
 * carries an empty recurrence id and is the post's own date.
 *
 * @param int $user_id Member to resolve dates for.
 *
 * @return array<int, array{event_id: int, recurrence_id: string, start: string, timezone: string, status: string}>
 *         Upcoming dates ordered by start time ascending. `start` is local to
 *         the event, matching what GatherPress stores, and `timezone` is the
 *         zone it is local to. `status` is the RSVP status, or empty for an
 *         authored event with no RSVP.
 */
function get_upcoming_events( int $user_id ): array {
	if ( ! $user_id ) {
		return array();
	}

	$candidates = array_merge(
		get_attending_candidates( $user_id ),
		get_authored_candidates( $user_id )
	);

	if ( empty( $candidates ) ) {
		return array();
	}

	return filter_to_upcoming( $candidates );
}

/**
 * Dates the member has already been to, most recent first.
 *
 * "Attended" means they RSVP'd as attending and the date has since finished,
 * unless the organizer checked people in on that date (#2130): then it means
 * they were checked in, whatever their RSVP said, so a no-show drops out and
 * a walk-in who ended up on the waiting list counts. Dates nobody checked
 * anyone in on keep the RSVP as the best record there is.
 *
 * Unlike `get_upcoming_events()`, authored events are not unioned in:
 * creating an event is not the same as going to it, and an organizer who
 * wants the full history of what they ran has the events archive for that.
 *
 * Cancelled dates are left out for the same reason (see
 * `get_past_occurrences()`): a date that did not happen was not attended.
 *
 * @param int $user_id Member to resolve dates for.
 *
 * @return array<int, array{event_id: int, recurrence_id: string, start: string, timezone: string}>
 *         Past dates ordered by start time descending. `start` is local to
 *         the event, matching what GatherPress stores, and `timezone` is the
 *         zone it is local to.
 */
function get_past_events( int $user_id ): array {
	if ( ! $user_id ) {
		return array();
	}

	$candidates = filter_to_attended(
		get_attending_candidates( $user_id )
	);

	if ( empty( $candidates ) ) {
		return array();
	}

	return filter_to_past( $candidates );
}

/**
 * Apply check-in to RSVP candidates for past dates.
 *
 * On a date with check-ins, keep exactly the checked-in RSVPs. On a date
 * without, keep the attending ones, as before check-in existed.
 *
 * @param array<int, array{event_id: int, recurrence_id: string, comment_id: int, status: string}> $candidates RSVP candidates.
 *
 * @return array<int, array{event_id: int, recurrence_id: string, comment_id: int, status: string}>
 */
function filter_to_attended( array $candidates ): array {
	if ( empty( $candidates ) ) {
		return array();
	}

	Check_In\prime_check_ins( array_column( $candidates, 'comment_id' ) );

	return array_values(
		array_filter(
			$candidates,
			static function ( array $candidate ): bool {
				if ( Check_In\event_has_check_ins( $candidate['event_id'], $candidate['recurrence_id'] ) ) {
					return Check_In\is_checked_in( $candidate['comment_id'] );
				}

				return 'attending' === $candidate['status'];
			}
		)
	);
}

/**
 * Reduce candidates to the dates that have finished, most recent first.
 *
 * The mirror of `filter_to_upcoming()`, and simpler for it: every candidate
 * here came from an RSVP, so there is no series without a date of its own to
 * stand in for, and nothing to deduplicate between an RSVP'd date and an
 * authored series.
 *
 * @param array<int, array{event_id: int, recurrence_id: string}> $candidates Candidate dates.
 *
 * @return array<int, array{event_id: int, recurrence_id: string, start: string, timezone: string}>
 *         Past dates ordered by start time descending.
 */
function filter_to_past( array $candidates ): array {
	$unique = array();
	foreach ( $candidates as $candidate ) {
		$unique[ $candidate['event_id'] . '|' . $candidate['recurrence_id'] ] = $candidate;
	}

	$event_ids   = array_values( array_unique( array_column( $unique, 'event_id' ) ) );
	$series      = get_series_datetimes( $event_ids );
	$occurrences = get_past_occurrences( $event_ids );
	$now         = current_time( 'mysql', true );

	$entries = array();

	foreach ( $unique as $candidate ) {
		if ( '' !== $candidate['recurrence_id'] ) {
			$occurrence = $occurrences[ $candidate['event_id'] ][ $candidate['recurrence_id'] ] ?? null;

			// Absent means still to come, or cancelled. Either way it is
			// not something the member has been to.
			if ( $occurrence ) {
				$entries[] = array(
					'event_id'      => $candidate['event_id'],
					'recurrence_id' => $candidate['recurrence_id'],
					'start'         => $occurrence->datetime_start,
					'start_gmt'     => $occurrence->datetime_start_gmt,
					'timezone'      => (string) $occurrence->timezone,
				);
			}

			continue;
		}

		/*
		 * No recurrence id means a plain event — or an RSVP older than the
		 * recurring-events extension, in which case GatherPress's row is the
		 * series' first date and that is the best the data supports, the same
		 * guess `filter_to_upcoming()` makes in the other direction.
		 */
		$row = $series[ $candidate['event_id'] ] ?? null;

		if ( $row && $row->datetime_end_gmt < $now ) {
			$entries[] = array(
				'event_id'      => $candidate['event_id'],
				'recurrence_id' => '',
				'start'         => $row->datetime_start,
				'start_gmt'     => $row->datetime_start_gmt,
				'timezone'      => (string) $row->timezone,
			);
		}
	}

	usort(
		$entries,
		static function ( array $a, array $b ): int {
			return array( $b['start_gmt'], $b['event_id'] ) <=> array( $a['start_gmt'], $a['event_id'] );
		}
	);

	return array_map(
		static function ( array $entry ): array {
			unset( $entry['start_gmt'] );

			return $entry;
		},
		$entries
	);
}

/**
 * Dates the member has RSVP'd to, as attending or on the waiting list.
 *
 * @param int $user_id Member to resolve RSVPs for.
 *
 * @return array<int, array{event_id: int, recurrence_id: string, comment_id: int, status: string}> Unordered.
 */
function get_attending_candidates( int $user_id ): array {
	return array_map(
		static function ( array $candidate ): array {
			unset( $candidate['user_id'] );

			return $candidate;
		},
		get_members_attending_candidates( array( $user_id ) )
	);
}

/**
 * Dates any of the given members RSVP'd to, as attending or on the waiting list.
 *
 * `get_attending_candidates()` for many members in one query, for lists such
 * as the Members tab's attendance counts (#2468).
 *
 * @param int[] $user_ids Members to resolve RSVPs for.
 *
 * @return array<int, array{user_id: int, event_id: int, recurrence_id: string, comment_id: int, status: string}> Unordered.
 */
function get_members_attending_candidates( array $user_ids ): array {
	$user_ids = array_values( array_filter( array_map( 'intval', $user_ids ) ) );

	if ( ! $user_ids ) {
		return array();
	}

	/*
	 * Uncapped, deliberately. A cap here is not a cap on the list -- it is a
	 * cap on the *candidates*, applied before anything knows which of them are
	 * upcoming, and `get_comments()` orders by date descending. So a member
	 * with more than the cap's worth of RSVPs lost their oldest ones, and an
	 * RSVP made early to an event still months away is exactly an old RSVP to
	 * an upcoming date: it vanished from "My upcoming events", which is the
	 * one thing the block exists to be able to confirm (#1810).
	 *
	 * The bound is the group's own event count -- these are comments on this
	 * site, not the network -- and a member cannot RSVP to an event twice.
	 */
	$rsvp_comments = get_comments(
		array(
			'author__in' => $user_ids,
			'type'       => 'gatherpress_rsvp',
			'status'     => 'approve',
		)
	);

	if ( empty( $rsvp_comments ) ) {
		return array();
	}

	$comment_event_ids = array();
	$comment_user_ids  = array();
	foreach ( $rsvp_comments as $rsvp_comment ) {
		$comment_event_ids[ (int) $rsvp_comment->comment_ID ] = (int) $rsvp_comment->comment_post_ID;
		$comment_user_ids[ (int) $rsvp_comment->comment_ID ]  = (int) $rsvp_comment->user_id;
	}

	$rsvp_terms = wp_get_object_terms(
		array_keys( $comment_event_ids ),
		'_gatherpress_rsvp_status',
		array( 'fields' => 'all_with_object_id' )
	);

	if ( is_wp_error( $rsvp_terms ) ) {
		return array();
	}

	// Filter to the wanted statuses without re-querying per event. Past dates
	// want the waiting list too, for walk-ins checked in there.
	$attending = array();
	$status_of = array();
	foreach ( $rsvp_terms as $rsvp_term ) {
		if ( ! in_array( $rsvp_term->slug, array( 'attending', 'waiting_list' ), true ) ) {
			continue;
		}

		$comment_id = (int) $rsvp_term->object_id;
		$event_id   = $comment_event_ids[ $comment_id ] ?? 0;

		if ( $event_id ) {
			$attending[ $comment_id ] = $event_id;
			$status_of[ $comment_id ] = $rsvp_term->slug;
		}
	}

	$recurrence_ids = get_comment_recurrence_ids( array_keys( $attending ) );
	$candidates     = array();

	foreach ( $attending as $comment_id => $event_id ) {
		$candidates[] = array(
			'user_id'       => $comment_user_ids[ $comment_id ],
			'event_id'      => $event_id,
			'recurrence_id' => $recurrence_ids[ $comment_id ] ?? '',
			'comment_id'    => $comment_id,
			'status'        => $status_of[ $comment_id ],
		);
	}

	return $candidates;
}

/**
 * Events the member authored.
 *
 * Carries no recurrence id: which of a series' dates to show an organizer is
 * a question for `filter_to_upcoming()`, which can see whether they already
 * RSVP'd to one.
 *
 * @param int $user_id Member to resolve authored events for.
 *
 * @return array<int, array{event_id: int, recurrence_id: string}> Unordered.
 */
function get_authored_candidates( int $user_id ): array {
	$event_ids = get_posts(
		array(
			'post_type'      => 'gatherpress_event',
			'post_status'    => 'publish',
			'author'         => $user_id,
			'fields'         => 'ids',
			'posts_per_page' => 100,
		)
	);

	return array_map(
		static function ( $event_id ): array {
			return array(
				'event_id'      => (int) $event_id,
				'recurrence_id' => '',
			);
		},
		$event_ids
	);
}

/**
 * The occurrence each RSVP was made on, for the RSVPs that have one.
 *
 * Only RSVPs to a recurring series are mapped, so a missing entry means a
 * plain event — or an RSVP older than the recurring-events extension.
 *
 * @param int[] $comment_ids RSVP comment IDs.
 *
 * @return array<int, string> Recurrence ID keyed by comment ID.
 */
function get_comment_recurrence_ids( array $comment_ids ): array {
	global $wpdb;

	if ( empty( $comment_ids ) || ! class_exists( '\WordPressdotorg\GatherPress_Recurring_Events\Database' ) ) {
		return array();
	}

	$table        = \WordPressdotorg\GatherPress_Recurring_Events\Database::comments_table();
	$placeholders = implode( ', ', array_fill( 0, count( $comment_ids ), '%d' ) );

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and placeholders are generated locally.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- As above.
			"SELECT comment_id, recurrence_id FROM {$table} WHERE comment_id IN ( {$placeholders} )",
			$comment_ids
		)
	);

	$recurrence_ids = array();
	foreach ( (array) $rows as $row ) {
		$recurrence_ids[ (int) $row->comment_id ] = (string) $row->recurrence_id;
	}

	return $recurrence_ids;
}

/**
 * Reduce candidates to the dates that have not finished yet, soonest first.
 *
 * Reads the datetime tables directly, as the block already did: the dates
 * live there rather than in post meta that `WP_Query` could order by, and a
 * query per table beats instantiating an event per candidate.
 *
 * @param array<int, array{event_id: int, recurrence_id: string, status?: string}> $candidates Candidate dates.
 *
 * @return array<int, array{event_id: int, recurrence_id: string, start: string, timezone: string, status: string}>
 *         Upcoming dates ordered by start time ascending.
 */
function filter_to_upcoming( array $candidates ): array {
	$unique = array();
	foreach ( $candidates as $candidate ) {
		$key = $candidate['event_id'] . '|' . $candidate['recurrence_id'];

		// An organizer's own event is both authored and RSVP'd; keep the RSVP's status.
		$unique[ $key ] = $candidate + ( $unique[ $key ] ?? array() );
	}

	$event_ids   = array_values( array_unique( array_column( $unique, 'event_id' ) ) );
	$series      = get_series_datetimes( $event_ids );
	$occurrences = get_upcoming_occurrences( $event_ids );
	$now         = current_time( 'mysql', true );

	$entries = array();

	// RSVP'd occurrences first, so an organizer who RSVP'd to one date of
	// their own series is shown that date rather than it and the series'
	// next one as two separate cards.
	foreach ( $unique as $candidate ) {
		if ( '' === $candidate['recurrence_id'] ) {
			continue;
		}

		$occurrence = $occurrences[ $candidate['event_id'] ][ $candidate['recurrence_id'] ] ?? null;

		// Absent means finished, cancelled, or no longer projected: an RSVP
		// to a date that is no longer happening is not upcoming.
		if ( $occurrence ) {
			$entries[] = array(
				'event_id'      => $candidate['event_id'],
				'recurrence_id' => $candidate['recurrence_id'],
				'start'         => $occurrence->datetime_start,
				'start_gmt'     => $occurrence->datetime_start_gmt,
				'timezone'      => (string) $occurrence->timezone,
				'status'        => (string) ( $candidate['status'] ?? '' ),
			);
		}
	}

	$seen = array_column( $entries, 'event_id' );

	foreach ( $unique as $candidate ) {
		$event_id = $candidate['event_id'];

		if ( '' !== $candidate['recurrence_id'] || in_array( $event_id, $seen, true ) ) {
			continue;
		}

		$row = $series[ $event_id ] ?? null;

		if ( $row && $row->datetime_end_gmt >= $now ) {
			$entries[] = array(
				'event_id'      => $event_id,
				'recurrence_id' => '',
				'start'         => $row->datetime_start,
				'start_gmt'     => $row->datetime_start_gmt,
				'timezone'      => (string) $row->timezone,
				'status'        => (string) ( $candidate['status'] ?? '' ),
			);
			continue;
		}

		/*
		 * A recurring series stores only its first date in GatherPress's
		 * table, so once that one passes the row above says the series is
		 * over while it runs for months yet (#2056). Its next date stands
		 * in: the member has no RSVP pinning them to a particular one.
		 */
		$upcoming = $occurrences[ $event_id ] ?? array();
		$next     = $upcoming ? reset( $upcoming ) : null;

		if ( $next ) {
			$entries[] = array(
				'event_id'      => $event_id,
				'recurrence_id' => $next->recurrence_id,
				'start'         => $next->datetime_start,
				'start_gmt'     => $next->datetime_start_gmt,
				'timezone'      => (string) $next->timezone,
				'status'        => (string) ( $candidate['status'] ?? '' ),
			);
		}
	}

	usort(
		$entries,
		static function ( array $a, array $b ): int {
			return array( $a['start_gmt'], $a['event_id'] ) <=> array( $b['start_gmt'], $b['event_id'] );
		}
	);

	return array_map(
		static function ( array $entry ): array {
			unset( $entry['start_gmt'] );

			return $entry;
		},
		$entries
	);
}

/**
 * The date GatherPress stores for each event.
 *
 * For a recurring series that is its first date, which is why
 * `filter_to_upcoming()` falls back to the occurrence table.
 *
 * @param int[] $event_ids Event post IDs.
 *
 * @return array<int, object> Row keyed by event ID.
 */
function get_series_datetimes( array $event_ids ): array {
	global $wpdb;

	if ( empty( $event_ids ) ) {
		return array();
	}

	$table        = sprintf( \GatherPress\Core\Event\Event::TABLE_FORMAT, $wpdb->prefix );
	$placeholders = implode( ', ', array_fill( 0, count( $event_ids ), '%d' ) );

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and placeholders are generated locally.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- As above.
			"SELECT post_id, datetime_start, datetime_start_gmt, datetime_end_gmt, timezone FROM {$table} WHERE post_id IN ( {$placeholders} )",
			$event_ids
		)
	);

	$series = array();
	foreach ( (array) $rows as $row ) {
		$series[ (int) $row->post_id ] = $row;
	}

	return $series;
}

/**
 * Build a `DateTimeZone` from a timezone as the events table spells it.
 *
 * The column holds whatever `Event::save_datetimes()` was handed, which is not
 * always a spelling PHP accepts -- GatherPress's wp-admin sidebar writes core's
 * `UTC+10` through raw, and `new DateTimeZone( 'UTC+10' )` throws. The
 * recurring-events extension has the canonical normalizer for this, so defer to
 * it when it is loaded and fall back to the site's own zone when it is not.
 *
 * @param string $timezone Timezone as stored, in any spelling.
 * @return \DateTimeZone The zone, falling back to the site's own.
 */
function get_timezone( string $timezone ): \DateTimeZone {
	if ( class_exists( '\WordPressdotorg\GatherPress_Recurring_Events\Occurrences' ) ) {
		return \WordPressdotorg\GatherPress_Recurring_Events\Occurrences::timezone( $timezone );
	}

	try {
		return new \DateTimeZone( trim( $timezone ) ?: wp_timezone_string() );
	} catch ( \Exception $exception ) {
		return wp_timezone();
	}
}

/**
 * Every projected date of these events that has not finished, soonest first.
 *
 * Cancelled dates are left out: "My upcoming events" is a list of what the
 * member is going to, and a cancelled date is not that.
 *
 * @param int[] $event_ids Event post IDs.
 *
 * @return array<int, array<string, object>> Rows keyed by event ID, then by
 *         recurrence ID, each event's dates in ascending order.
 */
function get_upcoming_occurrences( array $event_ids ): array {
	global $wpdb;

	if ( empty( $event_ids ) || ! class_exists( '\WordPressdotorg\GatherPress_Recurring_Events\Database' ) ) {
		return array();
	}

	$table        = \WordPressdotorg\GatherPress_Recurring_Events\Database::occurrences_table();
	$placeholders = implode( ', ', array_fill( 0, count( $event_ids ), '%d' ) );
	$query_args   = array_merge( $event_ids, array( current_time( 'mysql', true ) ) );

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and placeholders are generated locally.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- As above.
			"SELECT series_post_id, recurrence_id, datetime_start, datetime_start_gmt, timezone FROM {$table} WHERE series_post_id IN ( {$placeholders} ) AND datetime_end_gmt >= %s AND status <> 'cancelled' ORDER BY datetime_start_gmt ASC",
			$query_args
		)
	);

	$occurrences = array();
	foreach ( (array) $rows as $row ) {
		$occurrences[ (int) $row->series_post_id ][ (string) $row->recurrence_id ] = $row;
	}

	return $occurrences;
}

/**
 * Every projected date of these events that has finished, most recent first.
 *
 * Cancelled dates are left out, as in `get_upcoming_occurrences()`: "Past
 * events" is a list of what the member went to, and a cancelled date is not
 * that even once its time has passed.
 *
 * @param int[] $event_ids Event post IDs.
 *
 * @return array<int, array<string, object>> Rows keyed by event ID, then by
 *         recurrence ID, each event's dates in descending order.
 */
function get_past_occurrences( array $event_ids ): array {
	global $wpdb;

	if ( empty( $event_ids ) || ! class_exists( '\WordPressdotorg\GatherPress_Recurring_Events\Database' ) ) {
		return array();
	}

	$table        = \WordPressdotorg\GatherPress_Recurring_Events\Database::occurrences_table();
	$placeholders = implode( ', ', array_fill( 0, count( $event_ids ), '%d' ) );
	$query_args   = array_merge( $event_ids, array( current_time( 'mysql', true ) ) );

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and placeholders are generated locally.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- As above.
			"SELECT series_post_id, recurrence_id, datetime_start, datetime_start_gmt, datetime_end_gmt, timezone FROM {$table} WHERE series_post_id IN ( {$placeholders} ) AND datetime_end_gmt < %s AND status <> 'cancelled' ORDER BY datetime_start_gmt DESC",
			$query_args
		)
	);

	$occurrences = array();
	foreach ( (array) $rows as $row ) {
		$occurrences[ (int) $row->series_post_id ][ (string) $row->recurrence_id ] = $row;
	}

	return $occurrences;
}

/**
 * The URL a member's date should link to.
 *
 * @param int    $event_id      Event post ID.
 * @param string $recurrence_id Occurrence the date belongs to, if any.
 *
 * @return string Permalink, or the occurrence's own URL for a series.
 */
function get_entry_url( int $event_id, string $recurrence_id ): string {
	if ( '' !== $recurrence_id && class_exists( '\WordPressdotorg\GatherPress_Recurring_Events\Context' ) ) {
		return \WordPressdotorg\GatherPress_Recurring_Events\Context::occurrence_url( $event_id, $recurrence_id );
	}

	return (string) get_permalink( $event_id );
}
