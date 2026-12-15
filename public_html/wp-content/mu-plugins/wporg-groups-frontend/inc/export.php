<?php
/**
 * Event + RSVP history export for group organisers.
 *
 * Namespace: `wporg-groups/v1`
 *
 *   GET /export?format={csv|json}
 *       Returns every published event on this group site with its full RSVP
 *       history, either as a flat CSV download or as nested JSON. Organiser
 *       tier only (`current_user_can_manage_group_settings()`).
 *
 * Anonymous RSVPs are exported as a salted, non-reversible token instead of
 * the member's name — the attendee asked not to be identified, and an export
 * travels further than the site does.
 *
 * This covers the per-group half of the export feature; the network-wide,
 * aggregate-only export is a separate follow-up.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Export;

defined( 'WPINC' ) || die();

use GatherPress\Core\Event\Event;
use GatherPress\Core\Venue\Setup as Venue_Setup;
use WordCamp\Groups\Frontend\Check_In;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use const WordCamp\Groups\Frontend\REST\NAMESPACE_V1;

use function WordCamp\Groups\Frontend\Capabilities\current_user_can_manage_group_settings;

/**
 * Column order for the CSV export. One row per RSVP, with the event columns
 * repeated; a recurring series is walked occurrence by occurrence, and any
 * event or occurrence with no RSVPs still emits one row so it stays visible.
 */
const CSV_COLUMNS = array(
	'event_id',
	'event_title',
	'event_start_gmt',
	'event_end_gmt',
	'venue',
	'organiser',
	'attending_count',
	'waiting_list_count',
	'not_attending_count',
	'occurrence_start_gmt',
	'occurrence_end_gmt',
	'attendee_name',
	'attendee_login',
	'rsvp_status',
	'rsvp_timestamp_gmt',
	'rsvp_guests',
	// Appended rather than placed with their neighbours, so spreadsheets
	// built on the earlier column positions keep working.
	'checked_in_count',
	'checked_in',
	'walk_ins_without_account',
);

/**
 * Hook the export route into rest_api_init.
 */
function bootstrap(): void {
	add_action( 'rest_api_init', __NAMESPACE__ . '\register_routes' );
	add_filter( 'rest_pre_serve_request', __NAMESPACE__ . '\serve_raw_csv', 10, 3 );
}

/**
 * Register the export route.
 */
function register_routes(): void {
	register_rest_route(
		NAMESPACE_V1,
		'/export',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\get_export',
			'permission_callback' => __NAMESPACE__ . '\export_permissions_check',
			'args'                => array(
				'format'  => array(
					'type'              => 'string',
					'required'          => false,
					'default'           => 'csv',
					'enum'              => array( 'csv', 'json' ),
					'sanitize_callback' => 'sanitize_key',
					// `enum` isn't enforced unless a validate_callback runs it.
					'validate_callback' => 'rest_validate_request_arg',
				),
				'columns' => array(
					'type'              => 'array',
					'required'          => false,
					'default'           => array(),
					'items'             => array(
						'type' => 'string',
						'enum' => CSV_COLUMNS,
					),
					'sanitize_callback' => 'rest_sanitize_request_arg',
					'validate_callback' => 'rest_validate_request_arg',
				),
				'events'  => array(
					'type'              => 'array',
					'required'          => false,
					'default'           => array(),
					'items'             => array(
						'type' => 'integer',
					),
					'sanitize_callback' => 'rest_sanitize_request_arg',
					'validate_callback' => 'rest_validate_request_arg',
				),
				'range'   => array(
					'type'              => 'string',
					'required'          => false,
					'default'           => 'all',
					'enum'              => array( 'all', 'upcoming', 'past', 'custom' ),
					'sanitize_callback' => 'sanitize_key',
					'validate_callback' => 'rest_validate_request_arg',
				),
				'after'   => array(
					'type'              => 'string',
					'required'          => false,
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => __NAMESPACE__ . '\validate_date_param',
				),
				'before'  => array(
					'type'              => 'string',
					'required'          => false,
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
					'validate_callback' => __NAMESPACE__ . '\validate_date_param',
				),
			),
		)
	);
}

/**
 * Whether a date filter param is empty or a real `Y-m-d` calendar date.
 *
 * A shape-only regex would accept impossible dates like `2026-99-99`, which
 * PHP would silently roll over into a different date; the format round-trip
 * rejects them with the route's 400 instead.
 *
 * @param mixed $param The raw param value.
 */
function validate_date_param( $param ): bool {
	if ( '' === $param ) {
		return true;
	}

	$parsed = \DateTimeImmutable::createFromFormat( 'Y-m-d', (string) $param );

	return $parsed && $parsed->format( 'Y-m-d' ) === (string) $param;
}

/**
 * The 500 returned when one of the export's bulk reads fails.
 *
 * A failed read must fail the request — treating it as "no rows" would ship
 * an incomplete file that looks complete.
 */
function export_db_error(): WP_Error {
	return new WP_Error(
		'export_failed',
		__( 'The export could not be generated. Please try again.', 'wordcamporg' ),
		array( 'status' => 500 )
	);
}

/**
 * Capability check for the export route.
 *
 * Distinguishes "not logged in" from "not an Organiser" so clients get the
 * right status code, matching `Members_Controller`'s permission style.
 *
 * @return true|WP_Error
 */
