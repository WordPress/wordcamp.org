<?php
/**
 * Server-side rendering for the wporg/my-events block.
 *
 * Shows the current logged-in member their own events in two lists: the ones
 * still to come, and the ones they have already been to (#2061).
 *
 * "Upcoming" means both the events they have RSVP'd to (attending or on the
 * waiting list, which gets a tag) and the ones they authored, which on a
 * group site are the ones they organize.
 * Authorship is unioned into the query rather than written into the RSVP data,
 * so "attending" keeps meaning that the person said they are coming (#1810).
 * "Past" is RSVPs only: creating an event is not the same as going to it.
 *
 * A recurring series is one post with many dates, so both lists are of dates
 * rather than events (#2056): a member sees the occurrence they RSVP'd to,
 * and its card links to that occurrence rather than to the series.
 *
 * Renders nothing when the member has neither, so the surrounding page content
 * gets the visibility instead of a permanent empty-state message. Safe because
 * authored events are part of the upcoming query (#1810): an empty result
 * genuinely means nothing to show, not a query missing the member's own events.
 *
 * @package WordCamp\Groups\Frontend
 */

use function WordCamp\Groups\Frontend\Attended_Events\get_url as get_attended_events_url;
use function WordCamp\Groups\Frontend\Event_Date_Format\get_date_format;
use function WordCamp\Groups\Frontend\Event_Date_Format\get_time_format;
use function WordCamp\Groups\Frontend\My_Events\get_entry_url;
use function WordCamp\Groups\Frontend\My_Events\get_timezone as get_event_timezone;
use function WordCamp\Groups\Frontend\My_Events\get_past_events;
use function WordCamp\Groups\Frontend\My_Events\get_upcoming_events;

if ( ! is_user_logged_in() || ! is_user_member_of_blog() ) {
	return;
}

$wporg_member_id = get_current_user_id();

/*
 * `variant` lets the group home show the two lists in different places
 * (#2406): "My upcoming events" at the top, "Recently attended" below the
 * group's own upcoming events. The past variant still loads the upcoming list,
 * to know whether it has to carry the header link's anchor.
 */
$wporg_variant = $attributes['variant'] ?? 'combined';
if ( ! in_array( $wporg_variant, array( 'combined', 'upcoming', 'past' ), true ) ) {
	$wporg_variant = 'combined';
}

$wporg_shows_upcoming = 'past' !== $wporg_variant;
$wporg_shows_past     = 'upcoming' !== $wporg_variant;

$wporg_upcoming = get_upcoming_events( $wporg_member_id );
$wporg_past     = $wporg_shows_past ? get_past_events( $wporg_member_id ) : array();

if ( empty( $wporg_upcoming ) && empty( $wporg_past ) ) {
	return;
}

/*
 * A date whose event is no longer published (unpublished after the RSVP was
 * made, say) drops out here, before the past list is cut, so it doesn't take
 * one of the two places and a list that loses every entry takes its heading
 * with it. IDs only, so a long history adds no posts to load.
 */
$wporg_candidate_ids = array_values(
	array_unique(
		array_merge(
			array_column( $wporg_upcoming, 'event_id' ),
			array_column( $wporg_past, 'event_id' )
		)
	)
);

$wporg_published_ids = array_flip(
	get_posts(
		array(
			'post_type'      => 'gatherpress_event',
			'post_status'    => 'publish',
			'post__in'       => $wporg_candidate_ids,
			'posts_per_page' => count( $wporg_candidate_ids ),
			'fields'         => 'ids',
		)
	)
);

$wporg_resolved = static function ( array $entries ) use ( $wporg_published_ids ): array {
	return array_values(
		array_filter(
			$entries,
			static function ( array $entry ) use ( $wporg_published_ids ): bool {
				return isset( $wporg_published_ids[ $entry['event_id'] ] );
			}
		)
	);
};

$wporg_upcoming = $wporg_resolved( $wporg_upcoming );
$wporg_past     = $wporg_resolved( $wporg_past );

if ( empty( $wporg_upcoming ) && empty( $wporg_past ) ) {
	return;
}

/*
 * Two past dates here, so a long history doesn't push the rest of the front
 * page down; the full list has its own page (#2489). Cut before the posts
 * query so a long history adds no posts to load here.
 */
$wporg_has_more_past = count( $wporg_past ) > 2;
$wporg_past          = array_slice( $wporg_past, 0, 2 );

/*
 * Uncapped on purpose, for the upcoming list: the block exists so a member
 * can confirm their event is listed (#1810), and truncating could hide the one
 * they came to check. The past list is cut above.
 *
 * One query for the posts behind both lists, rather than one per card: a
 * recurring series is several dates on the same post (#2056), and a member who
 * attends a series regularly has it in both lists at once.
 */
$wporg_event_ids = array_values(
	array_unique(
		array_merge(
			array_column( $wporg_upcoming, 'event_id' ),
			array_column( $wporg_past, 'event_id' )
		)
	)
);

$wporg_event_posts = get_posts(
	array(
		'post_type'      => 'gatherpress_event',
		'post_status'    => 'publish',
		'post__in'       => $wporg_event_ids,
		'posts_per_page' => count( $wporg_event_ids ),
	)
);

$wporg_events_by_id = array();
foreach ( $wporg_event_posts as $wporg_event_post ) {
	$wporg_events_by_id[ $wporg_event_post->ID ] = $wporg_event_post;
}

$wporg_sections = array();

