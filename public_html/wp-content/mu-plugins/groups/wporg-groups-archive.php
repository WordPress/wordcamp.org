<?php
/**
 * Network administration for archiving and reactivating group sites.
 *
 * Uses WordPress multisite's native archived-site flag so group content,
 * RSVPs, and memberships remain intact.
 *
 * A group can also be unlisted (#2566): its site keeps working for anyone
 * with the link, but it is left out of the groups list and of the events feed,
 * so its events drop off events.wordpress.org's upcoming events and map, and
 * search engines are asked not to index it. That is for an internal test
 * group, and for hiding a group quickly while a problem is sorted out
 * without taking its site offline. Organizers cannot request archival
 * in v1; only users with the Groups tools capability (Program Supporters and
 * network admins, see `capabilities.php`) can use this screen.
 *
 * Only loaded on the Groups network, via
 * `load-other-mu-plugins.php::wcorg_include_network_only_plugins()`.
 *
 * @package WordCamp\Groups
 */

namespace WordCamp\Groups\Archive;

use WordCamp\Groups\Action_Log;
use WordCamp\Groups\Capabilities;
use WordCamp\Groups\Frontend\Sponsors;
use WP_Error;
use WP_Site;

defined( 'WPINC' ) || die();

const PAGE_SLUG      = 'wporg-groups';
const UPDATE_ACTION  = 'wporg_groups_update_archive_status';
const LISTING_ACTION = 'wporg_groups_update_listing';

/**
 * Site meta set on an unlisted group (#2566). Absent on every listed one.
 */
const UNLISTED_META = 'wporg_groups_unlisted';
const PER_PAGE      = 50;

// Priority 9, before Site_Provisioning's and Messaging's default-priority submenu
// registrations -- add_menu_page() must run first so it sets $admin_page_hooks[PAGE_SLUG]
// before add_submenu_page() reads it to build those pages' hookname. Otherwise WordPress
// registers their hooks under the wrong name and denies access to both screens.
add_action( 'network_admin_menu', __NAMESPACE__ . '\\register_page', 9 );
// Priority 20, after Site_Provisioning's and Messaging's default-priority tabs, so this
// link always lands last regardless of file load order.
add_action( 'network_admin_menu', __NAMESPACE__ . '\\register_sponsors_link', 20 );
add_action( 'network_admin_edit_' . UPDATE_ACTION, __NAMESPACE__ . '\\handle_update' );
add_action( 'network_admin_edit_' . LISTING_ACTION, __NAMESPACE__ . '\\handle_listing_update' );
add_filter( 'wp_robots', __NAMESPACE__ . '\\noindex_unlisted_group' );

/**
 * Get the group sites on the Groups network.
 *
 * Active-only is the safe default for directories and other public listings.
 * The Groups network placeholder site is never a group and is always omitted.
 *
 * @param bool $include_archived Whether archived groups should be returned.
 * @param int  $number           Maximum number of groups to return; 0 returns all.
 * @param int  $offset           Number of groups to skip.
 * @return WP_Site[]
 */
function get_group_sites( bool $include_archived = false, int $number = 0, int $offset = 0 ): array {
	$args = array(
		'network_id'   => GROUPS_NETWORK_ID,
		'number'       => max( 0, $number ),
		'offset'       => max( 0, $offset ),
		'site__not_in' => array( GROUPS_ROOT_BLOG_ID ),
		'deleted'      => 0,
		'spam'         => 0,
		'orderby'      => 'id',
		'order'        => 'ASC',
	);

	if ( ! $include_archived ) {
		$args['archived'] = 0;
	}

	return get_sites( $args );
}

/**
 * Whether a group is left out of the public listings (#2566).
 *
 * @param int $site_id Group site ID.
 */
function is_group_unlisted( int $site_id ): bool {
	return (bool) get_site_meta( $site_id, UNLISTED_META, true );
}

/**
 * IDs of the unlisted groups, for leaving them out of a list of groups.
 *
 * @return int[]
 */
function get_unlisted_group_site_ids(): array {
	$site_ids = get_sites(
		array(
			'network_id' => GROUPS_NETWORK_ID,
			'meta_key'   => UNLISTED_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Indexed blogmeta key, and set on a handful of sites at most.
			'number'     => 0,
			'fields'     => 'ids',
		)
	);

	return array_map( 'intval', $site_ids );
}

/**
 * Ask search engines not to index an unlisted group's pages.
 *
 * @param array $robots Robots directives.
 * @return array
 */
function noindex_unlisted_group( array $robots ): array {
	if ( is_group_unlisted( get_current_blog_id() ) ) {
		$robots['noindex'] = true;
	}

	return $robots;
}

