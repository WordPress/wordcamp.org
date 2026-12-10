<?php
/**
 * Extension bootstrap and hooks.
 *
 * @package WordPressdotorg\GatherPress_Recurring_Events
 */

namespace WordPressdotorg\GatherPress_Recurring_Events;

use GatherPress\Core\Calendar\External\External;
use GatherPress\Core\Event\Email;
use GatherPress\Core\Mailer;

defined( 'WPINC' ) || die();

final class Plugin {

	private static ?self $instance = null;

	/** @var array<int, array<string, true>> Schedule metadata allowed through the published-series lock. */
	private static array $schedule_updates_allowed = array();

	/** @var array<int, object|null> Date active before each email job, restored when the job ends. */
	private array $email_job_contexts = array();

	/** Gets the singleton instance. */
	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/** Prevents direct construction. */
	private function __construct() {}

	/**
	 * Removes scheduled projection jobs when the plugin is deactivated.
	 *
	 * @param bool $network_wide Whether the plugin is being network-deactivated.
	 */
	public static function deactivate( bool $network_wide ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			Occurrences::clear_cron();
			return;
		}

		$offset     = 0;
		$batch_size = 100;

		do {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => $batch_size,
					'offset' => $offset,
				)
			);

			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				Occurrences::clear_cron();
				restore_current_blog();
			}

			$site_count = count( $site_ids );
			$offset    += $site_count;
		} while ( $site_count === $batch_size );
	}

	/**
	 * The schedule metadata that is frozen once a series is published.
	 *
	 * @return string[]
	 */
	public static function locked_schedule_meta_keys(): array {
		return array(
			'gatherpress_datetime',
			Rule::META_PREFIX . 'frequency',
			Rule::META_PREFIX . 'interval',
			Rule::META_PREFIX . 'weekdays',
			Rule::META_PREFIX . 'monthly_mode',
			Rule::META_PREFIX . 'monthly_day',
			Rule::META_PREFIX . 'monthly_order',
			Rule::META_PREFIX . 'monthly_weekday',
			Rule::META_PREFIX . 'end_type',
			Rule::META_PREFIX . 'until',
			Rule::META_PREFIX . 'count',
		);
	}

	/**
	 * Runs a callback with the published-schedule lock lifted for one post.
	 *
	 * Needed by callers that established the right to write the schedule
	 * before the post reached `publish`, and only then persist it. Without
	 * this the write is short-circuited to `false` and silently lost.
	 *
	 * @param int      $post_id  Event post ID.
	 * @param callable $callback Work to run while the lock is lifted.
	 * @return mixed Whatever the callback returns.
	 */
	public static function with_schedule_unlocked( int $post_id, callable $callback ) {
		return self::with_schedule_keys_allowed( $post_id, self::locked_schedule_meta_keys(), $callback );
	}

	/**
	 * Runs a callback with specific schedule keys writable for one post.
	 *
	 * The allowlist entry is merged into whatever is already there and put back
	 * afterwards, so an inner lift never narrows or cancels an outer one. Both
	 * public entry points go through here for that reason: two hand-rolled
	 * save/restore blocks would only have to drift once to reintroduce the
	 * silent-loss bug they exist to prevent.
	 *
	 * @param int      $post_id  Event post ID.
	 * @param string[] $keys     Meta keys to make writable for the duration.
	 * @param callable $callback Work to run while the lock is lifted.
	 * @return mixed Whatever the callback returns.
	 */
	private static function with_schedule_keys_allowed( int $post_id, array $keys, callable $callback ) {
		$previous = self::$schedule_updates_allowed[ $post_id ] ?? null;

		self::$schedule_updates_allowed[ $post_id ] = array_merge(
			$previous ?? array(),
			array_fill_keys( $keys, true )
		);

		try {
			return $callback();
		} finally {
			if ( null === $previous ) {
				unset( self::$schedule_updates_allowed[ $post_id ] );
			} else {
				self::$schedule_updates_allowed[ $post_id ] = $previous;
			}
		}
	}

	/**
	 * Applies the dedicated, monotonic end-series mutation.
	 *
	 * @param int    $post_id Event post ID.
	 * @param string $until   Inclusive final occurrence date.
	 */
	public static function update_end_condition( int $post_id, string $until ): void {
		$end_type_key = Rule::META_PREFIX . 'end_type';
		$until_key    = Rule::META_PREFIX . 'until';

		self::with_schedule_keys_allowed(
			$post_id,
			array( $end_type_key, $until_key ),
			static function () use ( $post_id, $end_type_key, $until_key, $until ): void {
				update_post_meta( $post_id, $end_type_key, 'until' );
				update_post_meta( $post_id, $until_key, $until );
			}
		);
	}

	/** Registers extension hooks. */
	public function register(): void {
		add_action( 'init', array( $this, 'init' ), 20 );
		add_action( 'wp_initialize_site', array( $this, 'on_site_create' ), 20 );
		add_filter( 'query_vars', array( Context::class, 'query_vars' ) );
		add_action( 'template_redirect', array( Context::class, 'resolve' ), 1 );
		add_action( 'template_redirect', array( $this, 'series_ical' ), 5 );
		add_action( 'template_redirect', array( Ical::class, 'intercept_feed' ), 20 );
		add_action( 'gpre_occurrence_status_changed', array( Ical::class, 'mark_changed' ), 10, 0 );
		add_action( 'gpre_series_ended', array( Ical::class, 'mark_changed' ), 10, 0 );
		add_filter( 'get_post_metadata', array( Context::class, 'metadata' ), 10, 4 );
		add_filter( 'post_type_link', array( Context::class, 'post_link' ), 10, 2 );
		add_filter( 'redirect_canonical', array( Context::class, 'canonical_redirect' ) );
		add_filter( 'the_content', array( Context::class, 'prepend_selector' ), 3 );

		add_action( 'pre_get_comments', array( Comments::class, 'prepare_query' ), 5 );
		add_filter( 'comments_clauses', array( Comments::class, 'clauses' ), 20, 2 );
		add_action( 'comment_form', array( Comments::class, 'hidden_field' ) );
		add_filter( 'render_block_gatherpress/rsvp-form', array( Comments::class, 'rsvp_form' ), 50 );
		add_filter( 'preprocess_comment', array( Comments::class, 'capture_submission' ), 5 );
		add_action( 'wp_insert_comment', array( Comments::class, 'map_inserted' ), 20, 2 );
		add_action( 'deleted_comment', array( Database::class, 'delete_comment' ) );

		add_filter( 'render_block_gatherpress/rsvp', array( Context::class, 'render_rsvp_block' ), 50 );
		add_filter( 'gatherpress_calendar_external_url', array( $this, 'calendar_url' ), 10, 2 );
		add_filter( 'gatherpress_calendar_external_max_age', array( $this, 'calendar_max_age' ) );
		add_filter( 'gatherpress_email_recipients', array( $this, 'skip_series_reminders' ), 10, 3 );
		add_action( Mailer::JOB_HOOK, array( $this, 'start_email_job' ), 9, 2 );
		add_action( Mailer::JOB_HOOK, array( $this, 'end_email_job' ), 11 );
		add_filter( 'posts_clauses', array( Query::class, 'clauses' ), 30, 2 );
		add_filter( 'the_posts', array( Query::class, 'posts' ), 20, 2 );
		add_action( 'the_post', array( Query::class, 'activate' ), 10, 2 );
		add_action( 'loop_start', array( Query::class, 'remember' ), 10, 1 );
		add_action( 'loop_end', array( Query::class, 'deactivate' ), 10, 1 );

		add_action( 'rest_api_init', array( Rest_API::class, 'register' ) );
		add_filter( 'rest_request_before_callbacks', array( Rest_API::class, 'upstream_context' ), 10, 3 );
		add_filter( 'rest_prepare_gatherpress_event', array( Rest_API::class, 'hide_protected_schedule' ), 10, 3 );
		add_action( 'enqueue_block_editor_assets', array( Admin::class, 'enqueue' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'save_post_gatherpress_event', array( $this, 'save_event' ), 100, 2 );
		add_action( 'added_post_meta', array( Occurrences::class, 'reproject_on_schedule_write' ), 10, 3 );
		add_action( 'updated_post_meta', array( Occurrences::class, 'reproject_on_schedule_write' ), 10, 3 );
		add_filter( 'update_post_metadata', array( $this, 'lock_published_schedule' ), 10, 4 );
		add_filter( 'delete_post_metadata', array( $this, 'lock_published_schedule' ), 10, 4 );
		add_action( 'before_delete_post', array( $this, 'delete_event' ), 10, 2 );
		add_action( Occurrences::CRON_HOOK, array( Occurrences::class, 'project_all' ) );
	}

	/**
	 * Creates this extension's tables for a newly created multisite site.
	 *
	 * `Database::maybe_install()` is otherwise only reached from `init`,
	 * which fires once per request in the context of whichever site
	 * handled it -- not once per site a request happens to `switch_to_blog()`
	 * into. A brand-new site never gets its own `init` request until
	 * something visits it, so without this its occurrence tables wouldn't
	 * exist yet the first time a recurring event tried to use them (e.g. a
	 * cross-site cron run, or a switch_to_blog() in a test).
	 *
	 * @param \WP_Site $new_site The newly created site.
	 */
	public function on_site_create( \WP_Site $new_site ): void {
		switch_to_blog( (int) $new_site->blog_id );
		Database::maybe_install();
		restore_current_blog();
	}

	/** Registers runtime metadata, schema, routing, and cron. */
	public function init(): void {
		Database::maybe_install();
		Admin::register_meta();
		Context::register();
		Occurrences::schedule_cron();

		foreach ( array( 'ical', 'outlook', 'google-calendar', 'yahoo-calendar' ) as $endpoint ) {
			add_rewrite_rule(
				'^event/([^/]+)/([0-9]{8}(?:T[0-9]{6})?)/(' . preg_quote( $endpoint, '/' ) . ')/?$',
				'index.php?gatherpress_event=$matches[1]&gpre_occurrence=$matches[2]&gatherpress_calendar=$matches[3]',
				'top'
			);
		}

		if ( VERSION !== get_option( 'gpre_rewrite_version' ) ) {
			flush_rewrite_rules( false );
			update_option( 'gpre_rewrite_version', VERSION, false );
		}
	}

	/**
	 * Projects occurrence rows after saving an event.
	 *
	 * The series data is dropped when the event stops being a recurring one,
	 * because its occurrences and the RSVPs mapped onto them then point at
	 * dates that no longer exist. Losing its published status is not that:
	 * an unpublished or trashed series is hidden, not gone, and its rows are
	 * the only record of which date each RSVP was made on. Deleting them
	 * there took a member's attendance history with them and republishing
	 * could not bring it back, since projection only ever rebuilds future
	 * dates. Permanent deletion still clears everything, through
	 * `delete_event()`.
	 *
	 * `Occurrences::project()` is a no-op unless the event is published, so
	 * a recurring series can be handed to it whatever its status.
	 *
	 * This hook is not where a *changed* schedule lands. It runs before the
	 * events table has been rewritten, so it projects the previous one; the
	 * new one arrives via `Occurrences::reproject_on_schedule_write()`. See
	 * `Occurrences::SCHEDULE_META_KEYS`.
	 *
	 * @param int    $post_id Event post ID.
	 * @param object $post    Event post.
	 */
	public function save_event( int $post_id, $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		if ( Rule::is_recurring( $post_id ) ) {
			Occurrences::project( $post_id );
		} else {
			Database::delete_series( $post_id );
		}
	}

	/**
	 * Removes extension data when an event is permanently deleted.
	 *
	 * @param int    $post_id Event post ID.
	 * @param object $post    Event post.
	 */
	public function delete_event( int $post_id, $post ): void {
		if ( 'gatherpress_event' === $post->post_type ) {
			Database::delete_series( $post_id );
		}
	}

	/**
	 * Enqueues occurrence selector assets.
	 *
	 * Only on a page with an active occurrence, which is a date of a series
	 * viewed on its own page. Everything these assets act on exists only
	 * there: the stylesheet styles the date selector and the "series has
	 * ended" notice, both printed by `Context::selector()`, and the script
	 * drives that selector and tags GatherPress's RSVP requests with the
	 * date. Every other page was loading a render-blocking stylesheet and a
	 * script for nothing. `wp_enqueue_scripts` runs after
	 * `template_redirect`, so the context is already resolved here.
	 */
	public function assets(): void {
		if ( ! Context::get() ) {
			return;
		}

		$style_path  = DIR . '/assets/style.css';
		$script_path = DIR . '/assets/view.js';

		wp_enqueue_style( 'gpre', plugin_dir_url( FILE ) . 'assets/style.css', array(), (string) filemtime( $style_path ) );
		wp_enqueue_script( 'gpre', plugin_dir_url( FILE ) . 'assets/view.js', array(), (string) filemtime( $script_path ), true );

		wp_localize_script(
			'gpre',
			'gpreOccurrence',
			array(
				'recurrenceId' => Context::recurrence_id(),
				'eventApi'     => rest_url( Rest_API::upstream_namespace() . '/event/' ),
			)
		);
	}

	/**
	 * Points calendar actions at the selected occurrence endpoint.
	 *
	 * @param string $url  Existing calendar endpoint URL.
	 * @param object $post Event post.
	 * @return string Filtered URL.
	 */
	public function calendar_url( string $url, $post ): string {
		if ( ! get_query_var( 'gpre_occurrence' ) || ! Context::get() || (int) Context::get()->series_post_id !== (int) $post->ID ) {
			return $url;
		}

		/*
		 * GatherPress builds the endpoint from `get_permalink()`, which
		 * `Context::post_link()` already points at the occurrence here.
		 * Prepending the occurrence again gave `…/{occurrence}/{occurrence}/ical/`,
		 * which 404s.
		 */
		if ( str_starts_with( $url, Context::occurrence_url( (int) $post->ID, Context::recurrence_id() ) ) ) {
			return $url;
		}

		$base = Context::series_url( (int) $post->ID );
		if ( str_starts_with( $url, $base ) ) {
			return $base . Context::recurrence_id() . '/' . substr( $url, strlen( $base ) );
		}

		return $url;
	}

	/**
	 * Keeps an occurrence's calendar download out of GatherPress's iCal cache.
	 *
	 * GatherPress 0.36.0 keys that cache on the queried post, and every
	 * occurrence of a series is the same post, so the first date anyone
	 * downloaded was served for every other date too. The key cannot be
	 * extended, so an occurrence's download is rendered fresh and sent
	 * uncached, as before 0.36.0. Series downloads and feeds still cache.
	 *
	 * @param int $max_age Seconds a calendar response stays fresh.
	 * @return int Zero for an occurrence, otherwise unchanged.
	 */
	public function calendar_max_age( $max_age ) {
		return get_query_var( 'gpre_occurrence' ) ? 0 : $max_age;
	}

	/**
	 * Holds back GatherPress's event reminders for a recurring series.
	 *
	 * GatherPress reminds per post, and every occurrence shares the series post.
	 *
	 * @param array  $recipients Recipient rows in this batch.
	 * @param string $type       GatherPress mail type.
	 * @param array  $payload    Data the email was queued with.
	 * @return array No recipients for a series reminder, otherwise unchanged.
	 */
	public function skip_series_reminders( $recipients, $type, $payload ) {
		if ( Email::REMINDER_TYPE === $type && Rule::is_recurring( (int) ( $payload['post_id'] ?? 0 ) ) ) {
			return array();
		}

		return $recipients;
	}

	/**
	 * Activates the date of the RSVP a waiting-list promotion email is for.
	 *
	 * GatherPress queues the promotion with the series post and the RSVP only,
	 * and every occurrence shares the series post, so without the RSVP's date
	 * the email shows the series' first date. Runs just before GatherPress
	 * sends the job.
	 *
	 * @param string $type    GatherPress mail type.
	 * @param array  $payload Data the email was queued with.
	 */
	public function start_email_job( $type, $payload ): void {
		$this->email_job_contexts[] = Context::get();

		$post_id = (int) ( $payload['post_id'] ?? 0 );
		if ( Email::PROMOTION_TYPE !== $type || ! Rule::is_recurring( $post_id ) ) {
			return;
		}

		global $wpdb;
		$recurrence_id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT recurrence_id FROM %i WHERE comment_id = %d AND series_post_id = %d',
				Database::comments_table(),
				(int) ( $payload['comment_id'] ?? 0 ),
				$post_id
			)
		);
		$occurrence    = $recurrence_id ? Occurrences::get( $post_id, (string) $recurrence_id ) : null;

		if ( $occurrence ) {
			Context::set( $occurrence );
		}
	}

	/** Restores the date that was active before the email job. */
	public function end_email_job(): void {
		Context::set( array_pop( $this->email_job_contexts ) );
	}

	/**
	 * Blocks schedule updates and deletions after publishing a recurring series.
	 *
	 * Ending and cancelling remain available through their dedicated controls.
	 *
	 * @param mixed  $check      Existing short-circuit value.
	 * @param int    $object_id  Event post ID.
	 * @param string $meta_key   Metadata key.
	 * @param mixed  $meta_value Proposed value or deletion match value.
	 * @return mixed Existing value or false to block a mutation.
	 */
	public function lock_published_schedule( $check, int $object_id, string $meta_key, $meta_value ) {
		$locked = self::locked_schedule_meta_keys();

		if ( isset( self::$schedule_updates_allowed[ $object_id ][ $meta_key ] ) || 'publish' !== get_post_status( $object_id ) || ! Rule::is_recurring( $object_id ) || ! in_array( $meta_key, $locked, true ) || ! metadata_exists( 'post', $object_id, $meta_key ) ) {
			return $check;
		}

		$current = get_post_meta( $object_id, $meta_key, true );
		return maybe_serialize( $current ) === maybe_serialize( $meta_value ) ? $check : false;
	}

	/** Serves the series-level iCalendar download with its RRULE. */
	public function series_ical(): void {
		$body = self::series_ical_body();

		if ( '' === $body ) {
			return;
		}

		$post_id = get_queried_object_id();

		nocache_headers();
		header( 'Content-Type: text/calendar; charset=' . get_option( 'blog_charset' ) );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( get_post_field( 'post_name', $post_id ) . '.ics' ) . '"' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- RFC 5545 payload from GatherPress.
		exit;
	}

	/**
	 * Builds the series-level iCalendar body for the current request.
	 *
	 * @return string Calendar body, or an empty string when this request isn't one to serve.
	 */
	public static function series_ical_body(): string {
		$endpoint = (string) get_query_var( 'gatherpress_calendar' );
		$post_id  = get_queried_object_id();

		if ( get_query_var( 'gpre_occurrence' ) || ! in_array( $endpoint, array( 'ical', 'outlook' ), true ) || ! Rule::is_recurring( $post_id ) || post_password_required( $post_id ) ) {
			return '';
		}

		Context::set( null );
		$event = ( new External( $post_id ) )->get_ical_event_string();

		return Ical::recur( "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//WordPress.org//GatherPress Recurring Events//EN\r\n" . $event . "\r\nEND:VCALENDAR\r\n" );
	}
}