function export_permissions_check() {
	if ( ! is_user_logged_in() ) {
		return new WP_Error(
			'rest_not_logged_in',
			__( 'You must be logged in.', 'wordcamporg' ),
			array( 'status' => 401 )
		);
	}

	if ( ! current_user_can_manage_group_settings() ) {
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to export this group\'s data.', 'wordcamporg' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	return true;
}

/**
 * Route callback: build the export in the requested format.
 *
 * @param WP_REST_Request $request The request.
 *
 * @return WP_REST_Response|WP_Error
 */
function get_export( WP_REST_Request $request ) {
	$data = collect_export_data(
		array(
			'events' => array_map( 'absint', (array) $request->get_param( 'events' ) ),
			'range'  => (string) $request->get_param( 'range' ),
			'after'  => (string) $request->get_param( 'after' ),
			'before' => (string) $request->get_param( 'before' ),
		)
	);

	if ( is_wp_error( $data ) ) {
		return $data;
	}

	// An empty selection means "all columns"; a subset is reordered into the
	// canonical column order so the output is stable regardless of the order
	// the client sent them in.
	$columns = (array) $request->get_param( 'columns' );
	$columns = $columns ? array_values( array_intersect( CSV_COLUMNS, $columns ) ) : CSV_COLUMNS;

	$format   = $request->get_param( 'format' );
	$filename = sprintf(
		'%s-events-%s.%s',
		sanitize_title( get_bloginfo( 'name' ) ) ?: 'group',
		gmdate( 'Y-m-d' ),
		$format
	);

	if ( 'json' === $format ) {
		$response = new WP_REST_Response( filter_json_fields( $data, $columns ) );
		$response->header( 'Content-Disposition', 'attachment; filename="' . $filename . '"' );

		return $response;
	}

	$response = new WP_REST_Response( build_csv( $data, $columns ) );
	$response->header( 'Content-Type', 'text/csv; charset=utf-8' );
	$response->header( 'Content-Disposition', 'attachment; filename="' . $filename . '"' );

	return $response;
}

/**
 * Serve the CSV body raw instead of JSON-encoded.
 *
 * The REST server JSON-encodes every response body; for the CSV format the
 * body is already the finished file, so echo it as-is. Scoped to this route
 * only — everything else keeps the default serving.
 *
 * @param bool             $served  Whether the request has already been served.
 * @param WP_REST_Response $result  The response object.
 * @param WP_REST_Request  $request The request.
 */
function serve_raw_csv( bool $served, $result, $request ): bool {
	if ( $served || '/' . NAMESPACE_V1 . '/export' !== $request->get_route() ) {
		return $served;
	}

	$content_type = $result->get_headers()['Content-Type'] ?? '';

	if ( ! str_starts_with( $content_type, 'text/csv' ) ) {
		return $served;
	}

	echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV file body; cells are escaped by esc_csv_cell().

	return true;
}

/**
 * Assemble the full export: every published event with dates, venue,
 * organiser, per-status RSVP counts, and the individual RSVP records.
 *
 * Everything is fetched in a fixed number of bulk queries — one per data
 * source — so the cost doesn't grow per event or per RSVP.
 *
 * @param array $filters {
 *     Optional. Narrows which events are exported.
 *
 *     @type int[]  $events Event post IDs to export. Empty means all.
 *     @type string $range  One of 'all', 'upcoming', 'past', 'custom'.
 *     @type string $after  `Y-m-d`; with range 'custom', keep events starting on/after this day.
 *     @type string $before `Y-m-d`; with range 'custom', keep events starting on/before this day.
 * }
 *
 * @return array{generated_gmt: string, group: array{name: string, url: string}, events: array[]}|WP_Error
 */
function collect_export_data( array $filters = array() ) {
	$filters += array(
		'events' => array(),
		'range'  => 'all',
		'after'  => '',
		'before' => '',
	);

	$query = array(
		'post_type'      => Event::POST_TYPE,
		'post_status'    => 'publish',
		'posts_per_page' => -1,
		'orderby'        => 'ID',
		'order'          => 'ASC',
	);

	if ( ! empty( $filters['events'] ) ) {
		$query['post__in'] = array_map( 'intval', $filters['events'] );
	}

	$events = get_posts( $query );

	// The date filter reads both the dates table and the occurrence table, so
	// those two queries run first; everything else is only fetched for the
	// events that survive the filter.
	$candidate_ids = wp_list_pluck( $events, 'ID' );

	$dates = get_event_dates( $candidate_ids );
	if ( is_wp_error( $dates ) ) {
		return $dates;
	}

	$occurrence = get_occurrence_data( $candidate_ids );
	if ( is_wp_error( $occurrence ) ) {
		return $occurrence;
	}

	$events = filter_events_by_range(
		$events,
		$dates,
		$occurrence['by_event'],
		$filters['range'],
		$filters['after'],
		$filters['before']
	);

	$event_ids = wp_list_pluck( $events, 'ID' );
	$venues    = get_event_venue_names( $event_ids );

	$rsvps = get_event_rsvps( $event_ids );
	if ( is_wp_error( $rsvps ) ) {
		return $rsvps;
	}

	// Resolve organiser and attendee names in one user query.
	$user_ids = array_merge(
		array_map( 'intval', wp_list_pluck( $events, 'post_author' ) ),
		wp_list_pluck( $rsvps, 'user_id' )
	);
	$users    = get_users_by_id( array_filter( array_unique( $user_ids ) ) );

	$rsvps_by_event = array();
	foreach ( $rsvps as $rsvp ) {
		$rsvps_by_event[ $rsvp['event_id'] ][] = $rsvp;
	}

	$now         = current_time( 'mysql', true );
	$zero_counts = array(
		'attending'     => 0,
		'waiting_list'  => 0,
		'not_attending' => 0,
		'checked_in'    => 0,
		'walk_ins'      => 0,
	);

	$export_events = array();
	foreach ( $events as $event ) {
		$event_id     = (int) $event->ID;
		$is_recurring = ! empty( $occurrence['by_event'][ $event_id ] );

		// The range filter has to reach individual occurrences, not just the
		// series row: a series that started in the past can still have dates
		// ahead of it, and 'past' must not carry those through.
		$event_occurrences = array_values(
			array_filter(
				$occurrence['by_event'][ $event_id ] ?? array(),
				static function ( $row ) use ( $filters, $now ) {
					return matches_range(
						$row['start'],
						$row['start_gmt'],
						$row['end_gmt'],
						$filters['range'],
						$filters['after'],
						$filters['before'],
						$now
					);
				}
			)
		);

		// Only the range filter needs the local start; exported dates stay GMT.
		foreach ( array_keys( $event_occurrences ) as $index ) {
			unset( $event_occurrences[ $index ]['start'] );
		}

		$counts = $zero_counts;
		// Keyed by the occurrences that survived the filter, so an RSVP on a
		// dropped occurrence is recognised and skipped below.
		$occurrence_counts = array_fill_keys(
			array_column( $event_occurrences, 'recurrence_id' ),
			$zero_counts
		);

		// Check-in is per date (#2130): on a date nobody was checked in on,
		// "not checked in" says nothing about attendance, so it's exported
		// as unknown (null, a blank cell) rather than as a no.
		$check_in_scopes = Check_In\get_check_in_scopes( $event_id );

		// Walk-ins without an account (#2138) have no RSVP to count, so their
		// number comes straight from the event, per date like everything else.
		$walk_in_counts = Check_In\get_walk_in_counts( $event_id );

		if ( $is_recurring ) {
			foreach ( $occurrence_counts as $occurrence_id => $occurrence_count ) {
				$occurrence_counts[ $occurrence_id ]['walk_ins'] = $walk_in_counts[ $occurrence_id ] ?? 0;
				$counts['walk_ins']                             += $occurrence_counts[ $occurrence_id ]['walk_ins'];
			}
		} else {
			$counts['walk_ins'] = $walk_in_counts[''] ?? 0;
		}

		$export_rsvps = array();
		foreach ( $rsvps_by_event[ $event_id ] ?? array() as $rsvp ) {
			$occurrence_key  = $occurrence['map'][ $rsvp['comment_id'] ] ?? '';
			$rsvp_occurrence = $occurrence['occurrences'][ $occurrence_key ] ?? null;
			$recurrence_id   = $rsvp_occurrence['recurrence_id'] ?? '';

			// An RSVP goes wherever its occurrence went.
			if ( '' !== $recurrence_id && ! isset( $occurrence_counts[ $recurrence_id ] ) ) {
				continue;
			}

			if ( isset( $counts[ $rsvp['status'] ] ) ) {
				++$counts[ $rsvp['status'] ];

				if ( '' !== $recurrence_id ) {
					++$occurrence_counts[ $recurrence_id ][ $rsvp['status'] ];
				}
			}

			$uses_check_in = in_array( $recurrence_id, $check_in_scopes, true );

			if ( $uses_check_in && $rsvp['checked_in'] ) {
				++$counts['checked_in'];

				if ( '' !== $recurrence_id ) {
					++$occurrence_counts[ $recurrence_id ]['checked_in'];
				}
			}

			$attendee = $users[ $rsvp['user_id'] ] ?? null;

			if ( $rsvp['anonymous'] ) {
				$attendee_name  = anonymous_token( $rsvp['comment_id'] );
				$attendee_login = '';
			} else {
				$attendee_name  = $attendee->display_name ?? '';
				$attendee_login = $attendee->user_login ?? '';
			}

			$export_rsvps[] = array(
				'attendee_name'        => $attendee_name,
				'attendee_login'       => $attendee_login,
				'anonymous'            => $rsvp['anonymous'],
				'status'               => $rsvp['status'],
				'timestamp_gmt'        => $rsvp['timestamp_gmt'],
				'guests'               => $rsvp['guests'],
				'checked_in'           => $uses_check_in ? $rsvp['checked_in'] : null,
				'occurrence_id'        => $recurrence_id,
				'occurrence_start_gmt' => $rsvp_occurrence['start_gmt'] ?? null,
				'occurrence_end_gmt'   => $rsvp_occurrence['end_gmt'] ?? null,
			);
		}

		// Counts belong to the occurrence, not the series: repeating series
		// totals on every occurrence row makes any sum over the file wrong.
		foreach ( $event_occurrences as $index => $event_occurrence ) {
			$occurrence_count = $occurrence_counts[ $event_occurrence['recurrence_id'] ];

			if ( ! in_array( $event_occurrence['recurrence_id'], $check_in_scopes, true ) ) {
				$occurrence_count['checked_in'] = null;
			}

			$event_occurrences[ $index ]['counts'] = $occurrence_count;
		}

		if ( ! $check_in_scopes ) {
			$counts['checked_in'] = null;
		}

		$export_events[] = array(
			'id'           => $event_id,
			// Raw title, not get_the_title(): texturizing and entity-encoding
			// belong to HTML output, not to a data export. The stored value is
			// itself entity-encoded (see `wcorg_sanitize_plain_text()`), so it
			// gets decoded here for the same reason.
			'title'        => html_entity_decode( $event->post_title ),
			'start_gmt'    => $dates[ $event_id ]['start_gmt'] ?? '',
			'end_gmt'      => $dates[ $event_id ]['end_gmt'] ?? '',
			'venue'        => $venues[ $event_id ] ?? '',
			'organiser'    => $users[ (int) $event->post_author ]->display_name ?? '',
			'is_recurring' => $is_recurring,
			'counts'       => $counts,
			'occurrences'  => $event_occurrences,
			'rsvps'        => $export_rsvps,
		);
	}

	// Soonest event first; events without a date row sort last.
	usort(
		$export_events,
		static function ( $a, $b ) {
			return strcmp( $a['start_gmt'] ?: '9999', $b['start_gmt'] ?: '9999' );
		}
	);

	return array(
		'generated_gmt' => gmdate( 'Y-m-d H:i:s' ),
		'group'         => array(
			'name' => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
			'url'  => home_url(),
		),
		'events'        => $export_events,
	);
}

/**
 * Reduce events to the requested date range.
 *
 * Compares against the GatherPress dates table rows. Events without a
 * dates row can't be placed in time, so any range other than 'all' drops
 * them. A recurring series is judged by its occurrences instead — its series
 * row only describes the first one, so a series with a past start and future
 * dates would otherwise be missing from 'upcoming' entirely.
 *
 * @param \WP_Post[] $events               Candidate events.
 * @param array      $dates                Start/end rows from `get_event_dates()`, keyed by event ID.
 * @param array      $occurrences_by_event Occurrence rows from `get_occurrence_data()`, keyed by series post ID.
 * @param string     $range                One of 'all', 'upcoming', 'past', 'custom'.
 * @param string     $after                `Y-m-d` lower bound for 'custom', or empty.
 * @param string     $before               `Y-m-d` upper bound for 'custom', or empty.
 *
 * @return \WP_Post[]
 */
function filter_events_by_range( array $events, array $dates, array $occurrences_by_event, string $range, string $after, string $before ): array {
	if ( 'all' === $range ) {
		return $events;
	}

	$now = current_time( 'mysql', true );

	return array_values(
		array_filter(
			$events,
			static function ( $event ) use ( $dates, $occurrences_by_event, $range, $after, $before, $now ) {
				$occurrences = $occurrences_by_event[ (int) $event->ID ] ?? array();

				if ( $occurrences ) {
					foreach ( $occurrences as $occurrence ) {
						if ( matches_range( $occurrence['start'], $occurrence['start_gmt'], $occurrence['end_gmt'], $range, $after, $before, $now ) ) {
							return true;
						}
					}

					return false;
				}

				$row = $dates[ (int) $event->ID ] ?? null;

				return $row && matches_range( $row['start'], $row['start_gmt'], $row['end_gmt'], $range, $after, $before, $now );
			}
		)
	);
}

/**
 * Whether one start/end pair falls inside the requested range.
 *
 * Shared by the event filter and the per-occurrence filter, so a series and
 * its occurrences are always judged by the same rule.
 *
 * @param string $start     Start datetime, `Y-m-d H:i:s` in the event's timezone.
 * @param string $start_gmt Start datetime, `Y-m-d H:i:s` GMT.
 * @param string $end_gmt   End datetime, `Y-m-d H:i:s` GMT.
 * @param string $range     One of 'all', 'upcoming', 'past', 'custom'.
 * @param string $after     `Y-m-d` lower bound for 'custom', or empty.
 * @param string $before    `Y-m-d` upper bound for 'custom', or empty.
 * @param string $now       Current datetime, `Y-m-d H:i:s` GMT.
 */
function matches_range( string $start, string $start_gmt, string $end_gmt, string $range, string $after, string $before, string $now ): bool {
	if ( 'all' === $range ) {
		return true;
	}

	if ( 'upcoming' === $range ) {
		return $end_gmt >= $now;
	}

	if ( 'past' === $range ) {
		return $end_gmt < $now;
	}

	// 'custom': either bound may be open. The bounds are calendar days, so
	// they're compared with the day the event starts where it takes place.
	if ( '' !== $after && $start < $after . ' 00:00:00' ) {
		return false;
	}

	if ( '' !== $before && $start > $before . ' 23:59:59' ) {
		return false;
	}

	return true;
}

/**
 * Drop unselected fields from the JSON export.
 *
 * Column selection is defined in CSV terms (the names the UI shows); this
 * maps each CSV column to the JSON fields it covers so both formats honour
 * the same selection. The `anonymous` flag travels with `attendee_name`, and
 * the series occurrence list — plus each RSVP's occurrence key — with either
 * occurrence column. With no RSVP-level column selected the `rsvps` list is
 * dropped entirely.
 *
 * @param array    $data    Export data from `collect_export_data()`.
 * @param string[] $columns Selected CSV column names, in canonical order.
 */
function filter_json_fields( array $data, array $columns ): array {
	if ( count( $columns ) === count( CSV_COLUMNS ) ) {
		return $data;
	}

	$selected = array_flip( $columns );

	$event_fields = array(
		'id'        => 'event_id',
		'title'     => 'event_title',
		'start_gmt' => 'event_start_gmt',
		'end_gmt'   => 'event_end_gmt',
		'venue'     => 'venue',
		'organiser' => 'organiser',
	);

	$count_fields = array(
		'attending'     => 'attending_count',
		'waiting_list'  => 'waiting_list_count',
		'not_attending' => 'not_attending_count',
		'checked_in'    => 'checked_in_count',
		'walk_ins'      => 'walk_ins_without_account',
	);

	$rsvp_fields = array(
		'attendee_name'        => 'attendee_name',
		'anonymous'            => 'attendee_name',
		'attendee_login'       => 'attendee_login',
		'status'               => 'rsvp_status',
		'timestamp_gmt'        => 'rsvp_timestamp_gmt',
		'guests'               => 'rsvp_guests',
		'checked_in'           => 'checked_in',
		'occurrence_start_gmt' => 'occurrence_start_gmt',
		'occurrence_end_gmt'   => 'occurrence_end_gmt',
	);

	$keep_rsvps = (bool) array_intersect_key( $selected, array_flip( $rsvp_fields ) );

	foreach ( $data['events'] as &$event ) {
		foreach ( $event_fields as $field => $column ) {
			if ( ! isset( $selected[ $column ] ) ) {
				unset( $event[ $field ] );
			}
		}

		foreach ( $count_fields as $field => $column ) {
			if ( ! isset( $selected[ $column ] ) ) {
				unset( $event['counts'][ $field ] );
			}
		}

		if ( empty( $event['counts'] ) ) {
			unset( $event['counts'] );
		}

		// The series occurrence list stays when either occurrence column is
		// selected, trimmed to the selected value(s).
		$keep_occurrences = isset( $selected['occurrence_start_gmt'] ) || isset( $selected['occurrence_end_gmt'] );

		if ( ! $keep_occurrences ) {
			unset( $event['is_recurring'], $event['occurrences'] );
		} elseif ( isset( $event['occurrences'] ) ) {
			foreach ( $event['occurrences'] as &$series_occurrence ) {
				if ( ! isset( $selected['occurrence_start_gmt'] ) ) {
					unset( $series_occurrence['start_gmt'] );
				}
				if ( ! isset( $selected['occurrence_end_gmt'] ) ) {
					unset( $series_occurrence['end_gmt'] );
				}

				foreach ( $count_fields as $field => $column ) {
					if ( ! isset( $selected[ $column ] ) ) {
						unset( $series_occurrence['counts'][ $field ] );
					}
				}

				if ( empty( $series_occurrence['counts'] ) ) {
					unset( $series_occurrence['counts'] );
				}
			}
			unset( $series_occurrence );
		}

		if ( ! $keep_rsvps ) {
			unset( $event['rsvps'] );
			continue;
		}

		foreach ( $event['rsvps'] as &$rsvp ) {
			foreach ( $rsvp_fields as $field => $column ) {
				if ( ! isset( $selected[ $column ] ) ) {
					unset( $rsvp[ $field ] );
				}
			}

			// The occurrence key belongs to both occurrence columns, the same
			// way the occurrence list does.
			if ( ! $keep_occurrences ) {
				unset( $rsvp['occurrence_id'] );
			}
		}
		unset( $rsvp );
	}
	unset( $event );

	return $data;
}

/**
 * Event start/end times from GatherPress's dates table, keyed by event ID.
 *
 * The dates live in a custom table rather than post meta; one IN query beats
 * instantiating a GatherPress event object per post (same reasoning as
 * `My_Events\filter_to_upcoming()`).
 *
 * @param int[] $event_ids Event post IDs.
 *
 * @return array<int, array{start: string, start_gmt: string, end_gmt: string}>|WP_Error
 */
function get_event_dates( array $event_ids ) {
	global $wpdb;

	if ( empty( $event_ids ) ) {
		return array();
	}

	$table        = sprintf( Event::TABLE_FORMAT, $wpdb->prefix );
	$placeholders = implode( ', ', array_fill( 0, count( $event_ids ), '%d' ) );

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and placeholders are generated locally.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- As above; the placeholder list is generated locally.
			"SELECT post_id, datetime_start, datetime_start_gmt, datetime_end_gmt FROM {$table} WHERE post_id IN ( {$placeholders} )",
			$event_ids
		)
	);

	// A failed query must not read as "no dates" — the range filters would
	// silently turn that into an empty-but-200 export.
	if ( '' !== $wpdb->last_error ) {
		return export_db_error();
	}

	$dates = array();
	foreach ( (array) $rows as $row ) {
		$dates[ (int) $row->post_id ] = array(
			'start'     => $row->datetime_start,
			'start_gmt' => $row->datetime_start_gmt,
			'end_gmt'   => $row->datetime_end_gmt,
		);
	}

	return $dates;
}

