<?php
/**
 * Functions related to the v2 REST API for WordCamp Post Types
 *
 * @package WordCamp\Post_Types\REST_API
 */

namespace WordCamp\Post_Types\REST_API;
use WP_Rest_Server, WP_Post_Type, WP_Post, WP_User;

defined( 'WPINC' ) || die();

require_once 'favorite-schedule-shortcode.php';

/**
 * Actions and filters.
 */
add_action( 'init', __NAMESPACE__ . '\register_sponsor_post_meta' );
add_action( 'init', __NAMESPACE__ . '\register_speaker_post_meta' );
add_action( 'init', __NAMESPACE__ . '\register_session_post_meta' );
add_action( 'init', __NAMESPACE__ . '\register_organizer_post_meta' );
add_action( 'init', __NAMESPACE__ . '\register_volunteer_post_meta' );
add_action( 'rest_api_init', __NAMESPACE__ . '\register_user_validation_route' );
add_action( 'rest_api_init', __NAMESPACE__ . '\register_additional_rest_fields' );
add_filter( 'rest_wcb_session_query', __NAMESPACE__ . '\prepare_session_query_args', 10, 2 );
add_filter( 'rest_wcb_session_collection_params', __NAMESPACE__ . '\add_session_collection_params', 10, 2 );
add_action( 'rest_api_init', __NAMESPACE__ . '\register_fav_sessions_email' );
add_action( 'rest_api_init', __NAMESPACE__ . '\register_fav_sessions_user_meta_routes' );
add_filter( 'rest_prepare_wcb_speaker', __NAMESPACE__ . '\link_speaker_to_sessions', 10, 3 );
add_filter( 'rest_prepare_wcb_session', __NAMESPACE__ . '\link_session_to_speakers', 10, 2 );
add_filter( 'rest_avatar_sizes', __NAMESPACE__ . '\add_larger_avatar_sizes' );
add_filter( 'rest_pre_insert_wcb_speaker', __NAMESPACE__ . '\guard_user_name_meta', 10, 2 );
add_filter( 'rest_pre_insert_wcb_organizer', __NAMESPACE__ . '\guard_user_name_meta', 10, 2 );
add_filter( 'rest_pre_insert_wcb_volunteer', __NAMESPACE__ . '\guard_user_name_meta', 10, 2 );
add_filter( 'add_post_metadata', __NAMESPACE__ . '\guard_participant_link_meta', 10, 4 );
add_filter( 'update_post_metadata', __NAMESPACE__ . '\guard_participant_link_meta', 10, 4 );
add_filter( 'update_post_metadata_by_mid', __NAMESPACE__ . '\guard_participant_link_meta_by_mid', 10, 4 );

/**
 * Registers post meta to the Sponsor post type.
 *
 * @return void
 */
function register_sponsor_post_meta() {
	register_post_meta(
		'wcb_sponsor',
		'_wcpt_sponsor_website',
		array(
			'show_in_rest'  => true,
			'single'        => true,
			'auth_callback' => __NAMESPACE__ . '\meta_auth_callback',
		)
	);
	register_post_meta(
		'wcb_sponsor',
		'_wcb_sponsor_first_time',
		array(
			'type'              => 'string',
			'show_in_rest'      => array(
				'schema' => array(
					'context' => array( 'edit' ),
				),
			),
			'single'            => true,
			'auth_callback'     => __NAMESPACE__ . '\meta_auth_callback',
			'sanitize_callback' => __NAMESPACE__ . '\sanitize_first_time_value',
		)
	);
}

/**
 * Registers post meta to the Speaker post type.
 *
 * @return void
 */
function register_speaker_post_meta() {
	register_post_meta(
		'wcb_speaker',
		'_wcpt_user_id',
		array(
			'type'          => 'integer',
			// This is not set directly, but is set as a result of `_wcpt_user_name`.
			// See update_wcorg_user_id() in wc-post-types.php.
			'show_in_rest'  => false,
			'single'        => true,
			'auth_callback' => __NAMESPACE__ . '\meta_auth_callback',
		)
	);
	register_post_meta(
		'wcb_speaker',
		'_wcpt_user_name',
		array(
			'type'              => 'string',
			'single'            => true,
			'show_in_rest' => array(
				'prepare_callback' => __NAMESPACE__ . '\prepare_user_name_meta',
			),
			'sanitize_callback' => __NAMESPACE__ . '\sanitize_user_name_meta',
			'auth_callback'     => __NAMESPACE__ . '\meta_auth_callback',
		)
	);
	register_post_meta(
		'wcb_speaker',
		'_wcb_speaker_email',
		array(
			'type'          => 'string',
			'show_in_rest'  => array(
				'schema' => array(
					'context' => array( 'edit' ),
				),
			),
			'single'        => true,
			'auth_callback' => __NAMESPACE__ . '\meta_auth_callback',
		)
	);
	register_post_meta(
		'wcb_speaker',
		'_wcb_speaker_first_time',
		array(
			'type'              => 'string',
			'show_in_rest'      => array(
				'schema' => array(
					'context' => array( 'edit' ),
				),
			),
			'single'            => true,
			'auth_callback'     => __NAMESPACE__ . '\meta_auth_callback',
			'sanitize_callback' => __NAMESPACE__ . '\sanitize_first_time_value',
		)
	);
}

