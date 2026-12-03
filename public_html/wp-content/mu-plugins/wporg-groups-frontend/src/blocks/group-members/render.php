<?php
/**
 * Server-side rendering for the wporg/group-members block.
 *
 * @package WordCamp\Groups\Frontend
 */

use WordCamp\Groups\Frontend\Members\Members_Controller;
use function WordCamp\Groups\Frontend\Capabilities\current_user_can_manage_group_settings;
use function WordCamp\Groups\Frontend\Capabilities\current_user_can_switch_own_role;
use function WordCamp\Groups\Frontend\Member_Joined\describe_join;

/*
 * People join a group to hear about its events, not to be listed publicly,
 * so logged-out visitors get a login prompt instead of the list. The REST
 * routes draw the same line in `Members_Controller::read_permissions_check()`.
 */
if ( ! is_user_logged_in() ) :
	?>
	<div <?php echo get_block_wrapper_attributes( array( 'class' => 'wporg-group-members' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
		<h1 class="wporg-section-heading wporg-group-members__heading">
			<?php esc_html_e( 'Members', 'wordcamporg' ); ?>
		</h1>
		<p class="wporg-group-members__login">
			<?php
			printf(
				wp_kses(
					/* translators: %s: login URL */
					__( '<a href="%s">Log in</a> to see who is in this group.', 'wordcamporg' ),
					array( 'a' => array( 'href' => array() ) )
				),
				esc_url( wp_login_url( get_permalink() ?: home_url() ) )
			);
			?>
		</p>
	</div>
	<?php
	return;
endif;

$role_labels = Members_Controller::ROLE_LABELS;

/*
 * Organizers first, then everyone else, one REST-sized page at a time. A query
 * arg rather than /members/2/, which WordPress redirects back to the page.
 */
$page_size    = Members_Controller::MAX_PER_PAGE;
$current_page = max( 1, absint( $_GET['members-page'] ?? 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.

list( $users, $total_count ) = Members_Controller::query_members( $page_size, $current_page );

$pagination = paginate_links(
	array(
		'base'      => add_query_arg( 'members-page', '%#%' ),
		'format'    => '',
		'current'   => $current_page,
		'total'     => ceil( $total_count / $page_size ),
		'prev_text' => __( 'Previous', 'wordcamporg' ),
		'next_text' => __( 'Next', 'wordcamporg' ),
	)
);

// Prime the usermeta cache for all of them in one query instead of one
// `get_the_author_meta( 'description', ... )` call per user below.
update_meta_cache( 'user', wp_list_pluck( $users, 'ID' ) );

/*
 * Self-serve role switching is a beta-testing affordance, limited to the
 * groups in `Capabilities\SELF_SERVE_ROLE_GROUPS` — see that constant for
 * why it isn't offered on real community groups.
 */
$renders_role_switcher = current_user_can_switch_own_role();
$current_user_role     = '';

if ( $renders_role_switcher ) {
	$switcher_user     = wp_get_current_user();
	$current_user_role = reset( $switcher_user->roles ) ?: 'subscriber';

	// A role outside the three switchable tiers (a stray `contributor`, say)
	// has no button to mark as current; the switcher still lets them move
	// into one of the three.
	$switcher_roles = array(
		'subscriber' => array(
			'label'       => __( 'Member', 'wordcamporg' ),
			'description' => __( 'Join and leave, RSVP, set email preferences.', 'wordcamporg' ),
		),
		'author'     => array(
			'label'       => __( 'Event Organizer', 'wordcamporg' ),
			'description' => __( 'Everything a Member can do, plus create and manage your own events and venues.', 'wordcamporg' ),
		),
		'editor'     => array(
			'label'       => __( 'Organizer', 'wordcamporg' ),
			'description' => __( "Everything an Event Organizer can do, plus manage everyone's events, member roles, group info and design.", 'wordcamporg' ),
		),
	);

	$switcher_context = array(
		'currentRole' => $current_user_role,
		'saving'      => false,
		'message'     => '',
		'isError'     => false,
		'roleApi'     => rest_url( 'wporg-groups/v1/members/me/role' ),
		'restNonce'   => wp_create_nonce( 'wp_rest' ),
		'errorLabel'  => __( 'Your role could not be changed. Please try again.', 'wordcamporg' ),
	);
}

// When and how each member joined is for the group's organizers, like the
// rest of member management; members only see who's in the group.
$shows_joined = current_user_can_manage_group_settings();

$wrapper_attributes = get_block_wrapper_attributes(
	array( 'class' => 'wporg-group-members' )
);
?>
<div <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
	<h1 class="wporg-section-heading wporg-group-members__heading">
		<?php
		echo esc_html(
			sprintf(
				_n( '%s Member', '%s Members', $total_count, 'wordcamporg' ),
				number_format_i18n( $total_count )
			)
		);
		?>
	</h1>

	<?php if ( $renders_role_switcher ) : ?>
		<div
			class="wporg-group-members__role-switcher"
			data-wp-interactive="wporg/group-members"
			data-wp-context="<?php echo esc_attr( wp_json_encode( $switcher_context ) ); ?>"
		>
			<h2 class="wporg-group-members__role-switcher-heading" id="wporg-role-switcher-heading">
				<?php esc_html_e( 'Your role in this group', 'wordcamporg' ); ?>
			</h2>
			<p class="wporg-group-members__role-switcher-help">
				<?php esc_html_e( 'This is a testing group, so you can switch your own role to try out the organizer tools. Pick a role below, then switch back whenever you like.', 'wordcamporg' ); ?>
			</p>

			<div class="wporg-group-members__role-options" role="group" aria-labelledby="wporg-role-switcher-heading">
				<?php foreach ( $switcher_roles as $role_slug => $switcher_role ) :
					$is_current = $role_slug === $current_user_role;
					?>
					<button
						type="button"
						class="wporg-group-members__role-option<?php echo $is_current ? ' is-current' : ''; ?>"
						data-role="<?php echo esc_attr( $role_slug ); ?>"
						aria-pressed="<?php echo $is_current ? 'true' : 'false'; ?>"
						data-wp-on--click="actions.switchRole"
						data-wp-bind--disabled="context.saving"
						data-wp-bind--aria-busy="context.saving"
					>
						<span class="wporg-group-members__role-option-label">
							<?php echo esc_html( $switcher_role['label'] ); ?>
						</span>
						<span class="wporg-group-members__role-option-description">
							<?php echo esc_html( $switcher_role['description'] ); ?>
						</span>
					</button>
				<?php endforeach; ?>
			</div>

			<p
				class="wporg-group-members__role-switcher-status"
				role="status"
				aria-live="polite"
				data-wp-text="context.message"
				data-wp-class--is-error="context.isError"
			></p>
		</div>
	<?php endif; ?>

	<div class="wporg-group-members__grid">
		<?php foreach ( $users as $user ) :
			$user_role  = reset( $user->roles ) ?: 'subscriber';
			$role_label = $role_labels[ $user_role ] ?? __( 'Member', 'wordcamporg' );
			$bio        = wp_trim_words( get_the_author_meta( 'description', $user->ID ), 20, "\u{2026}" );
			$profile    = sprintf( 'https://profiles.wordpress.org/%s/', $user->user_nicename );
			$joined     = $shows_joined ? describe_join( $user->ID ) : '';
			?>
			<a class="wporg-group-members__card" href="<?php echo esc_url( $profile ); ?>" target="_blank" rel="noopener">
				<img
					class="wporg-group-members__avatar"
					src="<?php echo esc_url( get_avatar_url( $user->ID, array( 'size' => 128 ) ) ); ?>"
					alt=""
					width="64"
					height="64"
					loading="lazy"
				/>
				<div class="wporg-group-members__info">
					<span class="wporg-group-members__name"><?php echo esc_html( Members_Controller::member_name( $user ) ); ?></span>
					<span class="wporg-group-members__role wporg-group-members__role--<?php echo esc_attr( $user_role ); ?>">
						<?php echo esc_html( $role_label ); ?>
					</span>
					<?php if ( $joined ) : ?>
						<span class="wporg-group-members__joined"><?php echo esc_html( $joined ); ?></span>
					<?php endif; ?>
					<?php if ( $bio ) : ?>
						<span class="wporg-group-members__bio"><?php echo esc_html( $bio ); ?></span>
					<?php endif; ?>
				</div>
			</a>
		<?php endforeach; ?>
	</div>

	<?php if ( $pagination ) : ?>
		<nav class="wporg-group-members__pagination" aria-label="<?php esc_attr_e( 'Members pages', 'wordcamporg' ); ?>">
			<?php echo $pagination; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paginate_links() escapes its output. ?>
		</nav>
	<?php endif; ?>
</div>
