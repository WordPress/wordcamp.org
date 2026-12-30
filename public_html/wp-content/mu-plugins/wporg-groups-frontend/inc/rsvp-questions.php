<?php
/**
 * Per-event custom registration questions.
 *
 * Organizers define a short list of questions on an event; attendees answer
 * them when they RSVP. Deliberately minimal for a first pass — every question
 * is a single-line text field, and the count is capped so this stays a couple
 * of extra questions at signup rather than a form builder.
 *
 * Storage follows GatherPress's own RSVP custom fields, so the data is shaped
 * the way GatherPress reads, validates and uninstalls it:
 *
 *   - **Questions** are one form schema, `SCHEMA_ID`, inside the event's
 *     `gatherpress_rsvp_form_schemas` post meta. Each question is a field keyed
 *     by its id. Schemas from RSVP Form blocks in the same meta are left alone.
 *   - **Answers** are `gatherpress_custom_{question id}` comment meta on the
 *     GatherPress RSVP comment. Keeping them on the comment means cancelling
 *     an RSVP takes the answers with it, and no orphaned answers survive the
 *     RSVP they belong to.
 *
 * GatherPress only validates and saves custom fields on its open-RSVP form
 * route, which group sites switch off. RSVPs go through our own route in
 * `rest.php` instead, which validates and stores the answers itself.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\RSVP_Questions;

defined( 'WPINC' ) || die();

use GatherPress\Core\Event\Event;
use GatherPress\Core\Rsvp\Rsvp;

use function WordCamp\Groups\Frontend\Defaults\get_event_venue_post_id;
use function WordCamp\Groups\Frontend\RSVP_Window\check_rsvp;

const SCHEMAS_META       = 'gatherpress_rsvp_form_schemas';
const ANSWER_META_PREFIX = 'gatherpress_custom_';

/**
 * Our form's key in `gatherpress_rsvp_form_schemas`. Block-derived schemas are
 * keyed `form_N` or `N_form_M`, so this can never collide with one.
 */
const SCHEMA_ID = 'wporg_groups';

/**
 * Hard cap on questions per event. Meetup.com's own profile questions cap at
 * three; five leaves room for the common set (company, dietary needs, t-shirt
 * size) without turning the RSVP into a form.
 */
const MAX_QUESTIONS = 5;

/**
 * Cap on a single answer's length. Long enough for a sentence or two, short
 * enough that the attendee list stays readable.
 */
const MAX_ANSWER_LENGTH = 500;

/**
 * ID of the built-in question a hybrid event asks.
 */
const ATTENDANCE_MODE_ID = 'attendance_mode';

/**
 * Hook the guard on GatherPress's own RSVP route, and keep our schema when
 * GatherPress rebuilds the schemas on save.
 */
function bootstrap(): void {
	add_filter( 'rest_endpoints', __NAMESPACE__ . '\guard_gatherpress_rsvp_route' );
	add_filter( 'gpre_rsvp_allowed', __NAMESPACE__ . '\guard_recurring_rsvp_route', 10, 3 );
	add_filter( 'gatherpress_rsvp_form_schemas', __NAMESPACE__ . '\keep_schema', 10, 2 );
}

/**
 * Carry our schema over when GatherPress rebuilds an event's schemas.
 *
 * GatherPress derives the whole `gatherpress_rsvp_form_schemas` meta from the
 * post's RSVP Form blocks on every save. Our questions aren't blocks, so
 * without this an event edited in wp-admin would lose them.
 *
 * @param array $schemas Schemas derived from the post's RSVP Form blocks.
 * @param int   $post_id The post being saved.
 * @return array The schemas to store.
 */
function keep_schema( array $schemas, int $post_id ): array {
	$stored = get_post_meta( $post_id, SCHEMAS_META, true );

	if ( is_array( $stored ) && isset( $stored[ SCHEMA_ID ] ) ) {
		$schemas[ SCHEMA_ID ] = $stored[ SCHEMA_ID ];
	}

	return $schemas;
}

