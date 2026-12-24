<?php
/**
 * REST API controller for group members.
 *
 * Extends WP_REST_Users_Controller to provide a site-scoped member list
 * with role labels, join/leave endpoints, and profile URLs.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Members;

use WordCamp\Groups\Frontend\Attendance_Record;
use WordCamp\Groups\Frontend\Leave_Cleanup;
use WordCamp\Groups\Frontend\Member_Bans;
use WordCamp\Groups\Frontend\Member_Joined;
use WordCamp\Groups\Lead_Organizer;
use const WordCamp\Groups\Frontend\Capabilities\EVENT_MANAGER_ROLES;
use const WordCamp\Groups\Frontend\Capabilities\ORGANIZER_ROLES;

defined( 'WPINC' ) || die();

/**
 * Members REST controller.
 *
 * Routes:
 *   GET    /wporg-groups/v1/members       — list group members (logged in)
 *   GET    /wporg-groups/v1/members/{id}  — single member (logged in)
 *   DELETE /wporg-groups/v1/members/{id}  — remove a member, optionally banning them (organizers)
 *   GET    /wporg-groups/v1/members/banned      — people banned from the group (organizers)
 *   DELETE /wporg-groups/v1/members/banned/{id} — lift a ban (organizers)
 *   POST   /wporg-groups/v1/members/me/role — step down to Member; any role change on beta groups
 *   POST   /wporg-groups/v1/members/join  — join group
 *   DELETE /wporg-groups/v1/members/leave — leave group
 *   POST   /wporg-groups/v1/members/notification-preference — update event email preference
 */
class Members_Controller extends \WP_REST_Users_Controller {

	/**
	 * Maximum public collection page size.
	 *
	 * @var int
	 */
	const MAX_PER_PAGE = 250;

	/**
	 * Members per page on the Members page: a multiple of 12, so the 1–4 column grid always ends on a full row.
	 *
	 * @var int
	 */
	const PAGE_SIZE = 48;

	/**
	 * Role label mapping.
	 *
	 * @var array<string, string>
	 */
	const ROLE_LABELS = array(
		Lead_Organizer\ROLE => 'Lead Organizer',
		'administrator'     => 'Organizer',
		'editor'            => 'Organizer',
		'author'            => 'Event Organizer',
		'contributor'       => 'Member',
		'subscriber'        => 'Member',
	);

	/**
	 * Roles this controller is allowed to assign from the group settings UI.
	 *
	 * @var string[]
	 */
	const ASSIGNABLE_ROLES = array(
		'subscriber',
		'author',
		'editor',
	);

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->namespace = 'wporg-groups/v1';
		$this->rest_base = 'members';
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		// Collection: GET /members.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'read_permissions_check' ),
					'args'                => array(
						'per_page' => array(
							'default'           => 100,
							'sanitize_callback' => 'absint',
							'validate_callback' => array( $this, 'validate_per_page' ),
						),
						'page'     => array(
							'default'           => 1,
							'sanitize_callback' => 'absint',
							'validate_callback' => array( $this, 'validate_page' ),
						),
						'search'     => array(
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						// Opt-in, so the Hosts and Speakers pickers, which read
						// this list too, don't pay for counts they never show (#2468).
						'attendance' => array(
							'description' => 'Include each member\'s attendance record. Group settings managers only.',
							'type'        => 'boolean',
							'default'     => false,
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		// Single: GET /members/{id}, and DELETE to remove a member.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'read_permissions_check' ),
					'args'                => array(
						'id' => array(
							'validate_callback' => function ( $param ) {
								return is_numeric( $param );
							},
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_member' ),
					'permission_callback' => array( $this, 'update_member_role_permissions_check' ),
					'args'                => array(
						'id'  => array(
							'sanitize_callback' => 'absint',
						),
						'ban' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		// Bans: GET /members/banned, and DELETE /members/banned/{id} to lift one.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/banned',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_banned' ),
					'permission_callback' => array( $this, 'update_member_role_permissions_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/banned/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'unban_member' ),
					'permission_callback' => array( $this, 'update_member_role_permissions_check' ),
					'args'                => array(
						'id' => array(
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);

		// Role update: POST /members/{id}/role.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/role',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_member_role' ),
					'permission_callback' => array( $this, 'update_member_role_permissions_check' ),
					'args'                => array(
						'id'   => array(
							'sanitize_callback' => 'absint',
							'validate_callback' => function ( $param ) {
								return is_numeric( $param ) && (int) $param > 0;
							},
						),
						'role' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => array( $this, 'validate_assignable_role' ),
						),
					),
				),
			)
		);

		// Self-serve role change: POST /members/me/role.
		//
		// Distinct from `/members/{id}/role` rather than a relaxation of it:
		// that endpoint is the organizer-facing member manager and explicitly
		// refuses self-changes, and it should keep doing so. `me` can't
		// collide with it because the `{id}` route only matches digits.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/me/role',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_own_role' ),
					'permission_callback' => array( $this, 'update_own_role_permissions_check' ),
					'args'                => array(
						'role' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_key',
							'validate_callback' => array( $this, 'validate_assignable_role' ),
						),
					),
				),
			)
		);