/**
 * Venue display names keyed by event ID.
 *
 * Events carry a shadow term in `_gatherpress_venue`: the slug is the venue
 * post's `post_name` with a leading underscore, except the `online-event`
 * sentinel, which has no backing post. Venue titles are resolved in one
 * batched post query; hybrid events (physical + online) list both.
 *
 * @param int[] $event_ids Event post IDs.
 *
 * @return array<int, string>
 */
function get_event_venue_names( array $event_ids ): array {
	if ( empty( $event_ids ) ) {
		return array();
	}

	$terms = wp_get_object_terms(
		$event_ids,
		'_gatherpress_venue',
		array( 'fields' => 'all_with_object_id' )
	);

	if ( is_wp_error( $terms ) ) {
		return array();
	}

	$venue_setup = Venue_Setup::get_instance();

	// Collect the venue post slugs behind the shadow terms.
	$post_names = array();
	foreach ( $terms as $term ) {
		if ( $venue_setup->is_venue_term_slug( $term->slug ) ) {
			$post_names[] = ltrim( $term->slug, '_' );
		}
	}

	$titles_by_name = array();
	if ( $post_names ) {
		$venue_posts = get_posts(
			array(
				'post_type'      => 'gatherpress_venue',
				'post_status'    => 'any',
				'post_name__in'  => array_unique( $post_names ),
				'posts_per_page' => -1,
			)
		);

		foreach ( $venue_posts as $venue_post ) {
			$titles_by_name[ $venue_post->post_name ] = $venue_post->post_title;
		}
	}

	$venues = array();
	foreach ( $terms as $term ) {
		$event_id = (int) $term->object_id;

		if ( $venue_setup->is_online_event_term_slug( $term->slug ) ) {
			$name = __( 'Online', 'wordcamporg' );
		} else {
			// Decoded for the same reason as the event title: both the venue's
			// `post_title` and the term name are stored entity-encoded, and an
			// export is not an HTML medium.
			$name = html_entity_decode( $titles_by_name[ ltrim( $term->slug, '_' ) ] ?? $term->name );
		}

		$venues[ $event_id ] = isset( $venues[ $event_id ] )
			? $venues[ $event_id ] . ', ' . $name
			: $name;
	}

	return $venues;
}