/**
 * Stop GatherPress's `/gatherpress/v1/event/rsvp` route being used to attend an
 * event while skipping its required questions.
 *
 * Our own `wporg-groups/v1/event/{id}/rsvp` validates the answers, but
 * GatherPress's route stays registered and accepts any logged-in member, so
 * without this the "required" flag is only a front-end suggestion.
 *
 * The permission callback is wrapped rather than replaced, so GatherPress's own
 * token/membership checks still run. Only the case that can produce bad data is
 * refused — attending an event with unanswered required questions. Cancelling,
 * events without questions, and members whose stored answers already satisfy
 * the questions all pass through untouched.
 *
 * @param array $endpoints Registered REST endpoints.
 * @return array Filtered endpoints.
 */
function guard_gatherpress_rsvp_route( array $endpoints ): array {
	$route = '/gatherpress/v1/event/rsvp';

	if ( empty( $endpoints[ $route ] ) ) {
		return $endpoints;
	}

	foreach ( $endpoints[ $route ] as $index => $handler ) {
		if ( ! isset( $handler['permission_callback'] ) ) {
			continue;
		}

		$original = $handler['permission_callback'];

		$endpoints[ $route ][ $index ]['permission_callback'] = static function ( $request ) use ( $original ) {
			$allowed = call_user_func( $original, $request );

			if ( true !== $allowed ) {
				return $allowed;
			}

			$in_window = check_rsvp(
				(int) $request->get_param( 'post_id' ),
				sanitize_key( (string) $request->get_param( 'status' ) ),
				(int) $request->get_param( 'user_id' )
			);

			if ( true !== $in_window ) {
				return $in_window;
			}

			return rsvp_answers_satisfied( $request );
		};
	}

	return $endpoints;
}

/**
 * Whether a GatherPress RSVP request would leave required questions unanswered.
 *
 * @param \WP_REST_Request $request The RSVP request.
 * @return true|\WP_Error True when the request is fine to proceed.
 */
function rsvp_answers_satisfied( $request ) {
	return check_answers(
		(int) $request->get_param( 'post_id' ),
		sanitize_key( (string) $request->get_param( 'status' ) ),
		(int) $request->get_param( 'user_id' )
	);
}

/**
 * Hold the recurring events route's RSVP to the same required questions.
 *
 * It runs once the date is in context, so the answers checked are the ones
 * stored on that date's RSVP.
 *
 * @param true|\WP_Error $allowed Whether another check already refused it.
 * @param int            $post_id Series post ID.
 * @param string         $status  Requested RSVP status.
 * @return true|\WP_Error True when the RSVP may be saved.
 */
function guard_recurring_rsvp_route( $allowed, int $post_id, string $status ) {
	return true === $allowed ? check_answers( $post_id, $status ) : $allowed;
}

/**
 * Whether an RSVP would leave required questions unanswered.
 *
 * @param int    $post_id Event post ID.
 * @param string $status  Requested RSVP status.
 * @param int    $user_id User the RSVP is for. Defaults to the current user.
 * @return true|\WP_Error True when the RSVP is fine to proceed.
 */
function check_answers( int $post_id, string $status, int $user_id = 0 ) {
	if ( ! in_array( $status, array( 'attending', 'waiting_list' ), true ) ) {
		return true;
	}

	$questions = $post_id ? get_rsvp_questions( $post_id ) : array();

	if ( ! $questions ) {
		return true;
	}

	$user_id = $user_id ? $user_id : get_current_user_id();
	$missing = get_missing_required( $questions, get_user_answers( $post_id, $user_id ) );

	if ( ! $missing ) {
		return true;
	}

	return new \WP_Error(
		'wporg_groups_missing_answers',
		sprintf(
			/* translators: %s: comma-separated list of question labels. */
			__( 'Please answer: %s', 'wordcamporg' ),
			implode( ', ', $missing )
		),
		array( 'status' => 400 )
	);
}

/**
 * The questions defined on an event, in display order.
 *
 * @param int $event_id Event post ID.
 * @return array List of `array{id:string, label:string, required:bool}`.
 */
