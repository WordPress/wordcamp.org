<?php
/**
 * Show event speakers (#2075) and hosts (#2076) in their WordPress.org profile
 * activity.
 *
 * Profiles can't read this network, so changes are pushed to it from cron.
 * Each role's meta in `ROLES` records what Profiles was last told, and each
 * run sends only the difference.
 *
 * An event is credited once it has ended, so the profile shows when it
 * happened rather than when the organizer added the speaker (#2481).
 *
 * @package WordCamp\Groups
 */

namespace WordCamp\Groups\Profile_Activity;

use GatherPress\Core\Event\Event;
use WP_Post;
use WordCamp\Groups\Frontend\Event_Hosts;
use WordPressdotorg\Profiles;

use function WordCamp\Groups\Frontend\Capabilities\get_current_group_slug;
use function WordCamp\Groups\Frontend\Capabilities\self_serve_roles_enabled;

defined( 'WPINC' ) || die();

const SPEAKERS_META   = '_event_speakers';
const HOSTS_META      = '_event_hosts';
const ACTIVITY_META   = '_wporg_profile_activity';
const HOST_ACTIVITY   = '_wporg_profile_host_activity';
const SYNC_HOOK       = 'wporg_groups_sync_profile_activity';
const END_SYNC_HOOK   = 'wporg_groups_sync_profile_activity_at_end';
const RETRACT_HOOK    = 'wporg_groups_retract_profile_activity';
const MAX_ATTEMPTS    = 5;
const PROFILE_HELPERS = WP_CONTENT_DIR . '/mu-plugins-private/wporg-mu-plugins/pub/profile-helpers.php';

/**
 * The roles credited on Profiles: role => the post meta recording what
 * Profiles was last told about it.
 */
const ROLES = array(
	'speaker' => ACTIVITY_META,
	'host'    => HOST_ACTIVITY,
);

/**
 * Post meta marking an event imported from Meetup. See
 * `WordCamp\Groups\Meetup_Import\EVENT_ID_META`.
 */
const MEETUP_EVENT_META = '_wporg_meetup_event_id';

/**
 * Post meta GatherPress writes whenever an event's end changes, from any
 * editor.
 */
const END_META = 'gatherpress_datetime_end_gmt';

/**
 * Post meta holding a recurring series' frequency. See
 * `WordPressdotorg\GatherPress_Recurring_Events\Rule::is_recurring()`.
 */
const SERIES_META = '_gpre_frequency';

/**
 * How long a sync waits before running.
 *
 * The Group Settings form saves an event's speakers in a second request right
 * after the event itself, and the sync has to see both.
 */
const SYNC_DELAY = MINUTE_IN_SECONDS;

// Only on WordPress.org servers. Local stacks have no Profiles to talk to.
if ( is_readable( PROFILE_HELPERS ) ) {
	require_once PROFILE_HELPERS;
}

if ( ! function_exists( 'WordPressdotorg\Profiles\api' ) ) {
	return;
}

add_action( 'added_post_meta', __NAMESPACE__ . '\on_meta_change', 10, 3 );
add_action( 'updated_post_meta', __NAMESPACE__ . '\on_meta_change', 10, 3 );
add_action( 'deleted_post_meta', __NAMESPACE__ . '\on_meta_change', 10, 3 );
add_action( 'transition_post_status', __NAMESPACE__ . '\on_status_change', 10, 3 );
add_action( 'post_updated', __NAMESPACE__ . '\on_post_updated', 10, 3 );
add_action( 'before_delete_post', __NAMESPACE__ . '\on_delete', 10, 2 );
add_action( SYNC_HOOK, __NAMESPACE__ . '\sync', 10, 2 );
add_action( END_SYNC_HOOK, __NAMESPACE__ . '\sync' );
add_action( RETRACT_HOOK, __NAMESPACE__ . '\retract', 10, 4 );

/**
 * Queue a sync when an event's speakers, hosts or end change, or it becomes or
 * stops being a series.
 *
 * @param int|int[] $meta_id   Meta ID(s), unused.
 * @param int       $object_id Post ID.
 * @param string    $meta_key  Meta key.
 */
function on_meta_change( $meta_id, $object_id, $meta_key ): void {
	if ( in_array( $meta_key, array( SPEAKERS_META, HOSTS_META, END_META, SERIES_META ), true ) ) {
		schedule_sync( (int) $object_id );
	}
}