/**
 * Count the group sites on the Groups network.
 *
 * @param bool $include_archived Whether archived groups should be counted.
 */
function get_group_site_count( bool $include_archived = false ): int {
	$args = array(
		'network_id'   => GROUPS_NETWORK_ID,
		'site__not_in' => array( GROUPS_ROOT_BLOG_ID ),
		'deleted'      => 0,
		'spam'         => 0,
		'count'        => true,
	);

	if ( ! $include_archived ) {
		$args['archived'] = 0;
	}

	return (int) get_sites( $args );
}

/**
 * Register the top-level "Groups" Network Admin menu.
 *
 * This screen is the landing page for the menu -- Site_Provisioning and
 * Messaging add their own screens as submenus of `PAGE_SLUG` so the three
 * Groups admin tools live in one place instead of being scattered across
 * `sites.php` and `settings.php`.
 */
function register_page(): void {
	add_menu_page(
		__( 'Groups', 'wordcamporg' ),
		__( 'Groups', 'wordcamporg' ),
		Capabilities\CAPABILITY,
		PAGE_SLUG,
		__NAMESPACE__ . '\\render_page',
		'dashicons-groups'
	);

	// Explicit, so this screen -- not a duplicate "Groups" label -- is the
	// first submenu tab under the top-level item.
	add_submenu_page(
		PAGE_SLUG,
		__( 'Groups', 'wordcamporg' ),
		__( 'Groups', 'wordcamporg' ),
		Capabilities\CAPABILITY,
		PAGE_SLUG,
		__NAMESPACE__ . '\\render_page'
	);
}

/**
 * Add a "Sponsors" tab that links out to the sponsor post type's edit screen.
 *
 * Sponsors are stored on the events network, not this one -- see the file
 * header of `wporg-groups-frontend/inc/sponsors.php` for why -- so this is a
 * plain link to that site's own `edit.php`, not a page registered here. No
 * callback is passed, so WordPress renders the raw URL as the menu item's
 * `href` instead of routing it through `admin.php?page=`.
 */
function register_sponsors_link(): void {
	$store_blog_id = Sponsors\get_store_blog_id();

	if ( ! $store_blog_id ) {
		return;
	}

	add_submenu_page(
		PAGE_SLUG,
		__( 'Sponsors', 'wordcamporg' ),
		__( 'Sponsors', 'wordcamporg' ),
		'manage_network',
		get_admin_url( $store_blog_id, 'edit.php?post_type=' . Sponsors\POST_TYPE )
	);
}

/**
 * Whether the current user may archive or reactivate groups.
 *
 * Extracted so the capability is named in one place and can be asserted
 * directly in tests, matching `Groups\Messaging\current_user_can_send_messages()`.
 *
 * @return bool
 */
function current_user_can_archive_groups(): bool {
	return Capabilities\current_user_can_manage_groups();
}

/**
 * Archive or reactivate a group using WordPress core's site status.
 *
 * Callers are responsible for the capability check; use
 * `current_user_can_archive_groups()`. Both entry points in this file do.
 *
 * @param int  $site_id  Site ID to update.
 * @param bool $archived Whether the group should be archived.
 * @return true|WP_Error
 */
function update_group_archive_status( int $site_id, bool $archived ) {
	if ( ! is_manageable_group( $site_id ) ) {
		return new WP_Error(
			'invalid_group_site',
			__( 'That site is not an archivable group.', 'wordcamporg' )
		);
	}

	$result = wp_update_site(
		$site_id,
		array( 'archived' => $archived ? 1 : 0 )
	);

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return true;
}

/**
 * Whether a site is a group this screen can archive, reactivate, unlist or list.
 *
 * @param int $site_id Site ID.
 */
function is_manageable_group( int $site_id ): bool {
	$site = get_site( $site_id );

	return $site &&
		GROUPS_NETWORK_ID === (int) $site->network_id &&
		GROUPS_ROOT_BLOG_ID !== (int) $site->blog_id &&
		! $site->deleted &&
		! $site->spam;
}

/**
 * Unlist a group, or list it again (#2566).
 *
 * Callers are responsible for the capability check; use
 * `current_user_can_archive_groups()`.
 *
 * The groups list and the events feed are cached for up to 15 minutes, and
 * WordPress.org reads the feed hourly, so the change reaches
 * events.wordpress.org within about an hour.
 *
 * @param int  $site_id  Site ID to update.
 * @param bool $unlisted Whether the group should be unlisted.
 * @return true|WP_Error
 */