/**
 * All approved RSVPs for the given events, as flat records.
 *
 * One comment query, one bulk status-term fetch, and one meta-cache prime —
 * the same shape as `My_Events\get_attending_event_ids()`, without the
 * per-status filtering.
 *
 * @param int[] $event_ids Event post IDs.
 *
 * @return array<int, array{comment_id: int, event_id: int, user_id: int, status: string, timestamp_gmt: string, guests: int, anonymous: bool, checked_in: bool}>|WP_Error
 */
function get_event_rsvps( array $event_ids ) {
	if ( empty( $event_ids ) ) {
		return array();
	}

	$comments = get_comments(
		array(
			'post__in' => $event_ids,
			'type'     => 'gatherpress_rsvp',
			'status'   => 'approve',
			'number'   => 0,
			'orderby'  => 'comment_ID',
			'order'    => 'ASC',
		)
	);

	if ( empty( $comments ) ) {
		return array();
	}

	$comment_ids = array_map( 'intval', wp_list_pluck( $comments, 'comment_ID' ) );
	update_meta_cache( 'comment', $comment_ids );
	Check_In\prime_check_ins( $comment_ids );

	$status_terms = wp_get_object_terms(
		$comment_ids,
		'_gatherpress_rsvp_status',
		array( 'fields' => 'all_with_object_id' )
	);

	// Swallowing this would export every RSVP as `no_status` and zero out
	// all the counts — misleading data, not a degraded export.
	if ( is_wp_error( $status_terms ) ) {
		return export_db_error();
	}

	$status_by_comment = array();
	foreach ( $status_terms as $term ) {
		$status_by_comment[ (int) $term->object_id ] = $term->slug;
	}

	$rsvps = array();
	foreach ( $comments as $comment ) {
		$comment_id = (int) $comment->comment_ID;

		$rsvps[] = array(
			'comment_id'    => $comment_id,
			'event_id'      => (int) $comment->comment_post_ID,
			'user_id'       => (int) $comment->user_id,
			'status'        => $status_by_comment[ $comment_id ] ?? 'no_status',
			'timestamp_gmt' => $comment->comment_date_gmt,
			'guests'        => (int) get_comment_meta( $comment_id, 'gatherpress_rsvp_guests', true ),
			'anonymous'     => (bool) get_comment_meta( $comment_id, 'gatherpress_rsvp_anonymous', true ),
			'checked_in'    => Check_In\is_checked_in( $comment_id ),
		);
	}

	return $rsvps;
}