function get_questions( int $event_id ): array {
	$schemas = get_post_meta( $event_id, SCHEMAS_META, true );
	$fields  = $schemas[ SCHEMA_ID ]['fields'] ?? null;

	if ( ! is_array( $fields ) ) {
		return array();
	}

	$questions = array();

	foreach ( $fields as $id => $field ) {
		if ( is_array( $field ) ) {
			$questions[] = array(
				'id'       => (string) $id,
				'label'    => $field['label'] ?? '',
				'required' => $field['required'] ?? false,
			);
		}
	}

	return sanitize_questions( $questions );
}

/**
 * Everything an event asks when someone RSVPs: the built-in question, then the organizer's own.
 *
 * Kept apart from `get_questions()`, which also fills the organizer's question editor.
 *
 * @param int $event_id Event post ID.
 * @return array List of questions; one with `options` takes only those answers.
 */
function get_rsvp_questions( int $event_id ): array {
	$questions = get_questions( $event_id );

	if ( is_hybrid_event( $event_id ) ) {
		array_unshift(
			$questions,
			array(
				'id'           => ATTENDANCE_MODE_ID,
				'label'        => __( 'How will you attend?', 'wordcamporg' ),
				'answer_label' => _x( 'Attending', 'label before "In person" or "Online"', 'wordcamporg' ),
				'required'     => true,
				'options'      => get_attendance_modes(),
			)
		);
	}

	return $questions;
}

/**
 * The ways to attend a hybrid event.
 *
 * @return array<string, string> Stored value => label.
 */
function get_attendance_modes(): array {
	return array(
		'in_person' => __( 'In person', 'wordcamporg' ),
		'online'    => __( 'Online', 'wordcamporg' ),
	);
}

/**
 * Whether an event has a venue and is also online.
 *
 * @param int $event_id Event post ID.
 */
function is_hybrid_event( int $event_id ): bool {
	return ( new Event( $event_id ) )->is_online() && get_event_venue_post_id( $event_id );
}

/**
 * How many of the given RSVPs are for each way to attend.
 *
 * @param int[] $comment_ids RSVP comment IDs.
 * @return array<string, int> Stored value => count, with RSVPs that have no answer under `''`.
 */
function count_attendance_modes( array $comment_ids ): array {
	$counts = array_fill_keys( array_keys( get_attendance_modes() ), 0 ) + array( '' => 0 );

	foreach ( $comment_ids as $comment_id ) {
		$mode = get_answers( (int) $comment_id )[ ATTENDANCE_MODE_ID ] ?? '';

		++$counts[ isset( $counts[ $mode ] ) ? $mode : '' ];
	}

	return $counts;
}

/**
 * Persist an event's questions, replacing whatever was there before.
 *
 * @param int   $event_id Event post ID.
 * @param mixed $raw      Raw question list from the request.
 */
function save_questions( int $event_id, $raw ): void {
	$questions = sanitize_questions( $raw );
	$schemas   = get_post_meta( $event_id, SCHEMAS_META, true );
	$schemas   = is_array( $schemas ) ? $schemas : array();

	unset( $schemas[ SCHEMA_ID ] );

	if ( $questions ) {
		$schemas[ SCHEMA_ID ] = build_schema( $questions );
	}

	if ( empty( $schemas ) ) {
		delete_post_meta( $event_id, SCHEMAS_META );
		return;
	}

	update_post_meta( $event_id, SCHEMAS_META, $schemas );
}

/**
 * Turn a question list into a GatherPress form schema.
 *
 * Fields have the shape GatherPress extracts from Form Field blocks, so its
 * own validation and sanitizing work on them unchanged. Every question is a
 * single-line text field for now.
 *
 * @param array $questions Sanitized question list.
 * @return array A schema for `gatherpress_rsvp_form_schemas`.
 */
