<?php
/**
 * The `lead_organizer` role: the one organizer who owns a group (#2651).
 *
 * Organizers used to hold `administrator`, which also opened wp-admin's
 * Users, Plugins, Tools and Settings screens. The lead now holds this role
 * instead: an editor's capabilities plus the Site Editor and ownership
 * transfer. `administrator` stays for ops and support accounts.
 *
 * Only loaded on the Groups network, via
 * `load-other-mu-plugins.php::wcorg_include_network_only_plugins()`.
 *
 * @package WordCamp\Groups
 */

namespace WordCamp\Groups\Lead_Organizer;

use WP_Role;
use WP_Roles;
use WP_User;

defined( 'WPINC' ) || die();

const ROLE = 'lead_organizer';

/** Lets the lead hand the group to another organizer. */
const TRANSFER_CAPABILITY = 'transfer_group_ownership';

add_action( 'wp_roles_init', __NAMESPACE__ . '\register_role' );
add_filter( 'editable_roles', __NAMESPACE__ . '\hide_from_role_pickers' );
add_action( 'remove_user_from_blog', __NAMESPACE__ . '\alert_on_lead_removed', 10, 2 );

/**
 * Add the role to every group site, without writing it to their options.
 *
 * Runs again on each `switch_to_blog()`, and copies that site's editor
 * capabilities, so the two roles can't drift apart.
 *
 * @param WP_Roles $wp_roles The roles of the current site.
 */
function register_role( WP_Roles $wp_roles ): void {
	$editor = $wp_roles->roles['editor']['capabilities'] ?? array();

	$capabilities = array_merge(
		$editor,
		array(
			'edit_theme_options' => true,
			TRANSFER_CAPABILITY  => true,
		)
	);

	$name = 'Lead Organizer';

	$wp_roles->roles[ ROLE ]        = array(
		'name'         => $name,
		'capabilities' => $capabilities,
	);
	$wp_roles->role_objects[ ROLE ] = new WP_Role( ROLE, $capabilities );
	$wp_roles->role_names[ ROLE ]   = $name;
}

/**
 * Keep the role out of wp-admin's role pickers for everyone but super admins.
 *
 * Only provisioning and ownership transfer hand it out, so each group keeps
 * exactly one lead.
 *
 * @param array $roles Roles the current user may assign.
 *
 * @return array
 */
function hide_from_role_pickers( array $roles ): array {
	if ( ! is_super_admin() ) {
		unset( $roles[ ROLE ] );
	}

	return $roles;
}

/**
 * The lead organizer of a group site.
 *
 * @param int $site_id Group site ID.
 *
 * @return int User ID, or 0 if the group has none.
 */
function get_lead_id( int $site_id ): int {
	$leads = get_users(
		array(
			'blog_id' => $site_id,
			'role'    => ROLE,
			'number'  => 1,
			'fields'  => 'ID',
		)
	);

	return $leads ? (int) $leads[0] : 0;
}

/**
 * Whether a user is the current group's lead organizer.
 *
 * @param WP_User|false $user User object, as `get_userdata()` returns it.
 */
function is_lead( $user ): bool {
	return $user instanceof WP_User && in_array( ROLE, $user->roles, true );
}

/**
 * Whether a member's role is out of other organizers' reach: the lead, who
 * changes only through an ownership transfer, or an administrator (an ops
 * account, managed in wp-admin).
 *
 * @param WP_User|false $user User object, as `get_userdata()` returns it.
 */
function is_protected( $user ): bool {
	return is_lead( $user ) || ( $user instanceof WP_User && in_array( 'administrator', $user->roles, true ) );
}

/**
 * Tell ops when a group loses its lead without a transfer.
 *
 * Covers wp-admin removal and account deletion, which removes the user from
 * every site first. The front end can't remove the lead.
 *
 * @param int $user_id The user being removed.
 * @param int $site_id The site they're removed from.
 */
function alert_on_lead_removed( $user_id, $site_id ): void {
	// Deleting the whole group removes everyone; nobody needs to step in.
	if ( doing_action( 'wp_uninitialize_site' ) ) {
		return;
	}

	$user = new WP_User( (int) $user_id, '', (int) $site_id );

	if ( ! is_lead( $user ) ) {
		return;
	}

	trigger_error(
		sprintf(
			'Group site %1$d lost its lead organizer (user %2$d) without an ownership transfer. Give the role to another organizer in wp-admin → Users.',
			(int) $site_id, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Not HTML output; `0-error-handling.php` relays it to Slack.
			(int) $user_id // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ditto.
		),
		E_USER_WARNING
	);
}

/**
 * Accounts that keep `administrator` on a group: super admins and the
 * `wordcamp` support user that `wcorg-wordcamp-user.php` adds to every site.
 *
 * @param WP_User $user User object.
 */
function is_ops_account( WP_User $user ): bool {
	return is_super_admin( $user->ID ) || 'wordcamp' === $user->user_login;
}

/**
 * Move one group from organizer administrators to a single lead.
 *
 * The lead is the group's existing lead if it has one, else `$lead_id` when
 * given, else the organizer administrator with the oldest account. Every
 * other organizer administrator becomes an editor. Ops accounts keep
 * `administrator`. Safe to run again.
 *
 * @param int  $site_id Group site ID.
 * @param int  $lead_id Optional. The user to make lead.
 * @param bool $dry_run Whether to only report what would change.
 *
 * @return array{lead: int, demoted: int[], skipped: string} `skipped` says why nothing changed, if so.
 */
function migrate_site( int $site_id, int $lead_id = 0, bool $dry_run = false ): array {
	$result = array(
		'lead'    => 0,
		'demoted' => array(),
		'skipped' => '',
	);

	$existing_lead = get_lead_id( $site_id );

	switch_to_blog( $site_id );

	$admins    = get_users(
		array(
			'role'    => 'administrator',
			'orderby' => 'ID',
		)
	);
	$admin_ids = array();

	foreach ( $admins as $admin ) {
		if ( ! is_ops_account( $admin ) ) {
			$admin_ids[] = (int) $admin->ID;
		}
	}

	if ( $existing_lead && ( ! $admin_ids || ( $lead_id && $lead_id !== $existing_lead ) ) ) {
		$result['skipped'] = 'already has a lead organizer';
	} elseif ( $lead_id && ! is_user_member_of_blog( $lead_id, $site_id ) ) {
		$result['skipped'] = "user $lead_id is not a member";
	} elseif ( ! $existing_lead && ! $lead_id && ! $admin_ids ) {
		$result['skipped'] = 'no organizer holds administrator';
	} else {
		$result['lead']    = $existing_lead ?: ( $lead_id ?: $admin_ids[0] );
		$result['demoted'] = array_values( array_diff( $admin_ids, array( $result['lead'] ) ) );
	}

	if ( $result['lead'] && ! $dry_run ) {
		// Lead first, so the group always has someone in charge.
		( new WP_User( $result['lead'] ) )->set_role( ROLE );

		foreach ( $result['demoted'] as $user_id ) {
			( new WP_User( $user_id ) )->set_role( 'editor' );
		}
	}

	restore_current_blog();

	return $result;
}
