<?php
/**
 * Server-side rendering for the wporg/event-rsvp block.
 *
 * @package WordCamp\Groups\Frontend
 */

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Status as Event_Status;
use GatherPress\Core\Rsvp\Rsvp;

use function WordCamp\Groups\Frontend\Check_In\count_people;
use function WordCamp\Groups\Frontend\Check_In\get_attended_records;
use function WordCamp\Groups\Frontend\Member_Bans\get_message as get_banned_message;
use function WordCamp\Groups\Frontend\Member_Bans\is_banned;
use function WordCamp\Groups\Frontend\RSVP_Labels\get_count_formats;
use function WordCamp\Groups\Frontend\RSVP_Labels\get_count_label;
use function WordCamp\Groups\Frontend\RSVP_Labels\get_modal_title_formats;
use function WordCamp\Groups\Frontend\RSVP_Labels\get_modal_title_label;
use function WordCamp\Groups\Frontend\RSVP_Labels\get_waiting_formats;
use function WordCamp\Groups\Frontend\RSVP_Labels\get_waiting_label;
use function WordCamp\Groups\Frontend\RSVP_Questions\current_user_can_view_answers;
use function WordCamp\Groups\Frontend\RSVP_Questions\get_labelled_answers;
use function WordCamp\Groups\Frontend\RSVP_Questions\get_questions;
use function WordCamp\Groups\Frontend\RSVP_Questions\get_user_answers;
use function WordCamp\Groups\Frontend\RSVP_Window\get_state as get_rsvp_window_state;
use function WordCamp\Groups\Frontend\RSVP_Window\get_window as get_rsvp_window;
use function WordCamp\Groups\Frontend\RSVP_Window\get_unavailable_message;

use const WordCamp\Groups\Frontend\RSVP_Questions\MAX_ANSWER_LENGTH;

$event_post_id = ! empty( $block->context['postId'] )
	? (int) $block->context['postId']
	: ( get_the_ID() ?: get_queried_object_id() );

if ( ! $event_post_id || ! post_type_supports( (string) get_post_type( $event_post_id ), 'gatherpress-rsvp' ) ) {
	return;
}

if ( ! is_preview() && 'publish' !== get_post_status( $event_post_id ) ) {
	return;
}

// The roster follows the event's password gate. Unconditional: `preview` is
// a plain query var any visitor can set, so it must not relax this.
if ( post_password_required( $event_post_id ) ) {
	return;
}

$event     = new Event( $event_post_id );
$rsvp      = new Rsvp( $event_post_id );
$is_past   = $event->has_event_past();
$is_login  = is_user_logged_in();
$is_member = $is_login && is_user_member_of_blog();
$is_banned = $is_login && ! $is_member && is_banned( get_current_user_id() );

// A canceled event takes no RSVPs either; both RSVP routes refuse them.
$is_canceled = ( new Event_Status( $event_post_id ) )->is_canceled();
$is_closed   = $is_past || $is_canceled;

// Outside the event's RSVP window, attending is refused but cancelling isn't (#2397).
$rsvp_window    = $is_closed ? '' : get_rsvp_window_state( $event_post_id );
$window_message = $is_closed ? '' : get_unavailable_message( $event_post_id );

$responses = $rsvp->responses();
$attending = $responses['attending'] ?? array(
	'records' => array(),
	'count'   => 0,
);
$records   = $attending['records'] ?? array();
$count     = (int) ( $attending['count'] ?? 0 );

$waiting_count = (int) ( $responses['waiting_list']['count'] ?? 0 );
$capacity      = (int) get_post_meta( $event_post_id, 'gatherpress_capacity', true );
$guest_limit   = (int) get_post_meta( $event_post_id, 'gatherpress_guest_limit', true );

// A past event reports who attended, counted the way the attendee list counts
// them, so the card and the list show the same number (#2501). Its waiting
// list and capacity no longer mean anything, and "Full" would be RSVP talk.
if ( $is_past ) {
	$records       = get_attended_records( $event_post_id, $records );
	$count         = count_people( $records );
	$waiting_count = 0;
	$capacity      = 0;
}

$current_status = 'no_status';
$current_guests = 0;
if ( $is_login ) {
	$user_rsvp      = $rsvp->get( get_current_user_id() );
	$current_status = $user_rsvp['status'] ?? 'no_status';
	$current_guests = 'attending' === $current_status ? (int) ( $user_rsvp['guests'] ?? 0 ) : 0;
}

