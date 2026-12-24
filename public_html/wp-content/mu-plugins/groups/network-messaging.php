<?php
/**
 * Network-admin messaging for WordPress Group sites.
 *
 * Gives Program Managers a single Network Admin screen for emailing group
 * people, covering two audiences that were previously impossible to reach
 * without hand-assembling address lists:
 *
 * - Every group organizer across the whole Groups network (#1775).
 * - Every member of a hand-picked set of groups (#1776).
 *
 * Both are the same underlying tool: an audience filter (organizers only vs.
 * all members) crossed with a group filter (all groups vs. selected ones).
 *
 * Program Supporters can use it too, but only for organizers (#2294). All
 * members stays with `manage_network`, see `current_user_can_message_members()`.
 *
 * Delivery runs on cron in small batches rather than in the submit request,
 * so a send to thousands of recipients can't time out the browser. The queue
 * lives in a network option; recipients are resolved lazily, site by site,
 * as the queue drains — a network-wide `get_users()` would be a single
 * enormous query, and the row set would have to be held in the option too.
 *
 * Loaded on the groups network only (sits in the `groups/` mu-plugins folder).
 *
 * @package WordCamp\Groups
 */

namespace WordCamp\Groups\Messaging;

use WordCamp\Groups\Frontend\Member_Joined;
use WordCamp\Logger;
use WP_Error;

use const WordCamp\Groups\Frontend\Capabilities\ORGANIZER_ROLES;

defined( 'WPINC' ) || die();

/**
 * Capability required to compose and send: the Groups tools capability,
 * held by Program Supporters and by everyone with `manage_network`. See
 * `capabilities.php`.
 */
const CAPABILITY = \WordCamp\Groups\Capabilities\CAPABILITY;

/**
 * Capability required to message every member of a group, not just its
 * organizers. Program Supporters don't have it.
 */
const MEMBERS_CAPABILITY = 'manage_network';

/** Network Admin page slug. */
const MENU_SLUG = 'wporg-groups-messaging';

/** ID of the group selector, shared by the markup and the script enhancing it. */
const GROUPS_FIELD_ID = 'wporg-groups-message-groups';

/** `admin_post_` action the compose form submits to. */
const FORM_ACTION = 'wporg_groups_send_message';

/** Cron hook that drains the queue. */
const CRON_HOOK = 'wporg_groups_message_batch';

/** Network option holding queued jobs (a FIFO list). */
const JOBS_OPTION = 'wporg_groups_message_jobs';

/** Network option holding a summary of the last completed job. */
const SUMMARY_OPTION = 'wporg_groups_message_last_send';

/** Object-cache key serializing read-modify-write cycles on `JOBS_OPTION`. */
const LOCK_KEY = 'jobs_lock';

/** Object-cache group for `LOCK_KEY`. Registered global, see below. */
const LOCK_GROUP = 'wporg-groups-messaging';

/**
 * Seconds before an abandoned lock expires on its own, so a process that dies
 * mid-update can't wedge the queue permanently.
 */
const LOCK_TIMEOUT = 30;

/** Lock acquisition attempts, `LOCK_RETRY_DELAY` apart. */
const LOCK_ATTEMPTS = 20;

/** Microseconds between lock acquisition attempts. */
const LOCK_RETRY_DELAY = 50000;

/**
 * Emails sent per cron run. Small enough that a single run stays well inside
 * PHP's time limit even when the mail transport is slow.
 */
const BATCH_SIZE = 50;

/** Group scope: every group on the network. */
const SCOPE_ALL = 'all';

/** Group scope: only the groups picked in the selector. */
const SCOPE_SELECTED = 'selected';

/** Audience: the lead, editors and administrators only ("Organizers"). */
const AUDIENCE_ORGANIZERS = 'organizers';

/** Audience: everyone on the site, whatever their role. */
const AUDIENCE_MEMBERS = 'members';

/**
 * Audience: members the Meetup import added to the group, e.g. to tell them
 * their account is ready (#2408). Not those who joined on their own, even if
 * the import later found them in the group too.
 */
const AUDIENCE_IMPORTED = 'imported';

add_action( 'network_admin_menu', __NAMESPACE__ . '\add_page' );
// After `wcorg_register_scripts()`, which registers Select2 on the same hook.
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\enqueue_assets', 20 );
add_action( 'admin_post_' . FORM_ACTION, __NAMESPACE__ . '\handle_form_post' );
add_action( CRON_HOOK, __NAMESPACE__ . '\process_batch' );

