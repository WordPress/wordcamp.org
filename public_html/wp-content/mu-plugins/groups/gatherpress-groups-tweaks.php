<?php
/**
 * GatherPress tweaks for WordPress Group sites.
 *
 * Loaded on the groups network only (sits in the `groups/` mu-plugins folder).
 *
 * @package WordCamp\Groups
 */

namespace WordCamp\Groups\GatherPress_Tweaks;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Topic;
use GatherPress\Core\Venue\Setup as Venue_Setup;

use function WordCamp\Groups\Frontend\Event_Language\get_event_language;
use function WordCamp\Groups\Frontend\Event_Language\get_name as get_language_name;
use function WordCamp\Groups\Frontend\Event_Language\transliterate;

use const WordCamp\Groups\Frontend\Event_Language\META_KEY as LANGUAGE_META_KEY;

defined( 'WPINC' ) || die();

/**
 * Check whether the current request URI is the GatherPress event archive.
 *
 * @return bool
 */
function is_event_archive_request_uri(): bool {
	if ( empty( $_SERVER['REQUEST_URI'] ) ) {
		return false;
	}

	$archive_url = get_post_type_archive_link( 'gatherpress_event' );
	if ( ! $archive_url ) {
		return false;
	}

	$archive_path = wp_parse_url( $archive_url, PHP_URL_PATH );
	$request_uri  = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
	$request_path = wp_parse_url( $request_uri, PHP_URL_PATH );

	if ( ! $archive_path || ! $request_path ) {
		return false;
	}

	return trailingslashit( $archive_path ) === trailingslashit( $request_path );
}

/**
 * Resolve the GatherPress venue post assigned to an event.
 *
 * @param int $event_id Event post ID.
 * @return int Venue post ID, or 0 when no venue post can be resolved.
 */
function get_event_venue_post_id( int $event_id ): int {
	$terms = wp_get_object_terms(
		$event_id,
		\GatherPress\Core\Venue\Venue::TAXONOMY,
		array( 'fields' => 'all' )
	);

	if ( is_wp_error( $terms ) || empty( $terms ) ) {
		return 0;
	}

	$venue_slug = ltrim( $terms[0]->slug, '_' );
	if ( '' === $venue_slug ) {
		return 0;
	}

	$venue_post = get_page_by_path( $venue_slug, OBJECT, \GatherPress\Core\Venue\Venue::POST_TYPE );

	return $venue_post ? (int) $venue_post->ID : 0;
}

/**
 * Enable the "Show Timezone" GatherPress setting, disable anonymous RSVP
 * and Open RSVP, and pin the event permalink base, at the global setting level.
 *
 * GatherPress derives the event permalink base from the site language, so a
 * group switched to Japanese serves its events under `/イベント/`. The
 * occurrence rules in `gatherpress-recurring-events` only match `event/`,
 * which left every recurring event link on such a group a 404, and changing
 * the language would also break every link shared before the switch. Pinning
 * `events_url` keeps event URLs the same whatever language the group runs in.
 *
 * Timezone display used to be forced off here, because an event whose zone is
 * a bare UTC offset renders as "GMT+0000" and a group site is not required to
 * carry a `timezone_string`. Three testers asked for the timezone back (#2021),
 * and suppressing it is the worse trade: "6:00 PM" with no zone is wrong for
 * anyone reading it from somewhere else, where "6:00 PM GMT+0000" is merely
 * ugly. The front-end event form now makes the zone an explicit per-event
 * choice defaulting to a real identifier, so the ugly case is the exception
 * rather than the rule. See `inc/event-timezone.php`.
 *
 * Forced rather than left to GatherPress's own default (which is already on)
 * so the answer is the same on every group, including one whose organizer
 * switched it off before this changed.
 *
 * Capacity defaults to no limit, as the front-end form saves. GatherPress's
 * default of 50 applies to any event without a capacity of its own, so Meetup
 * imports put every RSVP past the 50th on the waiting list.
 *
 * Uses `option_`/`default_option_` (and `site_option_` variants; not `pre_option_`)
 * so the forced keys overlay the stored settings (or defaults when unset)
 * instead of replacing them.
 */
$force_gatherpress_settings = static function ( $value ) {
	if ( ! is_array( $value ) ) {
		$value = array();
	}

	$value['show_timezone']         = 1;
	$value['enable_anonymous_rsvp'] = 0;
	$value['enable_open_rsvp']      = 0;
	$value['events_url']            = 'event';
	$value['capacity']              = 0;

	return $value;
};
add_filter( 'option_gatherpress_settings', $force_gatherpress_settings );
add_filter( 'default_option_gatherpress_settings', $force_gatherpress_settings );
add_filter( 'site_option_gatherpress_settings', $force_gatherpress_settings );
add_filter( 'default_site_option_gatherpress_settings', $force_gatherpress_settings );

/**
 * Force anonymous RSVP off for all events on group sites.
 *
 * GatherPress checks `get_post_meta( $id, 'gatherpress_enable_anonymous_rsvp', true )`
 * to decide whether to show the anonymous checkbox. Returning a non-null value
 * from `get_post_metadata` short-circuits the real lookup; wrapping in an array
 * mirrors what WP would return for a single meta value of empty-string.
 */
add_filter(
	'get_post_metadata',
	static function ( $value, $object_id, $meta_key ) {
		if ( 'gatherpress_enable_anonymous_rsvp' === $meta_key ) {
			return array( '' );
		}

		return $value;
	},
	10,
	3
);

/**
 * Override the default Gravatar type for RSVP avatars.
 *
 * GatherPress hardcodes 'mystery' as the default and bakes it into the
 * URL via get_avatar_url(). This filter runs after (priority 20) and
 * rewrites the d= parameter in the already-built URL.
 */
add_filter(
	'get_avatar_data',
	static function ( array $args ): array {
		$default = get_option( 'avatar_default', 'wavatar' );

		if ( ! empty( $args['url'] ) && str_contains( $args['url'], 'd=mm' ) ) {
			$args['url'] = str_replace( 'd=mm', 'd=' . rawurlencode( $default ), $args['url'] );
		}

		if ( isset( $args['default'] ) && 'mystery' === $args['default'] ) {
			$args['default'] = $default;
		}

		return $args;
	},
	20
);

/**
 * Require login to post comments (Discussion section) on group sites.
 */
add_filter(
	'pre_option_comment_registration',
	static function () {
		return '1';
	}
);

/**
 * Grant edit_theme_options to editors so they can use the Site Editor
 * to customise their group site appearance (templates, colors, etc.).
 */
add_filter(
	'user_has_cap',
	static function ( array $allcaps, array $caps, array $args, $user ): array {
		if ( ! in_array( 'edit_theme_options', $caps, true ) ) {
			return $allcaps;
		}

		// Grant to editors (group organizers).
		if ( ! empty( $allcaps['edit_others_posts'] ) ) {
			$allcaps['edit_theme_options'] = true;
		}

		return $allcaps;
	},
	10,
	4
);

/**
 * The theme every group site runs.
 */
const GROUP_SITE_THEME = 'groups-site';

/**
 * Keep theme switching to network admins.
 *
 * `groups-site` isn't network-enabled, so once an organizer switches away
 * from it, it no longer shows up in Appearance > Themes and they can't switch
 * back (#2368). Mapped rather than filtered in `user_has_cap`, which super
 * admins skip.
 *
 * @param string[] $caps    Primitive caps the user needs.
 * @param string   $cap     Capability being checked.
 * @param int      $user_id User being checked.
 * @return string[]
 */