/**
 * Queue a sync when an event changes status, including trashing.
 *
 * @param string  $new_status New status.
 * @param string  $old_status Old status.
 * @param WP_Post $post       The post.
 */
function on_status_change( $new_status, $old_status, $post ): void {
	if ( $new_status !== $old_status ) {
		schedule_sync( (int) $post->ID );
	}
}

/**
 * Queue a sync when a field the activity depends on changes. The author hosts
 * an event that names no hosts.
 *
 * @param int     $post_id     Post ID.
 * @param WP_Post $post_after  The post after the update.
 * @param WP_Post $post_before The post before the update.
 */
function on_post_updated( $post_id, $post_after, $post_before ): void {
	foreach ( array( 'post_password', 'post_title', 'post_name', 'post_author' ) as $field ) {
		if ( $post_after->$field !== $post_before->$field ) {
			schedule_sync( (int) $post_id );
			return;
		}
	}
}

/**
 * Retract an event's profile activity before it's deleted, since its meta
 * goes with it.
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $post    The post.
 */
function on_delete( $post_id, $post ): void {
	if ( ! $post || 'gatherpress_event' !== $post->post_type ) {
		return;
	}

	schedule_end_sync( (int) $post_id, 0 );

	foreach ( array_keys( ROLES ) as $role ) {
		$user_ids = array_keys( get_synced( (int) $post_id, $role ) );

		if ( $user_ids ) {
			wp_schedule_single_event( time(), RETRACT_HOOK, array( (int) $post_id, $user_ids, 1, $role ) );
		}
	}
}

/**
 * Queue a sync for an event, unless one is already queued.
 *
 * Events with no speakers, no hosts, nothing sent and no end job are skipped.
 * Every published event has a host, so only unpublished ones are skipped for
 * that.
 *
 * @param int $event_id Event post ID.
 */
function schedule_sync( int $event_id ): void {
	$post = get_post( $event_id );

	if ( ! $post || 'gatherpress_event' !== $post->post_type ) {
		return;
	}

	if (
		! get_post_meta( $event_id, SPEAKERS_META, true )
		&& ! ( 'publish' === $post->post_status && get_host_ids( $event_id ) )
		&& ! get_synced( $event_id )
		&& ! get_synced( $event_id, 'host' )
		&& ! wp_next_scheduled( END_SYNC_HOOK, array( $event_id ) )
	) {
		return;
	}

	if ( ! wp_next_scheduled( SYNC_HOOK, array( $event_id ) ) ) {
		wp_schedule_single_event( time() + SYNC_DELAY, SYNC_HOOK, array( $event_id ) );
	}
}

/**
 * Queue the sync that credits an event's speakers and hosts once it ends,
 * replacing one queued for an earlier schedule.
 *
 * @param int $event_id Event post ID.
 * @param int $end      When the event ends, or 0 to queue nothing.
 */
function schedule_end_sync( int $event_id, int $end ): void {
	if ( (int) wp_next_scheduled( END_SYNC_HOOK, array( $event_id ) ) === $end ) {
		return;
	}

	wp_clear_scheduled_hook( END_SYNC_HOOK, array( $event_id ) );

	if ( $end ) {
		wp_schedule_single_event( $end, END_SYNC_HOOK, array( $event_id ) );
	}
}

/**
 * When an event ends. A recurring series stores its first date, so it's
 * credited once, after that.
 *
 * @param int $event_id Event post ID.
 * @return int Unix timestamp, or 0 if the event has no schedule yet.
 */
function get_end_time( int $event_id ): int {
	$end = ( new Event( $event_id ) )->get_datetime()['datetime_end_gmt'];

	return $end ? (int) strtotime( $end . ' UTC' ) : 0;
}

/**
 * Bring Profiles in line with the event's current speakers and hosts.
 *
 * Nobody is credited before the event ends, and anything sent earlier is
 * taken back until then. Profiles dates an activity when it's added, or
 * restored, so this keeps the date on the profile after the event.
 *
 * @param int $event_id Event post ID.
 * @param int $attempt  Which try this is.
 */
