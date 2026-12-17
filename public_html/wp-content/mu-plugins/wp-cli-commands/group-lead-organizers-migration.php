<?php
/**
 * One-time move of group organizers off `administrator` (#2651).
 *
 * Kept out of the `wc-group-leads` command class so PHPUnit can load it.
 * Delete it with that command once the migration has run.
 *
 * @package WordCamp\Groups
 */

namespace WordCamp\Groups\Lead_Organizer\Migration;

use WordCamp\Groups\Lead_Organizer;
use WP_User;

defined( 'WPINC' ) || die();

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

	$existing_lead = Lead_Organizer\get_lead_id( $site_id );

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
		( new WP_User( $result['lead'] ) )->set_role( Lead_Organizer\ROLE );

		foreach ( $result['demoted'] as $user_id ) {
			( new WP_User( $user_id ) )->set_role( 'editor' );
		}
	}

	restore_current_blog();

	return $result;
}