function restrict_switch_themes( array $caps, string $cap, int $user_id ): array {
	if ( 'switch_themes' === $cap && ! user_can( $user_id, 'manage_network' ) ) {
		$caps[] = 'do_not_allow';
	}

	return $caps;
}
add_filter( 'map_meta_cap', __NAMESPACE__ . '\restrict_switch_themes', 10, 3 );

/**
 * Backstop: put a group site back on `groups-site` if it ends up on another
 * theme anyway, e.g. through WP-CLI or code.
 *
 * The reverse of `revert_wrong_network_activation()` in
 * `wcorg-network-theme-control.php`. The network's root site isn't a group
 * and keeps whatever theme it has.
 */
function revert_group_site_theme(): void {
	if (
		GROUPS_ROOT_BLOG_ID === get_current_blog_id() ||
		GROUPS_NETWORK_ID !== (int) get_site()->network_id ||
		GROUP_SITE_THEME === get_stylesheet()
	) {
		return;
	}

	switch_theme( GROUP_SITE_THEME );

	// Appearance > Themes would otherwise also say "New theme activated."
	// under the notice below, about the theme this just switched away from.
	unset( $_GET['activated'] );

	add_action(
		'admin_notices',
		static function () {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Group sites always use the Groups theme, so this site has been switched back to it.', 'wordcamporg' )
			);
		}
	);
}
add_action( 'after_switch_theme', __NAMESPACE__ . '\revert_group_site_theme' );

/**
 * Keep the theme's locked blocks in place for everyone but network admins.
 *
 * The theme locks its shared blocks with `lock: { move, remove }`, but
 * anyone in the Site Editor can unlock them, or edit the markup in the code
 * editor, unless both are turned off (#2368).
 *
 * @param array $settings Block editor settings.
 * @return array
 */
function restrict_block_locking( array $settings ): array {
	if ( ! current_user_can( 'manage_network' ) ) {
		$settings['canLockBlocks']      = false;
		$settings['codeEditingEnabled'] = false;
	}

	return $settings;
}
add_filter( 'block_editor_settings_all', __NAMESPACE__ . '\restrict_block_locking' );

/**
 * Keep the theme's locked blocks visible on the site.
 *
 * The block "Hide" menu ignores the lock, and its "Omit from published
 * content" leaves a locked block, such as the shared header, out of the page
 * just as removing it would (#2368). Gutenberg offers it to anyone who can
 * edit the block, with no setting to turn it off, so a locked block's
 * visibility is dropped where it renders instead. This also covers a template
 * saved hidden before this, or through the REST API.
 *
 * @param array $parsed_block Block about to be rendered.
 * @return array
 */
function keep_locked_blocks_visible( array $parsed_block ): array {
	if ( ! empty( $parsed_block['attrs']['lock']['remove'] ) ) {
		unset( $parsed_block['attrs']['metadata']['blockVisibility'] );
	}

	return $parsed_block;
}
add_filter( 'render_block_data', __NAMESPACE__ . '\keep_locked_blocks_visible' );

/**
 * Keep templates and template parts read-only for everyone but network admins.
 *
 * A saved copy stops getting theme updates and translations, and most broke
 * something (#2446). Organizers can still reset a template to the theme's or
 * delete their copy. Wrapping the permission check drops the write methods
 * from the REST `Allow` header too, which the editors read to hide template
 * editing.
 *
 * @param array $endpoints REST routes and their handlers.
 * @return array
 */
function lock_templates( array $endpoints ): array {
	foreach ( $endpoints as $route => $handlers ) {
		// Templates, template parts, and their autosaves. Gutenberg's Template
		// Activation experiment moves template saves to `created-templates`.
		if ( ! str_starts_with( $route, '/wp/v2/template' ) && ! str_starts_with( $route, '/wp/v2/created-templates' ) ) {
			continue;
		}

		foreach ( $handlers as $key => $handler ) {
			$method = is_int( $key ) && is_array( $handler['callback'] ?? null ) ? $handler['callback'][1] : '';

			if ( ! in_array( $method, array( 'create_item', 'update_item' ), true ) ) {
				continue;
			}

			$check = $handler['permission_callback'];
			// Only the templates controller treats `source=theme` as a reset;
			// the posts one behind `created-templates` would save the content.
			$can_reset = 'update_item' === $method && $handler['callback'][0] instanceof \WP_REST_Templates_Controller;

			$endpoints[ $route ][ $key ]['permission_callback'] = static function ( $request ) use ( $check, $can_reset ) {
				$is_reset = $can_reset && 'theme' === $request['source'];

				if ( ! $is_reset && ! current_user_can( 'manage_network' ) ) {
					return new \WP_Error(
						'groups_locked_template',
						__( 'Every group uses the templates from the Groups theme, so they can\'t be changed here.', 'wordcamporg' ),
						array( 'status' => rest_authorization_required_code() )
					);
				}

				return call_user_func( $check, $request );
			};
		}
	}

	return $endpoints;
}
add_filter( 'rest_endpoints', __NAMESPACE__ . '\lock_templates' );

/**
 * Keep organizers out of template editing in the Site Editor.
 *
 * Template links, including the admin bar's "Edit site", go to the Site Editor
 * home instead. Core turns older URLs into `p` ones before this runs again.
 */
