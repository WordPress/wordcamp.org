<?php

namespace WordCamp\Groups\Tests;

use WP_REST_Request;
use WordCamp\Groups\Frontend\Members\Members_Controller;

use const WordCamp\Groups\Frontend\Capabilities\EVENT_MANAGER_ROLES;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * @group groups
 */
class Test_Groups_Members_Controller extends Groups_TestCase {

	/**
	 * @var Members_Controller
	 */
	protected static $controller;

	/**
	 * Builds the shared fixture and a single controller instance for these tests.
	 *
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		parent::wpSetUpBeforeClass( $factory );
		self::$controller = new Members_Controller();
	}

	/**
	 * Builds a REST request under the wporg-groups/v1 namespace.
	 */
	private function request( string $method, string $route ): WP_REST_Request {
		return new WP_REST_Request( $method, '/wporg-groups/v1' . $route );
	}

	/**
	 * An organizer can't hand out Administrator through the role endpoint.
	 */
	public function test_organizer_cannot_assign_administrator() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		wp_set_current_user( $editor_id );

		$request = $this->request( 'POST', "/members/{$member_id}/role" );
		$request->set_body_params( array( 'role' => 'administrator' ) );

		$response = rest_do_request( $request );

		$this->assertTrue( $response->is_error() );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array( 'subscriber' ), get_userdata( $member_id )->roles );
	}

	/**
	 * Authors (Event Organizers) can manage events but not member roles.
	 */
	public function test_author_blocked_from_role_changes() {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		wp_set_current_user( $author_id );

		$request = $this->request( 'POST', "/members/{$member_id}/role" );
		$request->set_param( 'id', $member_id );
		$request->set_param( 'role', 'author' );

		$result = self::$controller->update_member_role_permissions_check( $request );

		$this->assertWPError( $result );
		$this->assertSame( 'rest_cannot_edit_roles', $result->get_error_code() );
	}

	/**
	 * Editors (Organizers) can promote a member to Event Organizer.
	 */
	public function test_editor_promotes_subscriber_to_author() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		wp_set_current_user( $editor_id );

		$request = $this->request( 'POST', "/members/{$member_id}/role" );
		$request->set_param( 'id', $member_id );
		$request->set_param( 'role', 'author' );

		$permission = self::$controller->update_member_role_permissions_check( $request );
		$this->assertTrue( $permission );

		self::$controller->update_member_role( $request );

		$this->assertContains( 'author', get_userdata( $member_id )->roles );
	}

	/**
	 * Run a role change through the REST API and return the emails it sent.
	 *
	 * @param string $route Route under `wporg-groups/v1`.
	 * @param string $role  Role to assign.
	 * @return array[] `wp_mail()` arguments.
	 */
	private function change_role_and_capture_mail( string $route, string $role ): array {
		$mails = array();
		$trap  = static function ( $short_circuit, $atts ) use ( &$mails ) {
			$mails[] = $atts;

			return true;
		};

		$request = $this->request( 'POST', $route );
		$request->set_body_params( array( 'role' => $role ) );

		add_filter( 'pre_wp_mail', $trap, 10, 2 );
		$response = rest_do_request( $request );
		remove_filter( 'pre_wp_mail', $trap, 10 );

		$this->assertSame( 200, $response->get_status() );

		return $mails;
	}

	/**
	 * Demoting an organizer is logged, and they're emailed about it (#2699).
	 */
	public function test_demoted_organizer_is_emailed_and_change_is_logged() {
		$actor_id  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$target_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_option( 'blogname', 'Tom & Jo\'s Group' );

		wp_set_current_user( $actor_id );
		$mails = $this->change_role_and_capture_mail( "/members/{$target_id}/role", 'author' );

		$this->assertCount( 1, $mails );
		$this->assertSame( array( get_userdata( $target_id )->user_email ), $mails[0]['to'] );
		$this->assertStringContainsString( 'Tom & Jo\'s Group', $mails[0]['subject'] );
		$this->assertStringContainsString( 'from Organizer to Event Organizer', $mails[0]['message'] );
		$this->assertStringContainsString( home_url( '/' ), $mails[0]['message'] );
		$this->assertStringContainsString( EMAIL_CENTRAL_SUPPORT, $mails[0]['message'] );

		$entry = \WordCamp\Groups\Action_Log\get_entries()['entries'][0];
		$this->assertSame( 'role_changed', $entry['action'] );
		$this->assertSame( $actor_id, $entry['user_id'] );
		$this->assertSame( get_current_blog_id(), $entry['site_id'] );
		$this->assertStringContainsString( get_userdata( $target_id )->user_login, \WordCamp\Groups\Action_Log\format_details( $entry ) );
		$this->assertStringContainsString( 'from Organizer to Event Organizer', \WordCamp\Groups\Action_Log\format_details( $entry ) );
	}

	/**
	 * Promotions and stepping down are logged without an email, and an unchanged role is neither.
	 */
	public function test_other_role_changes_are_logged_without_an_email() {
		$actor_id  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$target_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$total     = \WordCamp\Groups\Action_Log\get_entries()['total'];

		wp_set_current_user( $actor_id );
		$this->assertSame( array(), $this->change_role_and_capture_mail( "/members/{$target_id}/role", 'subscriber' ) );
		$this->assertSame( $total, \WordCamp\Groups\Action_Log\get_entries()['total'] );

		$this->assertSame( array(), $this->change_role_and_capture_mail( "/members/{$target_id}/role", 'editor' ) );
		$this->assertSame( array(), $this->change_role_and_capture_mail( '/members/me/role', 'subscriber' ) );

		$entries = \WordCamp\Groups\Action_Log\get_entries();
		$this->assertSame( $total + 2, $entries['total'] );
		$this->assertSame( $actor_id, $entries['entries'][0]['context']['member_user_id'] );
		$this->assertSame( 'subscriber', $entries['entries'][0]['context']['new_role'] );
	}

	/**
	 * No one can change their own group role, even an Organizer.
	 */
	public function test_cannot_change_own_role() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$request = $this->request( 'POST', "/members/{$editor_id}/role" );
		$request->set_param( 'id', $editor_id );
		$request->set_param( 'role', 'author' );

		$result = self::$controller->update_member_role( $request );

		$this->assertWPError( $result );
		$this->assertSame( 'cannot_change_own_role', $result->get_error_code() );
	}

	/**
	 * A group must always keep at least one organizer.
	 */
	public function test_cannot_remove_last_organizer() {
		// Clear any organizers left over from fixture/site creation so the
		// count below is deterministic.
		$existing_organizers = get_users(
			array(
				'blog_id'  => self::$groups_root_site_id,
				'role__in' => array( 'lead_organizer', 'administrator', 'editor' ),
				'fields'   => 'ids',
			)
		);
		foreach ( $existing_organizers as $uid ) {
			remove_user_from_blog( $uid, self::$groups_root_site_id );
		}

		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );

		// A second organizer performs the (attempted) demotion so this isn't
		// also blocked by the separate "can't change your own role" check.
		$actor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $actor_id )->set_role( 'subscriber' );

		wp_set_current_user( $actor_id );

		$request = $this->request( 'POST', "/members/{$editor_id}/role" );
		$request->set_param( 'id', $editor_id );
		$request->set_param( 'role', 'subscriber' );

		$result = self::$controller->update_member_role( $request );

		$this->assertWPError( $result );
		$this->assertSame( 'cannot_remove_last_organizer', $result->get_error_code() );
	}

	/**
	 * A logged-in non-member can join the group.
	 */
	public function test_join_group() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		remove_user_from_blog( $member_id, self::$groups_root_site_id );

		wp_set_current_user( $member_id );

		$response = self::$controller->join_group( $this->request( 'POST', '/members/join' ) );

		$this->assertTrue( $response->get_data()['success'] );
		$this->assertTrue( is_user_member_of_blog( $member_id, self::$groups_root_site_id ) );
	}

	/**
	 * Organizers must be demoted before they can leave the group.
	 */
	public function test_organiser_cannot_leave_without_demotion() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$response = self::$controller->leave_group( $this->request( 'DELETE', '/members/leave' ) );

		$this->assertWPError( $response );
		$this->assertSame( 'cannot_leave', $response->get_error_code() );
	}

	/**
	 * An organizer removes a member: the member leaves the group, their
	 * upcoming RSVP is cancelled, and the removal is logged (#2395).
	 */
	public function test_organizer_removes_member() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$event_id  = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
			)
		);

		( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+2 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+2 days +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);
		( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $member_id, 'attending' );

		wp_set_current_user( $editor_id );
		$response = rest_do_request( $this->request( 'DELETE', "/members/{$member_id}" ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $response->get_data()['rsvps_cancelled'] );
		$this->assertFalse( is_user_member_of_blog( $member_id, get_current_blog_id() ) );

		$rsvp = new \GatherPress\Core\Rsvp\Rsvp( $event_id );
		$this->assertSame( 0, (int) ( $rsvp->responses()['attending']['count'] ?? 0 ) );

		$entry = \WordCamp\Groups\Action_Log\get_entries()['entries'][0];
		$this->assertSame( 'member_removed', $entry['action'] );
		$this->assertSame( $editor_id, $entry['user_id'] );
		$this->assertSame( $member_id, $entry['context']['removed_user_id'] );
	}

	/**
	 * Event Organizers can't remove anyone, and organizers have to be changed
	 * to Member before they can be removed.
	 */
	public function test_remove_member_refusals() {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$other_id  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		wp_set_current_user( $author_id );
		$this->assertSame( 403, rest_do_request( $this->request( 'DELETE', "/members/{$member_id}" ) )->get_status() );

		wp_set_current_user( $editor_id );
		$response = rest_do_request( $this->request( 'DELETE', "/members/{$other_id}" ) );
		$this->assertSame( 'cannot_remove_organizer', $response->get_data()['code'] );

		$this->assertTrue( is_user_member_of_blog( $member_id, get_current_blog_id() ) );
		$this->assertTrue( is_user_member_of_blog( $other_id, get_current_blog_id() ) );
	}

	/**
	 * MAX_PER_PAGE caps the collection regardless of requested per_page,
	 * so a public listing can't be used to pull the entire user table.
	 */
	public function test_members_collection_per_page_is_capped() {
		$this->assertFalse( self::$controller->validate_per_page( Members_Controller::MAX_PER_PAGE + 1 ) );
		$this->assertTrue( self::$controller->validate_per_page( Members_Controller::MAX_PER_PAGE ) );
	}

	/**
	 * How many people on this site the members list puts first.
	 */
	private function organizer_count(): int {
		return count(
			get_users(
				array(
					'blog_id'  => get_current_blog_id(),
					'role__in' => EVENT_MANAGER_ROLES,
					'fields'   => 'ID',
				)
			)
		);
	}

	/**
	 * Some older w.org accounts have an empty `display_name`. `wp_insert_user()`
	 * always fills one in, so blank it directly to reproduce them.
	 */
	private function create_member_without_display_name( string $login ): int {
		global $wpdb;

		$user_id = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_login' => $login,
			)
		);
		$wpdb->update( $wpdb->users, array( 'display_name' => '' ), array( 'ID' => $user_id ) );
		clean_user_cache( $user_id );

		return $user_id;
	}

	/**
	 * A member with no display name falls back to their username, instead of
	 * returning an empty name the Members page renders as a blank card.
	 */
	public function test_member_without_display_name_falls_back_to_login() {
		$user_id = $this->create_member_without_display_name( 'nonamemember' );

		$request = $this->request( 'GET', '/members/' . $user_id );
		$request->set_param( 'id', $user_id );
		$response = self::$controller->get_item( $request );

		$this->assertSame( 'nonamemember', $response->get_data()['name'] );
	}

	/**
	 * The fallback name is also what members are paged by, so a nameless
	 * member doesn't jump onto an earlier page.
	 */
	public function test_member_without_display_name_sorts_by_login() {
		self::factory()->user->create(
			array(
				'role'         => 'subscriber',
				'display_name' => 'Aaron Early',
			)
		);
		$this->create_member_without_display_name( 'zzz-nameless' );

		// Room for the organizers and one member.
		$request = $this->request( 'GET', '/members' );
		$request->set_param( 'per_page', $this->organizer_count() + 1 );

		$request->set_param( 'page', 1 );
		$first_page = wp_list_pluck( self::$controller->get_items( $request )->get_data(), 'name' );

		$request->set_param( 'page', 2 );
		$second_page = wp_list_pluck( self::$controller->get_items( $request )->get_data(), 'name' );

		$this->assertSame( 'Aaron Early', end( $first_page ) );
		$this->assertSame( 'zzz-nameless', $second_page[0] );
	}

	/**
	 * Organizers lead the list on every page, not just within the page their
	 * name would fall on alphabetically.
	 */
	public function test_organizers_listed_before_members_across_pages() {
		self::factory()->user->create(
			array(
				'role'         => 'subscriber',
				'display_name' => 'Aaron Early',
			)
		);
		self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Zed Organizer',
			)
		);

		$request = $this->request( 'GET', '/members' );
		$request->set_param( 'per_page', $this->organizer_count() );

		$request->set_param( 'page', 1 );
		$first_page = wp_list_pluck( self::$controller->get_items( $request )->get_data(), 'role' );

		$request->set_param( 'page', 2 );
		$second_page = wp_list_pluck( self::$controller->get_items( $request )->get_data(), 'name' );

		$this->assertEmpty( array_diff( $first_page, EVENT_MANAGER_ROLES ) );
		$this->assertSame( 'Aaron Early', $second_page[0] );
	}

	/**
	 * Clears every organizer the fixture/site creation left behind, so
	 * "is this the last organizer?" assertions are deterministic.
	 */
	private function remove_existing_organizers(): void {
		$existing_organizers = get_users(
			array(
				'blog_id'  => self::$groups_root_site_id,
				'role__in' => array( 'lead_organizer', 'administrator', 'editor' ),
				'fields'   => 'ids',
			)
		);

		foreach ( $existing_organizers as $uid ) {
			remove_user_from_blog( $uid, self::$groups_root_site_id );
		}
	}

	/**
	 * The point of the beta affordance: a plain Member can hand themselves
	 * the Organizer tier to try the organizer tools out.
	 */
	public function test_member_promotes_self_to_organizer() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		$request = $this->request( 'POST', '/members/me/role' );
		$request->set_param( 'role', 'editor' );

		$this->assertTrue( self::$controller->update_own_role_permissions_check( $request ) );

		$response = self::$controller->update_own_role( $request );

		$this->assertNotWPError( $response );
		$this->assertSame( 'editor', $response->get_data()['role'] );
		$this->assertSame( 'Organizer', $response->get_data()['roleLabel'] );
		$this->assertContains( 'editor', get_userdata( $member_id )->roles );
	}

	/**
	 * ...and switch back down again once they're done testing.
	 */
	public function test_organizer_demotes_self_when_another_organizer_remains() {
		$this->remove_existing_organizers();

		// The organizer left holding the group after the demotion below.
		self::factory()->user->create( array( 'role' => 'editor' ) );

		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$request = $this->request( 'POST', '/members/me/role' );
		$request->set_param( 'role', 'subscriber' );

		$response = self::$controller->update_own_role( $request );

		$this->assertNotWPError( $response );
		$this->assertContains( 'subscriber', get_userdata( $editor_id )->roles );
	}

	/**
	 * The last organizer can't step down and strand the group, whether
	 * someone else demotes them or they demote themselves.
	 */
	public function test_cannot_remove_last_organizer_by_self_demotion() {
		$this->remove_existing_organizers();

		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$request = $this->request( 'POST', '/members/me/role' );
		$request->set_param( 'role', 'subscriber' );

		$result = self::$controller->update_own_role( $request );

		$this->assertWPError( $result );
		$this->assertSame( 'cannot_remove_last_organizer', $result->get_error_code() );
		$this->assertContains( 'editor', get_userdata( $editor_id )->roles );
	}

	/**
	 * `administrator` is outside ASSIGNABLE_ROLES here too — self-serve must
	 * not become a back door to the role the organizer-facing endpoint
	 * already refuses to grant.
	 */
	public function test_update_own_role_rejects_administrator_role() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		$request = $this->request( 'POST', '/members/me/role' );
		$request->set_param( 'role', 'administrator' );

		$result = self::$controller->update_own_role( $request );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_role', $result->get_error_code() );
		$this->assertNotContains( 'administrator', get_userdata( $member_id )->roles );
	}

	/**
	 * The lead can't step down or leave; they transfer ownership first.
	 */
	public function test_lead_cannot_step_down_or_leave() {
		$lead_id = self::factory()->user->create( array( 'role' => 'lead_organizer' ) );
		wp_set_current_user( $lead_id );

		$request = $this->request( 'POST', '/members/me/role' );
		$request->set_param( 'role', 'subscriber' );

		$result = self::$controller->update_own_role_permissions_check( $request );

		$this->assertWPError( $result );
		$this->assertSame( 'cannot_manage_protected_member', $result->get_error_code() );

		$leave = self::$controller->leave_group( $this->request( 'DELETE', '/members/leave' ) );

		$this->assertWPError( $leave );
		$this->assertSame( array( 'lead_organizer' ), get_userdata( $lead_id )->roles );
	}

	/**
	 * Other organizers can't change the lead's role or remove them.
	 */
	public function test_organizer_cannot_demote_or_remove_the_lead() {
		$lead_id   = self::factory()->user->create( array( 'role' => 'lead_organizer' ) );
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$demote = $this->request( 'POST', "/members/{$lead_id}/role" );
		$demote->set_body_params( array( 'role' => 'subscriber' ) );
		$response = rest_do_request( $demote );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'cannot_manage_protected_member', $response->get_data()['code'] );

		$response = rest_do_request( $this->request( 'DELETE', "/members/{$lead_id}" ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( array( 'lead_organizer' ), get_userdata( $lead_id )->roles );
	}

	/**
	 * On a group that isn't on the `SELF_SERVE_ROLE_GROUPS` allow-list the
	 * endpoint is closed, even though the route itself is registered
	 * network-wide. Without this the beta affordance would be a privilege
	 * escalation on every real community group.
	 */
	public function test_update_own_role_blocked_when_self_serve_disabled() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		$request = $this->request( 'POST', '/members/me/role' );
		$request->set_param( 'role', 'editor' );

		add_filter( 'wporg_groups_frontend_self_serve_roles_enabled', '__return_false' );

		try {
			$result = self::$controller->update_own_role_permissions_check( $request );
		} finally {
			remove_filter( 'wporg_groups_frontend_self_serve_roles_enabled', '__return_false' );
		}

		$this->assertWPError( $result );
		$this->assertSame( 'rest_self_serve_roles_disabled', $result->get_error_code() );
	}

	/**
	 * Runs a callback with self-serve role switching off, as on every real
	 * community group.
	 */
	private function with_self_serve_disabled( callable $callback ) {
		add_filter( 'wporg_groups_frontend_self_serve_roles_enabled', '__return_false' );

		try {
			return $callback();
		} finally {
			remove_filter( 'wporg_groups_frontend_self_serve_roles_enabled', '__return_false' );
		}
	}

	/**
	 * Organizers can step down to Member on any group, not only the beta
	 * groups with self-serve switching.
	 */
	public function test_organizer_steps_down_when_self_serve_disabled() {
		$this->remove_existing_organizers();
		self::factory()->user->create( array( 'role' => 'editor' ) );

		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$request = $this->request( 'POST', '/members/me/role' );
		$request->set_param( 'role', 'subscriber' );

		$response = $this->with_self_serve_disabled(
			function () use ( $request ) {
				$this->assertTrue( self::$controller->update_own_role_permissions_check( $request ) );

				return self::$controller->update_own_role( $request );
			}
		);

		$this->assertNotWPError( $response );
		$this->assertSame( array( 'subscriber' ), get_userdata( $editor_id )->roles );
	}

	/**
	 * The last organizer still can't step down where self-serve is off.
	 */
	public function test_only_organizer_cannot_step_down_when_self_serve_disabled() {
		$this->remove_existing_organizers();

		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$request = $this->request( 'POST', '/members/me/role' );
		$request->set_param( 'role', 'subscriber' );

		$result = $this->with_self_serve_disabled(
			function () use ( $request ) {
				return self::$controller->update_own_role( $request );
			}
		);

		$this->assertWPError( $result );
		$this->assertSame( 'cannot_remove_last_organizer', $result->get_error_code() );
		$this->assertSame( array( 'editor' ), get_userdata( $editor_id )->roles );
	}

	/**
	 * Stepping down only goes to Member. An organizer can't use it to
	 * switch to Event Organizer, and a member can't use it to promote
	 * themselves, outside the beta groups.
	 *
	 * @dataProvider data_role_changes_outside_step_down
	 */
	public function test_only_step_down_allowed_when_self_serve_disabled( string $current_role, string $new_role ) {
		$user_id = self::factory()->user->create( array( 'role' => $current_role ) );
		wp_set_current_user( $user_id );

		$request = $this->request( 'POST', '/members/me/role' );
		$request->set_param( 'role', $new_role );

		$result = $this->with_self_serve_disabled(
			function () use ( $request ) {
				return self::$controller->update_own_role_permissions_check( $request );
			}
		);

		$this->assertWPError( $result );
		$this->assertSame( 'rest_self_serve_roles_disabled', $result->get_error_code() );
	}

	/**
	 * Data provider for test_only_step_down_allowed_when_self_serve_disabled().
	 */
	public function data_role_changes_outside_step_down(): array {
		return array(
			'organizer to event organizer' => array( 'editor', 'author' ),
			'member to organizer'          => array( 'subscriber', 'editor' ),
			'member to event organizer'    => array( 'subscriber', 'author' ),
			'event organizer to organizer' => array( 'author', 'editor' ),
		);
	}

	/**
	 * Administrators stay managed in wp-admin, also for stepping down.
	 */
	public function test_administrator_cannot_step_down_when_self_serve_disabled() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$request = $this->request( 'POST', '/members/me/role' );
		$request->set_param( 'role', 'subscriber' );

		$result = $this->with_self_serve_disabled(
			function () use ( $request ) {
				return self::$controller->update_own_role_permissions_check( $request );
			}
		);

		$this->assertWPError( $result );
		$this->assertSame( array( 'administrator' ), get_userdata( $admin_id )->roles );
	}

	/**
	 * You have to join the group before you can pick a role in it.
	 */
	public function test_update_own_role_rejects_non_member() {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		remove_user_from_blog( $user_id, self::$groups_root_site_id );
		wp_set_current_user( $user_id );

		$request = $this->request( 'POST', '/members/me/role' );
		$request->set_param( 'role', 'editor' );

		$result = self::$controller->update_own_role_permissions_check( $request );

		$this->assertWPError( $result );
		$this->assertSame( 'not_a_member', $result->get_error_code() );
	}

	/**
	 * Logged-out requests are rejected before anything else is checked.
	 */
	public function test_update_own_role_rejects_logged_out() {
		wp_set_current_user( 0 );

		$request = $this->request( 'POST', '/members/me/role' );
		$request->set_param( 'role', 'editor' );

		$result = self::$controller->update_own_role_permissions_check( $request );

		$this->assertWPError( $result );
		$this->assertSame( 'rest_not_logged_in', $result->get_error_code() );
	}
}