/**
 * Registers post meta to the Session post type.
 *
 * @return void
 */
function register_session_post_meta() {
	register_post_meta(
		'wcb_session',
		'_wcpt_session_time',
		array(
			'show_in_rest' => array(
				'prepare_callback' => function ( $value, $request, $args ) {
					if ( $request->get_param( 'wc_session_utc' ) ) {
						$datetime = date_create( wp_date( 'Y-m-d\TH:i:s\Z', $value ) );
						return $datetime->getTimestamp();
					}
					return (int) $value;
				},
			),
			'single'       => true,
			'type'         => 'integer',
			'auth_callback' => __NAMESPACE__ . '\meta_auth_callback',
		)
	);
	register_post_meta(
		'wcb_session',
		'_wcpt_session_duration',
		array(
			'type'          => 'integer',
			'show_in_rest'  => true,
			'single'        => true,
			'auth_callback' => __NAMESPACE__ . '\meta_auth_callback',
			'default'       => 50 * MINUTE_IN_SECONDS,
		)
	);
	register_post_meta(
		'wcb_session',
		'_wcpt_session_type',
		array(
			'show_in_rest'      => true,
			'single'            => true,
			'auth_callback'     => __NAMESPACE__ . '\meta_auth_callback',
			'sanitize_callback' => function ( $value ) {
				if ( 'custom' === $value ) {
					return $value;
				}
				return 'session';
			},
		)
	);
	register_post_meta(
		'wcb_session',
		'_wcpt_session_slides',
		array(
			// Session pages render these links through a server-side meta-link
			// block, so the REST field only needs the edit context. Limiting it
			// there keeps the value out of the default view response for a
			// session whose body is withheld by a password.
			'show_in_rest'  => array(
				'schema' => array(
					'type'    => 'string',
					'context' => array( 'edit' ),
				),
			),
			'single'        => true,
			'auth_callback' => __NAMESPACE__ . '\meta_auth_callback',
		)
	);
	register_post_meta(
		'wcb_session',
		'_wcpt_session_video',
		array(
			'show_in_rest'      => array(
				'schema' => array(
					'type'    => 'string',
					'context' => array( 'edit' ),
				),
			),
			'single'            => true,
			'auth_callback'     => __NAMESPACE__ . '\meta_auth_callback',
			'sanitize_callback' => function ( $value ) {
				if ( $value ) {
					$host = wp_parse_url( $value, PHP_URL_HOST );

					if ( 'wordpress.tv' === str_replace( 'www.', '', strtolower( $host ) ) ) {
						return $value;
					}
				}

				return '';
			},
		)
	);
	register_post_meta(
		'wcb_session',
		'_wcpt_speaker_id',
		array(
			'type'          => 'integer',
			'show_in_rest'  => true,
			'single'        => false,
			'auth_callback' => __NAMESPACE__ . '\meta_auth_callback',
		)
	);
}

/**
 * Registers post meta to the Organizer post type.
 *
 * @return void
 */
function register_organizer_post_meta() {
	register_post_meta(
		'wcb_organizer',
		'_wcpt_user_id',
		array(
			'type'         => 'integer',
			// This is not set directly, but is set as a result of `_wcpt_user_name`.
			// See update_wcorg_user_id() in wc-post-types.php.
			'show_in_rest' => false,
			'single'       => true,
			'auth_callback' => __NAMESPACE__ . '\meta_auth_callback',
		)
	);
	register_post_meta(
		'wcb_organizer',
		'_wcpt_user_name',
		array(
			'type'              => 'string',
			'single'            => true,
			'show_in_rest' => array(
				'prepare_callback' => __NAMESPACE__ . '\prepare_user_name_meta',
			),
			'sanitize_callback' => __NAMESPACE__ . '\sanitize_user_name_meta',
			'auth_callback' => __NAMESPACE__ . '\meta_auth_callback',
		)
	);
	register_post_meta(
		'wcb_organizer',
		'_wcb_organizer_first_time',
		array(
			'type'              => 'string',
			'show_in_rest'      => array(
				'schema' => array(
					'context' => array( 'edit' ),
				),
			),
			'single'            => true,
			'auth_callback'     => __NAMESPACE__ . '\meta_auth_callback',
			'sanitize_callback' => __NAMESPACE__ . '\sanitize_first_time_value',
		)
	);
}