function hide_site_editor_templates(): void {
	if ( current_user_can( 'manage_network' ) ) {
		return;
	}

	$path = sanitize_text_field( wp_unslash( $_GET['p'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing.

	if ( '/template' === $path || str_starts_with( $path, '/wp_template/' ) ) {
		wp_safe_redirect( admin_url( 'site-editor.php' ) );
		exit;
	}

	wp_add_inline_style( 'wp-edit-site', '#template-navigation-item { display: none; }' );

	// The editor's own links open a template without loading the page again,
	// such as the home preview of a group with a posts front page.
	$guard  = array(
		'homeIsTemplate' => 'page' !== get_option( 'show_on_front' ) || ! get_option( 'page_on_front' ),
		'message'        => __( 'Every group uses the templates from the Groups theme, so they can\'t be changed here.', 'wordcamporg' ),
	);
	$script = <<<'JS'
	( function ( guard ) {
		wp.data.subscribe( function () {
			const url = new URL( window.location.href );
			const path = url.searchParams.get( 'p' ) || '/';
			const isTemplate = path.startsWith( '/wp_template' ) || ( '/' === path && guard.homeIsTemplate );

			if ( 'edit' !== url.searchParams.get( 'canvas' ) || ! isTemplate ) {
				return;
			}

			// Back to the preview. The router reads the URL again on `popstate`.
			url.searchParams.delete( 'canvas' );
			window.history.replaceState( window.history.state, '', url );
			window.dispatchEvent( new PopStateEvent( 'popstate', { state: window.history.state } ) );
			wp.data.dispatch( 'core/notices' ).createNotice( 'info', guard.message, {
				id: 'groups-locked-template',
				type: 'snackbar',
			} );
		} );
	} )
	JS;

	wp_add_inline_script( 'wp-edit-site', sprintf( '%s( %s );', $script, wp_json_encode( $guard ) ) );
}
add_action( 'load-site-editor.php', __NAMESPACE__ . '\hide_site_editor_templates' );

/**
 * Keep saved template copies from being changed outside the REST API, such as
 * by restoring a revision.
 *
 * @param string[] $caps    Primitive caps the user needs.
 * @param string   $cap     Capability being checked.
 * @param int      $user_id User being checked.
 * @param array    $args    Extra arguments, starting with the post ID.
 * @return string[]
 */
function lock_template_posts( array $caps, string $cap, int $user_id, array $args ): array {
	if (
		'edit_post' === $cap &&
		in_array( get_post_type( $args[0] ?? 0 ), array( 'wp_template', 'wp_template_part' ), true ) &&
		! user_can( $user_id, 'manage_network' )
	) {
		$caps[] = 'do_not_allow';
	}

	return $caps;
}
add_filter( 'map_meta_cap', __NAMESPACE__ . '\lock_template_posts', 10, 4 );

/**
 * When searching on the events archive, keep the archive template active
 * instead of switching to the search template. WordPress treats ?s= as a
 * search query which loads search.html — we want to stay on the archive
 * so the Query Loop handles the filtering.
 */
add_action(
	'pre_get_posts',
	static function ( \WP_Query $query ): void {
		if ( ! $query->is_main_query() || is_admin() ) {
			return;
		}

		$post_type          = $query->get( 'post_type' );
		$is_event_post_type = 'gatherpress_event' === $post_type
			|| ( is_array( $post_type ) && in_array( 'gatherpress_event', $post_type, true ) );

		// If this is a search on the events archive path, force it back to archive.
		if ( $query->is_search() && ( isset( $_GET['event_time'] ) || $is_event_post_type || is_event_archive_request_uri() ) ) {
			$query->is_search            = false;
			$query->is_archive           = true;
			$query->is_post_type_archive = true;
			$query->set( 'post_type', 'gatherpress_event' );
		}
	},
	1
);

/**
 * Register event speakers post meta.
 *
 * Stores an array of user IDs who are speaking at the event.
 */
function register_event_speakers_meta(): void {
	register_post_meta(
		'gatherpress_event',
		'_event_speakers',
		array(
			'type'          => 'array',
			'single'        => true,
			'default'       => array(),
			'show_in_rest'  => array(
				'schema' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'integer' ),
				),
			),
			'auth_callback' => static function ( $allowed, $meta_key, $post_id ) {
				return current_user_can( 'edit_post', (int) $post_id );
			},
		)
	);
}
add_action( 'init', __NAMESPACE__ . '\register_event_speakers_meta' );

/**
 * Register a 480px image size for event cards and hero images.
 *
 * Here and not in the theme, because Meetup imports sideload photos from the
 * network admin, where no group's theme is loaded.
 */
function register_event_card_image_size(): void {
	add_image_size( 'groups-event-card', 480, 0 );
}
add_action( 'after_setup_theme', __NAMESPACE__ . '\register_event_card_image_size' );

/**
 * Rewrite the search block form action on the events archive to submit
 * to the archive URL instead of the default search URL, so search results
 * stay scoped to events. Also remove the required attribute and handle clearing
 * the search field to restore the full list of upcoming events.
 */
add_filter(
	'render_block_core/search',
	static function ( string $content ): string {
		if ( ! is_post_type_archive( 'gatherpress_event' ) ) {
			return $content;
		}

		$archive_url = get_post_type_archive_link( 'gatherpress_event' );
		$content     = preg_replace(
			'/action="[^"]*"/',
			'action="' . esc_url( $archive_url ) . '"',
			$content
		);

		// Remove required attribute safely and mark the events search form for the clear script.
		$processor = new \WP_HTML_Tag_Processor( $content );
		while ( $processor->next_tag() ) {
			if ( 'FORM' === $processor->get_tag() ) {
				$processor->set_attribute( 'data-events-search-form', '1' );
			} elseif ( 'INPUT' === $processor->get_tag() ) {
				$processor->remove_attribute( 'required' );
			}
		}
		$content = $processor->get_updated_html();

		// Add hidden field to default to "all" time when searching.
		$hidden = '<input type="hidden" name="event_time" value="all" />';

		// Keep the applied format and language, so searching narrows the
		// current view rather than resetting it back to every event (#2035).
		$format = get_event_format_filter();

		if ( 'all' !== $format ) {
			$hidden .= sprintf(
				'<input type="hidden" name="event_format" value="%s" />',
				esc_attr( $format )
			);
		}

		$language = get_event_language_filter();

		if ( 'all' !== $language ) {
			$hidden .= sprintf(
				'<input type="hidden" name="event_language" value="%s" />',
				esc_attr( $language )
			);
		}

		$topic = get_event_topic_filter();

		if ( 'all' !== $topic ) {
			$hidden .= sprintf(
				'<input type="hidden" name="event_topic" value="%s" />',
				esc_attr( $topic )
			);
		}

		$content = str_replace( '</form>', $hidden . '</form>', $content );

		return $content;
	}
);

/**
 * Normalize the event time filter ('upcoming', 'past', 'all').
 *
 * An empty search query should not force the "all" time view. Reverts to "upcoming"
 * when search query is empty and time is "all".
 *
 * @param string      $time   The event time filter slug.
 * @param string|null $search The search query string. If null, reads from $_GET['s'].
 * @return string Normalized time filter.
 */
function normalize_event_time_filter( string $time, ?string $search = null ): string {
	if ( null === $search ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state.
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : null;
	}

	if ( null !== $search && '' === trim( $search ) && 'all' === $time ) {
		return 'upcoming';
	}

	return $time;
}

/**
 * Register query filter options for event archive filtering.
 */
add_filter(
	'wporg_query_filter_options_event_time',
	static function (): array {
		$current = isset( $_GET['event_time'] ) ? sanitize_text_field( wp_unslash( $_GET['event_time'] ) ) : 'upcoming';
		$current = normalize_event_time_filter( $current );

		$options = array(
			'upcoming' => __( 'Upcoming', 'wordcamporg' ),
			'past'     => __( 'Past', 'wordcamporg' ),
			'all'      => __( 'All', 'wordcamporg' ),
		);

		if ( ! isset( $options[ $current ] ) ) {
			$current = 'upcoming';
		}

		$selected = array( $current );

		/*
		 * Name the applied view in the toggle, on the default view too. Single-
		 * select filters get no count badge from the wporg block, so a bare
		 * "Time" says only which axis the control filters on, not what picking
		 * it will offer or what is already applied (#2059). "Time: Upcoming"
		 * reads like the select it behaves as, and the reader can infer the
		 * rest of the set from the value in front of them.
		 */
		$label = sprintf(
			/* translators: %s: the selected time filter, e.g. "Past". */
			__( 'Time: %s', 'wordcamporg' ),
			$options[ $current ]
		);

		return array(
			'label'    => $label,
			'title'    => __( 'Filter by time', 'wordcamporg' ),
			'key'      => 'event_time',
			'action'   => get_post_type_archive_link( 'gatherpress_event' ),
			'options'  => $options,
			'selected' => $selected,
		);
	}
);

/**
 * The archive's format filter values, in the order they are offered.
 *
 * Keyed by the value that travels in the URL. "Format" rather than "Location"
 * because the axis is how you take part, not where the group is: a group's
 * country is site meta and identical for every event on its archive (#2035).
 *
 * @return array<string, string> Value => label.
 */
function get_event_format_filter_options(): array {
	return array(
		'all'       => __( 'All', 'wordcamporg' ),
		'in-person' => __( 'In person', 'wordcamporg' ),
		'online'    => __( 'Online', 'wordcamporg' ),
	);
}

/**
 * The format filter the current request asks for.
 *
 * Anything unrecognized falls back to `all`, which is also the default: the
 * archive's job is to list the group's events, so an unreadable filter should
 * widen the view rather than empty it.
 *
 * @return string One of the keys of `get_event_format_filter_options()`.
 */
function get_event_format_filter(): string {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state.
	$format = isset( $_GET['event_format'] ) ? sanitize_text_field( wp_unslash( $_GET['event_format'] ) ) : 'all';

	return isset( get_event_format_filter_options()[ $format ] ) ? $format : 'all';
}

/**
 * The published events carrying GatherPress's `online-event` venue term, or
 * an online link.
 *
 * The "Online" format filter is `post__in` this list.
 *
 * Deliberately *not* a `tax_query` on the archive's own query. A tax query
 * joins `term_relationships`, which makes WP_Query select `DISTINCT` — and
 * that collapses the duplicate rows `gatherpress-recurring-events` adds
 * through its `posts_clauses` LEFT JOIN to turn a series into one row per
 * date. Filtering by format would then silently show a weekly series once
 * instead of on each of its dates. Resolving the IDs in a separate query
 * keeps the join off the archive's SQL.
 *
 * The separate query asks for `fields => ids`, which is also what makes it
 * safe: `Query::clauses()` bails on ID queries, so it does not expand into
 * occurrences itself.
 *
 * @return int[] Event post IDs, empty when the group runs nothing online.
 */
function get_online_event_ids(): array {
	$venue_ids = get_event_ids_by_venue_kind();

	return $venue_ids['online'];
}

/**
 * The published events at a physical venue and not online.
 *
 * The "In person" format filter is `post__in` this list. An event with no
 * venue at all isn't on it: its card shows no format badge, so listing it
 * under "In person" would have the filter disagree with the card (#2449).
 * Hybrid events carry both terms and stay out, as they always have.
 *
 * @return int[] Event post IDs, empty when the group runs nothing in person.
 */
function get_in_person_event_ids(): array {
	$venue_ids = get_event_ids_by_venue_kind();

	return array_values( array_diff( $venue_ids['physical'], $venue_ids['online'] ) );
}

/**
 * The published events that are online (the `online-event` venue term, or an
 * online link), and those with a physical venue term.
 *
 * Read from the term relationships rather than through a venue `tax_query`.
 * GatherPress's `leave_password_protected_events_out()` drops
 * password-protected events from any front-end query that filters by venue,
 * so a format filter would hide them from visitors while "All" still lists
 * them with their badge. See `get_online_event_ids()` for why this is a
 * separate query.
 *
 * @return array{online: int[], physical: int[]} Event post IDs.
 */
function get_event_ids_by_venue_kind(): array {
	$taxonomy = Venue_Setup::get_instance()->taxonomy_for_event_post_type( Event::POST_TYPE );
	$term_ids = get_terms(
		array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'fields'     => 'id=>slug',
		)
	);

	$ids = array(
		'online'   => array(),
		'physical' => array(),
	);

	$term_ids          = is_array( $term_ids ) ? $term_ids : array();
	$online_term_ids   = array_keys( $term_ids, 'online-event', true );
	$physical_term_ids = array_diff( array_keys( $term_ids ), $online_term_ids );

	foreach ( array(
		'online'   => $online_term_ids,
		'physical' => $physical_term_ids,
	) as $kind => $kind_term_ids ) {
		$object_ids = $kind_term_ids ? get_objects_in_term( $kind_term_ids, $taxonomy ) : array();

		if ( ! is_array( $object_ids ) || ! $object_ids ) {
			continue;
		}

		$ids[ $kind ] = array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => 'gatherpress_event',
					'post_status'    => 'publish',
					'post__in'       => array_map( 'intval', $object_ids ),
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			)
		);
	}

	/*
	 * A saved online link counts as online too, as it does for the card's
	 * format badge (`get_event_format()` in the groups-site theme). The link
	 * can outlive the `online-event` term: switching off the online-event
	 * block's toggle in wp-admin removes the term and keeps the link. Without
	 * this, the card would say "Online" while neither filter listed the event.
	 */
	$linked_ids = get_posts(
		array(
			'post_type'      => 'gatherpress_event',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- A separate ID lookup, for the reasons `get_online_event_ids()` gives.
				array(
					'key'     => 'gatherpress_online_event_link',
					'value'   => '',
					'compare' => '!=',
				),
			),
		)
	);

	$ids['online'] = array_values( array_unique( array_merge( $ids['online'], array_map( 'intval', $linked_ids ) ) ) );

	return $ids;
}