		// Join: POST /members/join.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/join',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'join_group' ),
					'permission_callback' => 'is_user_logged_in',
					'args'                => array(
						// The RSVP block joins through here before it RSVPs.
						'source' => array(
							'type'    => 'string',
							'enum'    => array( Member_Joined\SOURCE_JOIN, Member_Joined\SOURCE_RSVP ),
							'default' => Member_Joined\SOURCE_JOIN,
						),
					),
				),
			)
		);

		// Leave: DELETE /members/leave.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/leave',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'leave_group' ),
					'permission_callback' => array( $this, 'leave_permissions_check' ),
				),
			)
		);

		// Event email preference: POST /members/notification-preference.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/notification-preference',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_notification_preference' ),
					'permission_callback' => array( $this, 'notification_preference_permissions_check' ),
					'args'                => array(
						'opt_in' => array(
							'type'              => 'boolean',
							'required'          => true,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				),
			)
		);
	}

	/**
	 * Check permissions for reading the member list or a single member.
	 *
	 * People join a group to hear about its events, not to be listed
	 * publicly, so the list is only shown to logged-in visitors (the same
	 * line Meetup draws). The Members page applies the same rule in
	 * `group-members/render.php`.
	 *
	 * @return true|\WP_Error
	 */
	public function read_permissions_check() {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in to see the members of this group.', 'wordcamporg' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Get group members.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		$per_page = min( self::MAX_PER_PAGE, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$search   = trim( (string) $request->get_param( 'search' ) );

		list( $users, $total ) = self::query_members( $per_page, $page, $search );

		// Organizers also see how often each member came and didn't, when the
		// Members tab asks for it (#2468). Event Organizers can't open that
		// tab, so they don't get it either.
		$attendance = $request->get_param( 'attendance' )
			&& \WordCamp\Groups\Frontend\Capabilities\current_user_can_manage_group_settings()
			? Attendance_Record\get_counts( wp_list_pluck( $users, 'ID' ) )
			: array();

		$data = array();
		foreach ( $users as $user ) {
			$member = $this->prepare_member( $user );

			if ( isset( $attendance[ $user->ID ] ) ) {
				$member['attendance'] = $attendance[ $user->ID ];
			}

			$data[] = $member;
		}

		$response = rest_ensure_response( $data );
		$response->header( 'X-WP-Total', $total );
		$response->header( 'X-WP-TotalPages', (int) ceil( $total / $per_page ) );

		return $response;
	}

	/**
	 * One page of the group's members, organizers first, and the total.
	 *
	 * @param int    $per_page Members per page.
	 * @param int    $page     1-based page number.
	 * @param string $search   Optional name search.
	 * @return array{0: \WP_User[], 1: int}
	 */
	public static function query_members( int $per_page, int $page = 1, string $search = '' ): array {
		global $wpdb;

		$query_args = array( 'blog_id' => get_current_blog_id() );

		if ( '' !== $search ) {
			$query_args['search']         = '*' . $search . '*';
			$query_args['search_columns'] = array( 'display_name', 'user_login', 'user_nicename' );
		}

		// Organizers come first across every page, so page them together with members by hand.
		$leaders = get_users( $query_args + array( 'role__in' => EVENT_MANAGER_ROLES ) );
		usort( $leaders, array( self::class, 'sort_by_role' ) );

		$leader_count = count( $leaders );
		$start        = ( $page - 1 ) * $per_page;
		$users        = array_slice( $leaders, $start, $per_page );
		$remaining    = $per_page - count( $users );

		// A page full of organizers still needs the members total, so only count then.
		$members_query = new \WP_User_Query();
		$members_query->prepare_query(
			$query_args + array(
				'exclude'     => wp_list_pluck( $leaders, 'ID' ),
				'number'      => max( 1, $remaining ),
				'offset'      => max( 0, $start - $leader_count ),
				'count_total' => true,
				'fields'      => $remaining > 0 ? 'all' : 'ID',
			)
		);

		// Page members by the name they're shown with (see member_name()), so nameless accounts don't all land on page 1.
		$members_query->query_orderby = "ORDER BY COALESCE( NULLIF( TRIM( {$wpdb->users}.display_name ), '' ), {$wpdb->users}.user_login ) ASC, {$wpdb->users}.ID ASC";
		$members_query->query();

		if ( $remaining > 0 ) {
			$users = array_merge( $users, $members_query->get_results() );
		}

		return array( $users, $leader_count + (int) $members_query->get_total() );
	}

	/**
	 * Get a single member.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$user_id = (int) $request->get_param( 'id' );
		$user    = get_userdata( $user_id );

		if ( ! $user || ! is_user_member_of_blog( $user_id ) ) {
			return new \WP_Error(
				'rest_user_not_found',
				__( 'User not found.', 'wordcamporg' ),
				array( 'status' => 404 )
			);
		}

		return rest_ensure_response( $this->prepare_member( $user ) );
	}

	/**
	 * Join the current group.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function join_group( $request ) {
		$user_id = get_current_user_id();
		$blog_id = get_current_blog_id();

		if ( is_user_member_of_blog( $user_id, $blog_id ) ) {
			return new \WP_Error(
				'already_member',
				__( 'You are already a member of this group.', 'wordcamporg' ),
				array( 'status' => 400 )
			);
		}

		$source = Member_Joined\SOURCE_RSVP === $request->get_param( 'source' )
			? Member_Joined\SOURCE_RSVP
			: Member_Joined\SOURCE_JOIN;

		$result = Member_Joined\with_source(
			$source,
			static function () use ( $blog_id, $user_id ) {
				return add_user_to_blog( $blog_id, $user_id, 'subscriber' );
			}
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$total = $this->get_site_member_count();

		return rest_ensure_response(
			array(
				'success'     => true,
				'memberCount' => $total,
			)
		);
	}

	/**
	 * Check permissions for leaving.
	 *
	 * @return true|\WP_Error
	 */
	public function leave_permissions_check() {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in.', 'wordcamporg' ),
				array( 'status' => 401 )
			);
		}

		if ( ! is_user_member_of_blog() ) {
			return new \WP_Error(
				'not_a_member',
				__( 'You are not a member of this group.', 'wordcamporg' ),
				array( 'status' => 400 )
			);
		}

		return true;
	}

	/**
	 * Leave the current group.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function leave_group( $request ) {
		$user_id = get_current_user_id();
		$user    = get_userdata( $user_id );

		// An organizer steps down to Member first (`POST /members/me/role`),
		// which is where the last-organizer floor is enforced.
		if ( $user && array_intersect( $user->roles, ORGANIZER_ROLES ) ) {
			return new \WP_Error(
				'cannot_leave',
				Lead_Organizer\is_lead( $user )
					? __( 'The lead organizer cannot leave the group. Transfer ownership first.', 'wordcamporg' )
					: __( 'Organizers cannot leave the group. Step down to Member first.', 'wordcamporg' ),
				array( 'status' => 403 )
			);
		}

		$cancelled = Leave_Cleanup\remove_from_group( $user_id );

		return rest_ensure_response(
			array(
				'success'         => true,
				'rsvps_cancelled' => $cancelled,
			)
		);
	}

	/**
	 * Check permissions for updating the current user's notification preference.
	 *
	 * @return true|\WP_Error
	 */
	public function notification_preference_permissions_check() {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in.', 'wordcamporg' ),
				array( 'status' => 401 )
			);
		}

		if ( ! is_user_member_of_blog() ) {
			return new \WP_Error(
				'not_a_member',
				__( 'You are not a member of this group.', 'wordcamporg' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Update the current user's GatherPress event email preference.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response
	 */
	public function update_notification_preference( $request ) {
		$opt_in = (bool) $request->get_param( 'opt_in' );

		update_user_meta(
			get_current_user_id(),
			'gatherpress_event_updates_opt_in',
			$opt_in ? 1 : 0
		);

		return rest_ensure_response(
			array(
				'success' => true,
				'optIn'   => $opt_in,
			)
		);
	}

	/**
	 * Check permissions for updating a member's role.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return true|\WP_Error
	 */
	public function update_member_role_permissions_check( $request ) {
		$user_id = (int) $request->get_param( 'id' );

		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in.', 'wordcamporg' ),
				array( 'status' => 401 )
			);
		}

		if ( ! \WordCamp\Groups\Frontend\Capabilities\current_user_can_manage_events() ) {
			return new \WP_Error(
				'rest_cannot_manage_group',
				__( 'Sorry, you are not allowed to manage this group.', 'wordcamporg' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		if ( ! \WordCamp\Groups\Frontend\Capabilities\current_user_can_manage_group_settings() ) {
			return new \WP_Error(
				'rest_cannot_edit_roles',
				__( 'Sorry, you are not allowed to edit roles of this user.', 'wordcamporg' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * Update a member's role within the current group.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_member_role( $request ) {
		$user_id = (int) $request->get_param( 'id' );
		$role    = (string) $request->get_param( 'role' );
		$blog_id = get_current_blog_id();
		$user    = get_userdata( $user_id );

		if ( ! $user || ! is_user_member_of_blog( $user_id, $blog_id ) ) {
			return new \WP_Error(
				'rest_user_not_found',
				__( 'User not found.', 'wordcamporg' ),
				array( 'status' => 404 )
			);
		}

		if ( Lead_Organizer\is_protected( $user ) ) {
			return $this->protected_member_error( $user );
		}

		if ( get_current_user_id() === $user_id ) {
			return new \WP_Error(
				'cannot_change_own_role',
				__( 'You cannot change your own group role.', 'wordcamporg' ),
				array( 'status' => 403 )
			);
		}

		if ( ! $this->validate_assignable_role( $role ) ) {
			return new \WP_Error(
				'invalid_role',
				__( 'Invalid role.', 'wordcamporg' ),
				array( 'status' => 400 )
			);
		}

		if ( ! $this->can_demote_organizer( $user, $role ) ) {
			return new \WP_Error(
				'cannot_remove_last_organizer',
				__( 'A group must have at least one organizer.', 'wordcamporg' ),
				array( 'status' => 403 )
			);
		}

		$this->change_role( $user, $role );
		$user = get_userdata( $user_id );

		return rest_ensure_response( $this->prepare_member( $user ) );
	}

	/**
	 * Remove a member from the current group, cancelling their upcoming RSVPs like leaving does.
	 *
	 * With `ban`, they're also banned from joining or RSVPing again (#2395).
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function remove_member( $request ) {
		$user_id = (int) $request->get_param( 'id' );
		$blog_id = get_current_blog_id();
		$user    = get_userdata( $user_id );

		if ( ! $user || ! is_user_member_of_blog( $user_id, $blog_id ) ) {
			return new \WP_Error(
				'rest_user_not_found',
				__( 'User not found.', 'wordcamporg' ),
				array( 'status' => 404 )
			);
		}

		// Organizers are changed to Member first, so the last-organizer rule stays in one place.
		if ( array_intersect( $user->roles, ORGANIZER_ROLES ) ) {
			return new \WP_Error(
				'cannot_remove_organizer',
				__( 'Change this organizer\'s role to Member before removing them.', 'wordcamporg' ),
				array( 'status' => 403 )
			);
		}

		$banned = (bool) $request->get_param( 'ban' );

		// Banned first, so the ban is in place before they stop being a member.
		if ( $banned ) {
			Member_Bans\ban( $user_id, get_current_user_id() );

			/**
			 * Fires after an organizer bans a member from a group.
			 *
			 * @param int $blog_id Group site ID.
			 * @param int $user_id The banned member.
			 */
			do_action( 'wporg_groups_member_banned', $blog_id, $user_id );
		}

		$cancelled = Leave_Cleanup\remove_from_group( $user_id );

		/**
		 * Fires after an organizer removes a member from a group.
		 *
		 * @param int $blog_id   Group site ID.
		 * @param int $user_id   The removed member.
		 * @param int $cancelled How many upcoming RSVPs were cancelled.
		 */
		do_action( 'wporg_groups_member_removed', $blog_id, $user_id, $cancelled );

		return rest_ensure_response(
			array(
				'success'         => true,
				'rsvps_cancelled' => $cancelled,
				'banned'          => $banned,
			)
		);
	}

	/**
	 * List the people banned from the current group.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_banned() {
		return rest_ensure_response( Member_Bans\get_banned_users() );
	}

	/**
	 * Lift a ban. The person isn't added back; they can join again themselves.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function unban_member( $request ) {
		$user_id = (int) $request->get_param( 'id' );
		$blog_id = get_current_blog_id();

		if ( ! Member_Bans\unban( $user_id ) ) {
			return new \WP_Error(
				'wporg_groups_not_banned',
				__( "This person isn't banned from this group.", 'wordcamporg' ),
				array( 'status' => 404 )
			);
		}

		/**
		 * Fires after an organizer lifts a member's ban from a group.
		 *
		 * @param int $blog_id Group site ID.
		 * @param int $user_id The person whose ban was lifted.
		 */
		do_action( 'wporg_groups_member_unbanned', $blog_id, $user_id );

		return rest_ensure_response( array( 'success' => true ) );
	}

	/**
	 * Check permissions for changing the current user's own role.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return true|\WP_Error
	 */
	public function update_own_role_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in.', 'wordcamporg' ),
				array( 'status' => 401 )
			);
		}

		// Stepping down to Member works on every group: the lowest tier can't
		// grant anything, and `update_own_role()` still refuses the last
		// organizer. Everything else is the beta's self-serve switching.
		$is_step_down = 'subscriber' === $request->get_param( 'role' )
			&& \WordCamp\Groups\Frontend\Capabilities\current_user_can_step_down();

		if ( $is_step_down ) {
			return true;
		}

		if ( ! \WordCamp\Groups\Frontend\Capabilities\self_serve_roles_enabled() ) {
			return new \WP_Error(
				'rest_self_serve_roles_disabled',
				__( 'Changing your own role is not available on this group.', 'wordcamporg' ),
				array( 'status' => 403 )
			);
		}

		if ( ! is_user_member_of_blog() ) {
			return new \WP_Error(
				'not_a_member',
				__( 'You are not a member of this group.', 'wordcamporg' ),
				array( 'status' => 403 )
			);
		}

		if ( Lead_Organizer\is_protected( wp_get_current_user() ) ) {
			return $this->protected_member_error( wp_get_current_user() );
		}

		// Catch-all, so the endpoint can never be more permissive than the
		// check that decides whether to render the button in the first place.
		if ( ! \WordCamp\Groups\Frontend\Capabilities\current_user_can_switch_own_role() ) {
			return new \WP_Error(
				'rest_cannot_change_own_role',
				__( 'Sorry, you are not allowed to change your role on this group.', 'wordcamporg' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * Change the current user's own role within this group.
	 *
	 * Organizers can step down to Member on any group. Any other change is
	 * only reachable on the beta groups listed in `SELF_SERVE_ROLE_GROUPS`;
	 * see that constant for why this isn't a general capability.
	 *
	 * @param \WP_REST_Request $request Full details about the request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_own_role( $request ) {
		$role = (string) $request->get_param( 'role' );
		$user = wp_get_current_user();

		if ( ! $this->validate_assignable_role( $role ) ) {
			return new \WP_Error(
				'invalid_role',
				__( 'Invalid role.', 'wordcamporg' ),
				array( 'status' => 400 )
			);
		}

		// The same floor `update_member_role()` enforces: the last organizer
		// can't step down and leave the group unmanageable, whether another
		// organizer demotes them or they demote themselves.
		if ( ! $this->can_demote_organizer( $user, $role ) ) {
			return new \WP_Error(
				'cannot_remove_last_organizer',
				__( 'A group must have at least one organizer. Promote someone else first.', 'wordcamporg' ),
				array( 'status' => 403 )
			);
		}

		$this->change_role( $user, $role );

		return rest_ensure_response( $this->prepare_member( get_userdata( $user->ID ) ) );
	}

	/**
	 * Set a member's role, and announce it if it's a different one.
	 *
	 * @param \WP_User $user The member.
	 * @param string   $role Their new role.
	 */
	private function change_role( \WP_User $user, string $role ): void {
		$old_role = (string) ( array_values( $user->roles )[0] ?? '' );

		$user->set_role( $role );

		if ( $old_role === $role ) {
			return;
		}

		/**
		 * Fires after a member's role in a group changes, by an organizer or themselves.
		 *
		 * @param int    $blog_id  Group site ID.
		 * @param int    $user_id  The member.
		 * @param string $old_role Their previous role.
		 * @param string $new_role Their new role.
		 */
		do_action( 'wporg_groups_member_role_changed', get_current_blog_id(), $user->ID, $old_role, $role );
	}

	/**
	 * Why a protected member's role can't be changed here.
	 *
	 * @param \WP_User $user The lead or an administrator.
	 * @return \WP_Error
	 */
	private function protected_member_error( \WP_User $user ): \WP_Error {
		return new \WP_Error(
			'cannot_manage_protected_member',
			Lead_Organizer\is_lead( $user )
				? __( 'The lead organizer changes only through an ownership transfer.', 'wordcamporg' )
				: __( 'Site administrators must be managed in wp-admin.', 'wordcamporg' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Prepare a member for REST response.
	 *
	 * @param \WP_User $user User object.
	 * @return array
	 */
	private function prepare_member( \WP_User $user ): array {
		$roles      = $user->roles;
		$role       = reset( $roles ) ?: 'subscriber';
		$role_label = self::ROLE_LABELS[ $role ] ?? 'Member';

		return array(
			'id'        => $user->ID,
			'name'      => self::member_name( $user ),
			'avatar'    => get_avatar_url( $user->ID, array( 'size' => 128 ) ),
			'profile'   => sprintf( 'https://profiles.wordpress.org/%s/', $user->user_nicename ),
			'bio'       => wp_trim_words( get_the_author_meta( 'description', $user->ID ), 20, "\u{2026}" ),
			'role'      => $role,
			'roleLabel' => $role_label,
		);
	}

	/**
	 * Sort users by role weight (organizers first), then by name.
	 *
	 * @param \WP_User $a First user.
	 * @param \WP_User $b Second user.
	 * @return int
	 */
	private static function sort_by_role( \WP_User $a, \WP_User $b ): int {
		$weight_a = self::role_weight( $a );
		$weight_b = self::role_weight( $b );

		if ( $weight_a !== $weight_b ) {
			return $weight_a - $weight_b;
		}

		return strcasecmp( self::member_name( $a ), self::member_name( $b ) );
	}

	/**
	 * A user's position in EVENT_MANAGER_ROLES; everyone else ties after them.
	 *
	 * @param \WP_User $user User object.
	 * @return int
	 */
	private static function role_weight( \WP_User $user ): int {
		$weights = array_intersect( EVENT_MANAGER_ROLES, $user->roles );

		return $weights ? (int) array_key_first( $weights ) : count( EVENT_MANAGER_ROLES );
	}

	/**
	 * The name to show for a member.
	 *
	 * `display_name` isn't required on WordPress.org accounts and some older
	 * ones have it empty, which left a blank card on the Members page. Fall
	 * back to the username so every member has a visible name.
	 *
	 * @param \WP_User $user User object.
	 * @return string
	 */
	public static function member_name( \WP_User $user ): string {
		$name = trim( (string) $user->display_name );

		return '' !== $name ? $name : (string) $user->user_login;
	}

	/**
	 * Get the public schema for a member.
	 *
	 * @return array
	 */
	public function get_public_item_schema() {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'group-member',
			'type'       => 'object',
			'properties' => array(
				'id'         => array(
					'type' => 'integer',
				),
				'name'       => array(
					'type' => 'string',
				),
				'avatar'     => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'profile'    => array(
					'type'   => 'string',
					'format' => 'uri',
				),
				'bio'        => array(
					'type' => 'string',
				),
				'role'       => array(
					'type' => 'string',
				),
				'roleLabel'  => array(
					'type' => 'string',
				),
				'attendance' => array(
					'description' => 'Dates attended and no-shows, counted only on dates that took attendance. Organizers only.',
					'type'        => 'object',
					'properties'  => array(
						'attended' => array(
							'type' => 'integer',
						),
						'noShows'  => array(
							'type' => 'integer',
						),
					),
				),
			),
		);
	}

	/**
	 * Validate the public collection page size.
	 *
	 * @param mixed $param Request parameter.
	 * @return bool
	 */
	public function validate_per_page( $param ): bool {
		$value = (int) $param;

		return $value >= 1 && $value <= self::MAX_PER_PAGE;
	}

	/**
	 * Validate the public collection page number.
	 *
	 * @param mixed $param Request parameter.
	 * @return bool
	 */
	public function validate_page( $param ): bool {
		return (int) $param >= 1;
	}

	/**
	 * Validate a role assignment from the group settings UI.
	 *
	 * @param mixed $role Role slug.
	 * @return bool
	 */
	public function validate_assignable_role( $role ): bool {
		return in_array( (string) $role, self::ASSIGNABLE_ROLES, true );
	}

	/**
	 * Get the current site's member count.
	 *
	 * @return int
	 */
	private function get_site_member_count(): int {
		$count = count_users( 'time', get_current_blog_id() );

		return (int) ( $count['total_users'] ?? 0 );
	}

	/**
	 * Check whether a role change would leave the group without an organizer.
	 *
	 * @param \WP_User $user Target user.
	 * @param string   $new_role New role slug.
	 * @return bool
	 */
	private function can_demote_organizer( \WP_User $user, string $new_role ): bool {
		if ( in_array( $new_role, ORGANIZER_ROLES, true ) ) {
			return true;
		}

		return ! \WordCamp\Groups\Frontend\Capabilities\is_only_organizer( $user->ID );
	}
}