function sync( int $event_id, int $attempt = 1 ): void {
	$post    = get_post( $event_id );
	$end     = get_end_time( $event_id );
	$ended   = $end && $end <= time();
	$series  = (bool) apply_filters( 'wporg_groups_frontend_is_recurring_event', false, $event_id );
	$waiting = false;
	$retry   = false;

	foreach ( array_keys( ROLES ) as $role ) {
		$synced = get_synced( $event_id, $role );
		$people = get_target_user_ids( $post, $synced, $role );

		if ( $people && ! $ended ) {
			$waiting = true;
		}

		if ( sync_role( $role, $event_id, $post, $synced, $ended ? $people : array(), $series ) ) {
			$retry = true;
		}
	}

	schedule_end_sync( $event_id, $waiting ? $end : 0 );

	if ( $retry ) {
		schedule_retry( SYNC_HOOK, array( $event_id ), $attempt );
	}
}

/**
 * Send Profiles what differs for one role.
 *
 * @param string       $role     See `ROLES`.
 * @param int          $event_id Event post ID.
 * @param WP_Post|null $post     The event.
 * @param array        $synced   See `get_synced()`.
 * @param int[]        $targets  Who should have the activity now.
 * @param bool         $series   Whether the event is a recurring series.
 * @return bool Whether a request failed and is worth retrying.
 */
function sync_role( string $role, int $event_id, ?WP_Post $post, array $synced, array $targets, bool $series ): bool {
	$retry = false;

	// Only a series adds to it, so activity sent for single events isn't sent again.
	$sig = $targets ? md5( $post->post_title . get_permalink( $post ) . ( $series ? '|series' : '' ) ) : '';

	foreach ( $targets as $user_id ) {
		if ( isset( $synced[ $user_id ] ) && $sig === $synced[ $user_id ] ) {
			continue;
		}

		$result = send( 'add', $role, $event_id, $user_id, $post, $series );

		if ( 'sent' === $result ) {
			$synced[ $user_id ] = $sig;
			save_synced( $event_id, $synced, $role );
		} elseif ( 'failed' === $result ) {
			$retry = true;

			// Profiles may have saved it anyway, so record it as pending: a
			// later sync then sends the add again, or a remove if it's no
			// longer wanted.
			$synced[ $user_id ] ??= '';
			save_synced( $event_id, $synced, $role );
		}
	}

	foreach ( array_diff( array_keys( $synced ), $targets ) as $user_id ) {
		$result = send( 'remove', $role, $event_id, $user_id );

		if ( 'sent' === $result ) {
			unset( $synced[ $user_id ] );
			save_synced( $event_id, $synced, $role );
		} elseif ( 'failed' === $result ) {
			$retry = true;
		}
	}

	return $retry;
}

/**
 * Remove the profile activity of an event that no longer exists.
 *
 * @param int    $event_id Event post ID.
 * @param int[]  $user_ids Users Profiles has activity for.
 * @param int    $attempt  Which try this is.
 * @param string $role     See `ROLES`.
 */
function retract( int $event_id, array $user_ids, int $attempt = 1, string $role = 'speaker' ): void {
	$failed = array();

	foreach ( $user_ids as $user_id ) {
		if ( 'failed' === send( 'remove', $role, $event_id, (int) $user_id ) ) {
			$failed[] = (int) $user_id;
		}
	}

	if ( $failed ) {
		schedule_retry( RETRACT_HOOK, array( $event_id, $failed ), $attempt, array( $role ) );
	}
}

/**
 * The people who should have profile activity for an event in a role, once
 * it ends.
 *
 * Only group members are added. Someone already sent stays after leaving the
 * group, since they still spoke or hosted.
 *
 * Testing groups send nothing: their events aren't real.
 *
 * @param WP_Post|null $post   The event.
 * @param array        $synced See `get_synced()`.
 * @param string       $role   See `ROLES`.
 * @return int[]
 */
function get_target_user_ids( ?WP_Post $post, array $synced, string $role = 'speaker' ): array {
	if ( ! $post || 'gatherpress_event' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
		return array();
	}

	if ( self_serve_roles_enabled() || 'internal-testing-group' === get_current_group_slug() ) {
		return array();
	}

	$ids = 'host' === $role ? get_host_ids( $post->ID ) : get_post_meta( $post->ID, SPEAKERS_META, true );
	$ids = array_unique( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );

	return array_values(
		array_filter(
			$ids,
			static fn( int $id ): bool => false !== get_userdata( $id )
				&& ( isset( $synced[ $id ] ) || is_user_member_of_blog( $id ) )
		)
	);
}