function update_group_listing( int $site_id, bool $unlisted ) {
	if ( ! is_manageable_group( $site_id ) ) {
		return new WP_Error(
			'invalid_group_site',
			__( 'That site is not a group.', 'wordcamporg' )
		);
	}

	if ( $unlisted ) {
		update_site_meta( $site_id, UNLISTED_META, 1 );
	} else {
		delete_site_meta( $site_id, UNLISTED_META );
	}

	return true;
}

/**
 * Process an unlist or list request from Network Admin.
 */
function handle_listing_update(): void {
	if ( ! current_user_can_archive_groups() ) {
		wp_die(
			esc_html__( 'Sorry, you are not allowed to manage groups.', 'wordcamporg' ),
			'',
			array( 'response' => 403 )
		);
	}

	$site_id  = isset( $_POST['site_id'] ) ? absint( wp_unslash( $_POST['site_id'] ) ) : 0;
	$unlisted = isset( $_POST['unlisted'] ) && '1' === wp_unslash( $_POST['unlisted'] );

	check_admin_referer( LISTING_ACTION . '_' . $site_id );

	$result = update_group_listing( $site_id, $unlisted );

	if ( is_wp_error( $result ) ) {
		wp_die(
			esc_html( $result->get_error_message() ),
			esc_html__( 'Could not update group', 'wordcamporg' ),
			array( 'response' => 400 )
		);
	}

	Action_Log\record( $unlisted ? 'group_unlisted' : 'group_listed', $site_id );

	wp_safe_redirect(
		add_query_arg(
			array(
				'page'    => PAGE_SLUG,
				'updated' => $unlisted ? 'unlisted' : 'listed',
			),
			network_admin_url( 'admin.php' )
		)
	);
	exit;
}

/**
 * Process an archive/reactivate request from Network Admin.
 */
function handle_update(): void {
	if ( ! current_user_can_archive_groups() ) {
		wp_die(
			esc_html__( 'Sorry, you are not allowed to manage groups.', 'wordcamporg' ),
			'',
			array( 'response' => 403 )
		);
	}

	$site_id  = isset( $_POST['site_id'] ) ? absint( wp_unslash( $_POST['site_id'] ) ) : 0;
	$archived = isset( $_POST['archived'] ) && '1' === wp_unslash( $_POST['archived'] );

	check_admin_referer( UPDATE_ACTION . '_' . $site_id );

	$result = update_group_archive_status( $site_id, $archived );

	if ( is_wp_error( $result ) ) {
		wp_die(
			esc_html( $result->get_error_message() ),
			esc_html__( 'Could not update group', 'wordcamporg' ),
			array( 'response' => 400 )
		);
	}

	Action_Log\record( $archived ? 'group_archived' : 'group_reactivated', $site_id );

	$redirect_url = add_query_arg(
		array(
			'page'    => PAGE_SLUG,
			'updated' => $archived ? 'archived' : 'reactivated',
		),
		network_admin_url( 'admin.php' )
	);

	wp_safe_redirect( $redirect_url );
	exit;
}

/**
 * Render the Groups management screen.
 */