/**
 * Occurrence dates and RSVP→occurrence mapping from the recurring-events
 * plugin, when it's active.
 *
 * Queries the two tables directly with IN lists — `Occurrences::all()` works
 * per series, which would be one query per event. RSVPs without a mapping row
 * (non-recurring events, or RSVPs predating the plugin) simply get no
 * occurrence columns.
 *
 * @param int[] $event_ids Event post IDs.
 *
 * @return array{map: array<int, string>, occurrences: array<string, array{recurrence_id: string, start: string, start_gmt: string, end_gmt: string, status: string}>, by_event: array<int, array[]>}|WP_Error
 */
function get_occurrence_data( array $event_ids ) {
	global $wpdb;

	$empty = array(
		'map'         => array(),
		'occurrences' => array(),
		'by_event'    => array(),
	);

	if ( empty( $event_ids ) || ! class_exists( '\WordPressdotorg\GatherPress_Recurring_Events\Database' ) ) {
		return $empty;
	}

	$occurrences_table = \WordPressdotorg\GatherPress_Recurring_Events\Database::occurrences_table();
	$comments_table    = \WordPressdotorg\GatherPress_Recurring_Events\Database::comments_table();
	$placeholders      = implode( ', ', array_fill( 0, count( $event_ids ), '%d' ) );

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and placeholders are generated locally.
	$occurrence_rows = $wpdb->get_results(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- As above.
			"SELECT series_post_id, recurrence_id, datetime_start, datetime_start_gmt, datetime_end_gmt, status FROM {$occurrences_table} WHERE series_post_id IN ( {$placeholders} ) ORDER BY datetime_start_gmt ASC",
			$event_ids
		)
	);

	// Checked per query — the second query resets `$wpdb->last_error`.
	if ( '' !== $wpdb->last_error ) {
		return export_db_error();
	}

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- As above.
	$mapping_rows = $wpdb->get_results(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- As above.
			"SELECT comment_id, series_post_id, recurrence_id FROM {$comments_table} WHERE series_post_id IN ( {$placeholders} )",
			$event_ids
		)
	);

	if ( '' !== $wpdb->last_error ) {
		return export_db_error();
	}

	// Indexed both ways: by series+recurrence for the RSVP lookup, and by
	// series for walking a series' dates in order.
	$occurrences = array();
	$by_event    = array();
	foreach ( (array) $occurrence_rows as $row ) {
		$entry = array(
			'recurrence_id' => $row->recurrence_id,
			'start'         => $row->datetime_start,
			'start_gmt'     => $row->datetime_start_gmt,
			'end_gmt'       => $row->datetime_end_gmt,
			// Cancelled occurrences must be tellable apart from scheduled
			// ones in a history export.
			'status'        => $row->status,
		);

		$occurrences[ $row->series_post_id . '|' . $row->recurrence_id ] = $entry;
		$by_event[ (int) $row->series_post_id ][]                        = $entry;
	}

	$map = array();
	foreach ( (array) $mapping_rows as $row ) {
		$map[ (int) $row->comment_id ] = $row->series_post_id . '|' . $row->recurrence_id;
	}

	return array(
		'map'         => $map,
		'occurrences' => $occurrences,
		'by_event'    => $by_event,
	);
}