/*
 * `JOBS_OPTION` is a network option, but `process_batch()` runs under whatever
 * blog happens to be current. Non-global cache groups are keyed per blog, so
 * without this two runs on different blogs would take two different locks and
 * not exclude each other at all.
 *
 * The object cache is started in `wp-settings.php` well before mu-plugins
 * load, so this is safe at file scope.
 */
wp_cache_add_global_groups( array( LOCK_GROUP ) );

/**
 * Whether the current user may use this tool.
 */
function current_user_can_send_messages(): bool {
	return current_user_can( CAPABILITY );
}

/**
 * Whether the current user may pick the "All members" or "Imported members"
 * audience.
 */
function current_user_can_message_members(): bool {
	return current_user_can( MEMBERS_CAPABILITY );
}

/**
 * Register the Network Admin screen.
 */
function add_page(): void {
	add_submenu_page(
		\WordCamp\Groups\Archive\PAGE_SLUG,
		'Message Groups',
		'Message Groups',
		CAPABILITY,
		MENU_SLUG,
		__NAMESPACE__ . '\render_page'
	);
}

/**
 * Make the group selector searchable on the compose screen.
 *
 * The network has far too many groups to scroll through, so the selector is
 * upgraded to Select2, which filters the list as you type. It enhances the
 * plain `<select multiple>` that `render_page()` outputs, so the form still
 * works without JavaScript.
 *
 * @param string $hook_suffix The current admin page.
 */
function enqueue_assets( string $hook_suffix ): void {
	if ( get_plugin_page_hookname( MENU_SLUG, \WordCamp\Groups\Archive\PAGE_SLUG ) !== $hook_suffix ) {
		return;
	}

	wp_enqueue_script( 'select2' );
	wp_enqueue_style( 'select2' );

	/*
	 * Select2 hides the labelled `<select>` from screen readers and moves focus
	 * to its own search box, which it rebuilds on every change: label it each
	 * time. Picking a group can only narrow the audience, so it also switches
	 * the scope to "Only the groups selected below".
	 */
	$script = <<<'JS'
jQuery( function ( $ ) {
	var $groups = $( SELECTOR );

	function labelSearchField() {
		$groups.next( '.select2' ).find( '.select2-search__field' ).attr( 'aria-label', LABEL );
	}

	$groups.select2( { placeholder: PLACEHOLDER, width: '25em' } ).on( 'change', function () {
		labelSearchField();

		if ( ( $groups.val() || [] ).length ) {
			$( 'input[name="scope"]' ).filter( function () {
				return this.value === SCOPE_SELECTED;
			} ).prop( 'checked', true );
		}
	} );

	labelSearchField();
} );
JS;

	wp_add_inline_script(
		'select2',
		strtr(
			$script,
			array(
				'SELECTOR'       => wp_json_encode( '#' . GROUPS_FIELD_ID ),
				'PLACEHOLDER'    => wp_json_encode( 'Type to search for a group' ),
				'LABEL'          => wp_json_encode( 'Search groups' ),
				'SCOPE_SELECTED' => wp_json_encode( SCOPE_SELECTED ),
			)
		)
	);
}

/**
 * Get the sites on the Groups network that represent an actual group.
 *
 * The network's root site is the `/group/` landing page rather than a group,
 * so it has no members to message. Archived, deleted and spam sites are
 * skipped for the same reason: nobody should be emailed on their behalf.
 *
 * @return int[] Site IDs.
 */
function get_group_site_ids(): array {
	$sites = get_sites(
		array(
			'network_id'   => GROUPS_NETWORK_ID,
			'site__not_in' => array( GROUPS_ROOT_BLOG_ID ),
			'archived'     => 0,
			'deleted'      => 0,
			'spam'         => 0,
			'number'       => 0,
			'orderby'      => 'path',
			'fields'       => 'ids',
		)
	);

	return array_map( 'intval', $sites );
}

/**
 * Get the group sites as `id => name` pairs, for the group selector.
 *
 * Sorted by name, so a group can be found by scanning the list. Site order
 * (by path) doesn't help there: a group's slug often differs from its name.
 *
 * @return array<int, string>
 */
