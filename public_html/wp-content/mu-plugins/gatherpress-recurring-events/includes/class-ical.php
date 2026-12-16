<?php
/**
 * Recurring series in iCalendar feeds and downloads.
 *
 * A series is one `VEVENT` with an `RRULE`, the shape GatherPress plans (GatherPress/gatherpress#1684).
 *
 * @package WordPressdotorg\GatherPress_Recurring_Events
 */

namespace WordPressdotorg\GatherPress_Recurring_Events;

use DateTimeImmutable;
use DateTimeZone;
use GatherPress\Core\Calendar\External\Cache;
use GatherPress\Core\Calendar\External\Setup;

defined( 'WPINC' ) || die();

final class Ical {

	/** Makes each series in a calendar GatherPress rendered an event that recurs. */
	public static function recur( string $calendar ): string {
		$zones    = array();
		$calendar = (string) preg_replace_callback(
			'/^BEGIN:VEVENT\r\n.*?\r\nEND:VEVENT/ms',
			static function ( array $matches ) use ( &$zones ): string {
				$is_series = preg_match( '/^UID:gatherpress_(\d+)\r?$/m', $matches[0], $uid ) && Rule::is_recurring( (int) $uid[1] );

				return $is_series ? self::series_event( (int) $uid[1], $matches[0], $zones ) : $matches[0];
			},
			$calendar
		);

		$definitions = '';
		foreach ( $zones as $tzid => $zone ) {
			$definitions .= self::timezone_component( $tzid, $zone['timezone'], $zone['from'] ) . "\r\n";
		}

		// A timezone is defined ahead of the events that use it.
		return (string) preg_replace( '/^BEGIN:VEVENT\r\n/m', $definitions . '$0', $calendar, 1 );
	}

	/** Builds the requested feed, or an empty string when it holds no series and GatherPress can serve it. */
	public static function feed_body(): string {
		$setup = Setup::get_instance();

		// A notice printed while the events are looped over would go out ahead of the calendar.
		ob_start();

		try {
			return Cache::get_instance()->remember(
				'gpre:' . $setup->get_ics_cache_key(),
				static function () use ( $setup ): string {
					$body      = $setup->get_ics_body();
					$recurring = self::recur( $body );

					return $recurring === $body ? '' : $recurring;
				}
			);
		} finally {
			ob_end_clean();
		}
	}

	/** Hooks ahead of GatherPress's feed template, once it is hooked: WordPress refuses a feed nothing is hooked to. */
	public static function intercept_feed(): void {
		$hook = 'do_feed_' . Setup::ICAL_SLUG;

		if ( is_feed( Setup::ICAL_SLUG ) && has_action( $hook ) ) {
			add_action( $hook, array( self::class, 'serve_feed' ), 5 );
		}
	}

	/** Serves a feed that holds a series, since GatherPress has no filter on a feed's body. */
	public static function serve_feed(): void {
		$body = self::feed_body();

		if ( '' === $body ) {
			return;
		}

		$setup         = Setup::get_instance();
		$filename      = $setup->generate_ics_filename();
		$etag          = $setup->get_etag( $body );
		$last_modified = Cache::get_instance()->get_last_modified();

		$setup->send_ics_headers( $filename, $etag, $last_modified );

		if ( $setup->is_not_modified( $etag, $last_modified ) ) {
			status_header( 304 );
			exit;
		}

		header( 'Content-Length: ' . strlen( $body ) );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- RFC 5545 payload from GatherPress.
		exit;
	}

	/** Drops GatherPress's cached calendars: cancelling a date or ending a series changes no post for it to notice. */
	public static function mark_changed(): void {
		Cache::get_instance()->mark_changed();
	}