/**
 * Users keyed by ID, fetched in one query.
 *
 * @param int[] $user_ids User IDs.
 *
 * @return array<int, \WP_User>
 */
function get_users_by_id( array $user_ids ): array {
	if ( empty( $user_ids ) ) {
		return array();
	}

	$users = array();

	// `blog_id => 0` looks the IDs up network-wide: someone can have RSVP'd
	// to this group's event without holding a role on the site, and their
	// RSVP row should still carry their name.
	foreach ( get_users( array(
		'include' => $user_ids, 'blog_id' => 0,
	) ) as $user ) {
		$users[ (int) $user->ID ] = $user;
	}

	return $users;
}

/**
 * Stable, non-identifying label for an anonymous RSVP.
 *
 * Salted so the token can't be reversed to a comment ID, but deterministic so
 * the same RSVP gets the same token on every export.
 *
 * @param int $comment_id The RSVP comment ID.
 */
function anonymous_token( int $comment_id ): string {
	return 'anonymous-' . substr( hash( 'sha256', $comment_id . wp_salt() ), 0, 12 );
}

/**
 * Flatten the export data into a CSV file body.
 *
 * @param array         $data    Export data from `collect_export_data()`.
 * @param string[]|null $columns Column names to emit, in canonical order.
 *                               Null means all of CSV_COLUMNS.
 */