// The names on the waiting list are for the people running the event, like
// the answers below. Everyone else sees only how many are waiting.
$can_view_roster = current_user_can_view_answers( $event_post_id );
$waiting_records = array();
if ( $waiting_count && $can_view_roster ) {
	$waiting_records = $responses['waiting_list']['records'] ?? array();

	// Queue order, which is the order `Rsvp::check_waiting_list()` promotes in.
	// RSVPs made in the same second stay in the order they came in.
	usort(
		$waiting_records,
		static fn( array $a, array $b ): int => array( $a['timestamp'], $a['commentId'] ) <=> array( $b['timestamp'], $b['commentId'] )
	);
}

$listed_records = array_merge( $records, $waiting_records );

// Prime the usermeta cache for every attendee in one query — the modal
// below lists all of them (not just the visible avatars), so without this
// each attendee's bio is otherwise a separate DB round trip.
$attendee_user_ids = array_filter( wp_list_pluck( $listed_records, 'userId' ) );
if ( $attendee_user_ids ) {
	update_meta_cache( 'user', $attendee_user_ids );
}

// Custom registration questions. Answers hold things attendees wouldn't post
// publicly (dietary needs, accessibility requirements), so they're only
// rendered for organizers.
$questions        = get_questions( $event_post_id );
$can_view_answers = $questions && $can_view_roster;
$own_answers      = ( $questions && $is_login ) ? get_user_answers( $event_post_id, get_current_user_id() ) : array();

// Same treatment for the answers, which live in commentmeta on each RSVP.
// GatherPress primes this incidentally while *building* `responses()`, but
// that result is object-cached for 15 minutes — on a cache hit the loop never
// runs and the reads below would be one query per attendee.
if ( $can_view_answers ) {
	$attendee_comment_ids = array_filter( wp_list_pluck( $listed_records, 'commentId' ) );
	if ( $attendee_comment_ids ) {
		update_meta_cache( 'comment', $attendee_comment_ids );
	}
}

$to_attendee = static function ( array $record ) use ( $can_view_answers, $questions ): array {
	$bio = '';
	if ( ! empty( $record['userId'] ) ) {
		$bio = get_the_author_meta( 'description', (int) $record['userId'] );
		$bio = wp_trim_words( $bio, 20, "\u{2026}" );
	}

	return array(
		'userId'  => (int) $record['userId'],
		'name'    => $record['name'] ?? '',
		'photo'   => $record['photo'] ?? '',
		'profile' => $record['profile'] ?? '',
		'guests'  => (int) ( $record['guests'] ?? 0 ),
		'bio'     => $bio,
		'answers' => $can_view_answers
			? get_labelled_answers( (int) ( $record['commentId'] ?? 0 ), $questions )
			: array(),
	);
};

$attendees         = array_map( $to_attendee, $records );
$waiting_attendees = array_map( $to_attendee, $waiting_records );

// Show at most $max_avatars avatars; the remaining $overflow_count is
// rendered as a "+N" pill, and the modal lists every attendee. Five avatars
// fit on one line at any card width — more would wrap onto a second row.
$max_avatars      = 5;
$overflow_count   = max( 0, count( $attendees ) - $max_avatars );
$event_title      = get_the_title( $event_post_id );
$is_attending     = 'attending' === $current_status;
$is_waiting       = 'waiting_list' === $current_status;
$has_response     = $is_attending || $is_waiting;
$is_full          = $capacity > 0 && $count >= $capacity;
$has_no_attendees = 0 === $count;
$modal_title      = get_modal_title_label( $count, $event_title );

// Both the count line and the formats the view module re-renders it from come
// out of `inc/rsvp-labels.php`, so the wording lives in one place. See
// `getCountParts()` in view.js for the browser-side half of the branching.
$count_label        = get_count_label( $count, $is_attending, $is_past );
$waiting_line_label = get_waiting_label( $waiting_count, $is_full );