	/** Adds a series' rule and cancelled dates to its event, with the dates in the series' timezone. */
	private static function series_event( int $post_id, string $event, array &$zones ): string {
		$rrule = (string) get_post_meta( $post_id, Rule::META_PREFIX . 'rrule', true );

		if ( '' === $rrule ) {
			return $event;
		}

		$lines  = array( 'RRULE:' . $rrule );
		$master = Occurrences::master_datetime( $post_id );
		$name   = $master ? $master['timezone']->getName() : 'UTC';

		// GatherPress writes UTC, where a rule drifts across clock changes and can name the day before or after.
		$local = 'UTC' !== $name;

		// A manual offset is spelled `+05:30` or `+05:30:15`, and a colon would end the parameter.
		$tzid = preg_match( '/^[+-]/', $name ) ? 'GMT' . str_replace( ':', '', $name ) : $name;

		if ( $local ) {
			$start = $master['start'];
			$event = preg_replace(
				array( '/^DTSTART:[^\r\n]*/m', '/^DTEND:[^\r\n]*/m' ),
				array(
					"DTSTART;TZID={$tzid}:" . $start->format( 'Ymd\THis' ),
					"DTEND;TZID={$tzid}:" . $start->add( $master['duration'] )->format( 'Ymd\THis' ),
				),
				$event,
				1
			);

			$zones[ $tzid ] = array(
				'timezone' => $master['timezone'],
				'from'     => min( $zones[ $tzid ]['from'] ?? PHP_INT_MAX, $start->getTimestamp() ),
			);
		}

		// An exception only matches a date written the way `DTSTART` is.
		foreach ( Occurrences::cancelled( $post_id ) as $occurrence ) {
			$lines[] = $local
				? "EXDATE;TZID={$tzid}:" . $occurrence->recurrence_id
				: 'EXDATE:' . gmdate( 'Ymd\THis\Z', strtotime( $occurrence->datetime_start_gmt . ' UTC' ) );
		}

		return substr( $event, 0, -strlen( 'END:VEVENT' ) ) . implode( "\r\n", $lines ) . "\r\nEND:VEVENT";
	}

	/** Defines a timezone, as a calendar must for each `TZID`, by its clock changes from a date to five years out. */
	private static function timezone_component( string $tzid, DateTimeZone $zone, int $from ): string {
		// A manual offset has no clock changes to list, only the offset it always has.
		$changes = $zone->getTransitions( $from, time() + 5 * YEAR_IN_SECONDS ) ?: array(
			array(
				'offset' => $zone->getOffset( new DateTimeImmutable() ),
				'isdst'  => false,
			),
		);
		$lines   = array( 'BEGIN:VTIMEZONE', 'TZID:' . $tzid );
		$offset  = $changes[0]['offset'];

		foreach ( $changes as $index => $change ) {
			$type = $change['isdst'] ? 'DAYLIGHT' : 'STANDARD';

			array_push(
				$lines,
				'BEGIN:' . $type,
				// A change is dated in the local time it leaves behind. The first entry is no change, only where the zone stood.
				'DTSTART:' . ( $index ? gmdate( 'Ymd\THis', $change['ts'] + $offset ) : '19700101T000000' ),
				'TZOFFSETFROM:' . self::utc_offset( $offset ),
				'TZOFFSETTO:' . self::utc_offset( $change['offset'] ),
				'END:' . $type
			);

			$offset = $change['offset'];
		}

		$lines[] = 'END:VTIMEZONE';

		return implode( "\r\n", $lines );
	}

	/** Formats a UTC offset as `-0500`, or `+053015` when it has seconds. */
	private static function utc_offset( int $seconds ): string {
		$abs    = abs( $seconds );
		$offset = sprintf( '%s%02d%02d', $seconds < 0 ? '-' : '+', intdiv( $abs, HOUR_IN_SECONDS ), intdiv( $abs % HOUR_IN_SECONDS, MINUTE_IN_SECONDS ) );

		return $abs % MINUTE_IN_SECONDS ? $offset . sprintf( '%02d', $abs % MINUTE_IN_SECONDS ) : $offset;
	}
}