function render_page(): void {
	if ( ! current_user_can_archive_groups() ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to manage groups.', 'wordcamporg' ) );
	}

	$total_groups = get_group_site_count( true );
	$total_pages  = max( 1, (int) ceil( $total_groups / PER_PAGE ) );
	$current_page = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
	$current_page = min( $current_page, $total_pages );
	$groups       = get_group_sites( true, PER_PAGE, ( $current_page - 1 ) * PER_PAGE );
	$updated      = isset( $_GET['updated'] ) ? sanitize_key( wp_unslash( $_GET['updated'] ) ) : '';
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Groups', 'wordcamporg' ); ?></h1>

		<?php
		$notices = array(
			'archived'    => __( 'Group archived.', 'wordcamporg' ),
			'reactivated' => __( 'Group reactivated.', 'wordcamporg' ),
			'unlisted'    => __( 'Group unlisted. It leaves the groups list within 15 minutes, and its events leave events.wordpress.org within about an hour.', 'wordcamporg' ),
			'listed'      => __( 'Group listed again. It returns to the groups list within 15 minutes, and its events to events.wordpress.org within about an hour.', 'wordcamporg' ),
		);
		?>
		<?php if ( isset( $notices[ $updated ] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notices[ $updated ] ); ?></p></div>
		<?php endif; ?>

		<p>
			<?php esc_html_e( 'Archive a group without deleting its events, RSVPs, or member records. Archived group sites are unavailable on the front end until reactivated.', 'wordcamporg' ); ?>
		</p>
		<p>
			<?php esc_html_e( 'Unlist a group to keep it off the groups list and keep its events off events.wordpress.org, while its site keeps working for anyone with the link. Use it for test groups, or to hide a group quickly while a problem is sorted out.', 'wordcamporg' ); ?>
		</p>
		<p>
			<?php esc_html_e( 'Only Program Supporters and network admins can perform this action. Already scheduled jobs are left unchanged.', 'wordcamporg' ); ?>
		</p>

		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Group', 'wordcamporg' ); ?></th>
					<th scope="col"><?php esc_html_e( 'URL', 'wordcamporg' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'wordcamporg' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Action', 'wordcamporg' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $groups ) ) : ?>
					<tr><td colspan="4"><?php esc_html_e( 'No groups found.', 'wordcamporg' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $groups as $group ) : ?>
						<?php
						$group_id     = (int) $group->blog_id;
						$is_archived  = (bool) $group->archived;
						$is_unlisted  = is_group_unlisted( $group_id );
						$group_name   = get_blog_option( $group_id, 'blogname' );
						$group_url    = get_home_url( $group_id, '/' );
						$confirmation = $is_archived
							? ''
							: __( 'Archive this group? The site will be unavailable until it is reactivated.', 'wordcamporg' );
						?>
						<tr>
							<td><strong><?php echo esc_html( $group_name ?: $group->domain . $group->path ); ?></strong></td>
							<td><a href="<?php echo esc_url( $group_url ); ?>"><?php echo esc_html( $group_url ); ?></a></td>
							<td>
								<?php echo esc_html( $is_archived ? __( 'Archived', 'wordcamporg' ) : __( 'Active', 'wordcamporg' ) ); ?>
								<?php if ( $is_unlisted ) : ?>
									<br><?php esc_html_e( 'Unlisted', 'wordcamporg' ); ?>
								<?php endif; ?>
							</td>
							<td>
								<form method="post" action="<?php echo esc_url( network_admin_url( 'edit.php?action=' . UPDATE_ACTION ) ); ?>">
									<input type="hidden" name="site_id" value="<?php echo esc_attr( $group_id ); ?>">
									<input type="hidden" name="archived" value="<?php echo esc_attr( $is_archived ? '0' : '1' ); ?>">
									<?php wp_nonce_field( UPDATE_ACTION . '_' . $group_id ); ?>
									<button
										type="submit"
										class="button <?php echo esc_attr( $is_archived ? 'button-secondary' : 'button-link-delete' ); ?>"
										<?php if ( $confirmation ) : ?>
											onclick="return window.confirm( '<?php echo esc_js( $confirmation ); ?>' );"
										<?php endif; ?>
									>
										<?php echo esc_html( $is_archived ? __( 'Reactivate', 'wordcamporg' ) : __( 'Archive', 'wordcamporg' ) ); ?>
									</button>
								</form>
								<form method="post" action="<?php echo esc_url( network_admin_url( 'edit.php?action=' . LISTING_ACTION ) ); ?>">
									<input type="hidden" name="site_id" value="<?php echo esc_attr( $group_id ); ?>">
									<input type="hidden" name="unlisted" value="<?php echo esc_attr( $is_unlisted ? '0' : '1' ); ?>">
									<?php wp_nonce_field( LISTING_ACTION . '_' . $group_id ); ?>
									<button type="submit" class="button button-secondary">
										<?php echo esc_html( $is_unlisted ? __( 'List again', 'wordcamporg' ) : __( 'Unlist', 'wordcamporg' ) ); ?>
									</button>
								</form>
								<?php if ( ! $is_archived && function_exists( 'WordCamp\\Groups\\Meetup_Import\\screen_url' ) && current_user_can( 'manage_sites' ) ) : ?>
									<a class="button button-secondary" href="<?php echo esc_url( \WordCamp\Groups\Meetup_Import\screen_url( $group_id ) ); ?>">
										<?php esc_html_e( 'Import from Meetup', 'wordcamporg' ); ?>
									</a>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>

		<?php if ( $total_pages > 1 ) : ?>
			<div class="tablenav bottom">
				<div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'      => network_admin_url( 'admin.php?page=' . PAGE_SLUG . '&paged=%#%' ),
								'current'   => $current_page,
								'total'     => $total_pages,
								'prev_text' => __( '&laquo; Previous', 'wordcamporg' ),
								'next_text' => __( 'Next &raquo;', 'wordcamporg' ),
							)
						)
					);
					?>
				</div>
			</div>
		<?php endif; ?>
	</div>
	<?php
}