/**
 * Register the archive's format filter options.
 */
add_filter(
	'wporg_query_filter_options_event_format',
	static function (): array {
		$options = get_event_format_filter_options();
		$current = get_event_format_filter();

		return array(
			// Named the same way the Time filter is, and for the same reason
			// (#2059): a single-select filter gets no count badge, so a bare
			// "Format" would say which axis the control filters on but not
			// what is already applied.
			'label'    => sprintf(
				/* translators: %s: the selected format filter, e.g. "Online". */
				__( 'Format: %s', 'wordcamporg' ),
				$options[ $current ]
			),
			'title'    => __( 'Filter by format', 'wordcamporg' ),
			'key'      => 'event_format',
			'action'   => get_post_type_archive_link( 'gatherpress_event' ),
			'options'  => $options,
			'selected' => array( $current ),
		);
	}
);

/**
 * The languages this group actually runs events in, as value => label.
 *
 * Built from the events rather than from the 593-entry language list: an
 * archive control is for narrowing what is in front of you, and a group that
 * meets in Spanish has no use for the other 592. Returns an empty array when
 * the answer would not narrow anything — no language recorded anywhere, or a
 * single one — and `wporg/query-filter` renders nothing for a filter with no
 * options, so the control disappears on the groups it cannot help.
 *
 * @return array<string, string> Value => label, or an empty array to hide the filter.
 */
function get_event_language_filter_options(): array {
	$named = array();

	foreach ( get_language_tagged_event_ids() as $event_id ) {
		$code = get_event_language( $event_id );
		$name = '' === $code ? '' : get_language_name( $code );

		if ( '' !== $name ) {
			$named[ $code ] = $name;
		}
	}

	// One language is not a choice: "All" and "Spanish" would select the same
	// events, so the control would only ever cost the reader a click.
	if ( count( $named ) < 2 ) {
		return array();
	}

	uasort( $named, static fn( string $first, string $second ): int => strcasecmp( transliterate( $first ), transliterate( $second ) ) );

	return array( 'all' => __( 'All', 'wordcamporg' ) ) + $named;
}

/**
 * The language filter the current request asks for.
 *
 * Anything the group does not run events in falls back to `all`, for the same
 * reason the format filter does: an unreadable filter should widen the archive
 * rather than empty it.
 *
 * @return string A key of `get_event_language_filter_options()`, or 'all'.
 */
function get_event_language_filter(): string {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state.
	$language = isset( $_GET['event_language'] ) ? sanitize_text_field( wp_unslash( $_GET['event_language'] ) ) : 'all';

	return isset( get_event_language_filter_options()[ $language ] ) ? $language : 'all';
}

/**
 * The published events that carry a language at all.
 *
 * Separate `fields => ids` query for the same two reasons `get_online_event_ids()`
 * uses one: it keeps the `postmeta` join off the archive's own SQL, and
 * `Query::clauses()` bails on ID queries, so it does not expand a series into
 * one row per occurrence here.
 *
 * @return int[] Event post IDs.
 */
function get_language_tagged_event_ids(): array {
	$ids = get_posts(
		array(
			'post_type'      => 'gatherpress_event',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- The archive filters on it; see the docblock.
				array(
					'key'     => LANGUAGE_META_KEY,
					'compare' => 'EXISTS',
				),
			),
		)
	);

	$ids = array_map( 'intval', $ids );

	// One query for every language on the archive instead of one per event,
	// since the options list and the filter both read each event's meta back.
	if ( $ids ) {
		update_meta_cache( 'post', $ids );
	}

	return $ids;
}

/**
 * The published events run in one language.
 *
 * @param string $code Language subtag.
 * @return int[] Event post IDs, empty when the group runs nothing in it.
 */
function get_event_ids_for_language( string $code ): array {
	return array_values(
		array_filter(
			get_language_tagged_event_ids(),
			static fn( int $event_id ): bool => get_event_language( $event_id ) === $code
		)
	);
}