function build_csv( array $data, ?array $columns = null ): string {
	$columns = $columns ?? CSV_COLUMNS;

	// UTF-8 BOM so Excel detects the encoding.
	$csv = "\xEF\xBB\xBF" . csv_line( $columns );

	foreach ( $data['events'] as $event ) {
		foreach ( csv_rows_for_event( $event ) as $cells ) {
			$line = array();

			foreach ( $columns as $column ) {
				$line[] = $cells[ $column ];
			}

			$csv .= csv_line( $line );
		}
	}

	return $csv;
}

/**
 * The CSV rows for one event, in file order.
 *
 * A recurring series is walked occurrence by occurrence rather than RSVP by
 * RSVP, so a date nobody signed up for still gets a row instead of dropping
 * out of the history. RSVPs with no occurrence of their own — a series that
 * predates the recurring-events plugin — follow the occurrence rows.
 *
 * @param array $event One event from `collect_export_data()`.
 *
 * @return array<int, array<string, string|int>>
 */
function csv_rows_for_event( array $event ): array {
	$rows = array();

	if ( empty( $event['occurrences'] ) ) {
		foreach ( empty( $event['rsvps'] ) ? array( null ) : $event['rsvps'] as $rsvp ) {
			$rows[] = csv_row_cells( $event, $rsvp );
		}

		return $rows;
	}

	$rsvps_by_occurrence = array();
	$unmapped            = array();

	foreach ( $event['rsvps'] as $rsvp ) {
		if ( '' === $rsvp['occurrence_id'] ) {
			$unmapped[] = $rsvp;
		} else {
			$rsvps_by_occurrence[ $rsvp['occurrence_id'] ][] = $rsvp;
		}
	}

	foreach ( $event['occurrences'] as $occurrence ) {
		$occurrence_rsvps = $rsvps_by_occurrence[ $occurrence['recurrence_id'] ] ?? array( null );

		foreach ( $occurrence_rsvps as $rsvp ) {
			$rows[] = csv_row_cells( $event, $rsvp, $occurrence );
		}
	}

	foreach ( $unmapped as $rsvp ) {
		$rows[] = csv_row_cells( $event, $rsvp );
	}

	return $rows;
}