/**
 * Registers post meta to the Volunteer post type.
 *
 * @return void
 */
function register_volunteer_post_meta() {
	register_post_meta(
		'wcb_volunteer',
		'_wcpt_user_id',
		array(
			'type'         => 'integer',
			// `false` because it's not set directly; it's set as a result of `_wcpt_user_name`.
			// See update_wcorg_user_id() in wc-post-types.php.
			'show_in_rest' => false,
			'single'       => true,
			'auth_callback' => __NAMESPACE__ . '\meta_auth_callback',
		)
	);

	register_post_meta(
		'wcb_volunteer',
		'_wcpt_user_name',
		array(
			'type'              => 'string',
			'single'            => true,
			'show_in_rest' => array(
				'prepare_callback' => __NAMESPACE__ . '\prepare_user_name_meta',
			),
			'sanitize_callback' => __NAMESPACE__ . '\sanitize_user_name_meta',
			'auth_callback' => __NAMESPACE__ . '\meta_auth_callback',
		)
	);

	register_post_meta(
		'wcb_volunteer',
		'_wcb_volunteer_email',
		array(
			'type'          => 'string',
			'show_in_rest'  => array(
				'schema' => array(
					'context' => array( 'edit' ),
				),
			),
			'single'        => true,
			'auth_callback' => __NAMESPACE__ . '\meta_auth_callback',
		)
	);

	register_post_meta(
		'wcb_volunteer',
		'_wcb_volunteer_first_time',
		array(
			'type'          => 'string',
			'show_in_rest'  => array(
				'schema' => array(
					'context' => array( 'edit' ),
				),
			),
			'single'        => true,
			'auth_callback' => __NAMESPACE__ . '\meta_auth_callback',
		)
	);
}

/**
 * Prepare `_wcpt_user_name` for REST reads by resolving it from the derived user ID.
 *
 * @param string $value The stored username.
 *
 * @return string The linked user's `user_login`, or the stored value when none is derived.
 */
function prepare_user_name_meta( $value ) {
	$user_id = get_post_meta( get_the_ID(), '_wcpt_user_id', true );

	if ( $user_id ) {
		$wporg_user = get_userdata( $user_id );

		if ( $wporg_user instanceof WP_User ) {
			return $wporg_user->user_login;
		}
	}

	return $value;
}

/**
 * Sanitize a submitted WordPress.org username for the `_wcpt_user_name` meta.
 *
 * Resolves the value to a canonical `user_login`, blanking an unknown username. Who may link which account
 * is enforced at the write boundary (see `guard_user_name_meta()` and the form handlers), not here, because
 * this runs on every write path and can only rewrite a value, never reject one.
 *
 * @param string $value The submitted username.
 *
 * @return string The canonical `user_login`, or an empty string.
 */
function sanitize_user_name_meta( $value ) {
	$wporg_user = wcorg_get_user_by_canonical_names( $value );

	if ( ! $wporg_user ) {
		return '';
	}

	return $wporg_user->user_login;
}

/**
 * Reject a REST write that links a participant record to an account the user may not claim.
 *
 * A user may set `_wcpt_user_name` to their own account; naming a different one is reserved for those who
 * can edit other authors' posts. Refusing the write here returns an error, rather than letting the meta
 * sanitizer silently drop the value.
 *
 * @param object          $prepared_post The post about to be inserted or updated.
 * @param WP_REST_Request $request       The REST request.
 *
 * @return object|WP_Error The unchanged post, or an error if the link is not allowed.
 */