/**
 * Register the archive's language filter options.
 */
add_filter(
	'wporg_query_filter_options_event_language',
	static function (): array {
		$options = get_event_language_filter_options();

		if ( ! $options ) {
			return array();
		}

		$current = get_event_language_filter();

		return array(
			// Named the way Time and Format are, and for the same reason
			// (#2059): a single-select filter gets no count badge, so a bare
			// "Language" would say which axis the control filters on but not
			// what is already applied.
			'label'    => sprintf(
				/* translators: %s: the selected language filter, e.g. "Spanish". */
				__( 'Language: %s', 'wordcamporg' ),
				$options[ $current ]
			),
			'title'    => __( 'Filter by language', 'wordcamporg' ),
			'key'      => 'event_language',
			'action'   => get_post_type_archive_link( 'gatherpress_event' ),
			'options'  => $options,
			'selected' => array( $current ),
		);
	}
);

/**
 * The topics this group has tagged a published event with, as slug => name.
 *
 * Keyed by slug because that is what the event page links with. Unlike the
 * language control, one topic is still a choice: plenty of events carry no
 * topic at all, so "All" and that topic select different events. Empty when
 * no event has a topic, which hides the control.
 *
 * @return array<string, string> Value => label, or an empty array to hide the filter.
 */
function get_event_topic_filter_options(): array {
	/*
	 * Without GatherPress there are no topics, and no `Topic` class to read
	 * the taxonomy from. The events empty state asks for the topic filter,
	 * and the editor's pattern list renders that pattern on every group site.
	 */
	if ( ! class_exists( Topic::class ) ) {
		return array();
	}

	$terms = get_terms(
		array(
			'taxonomy'   => Topic::TAXONOMY,
			// Counts published events only, so a topic that lives on a draft
			// is not offered as a filter that would come back empty.
			'hide_empty' => true,
			'orderby'    => 'name',
		)
	);

	if ( ! is_array( $terms ) || ! $terms ) {
		return array();
	}

	$named = array();

	foreach ( $terms as $term ) {
		$named[ $term->slug ] = html_entity_decode( $term->name );
	}

	return array( 'all' => __( 'All', 'wordcamporg' ) ) + $named;
}

/**
 * The topic filter the current request asks for.
 *
 * Run through `sanitize_title()` because a topic with non-ASCII letters has
 * a percent-encoded slug, and PHP hands the query arg back decoded. Anything
 * the group has no events on falls back to `all`, like the other filters.
 *
 * @return string A key of `get_event_topic_filter_options()`, or 'all'.
 */
function get_event_topic_filter(): string {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state.
	// `?event_topic[]=` arrives as an array, which `sanitize_title()` can't take.
	$topic = isset( $_GET['event_topic'] ) && is_string( $_GET['event_topic'] ) ? sanitize_title( wp_unslash( $_GET['event_topic'] ) ) : 'all';

	return isset( get_event_topic_filter_options()[ $topic ] ) ? $topic : 'all';
}

/**
 * The published events tagged with one topic.
 *
 * A separate `fields => ids` query for the reasons `get_online_event_ids()`
 * gives: a tax query on the archive's own SQL would collapse a recurring
 * series into one row.
 *
 * @param string $slug Topic slug.
 * @return int[] Event post IDs.
 */
function get_event_ids_for_topic( string $slug ): array {
	$ids = get_posts(
		array(
			'post_type'      => 'gatherpress_event',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- The archive filters on it; see the docblock.
				array(
					'taxonomy'         => Topic::TAXONOMY,
					'field'            => 'slug',
					'terms'            => array( $slug ),
					// A topic filter means that topic, not its children too.
					'include_children' => false,
				),
			),
		)
	);

	return array_map( 'intval', $ids );
}

/**
 * Register the archive's topic filter options.
 */
add_filter(
	'wporg_query_filter_options_event_topic',
	static function (): array {
		$options = get_event_topic_filter_options();

		if ( ! $options ) {
			return array();
		}

		$current = get_event_topic_filter();

		return array(
			// Named the way the other filters are (#2059).
			'label'    => sprintf(
				/* translators: %s: the selected topic filter, e.g. "Accessibility". */
				__( 'Topic: %s', 'wordcamporg' ),
				$options[ $current ]
			),
			'title'    => __( 'Filter by topic', 'wordcamporg' ),
			'key'      => 'event_topic',
			'action'   => get_post_type_archive_link( 'gatherpress_event' ),
			'options'  => $options,
			'selected' => array( $current ),
		);
	}
);

/**
 * Carry the archive's other view state through each filter's form.
 *
 * Every `wporg/query-filter` renders a form holding only its own control, so
 * submitting one would otherwise drop every other parameter in the URL and
 * silently reset the sibling filter and the search term. With one filter on
 * the archive that only cost the search term; with two it would make them
 * mutually exclusive, which is the whole point of having both.
 */
