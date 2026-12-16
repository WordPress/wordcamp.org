<?php
/**
 * Implements Event_Loader class
 *
 * @package WordCamp Post Type
 */

/**
 * Class Event_Loader
 */
abstract class Event_Loader {

	/**
	 * Event_Loader constructor. Add common hooks.
	 */
	public function __construct() {
		add_action( 'plugins_loaded', array( $this, 'includes' ) );
		add_action( 'init', array( $this, 'register_post_types' ) );
		add_action( 'init', array( $this, 'register_post_statuses' ) );
		// Re-register them when the locale changes, to have localised statuses.
		add_action( 'change_locale', array( $this, 'register_post_types' ) );
		add_action( 'change_locale', array( $this, 'register_post_statuses' ) );
		add_filter( 'pre_get_posts', array( $this, 'query_public_statuses_on_archives' ) );
		add_filter( 'cron_schedules', array( $this, 'add_weekly_cron_interval' ) );
		add_filter( 'map_meta_cap', array( $this, 'map_event_meta_caps' ), 10, 4 );
	}

	/**
	 * The event post type.
	 *
	 * @return string
	 */
	abstract protected function get_event_post_type();

	/**
	 * Leave the event's fields to its edit screen.
	 *
	 * @param string[] $caps The primitive capabilities.
	 * @param string   $cap  The capability being checked.
	 * @param int      $user The user ID.
	 * @param array    $args The post ID, then the meta key.
	 *
	 * @return string[]
	 */
	public function map_event_meta_caps( $caps, $cap, $user, $args ) {
		if ( ! in_array( $cap, array( 'add_post_meta', 'edit_post_meta', 'delete_post_meta' ), true ) || empty( $args[0] ) ) {
			return $caps;
		}

		$post = get_post( $args[0] );

		if ( $post && 'revision' === $post->post_type ) {
			$post = get_post( $post->post_parent );
		}

		if ( $post && $this->get_event_post_type() === $post->post_type ) {
			$caps[] = 'do_not_allow';
		}

		return $caps;
	}

	/**
	 * Include all event specific dependent files.
	 *
	 * @return void
	 */
	abstract protected function includes();

	/**
	 * Register event custom post type.
	 *
	 * @return void
	 */
	abstract protected function register_post_types();

	/**
	 * Return list of available post statuses with their labels.
	 *
	 * @return array
	 */
	abstract public static function get_post_statuses();

	/**
	 * Statuses whose single view resolves for everyone.
	 *
	 * Defaults to the statuses that public surfaces already list. Subclasses widen it for
	 * statuses that aren't listed but whose permalink is still linked from somewhere.
	 *
	 * @return array
	 */
	public static function get_publicly_viewable_post_statuses() {
		return static::get_public_post_statuses();
	}

	/**
	 * Register post statuses for this event type.
	 */
	public function register_post_statuses() {
		$viewable = static::get_publicly_viewable_post_statuses();

		foreach ( $this->get_post_statuses() as $key => $label ) {
			$is_viewable = in_array( $key, $viewable, true );

			register_post_status(
				$key, array(
					'label'               => $label,
					'public'              => $is_viewable,

					/*
					 * `protected` rather than plain non-public, so WP_Query still resolves the
					 * single view for users who can edit the post. Wranglers and mentors open
					 * applications they're processing that way. Everyone else gets a 404.
					 */
					'protected'           => ! $is_viewable,

					/*
					 * Deliberately false for every status. This governs `post_status => 'any'`,
					 * not the default status set, and `get_wordcamps()` / `get_wordcamp_post()`
					 * both rely on 'any' meaning all of them. Setting it true would also break
					 * asymmetrically, since these statuses are only registered on Central.
					 */
					'exclude_from_search' => false,

					'label_count'         => _nx_noop(
						sprintf( '%s <span class="count">(%s)</span>', $label, '%s' ),
						sprintf( '%s <span class="count">(%s)</span>', $label, '%s' ),
						'wordcamporg'
					),
				)
			);
		}
	}

	/**
	 * List of statuses when an Event can be tracked in any public facing widget.
	 *
	 * @return array
	 */
	abstract public static function get_public_post_statuses();

	/**
	 * Only query the public post statuses on WordCamp archives and feeds
	 *
	 * By default, any public post statuses are queried when the `post_status` parameter is not explicitly passed
	 * to WP_Query. This causes central.wordcamp.org/wordcamps/ and central.wordcamp.org/wordcamps/feed/ to display
	 * camps that are `needs-vetting`, etc, which is not desired.
	 *
	 * Another way to fix this would have been to register some of the posts statuses as `private`, but they're not
	 * consistently used in a public or private way, so that would have had more side effects.
	 *
	 * @param WP_Query $query
	 */
	public function query_public_statuses_on_archives( $query ) {
		if ( ! $query->is_post_type_archive( WCPT_POST_TYPE_ID ) ) {
			return;
		}

		if ( is_admin() ) {
			return;
		}

		// Sort by the date it was added to the schedule. See WordCamp_Loader::set_scheduled_date() for details.
		if ( '' === $query->get( 'orderby' ) ) {
			$query->set( 'orderby', 'menu_order date' );
		}

		if ( ! empty( $query->query_vars['post_status'] ) ) {
			return;
		}

		$query->query_vars['post_status'] = $this->get_public_post_statuses();
	}

	/**
	 * Add weekly schedule option to wp_schedule_event
	 *
	 * @param array $new_schedules
	 * @param array $schedules
	 *
	 * @return array
	 */
	public function add_weekly_cron_interval( $schedules ) {
		if ( isset( $schedules['weekly'] ) ) {
			return $schedules;
		}

		$schedules['weekly'] = array(
			'interval' => WEEK_IN_SECONDS,
			'display'  => __( 'Once weekly', 'wordcamporg' ),
		);

		return $schedules;
	}
}