$rsvp_labels = array_merge(
	get_count_formats(),
	get_waiting_formats(),
	get_modal_title_formats(),
	array(
		'loading'                    => "\u{2026}",
		'joinWaitingList'            => __( 'Join waiting list', 'wordcamporg' ),
		'leaveWaitingList'           => _x( 'Leave waiting list', 'button to give up a place on an event waiting list', 'wordcamporg' ),
		'rsvp'                       => __( 'Attend', 'wordcamporg' ),
		'rsvpNotOpen'                => __( 'Registration not open yet', 'wordcamporg' ),
		'rsvpClosed'                 => __( 'Registration closed', 'wordcamporg' ),
		'joinRsvp'                   => __( 'Join & attend', 'wordcamporg' ),
		'statusAttending'            => __( 'You are attending this event.', 'wordcamporg' ),
		'statusWaiting'              => __( "You're on the waiting list. If a spot opens up, you'll move to attending automatically.", 'wordcamporg' ),
		'statusNotAttending'         => __( 'You are not attending this event.', 'wordcamporg' ),
		'statusTitleAttending'       => __( "You're attending", 'wordcamporg' ),
		'statusTitleWaiting'         => __( "You're on the waiting list", 'wordcamporg' ),
		'statusHintWaiting'          => __( "If a spot opens up, you'll move to attending automatically.", 'wordcamporg' ),
		'confirmCancelAttending'     => __( 'This event is full, so you might not get your spot back.', 'wordcamporg' ),
		'confirmLeaveWaiting'        => __( "You'll lose your place in line.", 'wordcamporg' ),
		'keepSpot'                   => __( 'Keep my spot', 'wordcamporg' ),
		'stayOnList'                 => __( 'Stay on the list', 'wordcamporg' ),
		'cancelRsvp'                 => _x( 'Not attending', 'button to withdraw attendance from an event', 'wordcamporg' ),
		'attend'                     => __( 'Attend', 'wordcamporg' ),
		'emptyAttendees'             => __( 'No attendees yet. Be the first to attend!', 'wordcamporg' ),
		'rsvpSuccessAttending'       => __( 'You are now attending this event.', 'wordcamporg' ),
		'rsvpSuccessNotAttending'    => __( 'You are no longer attending this event.', 'wordcamporg' ),
		'rsvpSuccessWaitingList'     => __( 'You have joined the event waiting list.', 'wordcamporg' ),
		'rsvpSuccessLeftWaitingList' => __( 'You left the waiting list.', 'wordcamporg' ),
		'rsvpError'                  => __( 'Your attendance could not be updated. Please try again.', 'wordcamporg' ),
		'missingAnswers'             => __( 'Please answer the required questions.', 'wordcamporg' ),
		'answersSaved'               => __( 'Your answers have been saved.', 'wordcamporg' ),
		'guestsSaved'                => __( 'Your guest count has been saved.', 'wordcamporg' ),
		'rsvpUpdated'                => __( 'Your RSVP has been updated.', 'wordcamporg' ),
	)
);

// The SSR side of the same-named getters in view.js, picked by the same keys.
// The RSVP buttons only show before you respond, so their labels ignore the status.
$rsvp_button_label = $rsvp_labels[ $is_full ? 'joinWaitingList' : ( $is_member ? 'rsvp' : 'joinRsvp' ) ];
$modal_rsvp_label  = $rsvp_labels[ $is_full ? 'joinWaitingList' : 'attend' ];

$status_text  = $rsvp_labels[ $is_attending ? 'statusAttending' : ( $is_waiting ? 'statusWaiting' : 'statusNotAttending' ) ];
$status_title = $has_response ? $rsvp_labels[ $is_waiting ? 'statusTitleWaiting' : 'statusTitleAttending' ] : '';
$status_hint  = $is_waiting ? $rsvp_labels['statusHintWaiting'] : '';

$cancel_label   = $rsvp_labels[ $is_waiting ? 'leaveWaitingList' : 'cancelRsvp' ];
$keep_label     = $rsvp_labels[ $is_waiting ? 'stayOnList' : 'keepSpot' ];
$confirm_prompt = $rsvp_labels[ $is_waiting ? 'confirmLeaveWaiting' : 'confirmCancelAttending' ];

$is_unavailable = ! $has_response && '' !== $window_message;
if ( $is_unavailable ) {
	$rsvp_button_label = $rsvp_labels[ 'not_yet' === $rsvp_window ? 'rsvpNotOpen' : 'rsvpClosed' ];
	$modal_rsvp_label  = $rsvp_button_label;
}

$can_edit_guests    = $guest_limit > 0 && ! $is_waiting && '' === $window_message;
$show_guests_field  = $guest_limit > 0 && ! $is_banned && ! $is_waiting && ( $has_response || ! $is_full );
$is_guests_disabled = $has_response && '' !== $window_message;
$show_save_details  = $has_response && ( ! empty( $questions ) || $can_edit_guests );