function get_group_choices(): array {
	$choices = array();

	foreach ( get_group_site_ids() as $site_id ) {
		$name = get_blog_option( $site_id, 'blogname', '' );

		$choices[ $site_id ] = $name ? $name : untrailingslashit( get_site( $site_id )->path );
	}

	// `remove_accents()` so "Århus" sorts with the A's, not after "Zagreb".
	uasort(
		$choices,
		static function ( string $a, string $b ): int {
			return strnatcasecmp( remove_accents( $a ), remove_accents( $b ) );
		}
	);

	return $choices;
}

/**
 * Get one page of recipients from a single group.
 *
 * @param int      $site_id  Group site ID.
 * @param string   $audience One of the `AUDIENCE_*` constants.
 * @param int      $number   Maximum users to return.
 * @param int      $offset   Users to skip.
 * @param int|null $found    Set to the number of users the page held, before
 *                           those without a valid email are dropped. Advance
 *                           the offset by this, not by the number returned.
 * @return array<int, array{email: string, name: string}>
 */
function get_site_recipients( int $site_id, string $audience, int $number, int $offset = 0, ?int &$found = null ): array {
	$args = array(
		'blog_id' => $site_id,
		'number'  => $number,
		'offset'  => $offset,
		'orderby' => 'ID',
		'order'   => 'ASC',
		'fields'  => array( 'ID', 'user_email', 'display_name' ),
	);

	if ( AUDIENCE_ORGANIZERS === $audience ) {
		$args['role__in'] = ORGANIZER_ROLES;
	} elseif ( AUDIENCE_IMPORTED === $audience ) {
		$args['meta_key']   = Member_Joined\meta_key( Member_Joined\SOURCE_META, $site_id ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key
		$args['meta_value'] = Member_Joined\SOURCE_IMPORT; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_value
	}

	$users      = get_users( $args );
	$found      = count( $users );
	$recipients = array();

	foreach ( $users as $user ) {
		if ( ! is_email( $user->user_email ) ) {
			continue;
		}

		$recipients[] = array(
			'email' => $user->user_email,
			'name'  => $user->display_name,
		);
	}

	return $recipients;
}

/**
 * Queue a message for background delivery.
 *
 * @param string $subject  Message subject.
 * @param string $body     Message body (plain text).
 * @param string $audience One of the `AUDIENCE_*` constants.
 * @param int[]  $site_ids Group sites to message.
 * @return string The queued job's ID, or an empty string if the queue was
 *                locked by a concurrent update and the job wasn't stored.
 */
function queue_message( string $subject, string $body, string $audience, array $site_ids ): string {
	$job = array(
		'id'            => wp_generate_uuid4(),
		'subject'       => $subject,
		'body'          => $body,
		'audience'      => $audience,
		'sites'         => array_values( $site_ids ),
		'pending_sites' => array_values( $site_ids ),
		'site_offset'   => 0,
		'queue'         => array(),
		// Lowercased emails already mailed, used to dedupe people who belong
		// to more than one of the selected groups.
		'sent'          => array(),
		'sent_count'    => 0,
		'failed_count'  => 0,
		'author'        => get_current_user_id(),
		'created'       => time(),
	);

	$queued = with_jobs_lock(
		function () use ( $job ) {
			$jobs   = get_jobs();
			$jobs[] = $job;

			update_site_option( JOBS_OPTION, $jobs );

			return true;
		}
	);

	if ( ! $queued ) {
		return '';
	}

	schedule_next_batch();

	return $job['id'];
}

/**
 * Run `$callback` with exclusive access to `JOBS_OPTION`.
 *
 * Both the compose form and the cron batch read the whole job list, change
 * one part of it, and write the whole thing back. Interleave two of those and
 * one silently overwrites the other — cron reads `[A]`, an admin queues `B`
 * and writes `[A, B]`, cron finishes `A` and writes back `[]`, and `B` is
 * gone. Core's `doing_cron` lock only stops cron racing cron, not cron racing
 * a form submission.
 *
 * `wp_cache_add()` is atomic on a shared backend (memcached in production),
 * which makes it a usable cross-process mutex. Without a persistent object
 * cache the lock is per-process and this degrades to the unsynchronized
 * behavior it replaces — no worse than not having it.
 *
 * @param callable $callback Runs while the lock is held.
 * @param bool     $steal    Run the callback anyway if the lock can't be
 *                           acquired. For updates where dropping the write
 *                           loses more than a rare clobber would.
 * @return mixed The callback's return value, or null if the lock wasn't
 *               acquired and `$steal` is false.
 */
function with_jobs_lock( callable $callback, bool $steal = false ) {
	$acquired = false;

	for ( $attempt = 0; $attempt < LOCK_ATTEMPTS; $attempt++ ) {
		if ( wp_cache_add( LOCK_KEY, 1, LOCK_GROUP, LOCK_TIMEOUT ) ) {
			$acquired = true;
			break;
		}

		usleep( LOCK_RETRY_DELAY );
	}

	if ( ! $acquired && ! $steal ) {
		return null;
	}

	try {
		return $callback();
	} finally {
		wp_cache_delete( LOCK_KEY, LOCK_GROUP );
	}
}

/**
 * Get the queued jobs.
 *
 * @return array[]
 */
function get_jobs(): array {
	$jobs = get_site_option( JOBS_OPTION, array() );

	return is_array( $jobs ) ? $jobs : array();
}

/**
 * Schedule the next batch, unless one is already due.
 */
function schedule_next_batch(): void {
	if ( wp_next_scheduled( CRON_HOOK ) ) {
		return;
	}

	$scheduled = wp_schedule_single_event( time(), CRON_HOOK );

	if ( false === $scheduled ) {
		trigger_error(
			'Failed to schedule the next group message batch -- `wp_schedule_single_event()` returned false. Queued messages will not be delivered.',
			E_USER_WARNING
		);
	}
}

/**
 * Do up to `BATCH_SIZE` units of work on the oldest queued job.
 *
 * A unit is one recipient taken off the queue or one per-site recipient
 * lookup — not one email sent. Bounding on emails instead would leave a run
 * unbounded whenever the work doesn't produce mail: someone who organizes a
 * dozen groups is skipped as a duplicate, and a group with no members yields
 * nothing, so a run could walk any number of sites and queries before hitting
 * a send-based limit. Counting the work itself is what keeps a single cron
 * run inside the time limit.
 *
 * Reschedules itself until the queue is empty. Core's `doing_cron` lock keeps
 * two runs from overlapping; the `sent` map means that even if a run were
 * duplicated, an address already mailed wouldn't be mailed again.
 *
 * The job is claimed off `JOBS_OPTION` under `with_jobs_lock()` and written
 * back the same way, but the sending in between runs unlocked — holding the
 * lock across `BATCH_SIZE` `wp_mail()` calls would block the compose form for
 * as long as the mail transport takes.
 */
function process_batch(): void {
	$job = with_jobs_lock(
		function () {
			$jobs = get_jobs();

			if ( empty( $jobs ) ) {
				return null;
			}

			$claimed = array_shift( $jobs );

			// Claiming removes the job from the option for the duration of
			// the batch, so a concurrent queue_message() appends to a list
			// that no longer contains it and can't resurrect stale progress.
			update_site_option( JOBS_OPTION, $jobs );

			return $claimed;
		}
	);

	if ( empty( $job ) ) {
		return;
	}

	$processed = 0;
	$crashed   = false;

	/*
	 * The job was already removed from `JOBS_OPTION` by the claim above, and
	 * isn't written back until the commit below -- so a `Throwable` escaping
	 * this loop (a rogue `pre_wp_mail`/`wp_mail` filter, a transport that
	 * exhausts the request instead of returning cleanly) must not skip that
	 * commit, or the job -- and every recipient still in it -- disappears
	 * with nothing sent, re-queued, or recorded. `send_message()` already
	 * turns an ordinary transport failure into `false`, so this is only
	 * reached by something that couldn't be handled that way.
	 */
	try {
		while ( $processed < BATCH_SIZE ) {
			if ( empty( $job['queue'] ) ) {
				if ( empty( $job['pending_sites'] ) ) {
					break;
				}

				++$processed;

				$site_id = (int) $job['pending_sites'][0];
				$batch   = get_site_recipients( $site_id, $job['audience'], BATCH_SIZE, $job['site_offset'], $found );

				// Page on the users the query returned, not the valid emails, so a
				// page of invalid emails does not end the group early.
				if ( 0 === $found ) {
					array_shift( $job['pending_sites'] );
					$job['site_offset'] = 0;
				} else {
					$job['site_offset'] += $found;
					$job['queue']        = $batch;
				}

				continue;
			}

			$recipient = array_shift( $job['queue'] );
			$key       = strtolower( $recipient['email'] );

			++$processed;

			if ( isset( $job['sent'][ $key ] ) ) {
				continue;
			}

			/*
			 * Only mark the address done once the mail is actually away. Marking
			 * first meant a transient transport failure retired the recipient for
			 * good — no send, no retry, no trace. Left unmarked, the same person
			 * gets another chance if they turn up again via another group, and
			 * the failure is at least on the record either way.
			 */
			if ( send_message( $recipient, $job ) ) {
				$job['sent'][ $key ] = true;

				++$job['sent_count'];
			} else {
				$job['failed_count'] = ( $job['failed_count'] ?? 0 ) + 1;

				Logger\log(
					'groups_message_send_failed',
					array(
						'job'       => $job['id'],
						'recipient' => $recipient['email'],
					)
				);
			}
		}
	} catch ( \Throwable $error ) {
		$crashed = true;

		/*
		 * Not just `compact( 'error' )`: `redact_keys()` only special-cases
		 * `Exception`, not `Throwable` generally, so a plain `Error` (e.g. a
		 * `TypeError`) would fall through to an `(array)` cast instead --
		 * mangled keys for its private/protected properties that `wp_json_encode()`
		 * silently drops, per that function's own docblock.
		 */
		Logger\log(
			'groups_message_batch_crashed',
			array(
				'job'     => $job['id'],
				'error'   => array(
					'class'   => get_class( $error ),
					'message' => $error->getMessage(),
					'file'    => $error->getFile(),
					'line'    => $error->getLine(),
				),
			)
		);
	}

	$finished = ! $crashed && empty( $job['queue'] ) && empty( $job['pending_sites'] );

	$jobs = with_jobs_lock(
		function () use ( $job, $finished ) {
			$jobs = get_jobs();

			if ( $finished ) {
				record_summary( $job );
			} else {
				array_unshift( $jobs, $job );

				update_site_option( JOBS_OPTION, $jobs );
			}

			return $jobs;
		},
		// The batch's progress only exists in memory at this point, so
		// abandoning the write would re-send everything this run just sent.
		true
	);

	if ( ! empty( $jobs ) ) {
		schedule_next_batch();
	}
}

/**
 * Email a single recipient.
 *
 * @param array{email: string, name: string} $recipient Recipient.
 * @param array                              $job       Job being processed.
 * @return bool Whether the mail was handed off successfully.
 */
function send_message( array $recipient, array $job ): bool {
	$to = $recipient['name']
		? sprintf( '%s <%s>', $recipient['name'], $recipient['email'] )
		: $recipient['email'];

	/*
	 * Passed a string, `wp_mail()` splits it on commas to support multiple
	 * recipients — so a display name containing one ("evil@example.test, Jane")
	 * would smuggle an extra address into every message of a broadcast. Users
	 * pick their own display name, so that's attacker-controlled. An array
	 * skips the split entirely and this stays one address.
	 */
	return wp_mail(
		array( $to ),
		$job['subject'],
		$job['body'],
		array( 'Content-Type: text/plain; charset=UTF-8' )
	);
}

/**
 * Store a summary of a finished job, so the screen can report what happened.
 *
 * @param array $job Completed job.
 */
function record_summary( array $job ): void {
	update_site_option(
		SUMMARY_OPTION,
		array(
			'subject'      => $job['subject'],
			'audience'     => $job['audience'],
			'site_count'   => count( $job['sites'] ),
			'sent_count'   => (int) $job['sent_count'],
			'failed_count' => (int) ( $job['failed_count'] ?? 0 ),
			'author'       => (int) $job['author'],
			'finished'     => time(),
		)
	);
}

/**
 * Work out which groups a submission is addressed to.
 *
 * The scope has to be stated outright. It used to fall back to every group
 * unless it was exactly "selected", so a missing or mangled value turned into
 * a network-wide send: the one mistake this screen most needs to prevent.
 * For the same reason, "all groups" with groups also picked is refused
 * rather than guessed at.
 *
 * @param string $scope    Submitted scope, one of the `SCOPE_*` constants.
 * @param int[]  $selected Submitted group site IDs.
 * @return int[]|WP_Error Group site IDs to message, or an error whose code is
 *                        the notice to show.
 */
function get_scoped_group_ids( string $scope, array $selected ) {
	$group_ids = get_group_site_ids();
	$selected  = array_filter( $selected );

	if ( SCOPE_ALL === $scope ) {
		if ( $selected ) {
			return new WP_Error( 'conflicting-scope' );
		}

		return $group_ids;
	}

	if ( SCOPE_SELECTED === $scope ) {
		$group_ids = array_values( array_intersect( $group_ids, $selected ) );

		return $group_ids ? $group_ids : new WP_Error( 'no-groups' );
	}

	return new WP_Error( 'invalid-scope' );
}

/**
 * Handle the compose form submission.
 */
function handle_form_post(): void {
	if ( ! current_user_can_send_messages() ) {
		wp_die( 'You do not have permission to send messages to groups.', 403 );
	}

	check_admin_referer( FORM_ACTION );

	$subject  = sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) );
	$body     = sanitize_textarea_field( wp_unslash( $_POST['body'] ?? '' ) );
	$audience = sanitize_key( wp_unslash( $_POST['audience'] ?? '' ) );
	$scope    = sanitize_key( wp_unslash( $_POST['scope'] ?? '' ) );
	$selected = array_map( 'absint', (array) ( $_POST['groups'] ?? array() ) );

	if ( ! in_array( $audience, array( AUDIENCE_ORGANIZERS, AUDIENCE_MEMBERS, AUDIENCE_IMPORTED ), true ) ) {
		redirect_with_notice( 'invalid-audience' );
	}

	// The form doesn't offer it, so only a hand-made request gets here.
	if ( in_array( $audience, array( AUDIENCE_MEMBERS, AUDIENCE_IMPORTED ), true ) && ! current_user_can_message_members() ) {
		wp_die( 'You do not have permission to message all members of a group.', 403 );
	}

	if ( '' === $subject || '' === $body ) {
		redirect_with_notice( 'empty-message' );
	}

	$group_ids = get_scoped_group_ids( $scope, $selected );

	if ( is_wp_error( $group_ids ) ) {
		redirect_with_notice( $group_ids->get_error_code() );
	}

	if ( empty( $group_ids ) ) {
		redirect_with_notice( 'no-groups' );
	}

	if ( ! queue_message( $subject, $body, $audience, $group_ids ) ) {
		redirect_with_notice( 'queue-busy' );
	}

	$log_context = array(
		'audience'    => $audience,
		'scope'       => $scope,
		'group_count' => count( $group_ids ),
		'subject'     => $subject,
	);

	if ( SCOPE_SELECTED === $scope ) {
		$log_context['group_ids'] = $group_ids;
	}

	\WordCamp\Groups\Action_Log\record( 'message_queued', 0, $log_context );

	redirect_with_notice( 'queued', count( $group_ids ) );
}

