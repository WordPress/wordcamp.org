<?php
/**
 * Capability helpers for the groups frontend mu-plugin.
 *
 * Centralises the "can this user manage events on this group?" check so the
 * block, the routing layer, and the form handler all agree.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Capabilities;

use WordCamp\Groups\Lead_Organizer;

defined( 'WPINC' ) || die();

/**
 * WordPress roles that can create and manage their own events on a group
 * site. Mirrors the role tiers surfaced elsewhere in this plugin (see
 * `Members_Controller::ROLE_LABELS`): the lead organizer, administrators and
 * editors are full "Organizers", authors are "Event Organizers".
 *
 * Checked by role rather than by a raw capability (e.g. `edit_posts`) so
 * that a stray `contributor` account doesn't slip in — contributors also
 * have `edit_posts` in core, but this plugin treats them as plain
 * "Member" tier, not as event managers.
 *
 * Highest tier first: the Members list sorts by this order.
 */
const EVENT_MANAGER_ROLES = array( Lead_Organizer\ROLE, 'administrator', 'editor', 'author' );

/**
 * WordPress roles that make up the full "Organizer" tier — a narrower set
 * than `EVENT_MANAGER_ROLES`, since it excludes authors ("Event
 * Organizers"), who only manage their own events. Single source for the
 * role-set checked when deciding whether a member can be left without an
 * organizer, or whether they're shown the "Organizer" label.
 */
const ORGANIZER_ROLES = array( Lead_Organizer\ROLE, 'administrator', 'editor' );

/**
 * Translated display label for a member's role tier.
 *
 * Mirrors `Members_Controller::ROLE_LABELS`, which stays untranslated
 * because it's also read directly by `group-members/render.php` and
 * asserted against verbatim in `test-class-members-controller.php`'s REST
 * response checks. This is the translated counterpart for front-end markup
 * rendered directly by PHP (not consumed as REST JSON), such as the
 * `group-membership` block.
 */
function get_role_tier_label( string $role ): string {
	$labels = array(
		Lead_Organizer\ROLE => __( 'Lead Organizer', 'wordcamporg' ),
		'administrator'     => __( 'Organizer', 'wordcamporg' ),
		'editor'            => __( 'Organizer', 'wordcamporg' ),
		'author'            => __( 'Event Organizer', 'wordcamporg' ),
	);

	return $labels[ $role ] ?? __( 'Member', 'wordcamporg' );
}

/**
 * Whether the current user is allowed to create / edit events on this group.
 *
 * Authors ("Event Organizers") can create and manage their own events; the
 * REST layer's per-post capability checks (`edit_post`/`publish_post`)
 * already restrict them to events they own. Editors and administrators
 * ("Organizers") can manage everyone's events.
 *
 * Super admins are recognised explicitly because this is a role-array check
 * rather than a `current_user_can()` capability check (see the docblock on
 * `EVENT_MANAGER_ROLES`) — unlike `current_user_can_manage_group_settings()`,
 * it doesn't automatically pick up core's super-admin capability elevation.
 * Without this, a super admin whose nominal role on a given group is
 * `subscriber` (e.g. a deputy who isn't the group's own organizer) would see
 * the "Set up your group" button — gated by `current_user_can_manage_group_settings()`,
 * which does elevate — but the modal would render invisibly, because the
 * `wp-components`/`wp-block-editor` styles enqueued in `Modal::enqueue_supplementary_assets()`
 * are gated on this function.
 */
function current_user_can_manage_events(): bool {
	if ( ! is_user_logged_in() ) {
		return false;
	}

	$user_can = is_super_admin() || (bool) array_intersect( EVENT_MANAGER_ROLES, wp_get_current_user()->roles );

	/**
	 * Filters the capability check used by the front-end event management UI.
	 *
	 * @param bool $allowed Whether the current user can manage events.
	 */
	return (bool) apply_filters(
		'wporg_groups_frontend_user_can_manage_events',
		$user_can
	);
}

/**
 * Whether the current user is allowed to access the group settings UI
 * (venues, group info, member role management) — the full "Organizer"
 * tier only (editors and administrators), distinct from event management.
 */
function current_user_can_manage_group_settings(): bool {
	if ( ! is_user_logged_in() ) {
		return false;
	}

	/**
	 * Filters the capability check used by the front-end group settings UI.
	 *
	 * @param bool $allowed Whether the current user can manage group settings.
	 */
	return (bool) apply_filters(
		'wporg_groups_frontend_user_can_manage_group_settings',
		current_user_can( 'edit_others_posts' )
	);
}

/**
 * The `/group/{slug}/` segment identifying the current group site.
 *
 * Returns an empty string off the groups network (or on its `/group/`
 * root, which is the landing page rather than a group).
 */
function get_current_group_slug(): string {
	$site = get_site();

	if ( ! $site ) {
		return '';
	}

	$segments = explode( '/', trim( (string) $site->path, '/' ) );
	$slug     = (string) end( $segments );

	return 'group' === $slug ? '' : $slug;
}

/**
 * Whether the current user may step down from Organizer to Member.
 *
 * Only editors step down: the lead hands the group over first, and
 * administrators are ops accounts. `is_only_organizer()` guards the group's
 * last organizer.
 */
function current_user_can_step_down(): bool {
	if ( ! is_user_logged_in() || ! is_user_member_of_blog() ) {
		return false;
	}

	$user = wp_get_current_user();

	return in_array( 'editor', $user->roles, true ) && ! Lead_Organizer\is_protected( $user );
}

/**
 * Whether a user is the only organizer this group has.
 *
 * A group must keep at least one organizer, so this is the floor behind
 * every demotion: by another organizer or by stepping down.
 *
 * @param int $user_id User ID.
 */
function is_only_organizer( int $user_id ): bool {
	$user = get_userdata( $user_id );

	if ( ! $user || ! array_intersect( $user->roles, ORGANIZER_ROLES ) ) {
		return false;
	}

	$other_organizers = get_users(
		array(
			'blog_id'     => get_current_blog_id(),
			'role__in'    => ORGANIZER_ROLES,
			'exclude'     => array( $user_id ),
			'number'      => 1,
			'count_total' => false,
			'fields'      => 'ids',
		)
	);

	return empty( $other_organizers );
}