$context = array(
	'postId'            => (int) $event_post_id,
	'isLoggedIn'        => $is_login,
	'isMember'          => $is_member,
	'isRsvpClosed'      => $is_closed,
	'isPast'            => $is_past,
	'currentUserStatus' => $current_status,
	'attendingCount'    => $count,
	'waitingCount'      => $waiting_count,
	'capacity'          => $capacity,
	'guestLimit'        => $guest_limit,
	'currentUserGuests' => $current_guests,
	'guestFormatOne'    => __( '+%s guest', 'wordcamporg' ),
	'guestFormatMany'   => __( '+%s guests', 'wordcamporg' ),
	'maxAvatars'        => $max_avatars,
	'eventTitle'        => $event_title,
	'loginUrl'          => wp_login_url( get_permalink( $event_post_id ) ),
	'apiBase'           => rest_url( 'gatherpress/v1/event' ),
	// A non-member's RSVP joins the group first; `source` records that it was by RSVPing.
	'joinApi'           => add_query_arg( 'source', 'rsvp', rest_url( 'wporg-groups/v1/members/join' ) ),
	'rsvpApi'           => rest_url( sprintf( 'wporg-groups/v1/event/%d/rsvp', $event_post_id ) ),
	'recurrenceId'      => '',
	'hasQuestions'      => ! empty( $questions ),
	'canViewAnswers'    => $can_view_answers,
	'canViewWaiting'    => $can_view_roster,
	'modalOpen'         => false,
	'confirmingCancel'  => false,
	'rsvpLoading'       => false,
	'rsvpNotice'        => '',
	'rsvpNoticeSuccess' => false,
	'rsvpNoticeError'   => false,
	'questionsError'    => '',
	'rsvpWindow'        => $rsvp_window,
	'rsvpUnavailable'   => $window_message,
	'rsvpOpensAt'       => 'not_yet' === $rsvp_window ? (int) get_rsvp_window( $event_post_id )['opens'] * 1000 : 0,
	'labels'            => $rsvp_labels,
);

// Register server-side state so Interactivity API directives can evaluate
// derived getters during SSR.
wp_interactivity_state(
	'wporg/event-rsvp',
	array(
		'isWaiting'         => $is_waiting,
		'hasResponse'       => $has_response,
		'hasNoAttendees'    => $has_no_attendees,
		'countLabel'        => $count_label,
		'waitingLabel'      => $waiting_line_label,
		'modalTitle'        => $modal_title,
		'isMember'          => $is_member,
		'rsvpButtonLabel'   => $rsvp_button_label,
		'statusText'        => $status_text,
		'statusTitle'       => $status_title,
		'statusHint'        => $status_hint,
		'modalRsvpLabel'    => $modal_rsvp_label,
		'cancelLabel'       => $cancel_label,
		'keepLabel'         => $keep_label,
		'confirmPrompt'     => $confirm_prompt,
		'isUnavailable'     => $is_unavailable,
		'isButtonDisabled'  => $is_unavailable,
		'canEditGuests'     => $can_edit_guests,
		'showGuestsField'   => $show_guests_field,
		'isGuestsDisabled'  => $is_guests_disabled,
		'showSaveDetails'   => $show_save_details,
	)
);

// One row of the attendee modal, shared by the attendee and waiting lists.
$print_attendee_row = static function ( array $attendee ): void {
	?>
	<a class="wporg-event-rsvp__attendee" href="<?php echo esc_url( $attendee['profile'] ); ?>" target="_blank" rel="noopener">
		<img
			class="wporg-event-rsvp__attendee-avatar"
			src="<?php echo esc_url( $attendee['photo'] ); ?>"
			alt=""
			width="48"
			height="48"
			loading="lazy"
		/>
		<div class="wporg-event-rsvp__attendee-info">
			<span class="wporg-event-rsvp__attendee-name"><?php echo esc_html( $attendee['name'] ); ?></span>
			<?php if ( ! empty( $attendee['guests'] ) ) : ?>
				<span class="wporg-event-rsvp__attendee-guests">
					<?php echo esc_html( sprintf( _n( '+%s guest', '+%s guests', $attendee['guests'], 'wordcamporg' ), number_format_i18n( $attendee['guests'] ) ) ); ?>
				</span>
			<?php endif; ?>
			<?php if ( ! empty( $attendee['bio'] ) ) : ?>
				<span class="wporg-event-rsvp__attendee-bio"><?php echo esc_html( $attendee['bio'] ); ?></span>
			<?php endif; ?>
			<?php foreach ( $attendee['answers'] as $answer ) : ?>
				<span class="wporg-event-rsvp__attendee-answer">
					<strong><?php echo esc_html( $answer['label'] ); ?>:</strong>
					<?php echo esc_html( $answer['answer'] ); ?>
				</span>
			<?php endforeach; ?>
		</div>
	</a>
	<?php
};