function build_schema( array $questions ): array {
	$fields = array();

	foreach ( $questions as $question ) {
		$fields[ $question['id'] ] = array(
			'name'        => $question['id'],
			'type'        => 'text',
			'required'    => $question['required'],
			'label'       => $question['label'],
			'placeholder' => '',
		);
	}

	return array(
		'fields' => $fields,
		'hash'   => wp_hash( (string) wp_json_encode( $fields ) ),
	);
}

/**
 * Normalise a raw question list: drop unlabelled entries, assign ids to new
 * ones, and enforce `MAX_QUESTIONS`.
 *
 * @param mixed $raw Raw question list.
 * @return array Sanitized questions.
 */
function sanitize_questions( $raw ): array {
	if ( ! is_array( $raw ) ) {
		return array();
	}

	$questions = array();
	$used_ids  = array();

	foreach ( $raw as $question ) {
		if ( ! is_array( $question ) ) {
			continue;
		}

		$label = sanitize_text_field( (string) ( $question['label'] ?? '' ) );
		if ( '' === trim( $label ) ) {
			continue;
		}

		$id = sanitize_key( (string) ( $question['id'] ?? '' ) );
		if ( '' === $id || isset( $used_ids[ $id ] ) ) {
			$id = next_question_id( $used_ids );
		}
		$used_ids[ $id ] = true;

		$questions[] = array(
			'id'       => $id,
			'label'    => $label,
			'required' => ! empty( $question['required'] ),
		);

		if ( count( $questions ) >= MAX_QUESTIONS ) {
			break;
		}
	}

	return $questions;
}

/**
 * Mint an id for a question the organizer just added.
 *
 * Random rather than sequential on purpose: answers are stored against the
 * question id, so an id must never be reused. A counter would hand `q1` back
 * out after the first question was deleted, and the previous attendees'
 * answers to the old `q1` would resurface under the new question's label.
 *
 * @param array $used_ids Map of ids already taken in this set.
 */
function next_question_id( array $used_ids ): string {
	do {
		$id = 'q' . substr( md5( uniqid( '', true ) ), 0, 8 );
	} while ( isset( $used_ids[ $id ] ) );

	return $id;
}

/**
 * Filter a raw answer map down to the questions the event actually asks.
 *
 * A key that is **present but blank** is kept as `''` — that's how the caller
 * tells "the attendee cleared this answer" apart from "this question wasn't
 * submitted at all", which `merge_answers()` then treats differently. Keys the
 * request didn't mention are dropped entirely.
 *
 * @param array $questions Sanitized question list.
 * @param mixed $raw       Raw `question id => answer` map from the request.
 * @return array Sanitized `question id => answer` map of submitted keys only.
 */
function sanitize_answers( array $questions, $raw ): array {
	if ( ! is_array( $raw ) ) {
		return array();
	}

	$answers = array();

	foreach ( $questions as $question ) {
		if ( ! array_key_exists( $question['id'], $raw ) ) {
			continue;
		}

		$value = trim( sanitize_text_field( (string) $raw[ $question['id'] ] ) );

		if ( isset( $question['options'] ) && ! isset( $question['options'][ $value ] ) ) {
			$value = '';
		}

		$answers[ $question['id'] ] = mb_substr( $value, 0, MAX_ANSWER_LENGTH );
	}

	return $answers;
}

/**
 * Apply a submitted answer map on top of what's already stored.
 *
 * Only the questions the request actually mentioned are touched, so a client
 * that renders a stale form — or any caller that omits the field — can't wipe
 * answers it never showed. A submitted blank is an explicit clear.
 *
 * @param array $stored    Currently stored `question id => answer` map.
 * @param array $submitted Sanitized submitted map (blanks preserved).
 * @return array The resulting map.
 */
function merge_answers( array $stored, array $submitted ): array {
	foreach ( $submitted as $id => $value ) {
		if ( '' === $value ) {
			unset( $stored[ $id ] );
			continue;
		}

		$stored[ $id ] = $value;
	}

	return $stored;
}