/**
 * The people hosting an event, as its page shows them: the hosts it names, or
 * its author.
 *
 * Events imported from Meetup credit nobody: their hosts were picked on
 * Meetup, and a past event would be credited as if it happened today.
 *
 * @param int $event_id Event post ID.
 * @return int[]
 */
function get_host_ids( int $event_id ): array {
	if ( get_post_meta( $event_id, MEETUP_EVENT_META, true ) ) {
		return array();
	}

	return array_map(
		static fn( $user ): int => (int) $user->ID,
		Event_Hosts\get_event_hosts( $event_id )
	);
}

/**
 * What Profiles has been told about an event for a role: user ID => signature
 * of the event details sent. An empty signature marks an add that may not
 * have reached Profiles.
 *
 * @param int    $event_id Event post ID.
 * @param string $role     See `ROLES`.
 * @return array<int, string>
 */
function get_synced( int $event_id, string $role = 'speaker' ): array {
	$synced = get_post_meta( $event_id, ROLES[ $role ], true );

	return is_array( $synced ) ? $synced : array();
}

/**
 * Store what Profiles has been told, removing the meta when it's nothing.
 *
 * @param int    $event_id Event post ID.
 * @param array  $synced   See `get_synced()`.
 * @param string $role     See `ROLES`.
 */
function save_synced( int $event_id, array $synced, string $role = 'speaker' ): void {
	if ( $synced ) {
		update_post_meta( $event_id, ROLES[ $role ], $synced );
	} else {
		delete_post_meta( $event_id, ROLES[ $role ] );
	}
}

/**
 * Send one profile activity change to Profiles.
 *
 * @param string       $command  `add` or `remove`.
 * @param string       $role     See `ROLES`.
 * @param int          $event_id Event post ID.
 * @param int          $user_id  The speaker or host.
 * @param WP_Post|null $post     The event, needed for `add`.
 * @param bool         $series   Whether the event is a recurring series. Its
 *                               one activity stands in for every date, so
 *                               Profiles words it differently.
 * @return string `sent`, `rejected` (a 400, not worth retrying) or `failed`.
 */
function send( string $command, string $role, int $event_id, int $user_id, ?WP_Post $post = null, bool $series = false ): string {
	$payload = array(
		'action'   => 'wporg_handle_activity',
		'source'   => 'groups',
		'command'  => $command,
		'role'     => $role,
		'user'     => $user_id,
		'event_id' => $event_id,
		'group_id' => get_current_blog_id(),
	);

	if ( 'add' === $command ) {
		$payload['event_title'] = $post->post_title;
		$payload['url']         = get_permalink( $post );
		$payload['group_name']  = html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$payload['group_url']   = home_url( '/' );
		$payload['recurring']   = (int) $series;
	}

	$response = Profiles\api( $payload );
	$code     = (int) wp_remote_retrieve_response_code( $response );

	if ( 200 === $code && 1 === (int) wp_remote_retrieve_body( $response ) ) {
		return 'sent';
	}

	if ( 400 === $code ) {
		trigger_error(
			sprintf(
				'Profiles rejected the %s profile activity `%s` for user %d on event %d of site %d.',
				esc_html( $role ),
				esc_html( $command ),
				absint( $user_id ),
				absint( $event_id ),
				absint( get_current_blog_id() )
			),
			E_USER_WARNING
		);

		return 'rejected';
	}

	return 'failed';
}

/**
 * Try a job again in an hour, up to `MAX_ATTEMPTS` tries.
 *
 * @param string $hook    Cron hook.
 * @param array  $args    The job's arguments before the attempt.
 * @param int    $attempt The try that just failed.
 * @param array  $after   The job's arguments after the attempt.
 */
function schedule_retry( string $hook, array $args, int $attempt, array $after = array() ): void {
	if ( $attempt >= MAX_ATTEMPTS ) {
		trigger_error(
			sprintf(
				'Gave up on the profile activity job `%s` for event %d of site %d after %d tries.',
				esc_html( $hook ),
				absint( $args[0] ),
				absint( get_current_blog_id() ),
				absint( $attempt )
			),
			E_USER_WARNING
		);

		return;
	}

	$args[] = $attempt + 1;

	wp_schedule_single_event( time() + HOUR_IN_SECONDS, $hook, array_merge( $args, $after ) );
}