add_action(
	'wporg_query_filter_in_form',
	static function ( string $key ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view state.
		$carried = array();

		if ( 'event_time' !== $key && isset( $_GET['event_time'] ) ) {
			$carried['event_time'] = normalize_event_time_filter(
				sanitize_text_field( wp_unslash( $_GET['event_time'] ) )
			);
		}

		if ( 'event_format' !== $key && 'all' !== get_event_format_filter() ) {
			$carried['event_format'] = get_event_format_filter();
		}

		if ( 'event_language' !== $key && 'all' !== get_event_language_filter() ) {
			$carried['event_language'] = get_event_language_filter();
		}

		if ( 'event_topic' !== $key && 'all' !== get_event_topic_filter() ) {
			$carried['event_topic'] = get_event_topic_filter();
		}

		if ( isset( $_GET['s'] ) && '' !== trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) ) {
			$carried['s'] = sanitize_text_field( wp_unslash( $_GET['s'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		foreach ( $carried as $name => $value ) {
			printf(
				'<input type="hidden" name="%s" value="%s" />',
				esc_attr( $name ),
				esc_attr( $value )
			);
		}
	}
);

/**
 * Label the archive's result count in the query's own terms.
 *
 * The wporg/query-total block defaults to "N items"; on a page whose only
 * content is events, that generic label reads like lorem ipsum.
 */
add_filter(
	'wporg_query_total_label',
	static function ( string $label, int $found_posts, \WP_Block $block ): string {
		if ( 'gatherpress_event' !== ( $block->context['query']['postType'] ?? '' ) ) {
			return $label;
		}

		/* translators: %s: the number of events found. */
		return _n( '%s event', '%s events', $found_posts, 'wordcamporg' );
	},
	10,
	3
);

/**
 * Add event_time as an allowed query var.
 */
add_filter(
	'query_vars',
	static function ( array $vars ): array {
		$vars[] = 'event_time';
		$vars[] = 'event_format';
		$vars[] = 'event_language';
		$vars[] = 'event_topic';
		return $vars;
	}
);

/**
 * Map the archive's controls onto the event query's arguments.
 *
 * GatherPress supplies the SQL for upcoming and past event queries. This only
 * maps the archive's event_time, format, language, and topic controls and its
 * search field onto the native query arguments.
 *
 * @param array $query_vars The query's arguments, already set to the default
 *                          (upcoming) view.
 * @return array The arguments for the view the request asks for.
 */
function get_event_archive_query_vars( array $query_vars ): array {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view state.
	$time_filter = isset( $_GET['event_time'] ) ? sanitize_text_field( wp_unslash( $_GET['event_time'] ) ) : 'upcoming';

	// An empty search query should not force the "all" time view.
	if ( isset( $_GET['s'] ) && '' === trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) && 'all' === $time_filter ) {
		$time_filter = 'upcoming';
	}

	if ( 'past' === $time_filter ) {
		$query_vars['gatherpress_event_query'] = 'past';
		$query_vars['include_unfinished']      = 0;
		$query_vars['order']                   = 'DESC';
	} elseif ( 'all' === $time_filter ) {
		unset( $query_vars['gatherpress_event_query'] );

		// GatherPress's datetime ordering is tied to its upcoming/past
		// filters, so use a stable core ordering when showing both.
		$query_vars['orderby'] = 'date';
		$query_vars['order']   = 'DESC';
	}

	$format_filter   = get_event_format_filter();
	$language_filter = get_event_language_filter();
	$topic_filter    = get_event_topic_filter();

	/*
	 * Every ID filter has to resolve into the one `post__in`. WP_Query
	 * treats `post__in` and `post__not_in` as an if/elseif (see
	 * `parse_where()`), so a `post__not_in` left beside a `post__in`
	 * would be dropped without a word. Each filter narrows to a set in
	 * `$included`, and the sets are intersected in PHP.
	 */
	$included = array();

	if ( 'all' !== $language_filter ) {
		$included[] = get_event_ids_for_language( $language_filter );
	}

	if ( 'all' !== $topic_filter ) {
		$included[] = get_event_ids_for_topic( $topic_filter );
	}

	if ( 'online' === $format_filter ) {
		$included[] = get_online_event_ids();
	} elseif ( 'in-person' === $format_filter ) {
		$included[] = get_in_person_event_ids();
	}

	if ( $included ) {
		$ids = count( $included ) > 1 ? array_values( array_intersect( ...$included ) ) : $included[0];

		// `array( 0 )` rather than an empty array: an empty `post__in` is
		// ignored by WP_Query, which would show every event under a
		// filter that matched none.
		$query_vars['post__in'] = $ids ? $ids : array( 0 );
	}

	// Pass through search if present.
	if ( ! empty( $_GET['s'] ) ) {
		$query_vars['s'] = sanitize_text_field( wp_unslash( $_GET['s'] ) );
	}

	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	return $query_vars;
}

/**
 * Render the events archive grid from the main query.
 *
 * The archive template's Query Loop inherits the main query, so this is where
 * the grid's page size, order, and the archive's filters are applied. Being
 * the main query is what lets core skip lazy-loading the first card images,
 * which hold the page's largest contentful paint, and it saves running a main
 * query only to throw it away for a Query Loop of its own.
 *
 * Runs at priority 5 so `gatherpress_event_query` is set before GatherPress
 * reads it at 10 (`Event\Query::prepare_event_query_before_execution()`).
 *
 * @param \WP_Query $query The query about to run.
 */
function apply_event_archive_main_query( \WP_Query $query ): void {
	if ( is_admin() || ! $query->is_main_query() || $query->is_feed() || ! $query->is_post_type_archive( 'gatherpress_event' ) ) {
		return;
	}

	$query_vars = get_event_archive_query_vars(
		array(
			'posts_per_page'          => 12,
			'gatherpress_event_query' => 'upcoming',
			'include_unfinished'      => 1,
			'orderby'                 => 'datetime',
			'order'                   => 'ASC',
		)
	);

	// The "All" view drops the upcoming/past constraint altogether.
	if ( ! isset( $query_vars['gatherpress_event_query'] ) ) {
		$query->set( 'gatherpress_event_query', '' );
	}

	foreach ( $query_vars as $name => $value ) {
		$query->set( $name, $value );
	}
}
add_action( 'pre_get_posts', __NAMESPACE__ . '\apply_event_archive_main_query', 5 );

/**
 * Where an old Query Loop page link on the events archive now lives.
 *
 * Before the grid rendered from the main query, its Query Loop paginated with
 * `?query-page=N` (or `?query-{id}-page=N`). Those links are bookmarked and
 * indexed, and would now quietly show page 1, so they move to `/page/N/` with
 * the rest of the view state kept.
 *
 * @return string The URL to send the request to, or an empty string when it
 *                is not an old page link on the events archive.
 */
function get_legacy_event_archive_pagination_redirect(): string {
	if ( ! is_post_type_archive( 'gatherpress_event' ) ) {
		return '';
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view state.
	foreach ( $_GET as $key => $value ) {
		if ( ! preg_match( '/^query(-\d+)?-page$/', (string) $key ) ) {
			continue;
		}

		$page = is_string( $value ) ? absint( $value ) : 0;

		// `get_pagenum_link()` keeps the rest of the query string, and writes
		// `/page/N/` or `?paged=N` to suit the permalink structure.
		return remove_query_arg( $key, get_pagenum_link( max( 1, $page ), false ) );
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	return '';
}

/**
 * Redirect old Query Loop page links on the events archive.
 *
 * @see get_legacy_event_archive_pagination_redirect()
 */
function redirect_legacy_event_archive_pagination(): void {
	$url = get_legacy_event_archive_pagination_redirect();

	if ( '' === $url ) {
		return;
	}

	wp_safe_redirect( $url, 301 );
	exit;
}
add_action( 'template_redirect', __NAMESPACE__ . '\redirect_legacy_event_archive_pagination', 5 );

/**
 * Prevent GatherPress from 404-ing the event archive.
 *
 * GatherPress expects a WordPress page with the event rewrite slug to be
 * configured as an archive page. Without it, handle_event_archive_redirect()
 * sets a 404. We use a block theme template instead, so remove the redirect.
 */
add_action(
	'template_redirect',
	static function (): void {
		if ( ! class_exists( '\GatherPress\Core\Event\Setup' ) ) {
			return;
		}
		$setup = \GatherPress\Core\Event\Setup::get_instance();
		remove_action( 'template_redirect', array( $setup, 'handle_event_archive_redirect' ) );
	},
	1
);

/**
 * Append venue description and access requirements to the venue block output.
 *
 * GatherPress venue blocks only render address, phone, and website. This
 * filter adds the venue post content (description) and the
 * accessRequirements field from the venue information meta.
 *
 * Priority 20 so this runs after the password gate at priority 5
 * ({@see hide_venue_block_for_protected_event()}): for a protected event the
 * gate has already blanked $content, and the empty-content guard below then
 * bails rather than stranding the description under a withheld venue.
 *
 * GatherPress 0.35.x renders the venue block through its `render.php`
 * render_callback, which runs before any `render_block` filter, and registers
 * no `render_block_gatherpress/venue` callback of its own. So nothing competes
 * for this filter or rebuilds $content after us; the content we append to is
 * what render.php produced.
 */
add_filter(
	'render_block_gatherpress/venue',
	static function ( string $content ): string {
		// GatherPress seeds venue content with a venue block. Rendered into the
		// description below, it would repeat the address and map credit.
		static $rendering = false;
		if ( $rendering ) {
			return '';
		}

		// GatherPress renders nothing when it cannot resolve a venue the
		// viewer may see. Appending to that empty string would leave the
		// description stranded in the event card with no heading, name or
		// address around it, which reads as a stray sentence rather than a
		// venue. Nothing to append to means nothing to append.
		if ( '' === trim( $content ) ) {
			return $content;
		}

		// Only the viewed event: its "More events" cards render venue blocks too.
		$event_id = get_the_ID();
		if ( ! is_singular( 'gatherpress_event' ) || get_queried_object_id() !== $event_id ) {
			return $content;
		}

		$venue_id = get_event_venue_post_id( $event_id );
		if ( ! $venue_id ) {
			return $content;
		}

		$venue_desc = get_post_field( 'post_content', $venue_id );
		$access     = get_post_meta( $venue_id, 'gatherpress_access_requirements', true );

		$extra = '';

		if ( $venue_desc ) {
			$rendering = true;
			$plain     = wp_strip_all_tags( do_blocks( $venue_desc ) );
			$rendering = false;
			$plain     = trim( $plain );
			if ( $plain ) {
				$extra .= '<p class="wporg-venue-description">' . esc_html( $plain ) . '</p>';
			}
		}

		if ( $access ) {
			$extra .= '<p class="wporg-venue-access"><strong>'
				. esc_html__( 'Access:', 'wordcamporg' ) . '</strong> '
				. esc_html( $access ) . '</p>';
		}

		if ( $extra ) {
			$content .= '<div class="wporg-venue-extra">' . $extra . '</div>';
		}

		return $content;
	},
	20
);

/**
 * Hide a venue block when the event that hosts it is password-protected.
 *
 * The venue is part of the event, so it must follow the event's password
 * wherever the block renders — the event's own page (including the sidebar
 * details card), a list card, or a home-page card. This runs at render time,
 * where the hosting event is reliably known: GatherPress passes it as the
 * block's `postId` context, and the current post is it otherwise. Blanking the
 * whole block output (priority 5, before the append filter above) also stops
 * that filter adding the description and access notes.
 *
 * @param string         $content  Rendered block content.
 * @param array          $block    Parsed block (unused).
 * @param \WP_Block|null $instance Block instance, carrying the `postId` context, or null when the filter is applied without one.
 *
 * @return string The content, or an empty string for a protected event.
 */
function hide_venue_block_for_protected_event( string $content, array $block = array(), ?\WP_Block $instance = null ): string {
	$event_id = $instance?->context['postId'] ?? get_the_ID();

	if ( $event_id && post_password_required( $event_id ) ) {
		return '';
	}

	return $content;
}

add_filter( 'render_block_gatherpress/venue', __NAMESPACE__ . '\hide_venue_block_for_protected_event', 5, 3 );

/**
 * Make the gatherpress_venue post type non-public so it has no front-end
 * archive or singular URLs. Venues are only used as metadata on events.
 */
add_filter(
	'register_post_type_args',
	static function ( array $args, string $post_type ): array {
		if ( 'gatherpress_venue' === $post_type ) {
			$args['public']             = false;
			$args['publicly_queryable'] = false;
			$args['has_archive']        = false;
		}

		return $args;
	},
	10,
	2
);

/**
 * Make the `_gatherpress_venue` taxonomy non-public, like the venue post type.
 *
 * Otherwise its front-end archive (`?_gatherpress_venue=<slug>` or
 * `/venue/<slug>/`) lists every event with that venue — including
 * password-protected ones — under the venue's name, naming the venue the
 * password exists to withhold. The taxonomy only links events to venues
 * internally and is never meant to be browsed, so drop its public query var
 * and rewrite. `show_in_rest` stays on (GatherPress gates the REST surfaces), and
 * internal term lookups are unaffected.
 */
add_filter(
	'register_taxonomy_args',
	static function ( array $args, string $taxonomy ): array {
		if ( '_gatherpress_venue' === $taxonomy ) {
			$args['publicly_queryable'] = false;
			$args['query_var']          = false;
			$args['rewrite']            = false;
		}

		return $args;
	},
	10,
	2
);

/**
 * Report the gatherpress_venue post type as viewable.
 *
 * Only ever hooked for the duration of a `gatherpress/venue` block render;
 * see {@see open_venue_block_visibility()}.
 *
 * @param bool          $viewable  Whether the post type is viewable.
 * @param \WP_Post_Type $post_type The post type being tested.
 *
 * @return bool
 */
function treat_venue_post_type_as_viewable( bool $viewable, \WP_Post_Type $post_type ): bool {
	return 'gatherpress_venue' === $post_type->name ? true : $viewable;
}

/**
 * Let the venue block resolve its venue for logged-out visitors.
 *
 * GatherPress 0.35.4 gates the block's source post on
 * `is_post_publicly_viewable( $venue ) || current_user_can( 'read_post', $venue )`
 * (Blocks\Venue::get_viewable_source_post()). For a non-builtin post type
 * `is_post_type_viewable()` reads `publicly_queryable`, which the tweak above
 * deliberately turns off, so the first arm is always false here. Logged-in
 * users pass the second arm, which is why this only ever broke for anonymous
 * visitors: the whole Location section — label, venue name, address, website,
 * map — silently rendered as nothing on every public event page and card.
 *
 * Venues still have no front-end URL of their own: routing keys off the
 * registered `publicly_queryable`/`public` args, which stay false, and no
 * rewrite rules are registered for the type. This only changes the answer
 * `is_post_type_viewable()` gives, and only while the block is rendering, so
 * callers that read it for other purposes are untouched — `WP_Sitemaps_Posts`
 * above all, which would otherwise list venue URLs that 404.
 *
 * @param string|null $pre          Pre-render short-circuit value.
 * @param array       $parsed_block The block about to be rendered.
 *
 * @return string|null Unchanged.
 */
function open_venue_block_visibility( $pre, array $parsed_block ) {
	// A non-null $pre means an earlier callback short-circuited the render,
	// so `render_block_gatherpress/venue` never fires and the override would
	// have nothing to close it.
	//
	// This only makes the venue type viewable so GatherPress will render the
	// block at all; the post-password gate lives in the render filter below
	// ({@see hide_venue_block_for_protected_event()}), which blanks the block
	// for a protected event wherever it appears.
	if ( is_null( $pre ) && 'gatherpress/venue' === ( $parsed_block['blockName'] ?? '' ) ) {
		add_filter( 'is_post_type_viewable', __NAMESPACE__ . '\treat_venue_post_type_as_viewable', 10, 2 );
	}

	return $pre;
}

add_filter( 'pre_render_block', __NAMESPACE__ . '\open_venue_block_visibility', 10, 2 );

/**
 * Close the window opened by {@see open_venue_block_visibility()}.
 *
 * Priority 1 so the override is gone before any other callback on this filter
 * runs. `render.php` has already resolved the venue by this point, so nothing
 * downstream needs it.
 *
 * Venue blocks do not nest — GatherPress resolves one source post per block —
 * but a venue post whose own content embeds one would re-enter here; removing
 * an already-removed callback is a no-op, and the outer render has finished
 * resolving either way.
 *
 * @param string $content Rendered block content.
 *
 * @return string Unchanged.
 */
function close_venue_block_visibility( string $content ): string {
	remove_filter( 'is_post_type_viewable', __NAMESPACE__ . '\treat_venue_post_type_as_viewable', 10 );

	return $content;
}

add_filter( 'render_block_gatherpress/venue', __NAMESPACE__ . '\close_venue_block_visibility', 1 );

/**
 * Require an editing capability to read venues over the REST API.
 *
 * Making the post type non-public closes the front-end routes, but it does
 * not close the REST ones: WP_REST_Posts_Controller gates anonymous reads on
 * `show_in_rest` alone, and grants them for any `publish` post. GatherPress
 * needs `show_in_rest` for block-editor venue authoring, so it cannot simply
 * be turned off, and the collection endpoint otherwise hands out venue
 * addresses, descriptions and meta to unauthenticated callers.
 *
 * Wrap the read handlers' permission callbacks rather than replacing them,
 * so the controller's own checks still run for anyone who passes this gate.
 * Front-end venue output is server-rendered (see the
 * `render_block_gatherpress/venue` filter above) and the event form's venue
 * list comes from `wporg-groups/v1`, so neither depends on these routes.
 */
add_filter(
	'rest_endpoints',
	static function ( array $endpoints ): array {
		$post_type = get_post_type_object( 'gatherpress_venue' );

		if ( ! $post_type || empty( $post_type->show_in_rest ) ) {
			return $endpoints;
		}

		$base   = '/' . ( $post_type->rest_namespace ?: 'wp/v2' ) . '/' . ( $post_type->rest_base ?: $post_type->name );
		$routes = array_filter(
			array_keys( $endpoints ),
			static function ( string $route ) use ( $base ): bool {
				return $route === $base || str_starts_with( $route, $base . '/' );
			}
		);

		foreach ( $routes as $route ) {
			foreach ( $endpoints[ $route ] as $index => $handler ) {
				$methods = $handler['methods'] ?? array();

				if ( is_string( $methods ) ) {
					$methods = array_fill_keys( array_map( 'trim', explode( ',', $methods ) ), true );
				}

				// Writes already require capabilities; only reads are open.
				if ( empty( $methods['GET'] ) ) {
					continue;
				}

				$original = $handler['permission_callback'] ?? null;

				$endpoints[ $route ][ $index ]['permission_callback'] = static function ( $request ) use ( $original ) {
					if ( ! current_user_can( 'edit_posts' ) ) {
						return new \WP_Error(
							'rest_forbidden',
							__( 'Sorry, you are not allowed to view venues.', 'wordcamporg' ),
							array( 'status' => rest_authorization_required_code() )
						);
					}

					return is_callable( $original ) ? $original( $request ) : true;
				};
			}
		}

		return $endpoints;
	}
);

/**
 * Keep a password-protected event's speakers out of its REST item.
 *
 * The event page hides the `_event_speakers` roster behind the password, but
 * the REST response still listed it. Strip it while the event requires its
 * password for a caller who cannot edit it, the same way core blanks the
 * protected content; an editor (the event form) still gets it, and a public
 * event is untouched.
 *
 * GatherPress 0.36.1 keeps the rest of a protected event out of sight on its
 * own: the venue in REST, the venue terms route, post classes, venue-filtered
 * queries, RSS feeds, calendar endpoints and head feed links, and the date
 * and `geo_*` meta in REST.
 *
 * @param \WP_REST_Response $response The response object.
 * @param \WP_Post          $post     The event being prepared.
 *
 * @return \WP_REST_Response The response, with the speakers removed when gated.
 */
function hide_event_details_in_rest( \WP_REST_Response $response, \WP_Post $post ): \WP_REST_Response {
	if ( ! post_password_required( $post ) || current_user_can( 'edit_post', $post->ID ) ) {
		return $response;
	}

	$data = $response->get_data();

	unset( $data['meta']['_event_speakers'] );

	$response->set_data( $data );

	return $response;
}

add_filter( 'rest_prepare_gatherpress_event', __NAMESPACE__ . '\hide_event_details_in_rest', 20, 2 );

/**
 * Generate venue static maps in the background instead of during the save.
 *
 * GatherPress renders a venue's static map from `wp_after_insert_post`, so
 * every venue create/update pays for the OSM tile fetches and the GD
 * composite inline - once for the 1x image and again for the 2x retina one.
 * Each render is bounded by its own multi-second wall-clock budget, so a
 * single save can sit there for a long time when the tile host is slow.
 * Our front-end event form creates and updates venues over REST
 * (`wporg-groups-frontend/inc/rest.php`), and bulk imports create many in a
 * row, so that cost lands squarely on the organizer waiting for the form.
 *
 * Opting in here moves the render to a WP-Cron job a moment later and lets
 * the save return immediately. The trade-off is that the map appears on the
 * next cron tick rather than the instant the venue is saved, which is fine
 * for an image nobody is looking at yet when the address is first entered.
 *
 * Needs GatherPress 0.36.0 or newer; on older versions the filter is simply
 * never applied and generation stays synchronous. See
 * https://github.com/WordPress/wordcamp.org/issues/1823.
 */
add_filter( 'gatherpress_static_map_generate_async', '__return_true' );

/**
 * Record whether a comment query explicitly requested GatherPress RSVPs.
 *
 * GatherPress's own exclusion filter runs at priority 10 and rewrites an
 * explicit RSVP type query var to an empty string. Capturing the caller's
 * original intent before priority 10 allows both GatherPress's exclusion
 * opt-out filter and our own fallback exclusion to preserve legitimate RSVP
 * queries (such as attendee exports).
 *
 * @param \WP_Comment_Query $query The comment query instance.
 */
function capture_explicit_rsvp_query( \WP_Comment_Query $query ): void {
	$type    = $query->query_vars['type'] ?? '';
	$type_in = $query->query_vars['type__in'] ?? '';

	if ( 'gatherpress_rsvp' === $type
		|| ( is_array( $type ) && in_array( 'gatherpress_rsvp', $type, true ) )
		|| ( is_array( $type_in ) && in_array( 'gatherpress_rsvp', $type_in, true ) )
	) {
		$query->query_vars['_gatherpress_rsvp_explicit'] = true;
	}
}
add_action( 'pre_get_comments', __NAMESPACE__ . '\capture_explicit_rsvp_query', 5 );

/**
 * Opt out of GatherPress's RSVP comment exclusion when RSVPs were explicitly requested.
 *
 * @param bool              $exclude Whether GatherPress should exclude RSVPs.
 * @param \WP_Comment_Query $query   The comment query instance.
 * @return bool False to skip GatherPress's exclusion, or original value.
 */
function skip_rsvp_exclusion_for_explicit_queries( bool $exclude, \WP_Comment_Query $query ): bool {
	if ( ! empty( $query->query_vars['_gatherpress_rsvp_explicit'] ) ) {
		return false;
	}

	$type    = $query->query_vars['type'] ?? '';
	$type_in = $query->query_vars['type__in'] ?? '';

	if ( 'gatherpress_rsvp' === $type
		|| ( is_array( $type ) && in_array( 'gatherpress_rsvp', $type, true ) )
		|| ( is_array( $type_in ) && in_array( 'gatherpress_rsvp', $type_in, true ) )
	) {
		return false;
	}

	return $exclude;
}
add_filter( 'gatherpress_rsvp_comment_query_exclusion', __NAMESPACE__ . '\skip_rsvp_exclusion_for_explicit_queries', 10, 2 );

/**
 * Ensure GatherPress RSVP comments never leak into discussion comment queries.
 *
 * When a group site has RSVPs but no regular comments yet, GatherPress's
 * comment type exclusion leaves an empty array, which WP_Comment_Query
 * interprets as "no type filter", leaking RSVPs into the Discussion section.
 *
 * @param \WP_Comment_Query $query The comment query instance.
 */
function exclude_rsvps_from_general_comment_queries( \WP_Comment_Query $query ): void {
	if ( ! empty( $query->query_vars['_gatherpress_rsvp_explicit'] ) ) {
		return;
	}

	if ( ! apply_filters( 'gatherpress_rsvp_comment_query_exclusion', true, $query ) ) {
		return;
	}

	$type    = $query->query_vars['type'] ?? '';
	$type_in = $query->query_vars['type__in'] ?? '';

	// If the query specifically requests RSVPs, don't modify it.
	if ( 'gatherpress_rsvp' === $type
		|| ( is_array( $type ) && in_array( 'gatherpress_rsvp', $type, true ) )
		|| ( is_array( $type_in ) && in_array( 'gatherpress_rsvp', $type_in, true ) )
	) {
		return;
	}

	$not_in = (array) ( $query->query_vars['type__not_in'] ?? array() );
	if ( ! in_array( 'gatherpress_rsvp', $not_in, true ) ) {
		$not_in[]                          = 'gatherpress_rsvp';
		$query->query_vars['type__not_in'] = $not_in;
	}
}
add_action( 'pre_get_comments', __NAMESPACE__ . '\exclude_rsvps_from_general_comment_queries', 20 );