/**
 * Redirect back to the compose screen with a notice, and exit.
 *
 * @param string $notice Notice slug.
 * @param int    $groups Number of groups the message was queued for.
 */
function redirect_with_notice( string $notice, int $groups = 0 ): void {
	$url = add_query_arg(
		array(
			'page'   => MENU_SLUG,
			'notice' => $notice,
			'groups' => $groups,
		),
		network_admin_url( 'admin.php' )
	);

	wp_safe_redirect( $url );
	exit;
}

/**
 * Render the notice for the current request, if any.
 */
function render_notice(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of the result of an already-verified POST.
	$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';

	if ( ! $notice ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Ditto.
	$groups = isset( $_GET['groups'] ) ? absint( $_GET['groups'] ) : 0;

	$messages = array(
		'queued'            => array(
			'success',
			sprintf(
				/* translators: %s: number of groups. */
				_n(
					'Message queued for %s group. Delivery runs in the background.',
					'Message queued for %s groups. Delivery runs in the background.',
					$groups,
					'wordcamporg'
				),
				number_format_i18n( $groups )
			),
		),
		'empty-message'     => array( 'error', 'Please provide both a subject and a message.' ),
		'no-groups'         => array( 'error', 'Please select at least one group.' ),
		'invalid-audience'  => array( 'error', 'Please choose who should receive the message.' ),
		'invalid-scope'     => array( 'error', 'Please choose whether to message all groups or only selected ones.' ),
		'conflicting-scope' => array( 'error', 'You chose "All groups on the network" but also picked groups. Choose "Only the groups selected below", or clear the picked groups to message every group.' ),
		'queue-busy'        => array( 'error', 'The message queue was busy and your message was not queued. Please try again.' ),
	);

	if ( ! isset( $messages[ $notice ] ) ) {
		return;
	}

	list( $type, $text ) = $messages[ $notice ];

	printf(
		'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
		esc_attr( $type ),
		esc_html( $text )
	);
}

/**
 * Render the last-send summary, so an admin can confirm a message went out.
 */
function render_summary(): void {
	$summary = get_site_option( SUMMARY_OPTION );

	if ( ! is_array( $summary ) || empty( $summary['finished'] ) ) {
		return;
	}

	$author = get_userdata( (int) $summary['author'] );
	$failed = (int) ( $summary['failed_count'] ?? 0 );

	printf(
		'<p class="description">%s</p>',
		esc_html(
			sprintf(
				'Last send: "%1$s" reached %2$s recipient(s) across %3$s group(s), sent by %4$s on %5$s.%6$s',
				$summary['subject'],
				number_format_i18n( (int) $summary['sent_count'] ),
				number_format_i18n( (int) $summary['site_count'] ),
				$author ? $author->display_name : 'an unknown user',
				wp_date( 'Y-m-d H:i', (int) $summary['finished'] ),
				$failed
					? sprintf(
						/* translators: %s: number of failed recipients. */
						' %s message(s) could not be sent — see the error log.',
						number_format_i18n( $failed )
					)
					: ''
			)
		)
	);
}

/**
 * Render the compose screen.
 */
function render_page(): void {
	if ( ! current_user_can_send_messages() ) {
		wp_die( 'You do not have permission to access this page.', 403 );
	}

	$groups = get_group_choices();

	?>
	<div class="wrap">
		<h1>Message Groups</h1>

		<?php render_notice(); ?>

		<p>
			Send an email to group organizers or members across the Groups network.
			Messages are delivered in the background, in batches.
		</p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( FORM_ACTION ); ?>" />
			<?php wp_nonce_field( FORM_ACTION ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Recipients</th>
					<td>
						<fieldset>
							<legend class="screen-reader-text">Who should receive this message?</legend>
							<label>
								<input type="radio" name="audience" value="<?php echo esc_attr( AUDIENCE_ORGANIZERS ); ?>" required="required" />
								Organizers only (lead organizers, editors and administrators)
							</label>
							<br />
							<?php if ( current_user_can_message_members() ) : ?>
								<label>
									<input type="radio" name="audience" value="<?php echo esc_attr( AUDIENCE_MEMBERS ); ?>" required="required" />
									All members, whatever their role
								</label>
								<br />
								<label>
									<input type="radio" name="audience" value="<?php echo esc_attr( AUDIENCE_IMPORTED ); ?>" required="required" />
									Members added by the Meetup import, even if their event emails are off
								</label>
							<?php else : ?>
								<p class="description">Messaging all members of a group is limited to network admins.</p>
							<?php endif; ?>
						</fieldset>
					</td>
				</tr>

				<tr>
					<th scope="row">Groups</th>
					<td>
						<fieldset>
							<legend class="screen-reader-text">Which groups should receive this message?</legend>
							<label>
								<input type="radio" name="scope" value="<?php echo esc_attr( SCOPE_ALL ); ?>" required="required" />
								All groups on the network (<?php echo esc_html( number_format_i18n( count( $groups ) ) ); ?>)
							</label>
							<br />
							<label>
								<input type="radio" name="scope" value="<?php echo esc_attr( SCOPE_SELECTED ); ?>" required="required" />
								Only the groups selected below
							</label>
						</fieldset>

						<p>
							<label for="<?php echo esc_attr( GROUPS_FIELD_ID ); ?>" class="screen-reader-text">Groups</label>
							<select name="groups[]" id="<?php echo esc_attr( GROUPS_FIELD_ID ); ?>" multiple="multiple" size="10" style="min-width: 20rem;">
								<?php foreach ( $groups as $site_id => $name ) : ?>
									<option value="<?php echo esc_attr( $site_id ); ?>"><?php echo esc_html( $name ); ?></option>
								<?php endforeach; ?>
							</select>
						</p>
						<p class="description">Start typing a group's name to find it. You can select more than one group.</p>
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="wporg-groups-message-subject">Subject</label></th>
					<td>
						<input type="text" name="subject" id="wporg-groups-message-subject" class="regular-text" required="required" />
					</td>
				</tr>

				<tr>
					<th scope="row"><label for="wporg-groups-message-body">Message</label></th>
					<td>
						<textarea name="body" id="wporg-groups-message-body" rows="10" class="large-text" required="required"></textarea>
						<p class="description">Plain text only.</p>
					</td>
				</tr>
			</table>

			<?php submit_button( 'Send message' ); ?>
		</form>

		<?php render_summary(); ?>
	</div>
	<?php
}