function guard_user_name_meta( $prepared_post, $request ) {
	$meta = $request['meta'] ?? null;

	if ( ! is_array( $meta ) || ! array_key_exists( '_wcpt_user_name', $meta ) ) {
		return $prepared_post;
	}

	$submitted = $meta['_wcpt_user_name'];

	if ( ! is_string( $submitted ) || '' === $submitted ) {
		return $prepared_post;
	}

	$wporg_user = wcorg_get_user_by_canonical_names( $submitted );

	// An unknown username is left for the sanitizer to blank, as before.
	if ( ! $wporg_user ) {
		return $prepared_post;
	}

	// Only an actual change to the linked account is gated, so other fields on an already-linked record
	// stay editable by anyone who can edit the post.
	$post_id = $request['id'] ?? 0;
	if ( $post_id && get_post_meta( (int) $post_id, '_wcpt_user_name', true ) === $wporg_user->user_login ) {
		return $prepared_post;
	}

	if ( '' === wcorg_get_linkable_user_login( $submitted ) ) {
		return new \WP_Error(
			'wcpt_cannot_link_user',
			__( 'You are not allowed to link this record to another account.', 'wordcamporg' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	return $prepared_post;
}

/**
 * Block a participant meta write that would link the record to an account the user may not claim.
 *
 * Gates `_wcpt_user_name` and its derived `_wcpt_user_id` at the metadata layer, so all write paths inherit
 * the rule, not just the REST endpoint. Only a genuine change to an account the user isn't entitled to is
 * blocked; re-saving the current link or clearing it stays allowed.
 *
 * @param mixed  $check      Short-circuit value; `null` to proceed with the write.
 * @param int    $object_id  The post the meta is being written to.
 * @param string $meta_key   The meta key.
 * @param mixed  $meta_value The value being written.
 *
 * @return mixed `false` to block the write, or `$check` to allow it.
 */
function guard_participant_link_meta( $check, $object_id, $meta_key, $meta_value ) {
	if ( '_wcpt_user_name' !== $meta_key && '_wcpt_user_id' !== $meta_key ) {
		return $check;
	}

	if ( ! in_array( get_post_type( $object_id ), array( 'wcb_speaker', 'wcb_organizer', 'wcb_volunteer' ), true ) ) {
		return $check;
	}

	// No current user means WP-CLI, cron, or an import managing the link directly, not a request; leave it be.
	if ( 0 === get_current_user_id() ) {
		return $check;
	}

	if ( '_wcpt_user_name' === $meta_key ) {
		$target = wcorg_get_user_by_canonical_names( $meta_value );
	} else {
		$target = absint( $meta_value ) ? get_userdata( absint( $meta_value ) ) : false;
	}

	// An empty or unknown value links no account, so there's nothing to gate.
	if ( ! $target ) {
		return $check;
	}

	// Allow when the linked account isn't actually changing (e.g. a re-save), and when the user may claim it.
	$linked_id = (int) get_post_meta( $object_id, '_wcpt_user_id', true );
	if ( $linked_id === (int) $target->ID
		|| get_current_user_id() === (int) $target->ID
		|| current_user_can( 'edit_others_posts' )
	) {
		return $check;
	}

	return false;
}

/**
 * Apply `guard_participant_link_meta()` to a meta update addressed by its meta ID.
 *
 * @param mixed        $check      Short-circuit value; `null` to proceed with the write.
 * @param int          $meta_id    The meta ID.
 * @param mixed        $meta_value The value being written.
 * @param string|false $meta_key   The new meta key, or `false` to keep the current one.
 *
 * @return mixed `false` to block the write, or `$check` to allow it.
 */
function guard_participant_link_meta_by_mid( $check, $meta_id, $meta_value, $meta_key ) {
	$meta = get_metadata_by_mid( 'post', $meta_id );

	if ( ! $meta ) {
		return $check;
	}

	return guard_participant_link_meta( $check, (int) $meta->post_id, false === $meta_key ? $meta->meta_key : $meta_key, $meta_value );
}

/**
 * Check if the current user can edit the meta values.
 *
 * @param bool   $allowed   Whether the user can add the object meta. Default false.
 * @param string $meta_key  The meta key.
 * @param int    $object_id Object ID.
 */
function meta_auth_callback( $allowed, $meta_key, $object_id ) {
	if ( '_wcpt_' === substr( $meta_key, 0, 6 ) || '_wcb_' === substr( $meta_key, 0, 5 ) ) {
		return current_user_can( 'edit_post', $object_id );
	}
	return $allowed;
}

/**
 * Register route for validating usernames.
 *
 * @return void
 */
function register_user_validation_route() {
	register_rest_route(
		'wc-post-types/v1',
		'/validation',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => '__return_empty_string',
			'permission_callback' => '__return_true',
			'args'                => array(
				'username' => array(
					'type'              => 'string',
					// Existence only. Whether the current user may link the named account is enforced when
					// the value is saved (see `guard_user_name_meta()`), which surfaces its own error.
					'validate_callback' => function ( $value ) {
						return is_string( $value ) && (bool) wcorg_get_user_by_canonical_names( $value );
					},
				),
			),
		)
	);
}

/**
 * Additional fields to include in API responses for WordCamp post types.
 *
 * Note that this is for special cases. To expose specific post meta values, see `expose_public_post_meta()`.
 *
 * @return void
 */
function register_additional_rest_fields() {
	/**
	 * Speaker/organizer/volunteer avatars.
	 *
	 * We can't expose a Speaker's e-mail address in the API response, but can we go ahead
	 * and derive their Gravatar URL and expose that instead.
	 */
	$avatar_properties = array();
	$avatar_sizes      = rest_get_avatar_sizes();

	foreach ( $avatar_sizes as $size ) {
		$avatar_properties[ $size ] = array(
			/* translators: %d: avatar image size in pixels */
			'description' => sprintf( __( 'Avatar URL with image size of %d pixels.' ), $size ),
			'type'        => 'string',
			'format'      => 'uri',
			'context'     => array( 'embed', 'view', 'edit' ),
		);
	}

	$avatar_schema = array(
		'description' => __( 'Avatar URLs for the speaker.', 'wordcamporg' ),
		'type'        => 'object',
		'context'     => array( 'embed', 'view', 'edit' ),
		'readonly'    => true,
		'properties'  => $avatar_properties,
	);

	register_rest_field(
		'wcb_speaker',
		'avatar_urls',
		array(
			'get_callback' => __NAMESPACE__ . '\get_avatar_urls_from_username_email',
			'schema'       => $avatar_schema,
		)
	);

	register_rest_field(
		'wcb_organizer',
		'avatar_urls',
		array(
			'get_callback' => __NAMESPACE__ . '\get_avatar_urls_from_username_email',
			'schema'       => $avatar_schema,
		)
	);

	register_rest_field(
		'wcb_volunteer',
		'avatar_urls',
		array(
			'get_callback' => __NAMESPACE__ . '\get_avatar_urls_from_username_email',
			'schema'       => $avatar_schema,
		)
	);

	/**
	 * Session date and time
	 */
	register_rest_field(
		'wcb_session',
		'session_date_time',
		array(
			'get_callback' => function ( $object ) {
				$object = (object) $object;
				$raw    = absint( get_post_meta( $object->id, '_wcpt_session_time', true ) );
				$return = array(
					'date' => '',
					'time' => '',
				);

				if ( $raw ) {
					$return['date'] = wp_date( get_option( 'date_format' ), $raw );
					$return['time'] = wp_date( get_option( 'time_format' ), $raw );
				}

				return $return;
			},
			'schema'       => array(
				'description' => __( 'Date and time of the session', 'wordcamporg' ),
				'type'        => 'object',
				'context'     => array( 'embed', 'view', 'edit' ),
				'readonly'    => true,
				'properties'  => array(
					'date' => array(
						'type' => 'string',
					),
					'time' => array(
						'type' => 'string',
					),
				),
			),
		)
	);

	// Session speakers.
	register_rest_field(
		'wcb_session',
		'session_speakers',
		array(
			'get_callback' => function ( $post ) {
				$speaker_ids = get_post_meta( $post['id'], '_wcpt_speaker_id', false );
				$speakers    = array();

				if ( empty( $speaker_ids ) ) {
					return $speakers;
				}

				// One query rather than a lookup per speaker: this runs for every
				// session in a collection response.
				$speaker_posts = get_posts( array(
					'post_type'      => 'wcb_speaker',
					'post__in'       => array_map( 'absint', $speaker_ids ),
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'orderby'        => 'post__in',
					'no_found_rows'  => true,
					// Only the title, slug, permalink and status are used below.
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				) );

				foreach ( $speaker_posts as $speaker ) {
					// Served in the anonymous `view` context, and the controller's own
					// read check covers the session, not the posts dereferenced here.
					if ( 'publish' !== $speaker->post_status && ! current_user_can( 'read_post', $speaker->ID ) ) {
						continue;
					}

					$speakers[] = array(
						// Kept as the stored meta string so the response shape is unchanged.
						'id'   => (string) $speaker->ID,
						'slug' => $speaker->post_name,
						'name' => get_the_title( $speaker->ID ),
						'link' => get_permalink( $speaker->ID ),
					);
				}

				return $speakers;
			},
			'schema'       => array(
				'description' => __( 'List of speakers for session.', 'wordcamporg' ),
				'type'        => 'integer',
				'context'     => array( 'embed', 'view', 'edit' ),
				'readonly'    => true,
				'items'       => array(
					'type'        => 'object',
					'properties'  => array(
						'id'   => array(
							'type' => 'integer',
						),
						'name' => array(
							'type' => 'string',
						),
						'link' => array(
							'type' => 'string',
						),
					),
				),
			),
		)
	);

	// Session Categories.
	register_rest_field(
		'wcb_session',
		'session_cats_rendered',
		array(
			'get_callback' => function ( $post ) {
				$terms = get_terms( 'wcb_session_category', array( 'object_ids' => $post['id'] ) );
				if ( $terms ) {
					return implode( ', ', wp_list_pluck( $terms, 'name' ) );
				}
			},
			'schema'       => array(
				'description' => __( 'Rendered category list.', 'wordcamporg' ),
				'type'        => 'string',
				'context'     => array( 'embed', 'view', 'edit' ),
				'readonly'    => true,
			),
		)
	);
}

/**
 * Validate simple meta query parameters in an API request and add them to the args passed to WP_Query.
 *
 * @param array $args    The prepared args for the WP_Query object.
 * @param array $request The args from the REST API request.
 *
 * @return array
 */
function prepare_session_query_args( $args, $request ) {
	if ( isset( $request['wc_meta_key'], $request['wc_meta_value'] ) ) {
		$meta_query = array(
			'key' => $request['wc_meta_key'],
			'value' => $request['wc_meta_value'],
		);

		// If requesting only "session" types, also return null types, they're handled the same way.
		if ( '_wcpt_session_type' === $request['wc_meta_key'] && 'session' === $request['wc_meta_value'] ) {
			$meta_query = array(
				'relation' => 'OR',
				array(
					'key' => '_wcpt_session_type',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key' => '_wcpt_session_type',
					'value' => 'session',
				),
			);
		}

		if ( isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ) {
			$args['meta_query'][] = $meta_query;
		} else {
			$args['meta_query'] = array( $meta_query );
		}
	}

	if ( 'session_date' === $request['orderby'] ) {
		$args['meta_key'] = '_wcpt_session_time';
		$args['orderby']  = 'meta_value_num';
	}

	// The controller drops unreadable posts from the body but still counts them
	// in found_posts, so X-WP-Total would include what the caller never receives.
	$args['post_status'] = array( 'publish' );

	$post_type = get_post_type_object( 'wcb_session' );
	if ( $post_type && current_user_can( $post_type->cap->read_private_posts ) ) {
		$args['post_status'][] = 'private';
	} else {
		// Password-protected sessions are `publish`, so they would otherwise
		// appear in the public collection with their meta, and the wc_meta_key
		// / wc_meta_value filter above would confirm a value against them. Keep
		// them out for callers who could not open them anyway.
		$args['has_password'] = false;
	}

	return $args;
}

/**
 * Add meta field schemas to Sessions collection parameters.
 *
 * This enables and validates simple meta query parameters for the Sessions endpoint. Specific meta keys are
 * safelisted by filtering for ones that have `show_in_rest` set to `true`.
 *
 * TODO: This is necessary because as of version 5.2, WP does not support meta queries on the posts endpoint.
 *       See https://core.trac.wordpress.org/ticket/47194
 *
 * The parameters registered here are prefixed with `wc_` because we don't want to have a collision with a
 * future implementation in Core, if there ever is one.
 *
 * @param array        $query_params
 * @param WP_Post_Type $post_type
 *
 * @return array
 */
function add_session_collection_params( $query_params, $post_type ) {
	// Avoid exposing potentially sensitive data.
	$public_meta_fields = wp_list_filter( get_registered_meta_keys( 'post', $post_type->name ), array( 'show_in_rest' => true ) );

	$query_params['wc_meta_key'] = array(
		'description' => __( 'Limit result set to posts with a value set for a specific meta key. Use in conjunction with the wc_meta_value parameter.', 'wordcamporg' ),
		'type'        => 'string',
		'enum'        => array_keys( $public_meta_fields ),
	);

	$query_params['wc_meta_value'] = array(
		'description' => __( 'Limit result set to posts with a specific meta value. Use in conjunction with the wc_meta_key parameter.', 'wordcamporg' ),
		'type'        => 'string',
	);

	// Add a parameter for the faux-UTC time.
	$query_params['wc_session_utc'] = array(
		'description' => __( 'Toggle the legacy timestamp.', 'wordcamporg' ),
		'type'        => 'boolean',
		'default'     => false,
	);

	$query_params['orderby']['enum'][] = 'session_date';

	return $query_params;
}

/**
 * Get the URLs for an avatar based on an email address or username.
 *
 * @param array $post
 *
 * @return array
 */
function get_avatar_urls_from_username_email( $post ) {
	$post        = (object) $post;
	$avatar_urls = array();
	$email       = get_post_meta( $post->id, '_wcb_speaker_email', true );
	$user_id     = get_post_meta( $post->id, '_wcpt_user_id', true );

	if ( $email ) {
		$avatar_urls = rest_get_avatar_urls( $email );
	} elseif ( $user_id ) {
		$user = get_user_by( 'id', $user_id );

		if ( $user ) {
			$avatar_urls = rest_get_avatar_urls( $user->user_email );
		}
	}

	if ( empty( $avatar_urls ) ) {
		$avatar_urls = rest_get_avatar_urls( '' );
	}

	return $avatar_urls;
}

/**
 * Register route for sending schedule of favourite sessions via e-mail.
 *
 * This can be disabled in email_fav_sessions_disabled() from favorite-schedule-shortcode.php.
 *
 * @return void
 */
function register_fav_sessions_email() {
	register_rest_route(
		'wc-post-types/v1',
		'/email-fav-sessions/',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'send_favourite_sessions_email',
			'permission_callback' => '__return_true',
			'args'                => array(
				'email-address' => array(
					'required'          => true,
					'type'              => 'string',
					'validate_callback' => function ( $value, $request, $param ) {
						if ( ! is_string( $value ) ) {
							return false;
						}
						return is_email( trim( $value ) );
					},
					'sanitize_callback' => function ( $value, $request, $param ) {
						return sanitize_email( $value );
					},
				),

				'session-list'  => array(
					'required'          => true,
					'type'              => 'string',
					'validate_callback' => function ( $value, $request, $param ) {
						if ( ! is_string( $value ) ) {
							return false;
						}
						$session_ids = explode( ',', $value );
						$session_count = count( $session_ids );
						for ( $i = 0; $i < $session_count; $i++ ) {
							if ( ! is_numeric( $session_ids[ $i ] ) ) {
								return false;
							}
						}
						return true;
					},
					'sanitize_callback' => function ( $value, $request, $param ) {
						$session_ids = explode( ',', $value );
						return implode( ',', array_filter( $session_ids, 'is_numeric' ) );
					},
				),

				'page-slug'     => array(
					'required'          => true,
					'type'              => 'string',
					'validate_callback' => function ( $value, $request, $param ) {
						if ( ! is_string( $value ) ) {
							return false;
						}
						$pages = get_posts( array(
							'name'        => $value,
							'post_type'   => 'page',
							'post_status' => 'publish',
							'fields'      => 'ids',
						) );

						if ( empty( $pages ) ) {
							return false;
						}

						return true;
					},
					'sanitize_callback' => function ( $value, $request, $param ) {
						return sanitize_title( $value );
					},
				),
			),
		)
	);
}

/**
 * Link all sessions to the speaker in the `speakers` API endpoint
 *
 * This allows clients to request a speaker and get all their sessions embedded in the response, avoiding
 * extra HTTP requests
 *
 * @param \WP_REST_Response $response
 * @param \WP_Post          $post
 * @param \WP_REST_Request  $request
 *
 * @return \WP_REST_Response
 */
function link_speaker_to_sessions( $response, $post, $request ) {
	// Finding the sessions takes a query per speaker, so skip it when `_fields` leaves the links out, like Core
	// does for its own links. `_embed` is built from the links, so it still needs them.
	$fields = wp_parse_list( $request['_fields'] ?? array() );
	if ( $fields && ! $request->has_param( '_embed' ) && ! rest_is_field_included( '_links', $fields ) ) {
		return $response;
	}

	$query = array(
		'post_type'      => 'wcb_session',
		'posts_per_page' => 100,
		'fields'         => 'ids',

		'meta_query'     => array(
			array(
				'key'   => '_wcpt_speaker_id',
				'value' => $post->ID,
			),
		),
	);

	// A password-protected session is published, so it would otherwise be
	// linked (and `_embed`ed) from the speaker, naming a session the password
	// withholds. Drop protected sessions for a caller who cannot read them.
	$session_type = get_post_type_object( 'wcb_session' );
	if ( ! $session_type || ! current_user_can( $session_type->cap->read_private_posts ) ) {
		$query['has_password'] = false;
	}

	$sessions = get_posts( $query );

	foreach ( $sessions as $session_id ) {
		$response->add_link(
			'sessions',
			add_query_arg(
				array(
					// Ensure that taxonomy data gets included in the embed.
					'_embed'  => true,
					'context' => 'view',
				),
				get_rest_url( null, "/wp/v2/sessions/$session_id" )
			),
			array( 'embeddable' => true )
		);
	}

	return $response;
}

/**
 * Link all speakers to the session in the `sessions` API endpoint
 *
 * This allows clients to request a session and get all its speakers embedded in the response, avoiding extra
 * HTTP requests
 *
 * @param \WP_REST_Response $response
 * @param \WP_Post          $post
 *
 * @return \WP_REST_Response
 */
function link_session_to_speakers( $response, $post ) {
	// A password-protected session hides its speakers the way the event page
	// hides the venue and event speakers: drop the speaker meta, the resolved
	// `session_speakers` list and the speaker links for a caller who cannot
	// edit it. An editor (the session form) still gets everything.
	if ( post_password_required( $post ) && ! current_user_can( 'edit_post', $post->ID ) ) {
		$data = $response->get_data();
		unset( $data['meta']['_wcpt_speaker_id'] );
		if ( isset( $data['session_speakers'] ) ) {
			$data['session_speakers'] = array();
		}
		$response->set_data( $data );

		return $response;
	}

	$speaker_ids = get_post_meta( $post->ID, '_wcpt_speaker_id', false );

	foreach ( $speaker_ids as $speaker_id ) {
		$response->add_link(
			'speakers',
			get_rest_url( null, "/wp/v2/speakers/$speaker_id" ),
			array( 'embeddable' => true )
		);
	}

	return $response;
}

/**
 * Add larger avatar sizes to the API response.
 *
 * @param int[] $sizes An array of int values that are the pixel sizes for avatars.
 *
 * @return array
 */
function add_larger_avatar_sizes( $sizes ) {
	$sizes[] = 128;
	$sizes[] = 256;
	$sizes[] = 512;

	return $sizes;
}

/**
 * Register REST API routes for saving/retrieving favourite sessions in user meta.
 *
 * This stores favourite sessions per-site in user meta, allowing users to access
 * their favourites across devices when logged in.
 *
 * @return void
 */
function register_fav_sessions_user_meta_routes() {
	register_rest_route(
		'wc-post-types/v1',
		'/fav-sessions/',
		array(
			array(
				'methods'             => WP_Rest_Server::READABLE,
				'callback'            => __NAMESPACE__ . '\get_fav_sessions_user_meta',
				'permission_callback' => 'is_user_logged_in',
			),
			array(
				'methods'             => WP_Rest_Server::CREATABLE,
				'callback'            => __NAMESPACE__ . '\save_fav_sessions_user_meta',
				'permission_callback' => 'is_user_logged_in',
				'args'                => array(
					'session_ids' => array(
						'required'          => true,
						'validate_callback' => function ( $value ) {
							if ( ! is_array( $value ) ) {
								return false;
							}

							foreach ( $value as $id ) {
								if ( ! is_numeric( $id ) ) {
									return false;
								}
							}

							return true;
						},
						'sanitize_callback' => function ( $value ) {
							return array_map( 'absint', $value );
						},
					),
				),
			),
		)
	);
}

/**
 * Get favourite sessions from user meta for the current site.
 *
 * @return \WP_REST_Response
 */
function get_fav_sessions_user_meta() {
	$user_id     = get_current_user_id();
	$meta_key    = get_fav_sessions_meta_key();
	$session_ids = get_user_meta( $user_id, $meta_key, true );

	if ( ! is_array( $session_ids ) ) {
		$session_ids = array();
	}

	return new \WP_REST_Response(
		array( 'session_ids' => array_map( 'absint', $session_ids ) ),
		200
	);
}

/**
 * Save favourite sessions to user meta for the current site.
 *
 * @param \WP_REST_Request $request REST API Request object.
 *
 * @return \WP_REST_Response
 */
function save_fav_sessions_user_meta( \WP_REST_Request $request ) {
	$user_id     = get_current_user_id();
	$meta_key    = get_fav_sessions_meta_key();
	$session_ids = $request->get_param( 'session_ids' );

	update_user_meta( $user_id, $meta_key, $session_ids );

	return new \WP_REST_Response(
		array( 'session_ids' => $session_ids ),
		200
	);
}

/**
 * Get the user meta key for storing favourite sessions.
 *
 * Uses the current blog ID to scope favourites per-site, since each
 * WordCamp site has its own set of sessions.
 *
 * @return string
 */
function get_fav_sessions_meta_key() {
	return 'wc_favourite_sessions_' . get_current_blog_id();
}

/**
 * Sanitize the 'first_time' meta value before storing it.
 *
 * @param string $value The unsanitized meta value.
 *
 * @return string The sanitized meta value.
 */
function sanitize_first_time_value( $value ) {
	$allowed_values = array( 'yes', 'no', 'unsure' );

	if ( in_array( $value, $allowed_values, true ) ) {
		return $value;
	} else {
		return 'unsure';
	}
}