$wrapper_attributes = get_block_wrapper_attributes(
	array(
		'data-wp-interactive' => 'wporg/event-rsvp',
		'data-wp-context'     => wp_json_encode( $context ),
		'data-wp-init'        => 'callbacks.openWhenRsvpsOpen',
	)
);
?>
<div <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes escapes. ?>>

	<?php if ( ! $is_closed && $is_banned ) : ?>
		<p class="wporg-event-rsvp__banned"><?php echo esc_html( get_banned_message() ); ?></p>
	<?php elseif ( ! $is_closed ) : ?>
		<?php // Only an offer to RSVP. Once you have, the status panel below takes its place. ?>
		<div
			class="wp-block-button<?php echo $has_response ? ' is-hidden' : ''; ?><?php echo $is_unavailable ? ' is-style-outline' : ''; ?>"
			data-wp-class--is-hidden="state.hasResponse"
			data-wp-class--is-style-outline="state.isUnavailable"
		>
			<?php
			/*
			 * `aria-busy="true"` does two things: the theme's custom.css
			 * draws the loading spinner from it, and screen readers use it
			 * to announce the button as busy rather than unavailable.
			 */
			?>
			<button
				type="button"
				class="wp-block-button__link wp-element-button wporg-event-rsvp__button"
				data-wp-on--click="actions.handleRsvpButton"
				data-wp-text="state.rsvpButtonLabel"
				data-wp-bind--disabled="state.isButtonDisabled"
				data-wp-bind--aria-busy="context.rsvpLoading"
				<?php disabled( $is_unavailable ); ?>
			>
				<?php echo esc_html( $rsvp_button_label ); ?>
			</button>
		</div>
	<?php else : ?>
		<div class="wp-block-button is-style-outline">
			<button type="button" class="wp-block-button__link wp-element-button is-past" disabled>
				<?php echo $is_canceled ? esc_html__( 'Canceled', 'wordcamporg' ) : esc_html__( 'Past Event', 'wordcamporg' ); ?>
			</button>
		</div>
	<?php endif; ?>

	<?php if ( ! $is_closed && $is_login ) : ?>
		<?php
		/*
		 * Your RSVP as a status, with the ways to change it beside it. Being
		 * attending is not an action, so it isn't a button (#2058).
		 *
		 * Rendered for every signed-in visitor and hidden until they respond:
		 * RSVPing doesn't reload the page, so the panel has to already be in
		 * the DOM for `state.hasResponse` to reveal it.
		 */
		$confirm_prompt_id = 'wporg-event-rsvp-confirm-' . $event_post_id;
		?>
		<div
			class="wporg-event-rsvp__status<?php echo $has_response ? '' : ' is-hidden'; ?><?php echo $is_waiting ? ' is-waiting' : ''; ?>"
			data-wp-class--is-hidden="!state.hasResponse"
			data-wp-class--is-waiting="state.isWaiting"
			tabindex="-1"
		>
			<p class="wporg-event-rsvp__status-title">
				<svg class="wporg-event-rsvp__status-icon is-attending-icon" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false">
					<circle cx="12" cy="12" r="12" />
					<path d="M7 12.4l3.2 3.1L17 8.8" />
				</svg>
				<svg class="wporg-event-rsvp__status-icon is-waiting-icon" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false">
					<circle cx="12" cy="12" r="11" />
					<path d="M12 7v5.2l3.2 2" />
				</svg>
				<span data-wp-text="state.statusTitle"><?php echo esc_html( $status_title ); ?></span>
			</p>
			<p
				class="wporg-event-rsvp__status-hint<?php echo '' === $status_hint ? ' is-hidden' : ''; ?>"
				data-wp-text="state.statusHint"
				data-wp-class--is-hidden="!state.statusHint"
			><?php echo esc_html( $status_hint ); ?></p>

			<div class="wporg-event-rsvp__status-actions" data-wp-class--is-hidden="context.confirmingCancel">
				<?php if ( $questions ) : ?>
					<button
						type="button"
						class="wporg-event-rsvp__status-button"
						data-wp-on--click="actions.openModal"
					>
						<?php esc_html_e( 'Edit answers', 'wordcamporg' ); ?>
					</button>
				<?php elseif ( $guest_limit > 0 ) : ?>
					<button
						type="button"
						class="wporg-event-rsvp__status-button<?php echo $can_edit_guests ? '' : ' is-hidden'; ?>"
						data-wp-on--click="actions.openModal"
						data-wp-class--is-hidden="!state.canEditGuests"
					>
						<?php esc_html_e( 'Edit guests', 'wordcamporg' ); ?>
					</button>
				<?php endif; ?>
				<button
					type="button"
					class="wporg-event-rsvp__status-button wporg-event-rsvp__cancel"
					data-wp-on--click="actions.requestCancel"
					data-wp-text="state.cancelLabel"
					data-wp-bind--disabled="context.rsvpLoading"
					data-wp-bind--aria-busy="context.rsvpLoading"
				>
					<?php echo esc_html( $cancel_label ); ?>
				</button>
			</div>

			<?php // Only a full event asks first: there, giving up your spot can't be undone by RSVPing again. ?>
			<div
				class="wporg-event-rsvp__confirm is-hidden"
				data-wp-class--is-hidden="!context.confirmingCancel"
				data-wp-on--keydown="actions.handleConfirmKeydown"
			>
				<p class="wporg-event-rsvp__confirm-prompt" id="<?php echo esc_attr( $confirm_prompt_id ); ?>" data-wp-text="state.confirmPrompt">
					<?php echo esc_html( $confirm_prompt ); ?>
				</p>
				<div class="wporg-event-rsvp__status-actions">
					<button
						type="button"
						class="wporg-event-rsvp__status-button"
						data-wp-on--click="actions.toggleRsvp"
						data-wp-text="state.cancelLabel"
						data-wp-bind--disabled="context.rsvpLoading"
						data-wp-bind--aria-busy="context.rsvpLoading"
					>
						<?php echo esc_html( $cancel_label ); ?>
					</button>
					<button
						type="button"
						class="wporg-event-rsvp__status-button wporg-event-rsvp__keep"
						data-wp-on--click="actions.dismissCancel"
						data-wp-text="state.keepLabel"
						data-wp-bind--disabled="context.rsvpLoading"
						aria-describedby="<?php echo esc_attr( $confirm_prompt_id ); ?>"
					>
						<?php echo esc_html( $keep_label ); ?>
					</button>
				</div>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( $window_message ) : ?>
		<p
			class="wporg-event-rsvp__window<?php echo $is_unavailable ? '' : ' is-hidden'; ?>"
			data-wp-class--is-hidden="!state.isUnavailable"
		><?php echo esc_html( $window_message ); ?></p>
	<?php endif; ?>

	<?php // A past event nobody attended has no one to list, and nobody left to invite. ?>
	<?php if ( $count || ! $is_past ) : ?>
	<button
		type="button"
		class="wporg-event-rsvp__summary<?php echo $has_no_attendees ? ' has-no-attendees' : ''; ?>"
		data-wp-class--has-no-attendees="state.hasNoAttendees"
		data-wp-on--click="actions.openModal">

		<span class="wporg-event-rsvp__avatars" aria-hidden="true">
			<?php foreach ( array_slice( $attendees, 0, $max_avatars ) as $attendee ) : ?>
				<img
					class="wporg-event-rsvp__avatar"
					src="<?php echo esc_url( $attendee['photo'] ); ?>"
					alt=""
					width="28"
					height="28"
					loading="lazy"
				/>
			<?php endforeach; ?>
			<?php if ( $overflow_count > 0 ) : ?>
				<span class="wporg-event-rsvp__overflow">+<?php echo (int) $overflow_count; ?></span>
			<?php endif; ?>
		</span>

		<span class="wporg-event-rsvp__summary-text">
			<span class="wporg-event-rsvp__count" data-wp-text="state.countLabel">
				<?php echo esc_html( $count_label ); ?>
			</span>

			<span
				class="wporg-event-rsvp__waiting<?php echo '' === $waiting_line_label ? ' is-hidden' : ''; ?>"
				data-wp-text="state.waitingLabel"
				data-wp-class--is-hidden="!state.waitingLabel"
			><?php echo esc_html( $waiting_line_label ); ?></span>
		</span>

		<?php
		/*
		 * The button's accessible name has to start with the count it shows,
		 * so a voice-control user can say what they see ("click 5 going").
		 * An `aria-label` would replace that text, so what the button does is
		 * added after it as hidden text instead.
		 */
		?>
		<span class="screen-reader-text"><?php esc_html_e( 'View attendees', 'wordcamporg' ); ?></span>
	</button>
	<?php endif; ?>

	<p
		class="screen-reader-text wporg-event-rsvp__notice"
		role="status"
		aria-live="polite"
		aria-atomic="true"
		data-wp-text="context.rsvpNotice"
		data-wp-class--screen-reader-text="!context.rsvpNotice"
		data-wp-class--is-success="context.rsvpNoticeSuccess"
		data-wp-class--is-error="context.rsvpNoticeError"
	></p>

	<div
		class="wporg-event-rsvp__modal"
		data-wp-class--is-open="context.modalOpen"
		data-wp-on--click="actions.handleBackdropClick"
		data-wp-on-window--keydown="actions.handleModalKeydown"
		role="dialog"
		aria-modal="true"
		tabindex="-1"
		aria-label="<?php esc_attr_e( 'Event attendees', 'wordcamporg' ); ?>"
	>
		<div class="wporg-event-rsvp__modal-content">
			<div class="wporg-event-rsvp__modal-header">
				<h2 class="wporg-event-rsvp__modal-title" data-wp-text="state.modalTitle">
					<?php
					echo esc_html( $modal_title );
					?>
				</h2>
				<button
					type="button"
					class="wporg-event-rsvp__modal-close"
					data-wp-on--click="actions.closeModal"
					aria-label="<?php esc_attr_e( 'Close', 'wordcamporg' ); ?>"
				>&times;</button>
			</div>

			<?php if ( ! $is_closed ) : ?>
				<div class="wporg-event-rsvp__modal-action">
					<?php if ( $is_login ) : ?>
						<p class="wporg-event-rsvp__modal-status" data-wp-text="state.statusText">
							<?php echo esc_html( $status_text ); ?>
						</p>

						<?php if ( $guest_limit > 0 && ! $is_banned ) : ?>
							<?php
							$guests_id = 'wporg-event-rsvp-guests-' . $event_post_id;
							$error_id  = 'wporg-event-rsvp-questions-error-' . $event_post_id;
							?>
							<div
								class="wporg-event-rsvp__guests<?php echo $show_guests_field ? '' : ' is-hidden'; ?>"
								data-wp-class--is-hidden="!state.showGuestsField"
							>
								<label class="wporg-event-rsvp__question-label" for="<?php echo esc_attr( $guests_id ); ?>">
									<?php esc_html_e( 'Guests', 'wordcamporg' ); ?>
								</label>
								<input
									type="number"
									id="<?php echo esc_attr( $guests_id ); ?>"
									class="wporg-event-rsvp__guests-input"
									min="0"
									max="<?php echo (int) $guest_limit; ?>"
									step="1"
									inputmode="numeric"
									value="<?php echo (int) $current_guests; ?>"
									data-wp-bind--disabled="state.isGuestsDisabled"
									<?php disabled( $is_guests_disabled ); ?>
									aria-describedby="<?php echo esc_attr( $guests_id . '-hint ' . $error_id ); ?>"
								/>
								<span class="wporg-event-rsvp__guests-hint" id="<?php echo esc_attr( $guests_id . '-hint' ); ?>">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: maximum number of guests per RSVP. */
											_n( 'You can bring up to %s guest.', 'You can bring up to %s guests.', $guest_limit, 'wordcamporg' ),
											number_format_i18n( $guest_limit )
										)
									);
									?>
								</span>
							</div>
						<?php endif; ?>

						<?php if ( $questions ) : ?>
							<?php $error_id = 'wporg-event-rsvp-questions-error-' . $event_post_id; ?>
							<?php // Stays visible while attending: an organizer can add a required question after people have signed up, and correcting an answer shouldn't mean cancelling the RSVP. ?>
							<fieldset class="wporg-event-rsvp__questions">
								<legend class="screen-reader-text">
									<?php esc_html_e( 'Registration questions', 'wordcamporg' ); ?>
								</legend>
								<?php foreach ( $questions as $question ) : ?>
									<?php $field_id = 'wporg-event-rsvp-question-' . $event_post_id . '-' . $question['id']; ?>
									<div class="wporg-event-rsvp__question">
										<label class="wporg-event-rsvp__question-label" for="<?php echo esc_attr( $field_id ); ?>">
											<?php echo esc_html( $question['label'] ); ?>
											<?php if ( $question['required'] ) : ?>
												<span class="wporg-event-rsvp__question-required" aria-hidden="true">*</span>
											<?php endif; ?>
										</label>
										<input
											type="text"
											id="<?php echo esc_attr( $field_id ); ?>"
											class="wporg-event-rsvp__question-input"
											data-question-id="<?php echo esc_attr( $question['id'] ); ?>"
											maxlength="<?php echo (int) MAX_ANSWER_LENGTH; ?>"
											value="<?php echo esc_attr( $own_answers[ $question['id'] ] ?? '' ); ?>"
											aria-describedby="<?php echo esc_attr( $error_id ); ?>"
											<?php echo $question['required'] ? 'required aria-required="true"' : ''; ?>
										/>
									</div>
								<?php endforeach; ?>
							</fieldset>
						<?php endif; ?>

						<?php if ( $questions || $guest_limit > 0 ) : ?>
							<p
								class="wporg-event-rsvp__questions-error"
								id="<?php echo esc_attr( 'wporg-event-rsvp-questions-error-' . $event_post_id ); ?>"
								data-wp-text="context.questionsError"
							></p>
						<?php endif; ?>

						<div class="wporg-event-rsvp__modal-buttons">
							<?php if ( $questions || $guest_limit > 0 ) : ?>
								<button
									type="button"
									class="wporg-event-rsvp__save-answers wp-element-button<?php echo $show_save_details ? '' : ' is-hidden'; ?>"
									data-wp-on--click="actions.saveAnswers"
									data-wp-class--is-hidden="!state.showSaveDetails"
									data-wp-bind--disabled="context.rsvpLoading"
									data-wp-bind--aria-busy="context.rsvpLoading"
								>
									<?php echo esc_html( $questions ? __( 'Save answers', 'wordcamporg' ) : __( 'Save guests', 'wordcamporg' ) ); ?>
								</button>
							<?php endif; ?>

							<?php // Cancelling lives in the status panel on the page, so this only RSVPs. ?>
							<?php if ( ! $is_banned ) : ?>
								<button
									type="button"
									class="wporg-event-rsvp__modal-rsvp-btn wp-element-button<?php echo $has_response ? ' is-hidden' : ''; ?>"
									data-wp-on--click="actions.toggleRsvp"
									data-wp-text="state.modalRsvpLabel"
									data-wp-class--is-hidden="state.hasResponse"
									data-wp-bind--disabled="state.isButtonDisabled"
									<?php disabled( $is_unavailable ); ?>
									data-wp-bind--aria-busy="context.rsvpLoading"
								>
									<?php echo esc_html( $modal_rsvp_label ); ?>
								</button>
							<?php endif; ?>
						</div>
					<?php else : ?>
						<p class="wporg-event-rsvp__modal-status">
							<?php
							printf(
								wp_kses(
									/* translators: %s: login URL */
									__( '<a href="%s">Log in</a> to attend this event.', 'wordcamporg' ),
									array( 'a' => array( 'href' => array() ) )
								),
								esc_url( wp_login_url( get_permalink( $event_post_id ) ) )
							);
							?>
						</p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<div class="wporg-event-rsvp__attendee-list">
				<?php foreach ( $attendees as $attendee ) : ?>
					<?php $print_attendee_row( $attendee ); ?>
				<?php endforeach; ?>
				<?php if ( empty( $attendees ) && ! $is_past ) : ?>
					<p class="wporg-event-rsvp__empty"><?php esc_html_e( 'No attendees yet. Be the first to attend!', 'wordcamporg' ); ?></p>
				<?php endif; ?>

				<?php // Inside the scrolling list so a long waiting list scrolls with the attendees. Organizers only; see `$waiting_records`. ?>
				<?php if ( $waiting_attendees ) : ?>
					<h3 class="wporg-event-rsvp__waiting-heading">
						<?php
						printf(
							/* translators: %s: number of people on the waiting list. */
							esc_html__( 'Waiting list (%s)', 'wordcamporg' ),
							esc_html( number_format_i18n( $waiting_count ) )
						);
						?>
					</h3>
					<?php foreach ( $waiting_attendees as $attendee ) : ?>
						<?php $print_attendee_row( $attendee ); ?>
					<?php endforeach; ?>
				<?php endif; ?>
			</div>
		</div>
	</div>
</div>