// Upcoming first: what the member still has to turn up to outranks what
// they have already done.
if ( $wporg_shows_upcoming && $wporg_upcoming ) {
	$wporg_sections[] = array(
		'heading' => __( 'My upcoming events', 'wordcamporg' ),
		'entries' => $wporg_upcoming,
	);
}

if ( $wporg_past ) {
	$wporg_sections[] = array(
		'heading'  => __( 'Recently attended', 'wordcamporg' ),
		'entries'  => $wporg_past,
		'more_url' => $wporg_has_more_past ? get_attended_events_url() : '',
	);
}

if ( empty( $wporg_sections ) ) {
	return;
}

/*
 * The `id` is the header's "My events" link target (#2060): the section only
 * exists on the group's front page, so the link is an anchor into it rather
 * than a route of its own. A member with nothing to show has no section to
 * jump to and lands at the top of the front page, which is the same trade the
 * block already makes by rendering nothing.
 *
 * A past-only instance takes the anchor only when the member has nothing
 * upcoming, since otherwise the upcoming instance above already has it.
 */
$wporg_wrapper_args = array( 'class' => 'wporg-my-events' );

if ( $wporg_shows_upcoming || ! $wporg_upcoming ) {
	$wporg_wrapper_args['id'] = 'my-events';
}

$wporg_wrapper_attributes = get_block_wrapper_attributes( $wporg_wrapper_args );

/*
 * The group's own choice of how its dates are written (#2033), with the
 * template's previous literal as the fallback for a group that has not chosen.
 * The event page, the event cards and the event emails all honour it; this
 * block hard-coded its own format and so was the one surface that disagreed.
 *
 * `T` names the zone. Every date here is wall-clock time in the event's own
 * zone (#2021), which for a member reading a list that can mix events is not
 * necessarily theirs, so the list has to say which.
 */
$wporg_date_format = ( get_date_format() ?: 'M j, Y' ) . ' \· ' . ( get_time_format() ?: 'g:i A' ) . ' T';
?>
<section <?php echo $wporg_wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
	<?php foreach ( $wporg_sections as $wporg_section ) : ?>
		<?php if ( ! empty( $wporg_section['more_url'] ) ) : ?>
			<?php // Beside the heading, so the list reads as a teaser before the cards do. ?>
			<div class="wporg-my-events__header">
				<h2 class="wporg-section-heading wporg-my-events__heading">
					<?php echo esc_html( $wporg_section['heading'] ); ?>
				</h2>
				<p class="wporg-my-events__more has-small-font-size">
					<a href="<?php echo esc_url( $wporg_section['more_url'] ); ?>">
						<?php esc_html_e( 'View all', 'wordcamporg' ); ?><span class="screen-reader-text"> <?php esc_html_e( 'events I attended', 'wordcamporg' ); ?></span> &rarr;
					</a>
				</p>
			</div>
		<?php else : ?>
			<h2 class="wporg-section-heading wporg-my-events__heading">
				<?php echo esc_html( $wporg_section['heading'] ); ?>
			</h2>
		<?php endif; ?>
		<div class="wporg-my-events__list">
			<?php
			foreach ( $wporg_section['entries'] as $wporg_entry ) :
				$wporg_event_post = $wporg_events_by_id[ $wporg_entry['event_id'] ];
				$wporg_start      = $wporg_entry['start'];
				$wporg_date_label = '';
				$wporg_date_attr  = '';

				if ( $wporg_start ) {
					try {
						/*
						 * The event's own zone, not PHP's default and not the
						 * reader's: the stored value is wall-clock time there,
						 * so reading it in any other zone would move the event.
						 * Normalized on the way in because the column can hold
						 * a spelling `DateTimeZone` rejects -- see
						 * `My_Events\get_timezone()`.
						 */
						$wporg_timezone = get_event_timezone( (string) ( $wporg_entry['timezone'] ?? '' ) );
						$wporg_datetime = new \DateTimeImmutable( $wporg_start, $wporg_timezone );

						$wporg_date_label = wp_date(
							$wporg_date_format,
							$wporg_datetime->getTimestamp(),
							$wporg_timezone
						);

						/*
						 * Local time with no offset. The stored value is
						 * already in the event's own timezone, and PHP's
						 * default timezone — which `c` would stamp on it —
						 * is not necessarily that one.
						 */
						$wporg_date_attr = $wporg_datetime->format( 'Y-m-d\TH:i' );
					} catch ( \Exception $e ) {
						$wporg_date_label = $wporg_start;
					}
				}
				?>
				<div class="wporg-my-events__card">
					<?php if ( $wporg_date_label ) : ?>
						<p class="wporg-my-events__date">
							<?php if ( $wporg_date_attr ) : ?>
								<time datetime="<?php echo esc_attr( $wporg_date_attr ); ?>"><?php echo esc_html( $wporg_date_label ); ?></time>
							<?php else : ?>
								<?php echo esc_html( $wporg_date_label ); ?>
							<?php endif; ?>
						</p>
					<?php endif; ?>
					<h3 class="wporg-my-events__title">
						<a href="<?php echo esc_url( get_entry_url( $wporg_entry['event_id'], $wporg_entry['recurrence_id'] ) ); ?>">
							<?php echo esc_html( get_the_title( $wporg_event_post->ID ) ); ?>
						</a>
					</h3>
					<?php if ( 'waiting_list' === ( $wporg_entry['status'] ?? '' ) ) : ?>
						<p class="wporg-my-events__status"><?php esc_html_e( 'Waiting list', 'wordcamporg' ); ?></p>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
	<?php endforeach; ?>
</section>