/**
 * The full set of CSV cells for one event/RSVP pair, keyed by column name.
 *
 * Zero-RSVP events pass a null RSVP and get blank RSVP cells, so they stay
 * visible in the file.
 *
 * @param array      $event      One event from `collect_export_data()`.
 * @param array|null $rsvp       One of its RSVPs, or null for the event-only row.
 * @param array|null $occurrence The occurrence this row belongs to, if any.
 *
 * @return array<string, string|int>
 */
function csv_row_cells( array $event, ?array $rsvp, ?array $occurrence = null ): array {
	// The count columns describe whatever the row is about: an occurrence on
	// a recurring series, the event otherwise. An RSVP on a series with no
	// occurrence of its own is about neither, so it leaves them blank instead
	// of repeating series totals that any sum over the file would then
	// double-count.
	if ( $occurrence ) {
		$counts = $occurrence['counts'];
	} elseif ( empty( $event['occurrences'] ) ) {
		$counts = $event['counts'];
	} else {
		$counts = array(
			'attending'     => '',
			'waiting_list'  => '',
			'not_attending' => '',
			'checked_in'    => '',
			'walk_ins'      => '',
		);
	}

	$checked_in = $rsvp['checked_in'] ?? null;

	return array(
		'event_id'             => $event['id'],
		'event_title'          => esc_csv_cell( $event['title'] ),
		'event_start_gmt'      => $event['start_gmt'],
		'event_end_gmt'        => $event['end_gmt'],
		'venue'                => esc_csv_cell( $event['venue'] ),
		'organiser'            => esc_csv_cell( $event['organiser'] ),
		'attending_count'      => $counts['attending'],
		'waiting_list_count'   => $counts['waiting_list'],
		'not_attending_count'  => $counts['not_attending'],
		'occurrence_start_gmt' => $occurrence['start_gmt'] ?? $rsvp['occurrence_start_gmt'] ?? '',
		'occurrence_end_gmt'   => $occurrence['end_gmt'] ?? $rsvp['occurrence_end_gmt'] ?? '',
		'attendee_name'        => esc_csv_cell( $rsvp['attendee_name'] ?? '' ),
		'attendee_login'       => esc_csv_cell( $rsvp['attendee_login'] ?? '' ),
		'rsvp_status'          => $rsvp['status'] ?? '',
		'rsvp_timestamp_gmt'   => $rsvp['timestamp_gmt'] ?? '',
		'rsvp_guests'          => $rsvp['guests'] ?? '',
		'checked_in_count'     => $counts['checked_in'] ?? '',
		'checked_in'           => null === $checked_in ? '' : ( $checked_in ? 'yes' : 'no' ),
		'walk_ins_without_account' => $counts['walk_ins'] ?? '',
	);
}

/**
 * One CSV record, with every field quoted.
 *
 * Quoting unconditionally — rather than only when the value contains a comma,
 * as `fputcsv()` does — keeps each value in one field whichever delimiter the
 * reader picks, and `;` is the default in several locales. That's what stops
 * a cell from being re-split into a formula, so the escaping itself only has
 * to look at the start of the value.
 *
 * Quotes are doubled per RFC 4180; nothing is backslash-escaped, since strict
 * readers treat a backslash as data.
 *
 * @param array $fields Field values, already passed through `esc_csv_cell()`.
 */
function csv_line( array $fields ): string {
	$quoted = array();

	foreach ( $fields as $field ) {
		$quoted[] = '"' . str_replace( '"', '""', (string) $field ) . '"';
	}

	return implode( ',', $quoted ) . "\n";
}

/**
 * Neutralise spreadsheet formula injection in a CSV cell.
 *
 * A leading formula trigger (`=`, `+`, `-`, `@`) gets an apostrophe, looking
 * past any leading whitespace a spreadsheet would trim away. Triggers further
 * into the value are left alone: `csv_line()` quotes every field, so no
 * delimiter choice can promote one to the start of a cell, and escaping them
 * the way CampTix's `esc_csv()` does would rewrite ordinary titles such as
 * `WordPress - Istanbul` or `Meetup @ Venue`.
 *
 * @param string $value Cell value.
 */
function esc_csv_cell( string $value ): string {
	if ( '' === $value || is_numeric( $value ) ) {
		return $value;
	}

	$first = mb_substr( ltrim( $value ), 0, 1 );

	return in_array( $first, array( '=', '+', '-', '@' ), true ) ? "'" . $value : $value;
}