/**
 * Whether a question has an answer.
 *
 * Deliberately not `empty()`: an answer of `"0"` is a real answer (a count, a
 * guest number, a size), and `empty( '0' )` is true in PHP while the browser
 * treats the same string as filled in — so the two ends would disagree about
 * whether a required question had been answered.
 *
 * @param array  $answers Answer map.
 * @param string $id      Question ID.
 */
function has_answer( array $answers, string $id ): bool {
	return isset( $answers[ $id ] ) && '' !== $answers[ $id ];
}

/**
 * Labels of the required questions left unanswered.
 *
 * @param array $questions Sanitized question list.
 * @param array $answers   Sanitized answer map.
 * @return string[] Labels of the missing answers, in question order.
 */
function get_missing_required( array $questions, array $answers ): array {
	$missing = array();

	foreach ( $questions as $question ) {
		if ( $question['required'] && ! has_answer( $answers, $question['id'] ) ) {
			$missing[] = $question['label'];
		}
	}

	return $missing;
}

/**
 * Store the answers on an RSVP, replacing whatever was there before.
 *
 * Answers not in the map are deleted, so an empty map clears them all.
 *
 * @param int   $comment_id RSVP comment ID.
 * @param array $answers    Sanitized answer map.
 */
function save_answers( int $comment_id, array $answers ): void {
	foreach ( array_keys( get_answers( $comment_id ) ) as $id ) {
		if ( ! isset( $answers[ $id ] ) ) {
			delete_comment_meta( $comment_id, ANSWER_META_PREFIX . $id );
		}
	}

	foreach ( $answers as $id => $answer ) {
		update_comment_meta( $comment_id, ANSWER_META_PREFIX . $id, $answer );
	}
}

/**
 * The answers stored on a single RSVP.
 *
 * @param int $comment_id RSVP comment ID.
 * @return array `question id => answer` map.
 */
function get_answers( int $comment_id ): array {
	$answers = array();

	foreach ( get_comment_meta( $comment_id ) as $key => $values ) {
		if ( str_starts_with( $key, ANSWER_META_PREFIX ) ) {
			$answers[ substr( $key, strlen( ANSWER_META_PREFIX ) ) ] = (string) maybe_unserialize( $values[0] );
		}
	}

	return $answers;
}

/**
 * An RSVP's answers paired with the question labels, ready to display.
 *
 * Questions the attendee skipped, and answers to questions the organizer has
 * since deleted, are both left out.
 *
 * @param int   $comment_id RSVP comment ID.
 * @param array $questions  Sanitized question list for the event.
 * @return array List of `array{label:string, answer:string}`.
 */
function get_labelled_answers( int $comment_id, array $questions ): array {
	$answers  = get_answers( $comment_id );
	$labelled = array();

	foreach ( $questions as $question ) {
		if ( ! has_answer( $answers, $question['id'] ) ) {
			continue;
		}

		$answer = (string) $answers[ $question['id'] ];

		$labelled[] = array(
			'label'  => $question['answer_label'] ?? $question['label'],
			'answer' => $question['options'][ $answer ] ?? $answer,
		);
	}

	return $labelled;
}

/**
 * Whether the current user may see other attendees' answers.
 *
 * Answers can hold things attendees would not post publicly (dietary needs,
 * accessibility requirements), so they're limited to the people who need them
 * to run the event: whoever can edit it.
 *
 * @param int $event_id Event post ID.
 */
function current_user_can_view_answers( int $event_id ): bool {
	return current_user_can( 'edit_post', $event_id );
}

/**
 * The current user's own answers for an event, for prefilling the RSVP form.
 *
 * @param int $event_id Event post ID.
 * @param int $user_id  User ID.
 * @return array `question id => answer` map.
 */
function get_user_answers( int $event_id, int $user_id ): array {
	if ( ! $user_id || ! class_exists( Rsvp::class ) ) {
		return array();
	}

	$rsvp       = ( new Rsvp( $event_id ) )->get( $user_id );
	$comment_id = (int) ( $rsvp['comment_id'] ?? 0 );

	return $comment_id ? get_answers( $comment_id ) : array();
}
