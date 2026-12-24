<?php

namespace WordCamp\Groups\Tests;

use WordCamp\Groups\Frontend\Members\Members_Controller;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * @group groups
 */
class Test_Groups_Blocks extends Groups_TestCase {

	const EXPECTED_BLOCKS = array(
		'wporg/event-attendees',
		'wporg/event-flyer-link',
		'wporg/event-flyer-qr',
		'wporg/event-hosts',
		'wporg/event-language',
		'wporg/event-manage',
		'wporg/event-resources',
		'wporg/event-rsvp',
		'wporg/event-short-link',
		'wporg/event-speakers',
		'wporg/event-topics',
		'wporg/group-contact',
		'wporg/group-members',
		'wporg/group-membership',
		'wporg/group-location',
		'wporg/group-settings',
		'wporg/group-news',
		'wporg/groups-directory',
		'wporg/my-events',
		'wporg/page-content',
		'wporg/sponsors',
	);

	/**
	 * Block stylesheets are versioned by file, not by `block.json`, so a
	 * deploy that changes the CSS also changes its URL (#2153).
	 */
	public function test_block_styles_are_versioned_by_file() {
		$build_dir = dirname( __DIR__ ) . '/build/blocks';
		$checked   = 0;

		foreach ( self::EXPECTED_BLOCKS as $name ) {
			$block_type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
			$handles    = array_merge( (array) $block_type->style_handles, (array) $block_type->view_style_handles );

			foreach ( $handles as $handle ) {
				$style = wp_styles()->query( $handle, 'registered' );
				$file  = $build_dir . '/' . substr( $name, strlen( 'wporg/' ) ) . '/' . wp_basename( wp_parse_url( $style->src, PHP_URL_PATH ) );

				$this->assertFileExists( $file );
				$this->assertSame( (string) filemtime( $file ), $style->ver, "$handle is not versioned by its file." );
				++$checked;
			}
		}

		$this->assertGreaterThan( 0, $checked );
	}

	/**
	 * The `render_block_gatherpress/rsvp-count` filter should suppress the
	 * block entirely when the resolved RSVP count is 0, so a "0 RSVPs" line
	 * never shows on a public page. Mirrors the `wp eval` check from #1793's
	 * manual test plan.
	 */
	public function test_rsvp_count_block_hidden_when_zero() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
			)
		);

		global $post;
		$post = get_post( $event_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$output = trim( (string) do_blocks( '<!-- wp:gatherpress/rsvp-count /-->' ) );

		wp_reset_postdata();

		$this->assertSame( '', $output );
	}

	/**
	 * The attendee summary is a native button and its avatar stack is
	 * decorative, so attendee names do not pollute the control's name.
	 *
	 * Its name starts with the count it shows, so a voice-control user can
	 * say what they see (WCAG 2.5.3, Label in Name). An `aria-label` would
	 * replace that text, so what the button does follows it as hidden text.
	 */
	public function test_event_rsvp_summary_uses_accessible_markup() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'Accessible RSVP Event',
			)
		);
		$user_id  = self::factory()->user->create(
			array(
				'display_name' => 'Avatar Name Must Stay Decorative',
			)
		);

		$rsvp     = new \GatherPress\Core\Rsvp\Rsvp( $event_id );
		$response = $rsvp->save( $user_id, 'attending' );

		$this->assertSame( 'attending', $response['status'] );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		$this->assertMatchesRegularExpression( '/<button\s+type="button"\s+class="wporg-event-rsvp__summary"/', $output );
		$this->assertStringNotContainsString( 'role="button"', $output );
		$this->assertStringNotContainsString( 'actions.handleSummaryKeydown', $output );
		$this->assertSame( 2, substr_count( $output, 'alt=""' ) );
		$this->assertStringNotContainsString( 'alt="Avatar Name Must Stay Decorative"', $output );

		$this->assertSame( 1, preg_match( '/<button[^>]*wporg-event-rsvp__summary.*?<\/button>/s', $output, $summary ) );
		$this->assertStringNotContainsString( 'aria-label', strtok( $summary[0], '>' ), 'An aria-label would hide the visible count from the button\'s name.' );
		$this->assertSame(
			\WordCamp\Groups\Frontend\RSVP_Labels\get_count_label( 1, false ) . ' View attendees',
			trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $summary[0] ) ) ),
			'The button\'s name should be its visible count, then what it does.'
		);
	}

	/**
	 * The speaker list should stay behind an event's password gate.
	 */
	public function test_event_speakers_hides_speakers_behind_the_password_gate() {
		$speaker_id = self::factory()->user->create(
			array(
				'display_name' => 'Speaker Behind The Gate',
				'description'  => 'Bio that should not leak.',
			)
		);
		$event_id   = self::factory()->post->create(
			array(
				'post_type'     => 'gatherpress_event',
				'post_status'   => 'publish',
				'post_title'    => 'Locked Speaker Event',
				'post_password' => 'secret-pass',
			)
		);

		update_post_meta( $event_id, '_event_speakers', array( $speaker_id ) );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$locked = do_blocks( '<!-- wp:wporg/event-speakers /-->' );

		$this->assertStringNotContainsString( 'Speaker Behind The Gate', $locked );
		$this->assertStringNotContainsString( 'Bio that should not leak.', $locked );

		// `preview` is a plain query var with no capability check behind it
		// (`WP_Query::parse_query()` sets `is_preview` for any non-empty
		// value), so it must not reopen the gate for an anonymous visitor.
		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event&preview=1" ) );
		$previewed = do_blocks( '<!-- wp:wporg/event-speakers /-->' );

		$this->assertTrue( is_preview(), 'Expected the preview query var to set is_preview() without any capability check.' );
		$this->assertStringNotContainsString( 'Speaker Behind The Gate', $previewed );
		$this->assertStringNotContainsString( 'Bio that should not leak.', $previewed );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );

		require_once ABSPATH . WPINC . '/class-phpass.php';
		$hasher                                 = new \PasswordHash( 8, true );
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = $hasher->HashPassword( 'secret-pass' );

		$unlocked = do_blocks( '<!-- wp:wporg/event-speakers /-->' );

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertStringContainsString( 'Speaker Behind The Gate', $unlocked );
	}

	/**
	 * The attendee roster should stay behind an event's password gate.
	 */
	public function test_event_rsvp_hides_attendees_behind_the_password_gate() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'     => 'gatherpress_event',
				'post_status'   => 'publish',
				'post_title'    => 'Locked RSVP Event',
				'post_password' => 'secret-pass',
			)
		);
		$user_id  = self::factory()->user->create(
			array(
				'display_name' => 'Attendee Behind The Gate',
			)
		);

		( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $user_id, 'attending' );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$locked = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		$this->assertStringNotContainsString( 'Attendee Behind The Gate', $locked );
		$this->assertStringNotContainsString( 'wporg-event-rsvp__attendee-list', $locked );

		// Same for the roster: `preview` is visitor-settable, so the gate has
		// to hold with it set.
		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event&preview=1" ) );
		$previewed = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		$this->assertTrue( is_preview(), 'Expected the preview query var to set is_preview() without any capability check.' );
		$this->assertStringNotContainsString( 'Attendee Behind The Gate', $previewed );
		$this->assertStringNotContainsString( 'wporg-event-rsvp__attendee-list', $previewed );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );

		// The same viewer sees the roster once the password has been entered.
		require_once ABSPATH . WPINC . '/class-phpass.php';
		$hasher                                 = new \PasswordHash( 8, true );
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = $hasher->HashPassword( 'secret-pass' );

		$unlocked = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertStringContainsString( 'Attendee Behind The Gate', $unlocked );
	}

	/**
	 * The RSVP action should precede the attendee summary in the rendered block.
	 */
	public function test_event_rsvp_action_precedes_attendee_summary() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'RSVP Action Order Event',
			)
		);

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		$action_position  = strpos( $output, 'class="wp-block-button__link wp-element-button' );
		$summary_position = strpos( $output, 'class="wporg-event-rsvp__summary' );

		$this->assertNotFalse( $action_position );
		$this->assertNotFalse( $summary_position );
		$this->assertLessThan( $summary_position, $action_position );
	}

	/** A canceled event offers no RSVP, only a disabled "Canceled" button. */
	public function test_event_rsvp_closes_on_a_canceled_event() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );

		$this->assertStringContainsString( 'wporg-event-rsvp__button', do_blocks( '<!-- wp:wporg/event-rsvp /-->' ) );

		( new \GatherPress\Core\Event\Status( $event_id ) )->set( \GatherPress\Core\Event\Status::STATUS_CANCELED );
		$output = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		$this->assertStringNotContainsString( 'wporg-event-rsvp__button', $output );
		$this->assertStringNotContainsString( 'wporg-event-rsvp__modal-action', $output );
		$this->assertMatchesRegularExpression( '/<button[^>]*disabled>\s*Canceled\s*<\/button>/', $output );
	}

	/**
	 * RSVP success and failure messages need an always-present live region;
	 * the modal itself is hidden for the main RSVP-button flow.
	 */
	public function test_event_rsvp_renders_live_status_region_outside_modal() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
			)
		);

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		$status_position = strpos( $output, 'class="screen-reader-text wporg-event-rsvp__notice"' );
		$modal_position  = strpos( $output, 'class="wporg-event-rsvp__modal"' );

		$this->assertNotFalse( $status_position );
		$this->assertNotFalse( $modal_position );
		$this->assertLessThan( $modal_position, $status_position );
		$this->assertStringContainsString( 'role="status"', $output );
		$this->assertStringContainsString( 'aria-live="polite"', $output );
		$this->assertStringContainsString( 'aria-atomic="true"', $output );
		$this->assertStringContainsString( 'data-wp-text="context.rsvpNotice"', $output );
	}

	/**
	 * Attending reads as a status with a Cancel button beside it, not as a button (#2058).
	 */
	public function test_event_rsvp_shows_attending_as_a_status_with_cancel() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'Cancellable RSVP Event',
			)
		);
		$user_id  = self::factory()->user->create();

		wp_set_current_user( $user_id );

		$response = ( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $user_id, 'attending' );

		$this->assertSame( 'attending', $response['status'] );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		$this->assertStringContainsString( 'class="wp-block-button is-hidden"', $output, 'The RSVP button still shows for somebody who is attending.' );
		$this->assertStringContainsString( 'class="wporg-event-rsvp__status"', $output );
		$this->assertMatchesRegularExpression( '/data-wp-text="state.statusTitle">You&#039;re attending</', $output );

		$cancel_position = strpos( $output, 'data-wp-on--click="actions.requestCancel"' );
		$modal_position  = strpos( $output, 'class="wporg-event-rsvp__modal"' );

		$this->assertNotFalse( $cancel_position, 'No cancel control on the page for somebody who is attending.' );
		$this->assertLessThan( $modal_position, $cancel_position, 'The cancel control is inside the modal, out of reach.' );
		$this->assertStringContainsString( 'class="wporg-event-rsvp__modal-rsvp-btn wp-element-button is-hidden"', $output, 'The modal offers a second way to cancel.' );
	}

	/**
	 * The status panel ships hidden for a non-attendee: RSVPing doesn't reload, and `state.hasResponse` can only reveal what's in the DOM.
	 */
	public function test_event_rsvp_status_ships_hidden_for_a_non_attendee() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'Uncancelled RSVP Event',
			)
		);

		wp_set_current_user( self::factory()->user->create() );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		$this->assertStringContainsString( 'class="wporg-event-rsvp__status is-hidden"', $output );
		$this->assertStringContainsString( 'class="wp-block-button"', $output );
	}

	/**
	 * A logged-out visitor has no RSVP to show, so the status panel isn't rendered at all.
	 */
	public function test_event_rsvp_status_is_absent_for_a_logged_out_visitor() {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'Logged Out RSVP Event',
			)
		);

		wp_set_current_user( 0 );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		$this->assertStringNotContainsString( 'wporg-event-rsvp__status', $output );
	}

	/**
	 * Unspecified locations leave no empty header markup.
	 */
	public function test_group_location_block_is_hidden_when_unspecified() {
		delete_site_meta( get_current_blog_id(), 'wporg_group_location_type' );
		delete_site_meta( get_current_blog_id(), 'wporg_group_location_city' );
		delete_site_meta( get_current_blog_id(), 'wporg_group_location_country' );

		$this->assertSame( '', trim( do_blocks( '<!-- wp:wporg/group-location /-->' ) ) );
	}

	/**
	 * Physical locations render their city and localized country.
	 */
	public function test_group_location_block_renders_physical_location() {
		update_site_meta( get_current_blog_id(), 'wporg_group_location_type', 'physical' );
		update_site_meta( get_current_blog_id(), 'wporg_group_location_city', 'İstanbul' );
		update_site_meta( get_current_blog_id(), 'wporg_group_location_country', 'TR' );

		$output = do_blocks( '<!-- wp:wporg/group-location /-->' );

		$this->assertStringContainsString( 'İstanbul', $output );
		$this->assertStringContainsString( wcorg_get_country_name_from_code( 'TR' ), $output );
		$this->assertStringContainsString( '<svg', $output );
		$this->assertStringContainsString( 'aria-hidden="true"', $output );
	}

	/**
	 * A country code that no longer resolves is dropped from the label.
	 */
	public function test_group_location_block_omits_unrecognized_country() {
		update_site_meta( get_current_blog_id(), 'wporg_group_location_type', 'physical' );
		update_site_meta( get_current_blog_id(), 'wporg_group_location_city', 'İstanbul' );
		update_site_meta( get_current_blog_id(), 'wporg_group_location_country', 'ZZ' );

		$output = do_blocks( '<!-- wp:wporg/group-location /-->' );

		$this->assertStringContainsString( 'İstanbul', $output );
		$this->assertStringNotContainsString( 'İstanbul,', $output );
		$this->assertStringNotContainsString( 'ZZ', $output );
	}

	/**
	 * The online label depends only on the group location type.
	 */
	public function test_group_location_block_renders_online_location() {
		update_site_meta( get_current_blog_id(), 'wporg_group_location_type', 'online' );
		delete_site_meta( get_current_blog_id(), 'wporg_group_location_city' );
		delete_site_meta( get_current_blog_id(), 'wporg_group_location_country' );

		$output = do_blocks( '<!-- wp:wporg/group-location /-->' );

		$this->assertStringContainsString( 'Online', $output );
	}

	/**
	 * A city with a country code that no longer resolves to a name (e.g.
	 * CLDR data changed since it was saved) still renders — with just the
	 * city — rather than disappearing or printing a dangling "City, ".
	 */
	public function test_group_location_block_renders_city_when_country_code_is_stale() {
		update_site_meta( get_current_blog_id(), 'wporg_group_location_type', 'physical' );
		update_site_meta( get_current_blog_id(), 'wporg_group_location_city', 'Warsaw' );
		update_site_meta( get_current_blog_id(), 'wporg_group_location_country', 'ZZ' );

		$output = do_blocks( '<!-- wp:wporg/group-location /-->' );

		$this->assertStringContainsString( 'Warsaw', $output );
		$this->assertStringNotContainsString( 'Warsaw,', $output );
	}

	/**
	 * Logged-out visitors get a login prompt on the Members page, not the
	 * list: people join a group to hear about its events, not to be listed
	 * publicly (#2304).
	 */
	public function test_group_members_block_hides_members_from_logged_out_visitors() {
		self::factory()->user->create(
			array(
				'role'         => 'subscriber',
				'display_name' => 'Hidden Member Name',
			)
		);
		wp_set_current_user( 0 );

		$output = do_blocks( '<!-- wp:wporg/group-members /-->' );

		$this->assertStringContainsString( '<h1 class="wporg-section-heading wporg-group-members__heading">', $output );
		$this->assertStringContainsString( 'wporg-group-members__login', $output );
		$this->assertStringContainsString( wp_login_url(), html_entity_decode( $output ) );
		$this->assertStringNotContainsString( 'Hidden Member Name', $output );
		$this->assertStringNotContainsString( 'wporg-group-members__card', $output );
	}

	/**
	 * Any logged-in visitor sees the list, member of this group or not.
	 */
	public function test_group_members_block_lists_members_for_logged_in_visitors() {
		self::factory()->user->create(
			array(
				'role'         => 'subscriber',
				'display_name' => 'Listed Member Name',
			)
		);
		$outsider_id = self::factory()->user->create();
		remove_user_from_blog( $outsider_id, get_current_blog_id() );
		wp_set_current_user( $outsider_id );

		$output = do_blocks( '<!-- wp:wporg/group-members /-->' );

		$this->assertStringContainsString( '<h1 class="wporg-section-heading wporg-group-members__heading">', $output );
		$this->assertStringContainsString( 'Listed Member Name', $output );
		$this->assertStringNotContainsString( 'wporg-group-members__login', $output );
	}

	/**
	 * Groups bigger than one page link to the rest, and the heading counts everyone (#2488).
	 */
	public function test_group_members_block_pages_large_groups() {
		$existing = count( get_users( array( 'blog_id' => get_current_blog_id() ) ) );
		self::factory()->user->create_many( Members_Controller::PAGE_SIZE - $existing );
		self::factory()->user->create(
			array(
				'role'         => 'subscriber',
				'display_name' => 'Zz Last Member',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$total = Members_Controller::PAGE_SIZE + 2;

		$first_page = do_blocks( '<!-- wp:wporg/group-members /-->' );

		$this->assertStringContainsString( "$total Members", $first_page );
		$this->assertStringContainsString( 'members-page=2', $first_page );
		$this->assertStringNotContainsString( 'Zz Last Member', $first_page );

		$_GET['members-page'] = '2';
		$second_page          = do_blocks( '<!-- wp:wporg/group-members /-->' );
		unset( $_GET['members-page'] );

		$this->assertStringContainsString( "$total Members", $second_page );
		$this->assertStringContainsString( 'Zz Last Member', $second_page );
		$this->assertSame( 2, substr_count( $second_page, 'wporg-group-members__card' ) );
	}

	/**
	 * The role panel heading sits under the page's h1, so it's an h2.
	 */
	public function test_group_members_block_role_switcher_heading_follows_h1() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		$output = do_blocks( '<!-- wp:wporg/group-members /-->' );

		$this->assertStringContainsString( '<h2 class="wporg-group-members__role-switcher-heading"', $output );
	}

	/**
	 * The default combined variant preserves the original unheaded output.
	 */
	public function test_group_membership_block_defaults_to_combined_variant() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		$output = do_blocks( '<!-- wp:wporg/group-membership /-->' );

		$this->assertStringContainsString( 'wporg-group-membership__badge', $output );
		$this->assertStringContainsString( 'wporg-group-membership__count', $output );
		$this->assertStringContainsString( 'wporg-group-membership__leave', $output );
		$this->assertStringContainsString( 'class="wporg-group-membership__preference"', $output );
		$this->assertStringNotContainsString( 'wporg-group-membership__heading', $output );
		$this->assertStringNotContainsString( 'wporg-group-membership__preference-heading', $output );
	}

	/**
	 * Membership placements include their heading, and omit both the
	 * preference and the member count — the count belongs to the hero's
	 * standalone `count` variant.
	 */
	public function test_group_membership_block_renders_membership_variant() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		$output = do_blocks(
			'<!-- wp:wporg/group-membership {"variant":"membership"} /-->'
		);

		$this->assertStringContainsString( '<h2 class="wporg-group-membership__heading">', $output );
		$this->assertStringContainsString( 'Membership', $output );
		$this->assertStringContainsString( 'wporg-group-membership__leave', $output );
		$this->assertStringNotContainsString( 'wporg-group-membership__count', $output );
		$this->assertStringNotContainsString( 'wporg-group-membership__preference', $output );
	}

	/**
	 * Every member sees their role, so they know why they get "Leave group"
	 * or "Step down to Member".
	 *
	 * @dataProvider data_group_membership_role_badges
	 */
	public function test_group_membership_block_badges_every_role( string $role, string $label ) {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user_id );

		$output = do_blocks(
			'<!-- wp:wporg/group-membership {"variant":"membership"} /-->'
		);

		$this->assertMatchesRegularExpression( '#wporg-group-membership__badge[^>]*>\s*' . preg_quote( $label, '#' ) . '\s*<#', $output );
		$this->assertStringNotContainsString( 'wporg-group-membership__count', $output );
	}

	/**
	 * Data provider for test_group_membership_block_badges_every_role().
	 */
	public function data_group_membership_role_badges(): array {
		return array(
			'member'          => array( 'subscriber', 'Member' ),
			'event organizer' => array( 'author', 'Event Organizer' ),
			'organizer'       => array( 'editor', 'Organizer' ),
		);
	}

	/**
	 * Clears the organizers site creation left behind, so "only organizer"
	 * rendering is deterministic.
	 */
	private function remove_existing_organizers(): void {
		$organizer_ids = get_users(
			array(
				'blog_id'  => get_current_blog_id(),
				'role__in' => array( 'administrator', 'editor' ),
				'fields'   => 'ids',
			)
		);

		foreach ( $organizer_ids as $organizer_id ) {
			remove_user_from_blog( (int) $organizer_id, get_current_blog_id() );
		}
	}

	/**
	 * An organizer gets "Step down to Member" instead of "Leave group".
	 */
	public function test_group_membership_block_offers_organizer_step_down() {
		$this->remove_existing_organizers();
		self::factory()->user->create( array( 'role' => 'editor' ) );

		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$output = do_blocks( '<!-- wp:wporg/group-membership {"variant":"membership"} /-->' );

		$this->assertStringContainsString( 'data-wp-on--click="actions.stepDown"', $output );
		$this->assertStringContainsString( 'Step down to Member', $output );
		$this->assertStringContainsString( 'wporg-group-membership__status', $output );
		$this->assertStringNotContainsString( 'actions.leave', $output );
		$this->assertStringNotContainsString( 'wporg-group-membership__note', $output );
	}

	/**
	 * The only organizer is told to promote someone first, and gets no
	 * button the endpoint would refuse anyway.
	 */
	public function test_group_membership_block_tells_only_organizer_to_promote_first() {
		$this->remove_existing_organizers();

		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$output = do_blocks( '<!-- wp:wporg/group-membership {"variant":"membership"} /-->' );

		$this->assertStringContainsString( 'wporg-group-membership__note', $output );
		$this->assertStringContainsString( 'only organizer', $output );
		$this->assertStringContainsString( 'data-wporg-settings-open="members"', $output );
		$this->assertStringNotContainsString( 'actions.stepDown', $output );
		$this->assertStringNotContainsString( 'actions.leave', $output );
	}

	/**
	 * Administrators are managed in wp-admin, so they get neither action.
	 */
	public function test_group_membership_block_offers_administrator_no_role_action() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$output = do_blocks( '<!-- wp:wporg/group-membership {"variant":"membership"} /-->' );

		$this->assertStringContainsString( 'wporg-group-membership__badge', $output );
		$this->assertStringNotContainsString( 'actions.stepDown', $output );
		$this->assertStringNotContainsString( 'actions.leave', $output );
		$this->assertStringNotContainsString( 'wporg-group-membership__note', $output );
	}

	/**
	 * A visitor sees what joining gets them under the Join button.
	 */
	public function test_group_membership_block_tells_visitor_what_joining_does() {
		wp_set_current_user( 0 );

		$output = do_blocks( '<!-- wp:wporg/group-membership {"variant":"membership"} /-->' );

		$this->assertStringContainsString( 'actions.join', $output );
		$this->assertStringContainsString( 'wporg-group-membership__note', $output );
	}

	/**
	 * Force `count_users()` to a known result and record how often it runs.
	 *
	 * Returns the call counter; the filter is removed in `tear_down()` via
	 * `remove_all_filters()` on the WordPress test case.
	 *
	 * @param int $total_users The member count to report.
	 *
	 * @return object A `{ calls: int }` counter, updated as the filter fires.
	 */
	private function stub_count_users( int $total_users ): object {
		$counter = new \stdClass();

		$counter->calls = 0;

		add_filter(
			'pre_count_users',
			static function () use ( &$counter, $total_users ) {
				++$counter->calls;

				return array(
					'total_users' => $total_users,
					'avail_roles' => array( 'subscriber' => $total_users ),
				);
			}
		);

		return $counter;
	}

	/**
	 * The hero's standalone count prints a locale-formatted total that links
	 * to the member directory.
	 */
	public function test_group_membership_count_variant_renders_count_and_members_link() {
		$this->stub_count_users( 1234 );

		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Members',
				'post_name'   => 'members',
			)
		);

		$output = do_blocks( '<!-- wp:wporg/group-membership {"variant":"count"} /-->' );

		$this->assertStringContainsString( 'wporg-group-membership__count', $output );
		$this->assertStringContainsString( '1,234 members', $output );
		$this->assertStringContainsString(
			'href="' . esc_url( get_permalink( get_page_by_path( 'members' ) ) ) . '"',
			$output
		);
		$this->assertStringNotContainsString( 'wporg-group-membership__leave', $output );
		$this->assertStringNotContainsString( 'Join this group', $output );
	}

	/**
	 * The count's own text comes from the interactivity store, not from the
	 * PHP fallback: the server-side directive processor blanks a
	 * `data-wp-text` node whose `state.*` reference isn't registered, so the
	 * registered `countLabel` is what actually reaches the page.
	 */
	public function test_group_membership_count_variant_registers_server_rendered_count_label() {
		$this->stub_count_users( 42 );

		$output = do_blocks( '<!-- wp:wporg/group-membership {"variant":"count"} /-->' );

		$state = wp_interactivity_state( 'wporg/group-membership' );

		$this->assertSame( '42 members', $state['countLabel'] );
		$this->assertSame( 42, $state['memberCount'] );
		$this->assertMatchesRegularExpression(
			'/data-wp-text="state\.countLabel"[^>]*>\s*42 members\s*</',
			$output
		);
	}

	/**
	 * The hero's lone Join button is for visitors who haven't joined; members get nothing.
	 */
	public function test_group_membership_join_variant_is_only_for_non_members() {
		wp_set_current_user( 0 );

		$this->assertMatchesRegularExpression(
			'/<button[^>]*data-wp-on--click="actions\.join"[^>]*>\s*Join this group\s*</',
			do_blocks( '<!-- wp:wporg/group-membership {"variant":"join"} /-->' )
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( '', trim( do_blocks( '<!-- wp:wporg/group-membership {"variant":"join"} /-->' ) ) );
	}

	/**
	 * Logging in from Join returns the visitor to the page they were on, not
	 * to the latest news post, which is the global post on the group home.
	 */
	public function test_group_membership_join_login_returns_to_the_current_page() {
		$post_id = self::factory()->post->create();
		$this->go_to( home_url( '/' ) );
		wp_set_current_user( 0 );

		$output = html_entity_decode( do_blocks( '<!-- wp:wporg/group-membership {"variant":"join"} /-->' ) );

		$this->assertMatchesRegularExpression(
			'/redirect_to=' . preg_quote( rawurlencode( home_url( '/' ) ), '/' ) . '(?![%\\w])/',
			$output
		);
		$this->assertStringNotContainsString( rawurlencode( get_permalink( $post_id ) ), $output );
	}

	/**
	 * The front page renders a `count` block in the hero and a `membership`
	 * block in the sidebar, and only the first needs the total.
	 * `count_users()` runs Core's usermeta aggregate, so a second block
	 * asking for it is a second aggregate on every request.
	 */
	public function test_group_membership_counts_members_once_per_front_page_render() {
		$counter = $this->stub_count_users( 7 );

		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		do_blocks(
			'<!-- wp:wporg/group-membership {"variant":"count"} /-->'
			. '<!-- wp:wporg/group-membership {"variant":"membership"} /-->'
		);

		$this->assertSame( 1, $counter->calls );
	}

	/**
	 * A logged-out visitor still gets a labelled Join button. The label is
	 * server-rendered through `state.buttonLabel`, which the membership
	 * variant has to keep registering even though it no longer counts
	 * members — an unregistered reference renders the button empty.
	 */
	public function test_group_membership_membership_variant_renders_labelled_join_button() {
		wp_set_current_user( 0 );

		$output = do_blocks(
			'<!-- wp:wporg/group-membership {"variant":"membership"} /-->'
		);

		$this->assertMatchesRegularExpression(
			'/data-wp-text="state\.buttonLabel"[^>]*>\s*Join this group\s*</',
			$output
		);
	}

	/**
	 * Combined placements keep both halves: the count and the membership
	 * controls around it.
	 */
	public function test_group_membership_combined_variant_renders_count_and_controls() {
		$this->stub_count_users( 9 );

		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		$output = do_blocks( '<!-- wp:wporg/group-membership {"variant":"combined"} /-->' );

		$this->assertStringContainsString( 'wporg-group-membership__count', $output );
		$this->assertStringContainsString( '9 members', $output );
		$this->assertStringContainsString( 'wporg-group-membership__leave', $output );
		$this->assertStringContainsString( 'wporg-group-membership__meta-divider', $output );
	}

	/**
	 * Preference placements include their heading and omit membership controls.
	 */
	public function test_group_membership_block_renders_preference_variant() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		$output = do_blocks(
			'<!-- wp:wporg/group-membership {"variant":"preference"} /-->'
		);

		$this->assertStringContainsString( '<h2 class="wporg-group-membership__preference-heading">', $output );
		$this->assertStringContainsString( 'Email preferences', $output );
		$this->assertStringContainsString( 'class="wporg-group-membership__preference"', $output );
		$this->assertStringNotContainsString( 'wporg-group-membership__heading', $output );
		$this->assertStringNotContainsString( 'wporg-group-membership__badge', $output );
		$this->assertStringNotContainsString( 'wporg-group-membership__count', $output );
		$this->assertStringNotContainsString( 'wporg-group-membership__leave', $output );
	}

	/**
	 * A member with nothing coming up gets no "My upcoming events" section at
	 * all — the block leaves the space to the page rather than printing a
	 * permanent empty state.
	 */
	public function test_my_events_block_is_hidden_without_upcoming_events() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		$this->assertSame( '', trim( do_blocks( '<!-- wp:wporg/my-events /-->' ) ) );
	}

	/**
	 * The section the block does render carries the `my-events` anchor the
	 * header's "My events" link points at (#2060). The link is an anchor into
	 * the group's front page rather than a route of its own, so the id is the
	 * whole contract between the two.
	 */
	public function test_my_events_block_renders_the_header_link_anchor() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'A meetup worth finding',
				'post_author' => $member_id,
			)
		);

		( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+7 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+7 days +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		$output = do_blocks( '<!-- wp:wporg/my-events /-->' );

		$this->assertStringContainsString( 'A meetup worth finding', $output );
		$this->assertStringContainsString( 'id="my-events"', $output );
	}

	/**
	 * Past attendance gets its own list in the same section (#2061). The
	 * heading is what distinguishes it — both lists draw the same card.
	 */
	public function test_my_events_block_lists_events_the_member_attended() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'A meetup already had',
				'post_author' => self::factory()->user->create(),
			)
		);

		( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '-7 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '-7 days +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		wp_set_current_user( $member_id );
		( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $member_id, 'attending' );

		$output = do_blocks( '<!-- wp:wporg/my-events /-->' );

		$this->assertStringContainsString( 'Recently attended', $output );
		$this->assertStringContainsString( 'A meetup already had', $output );

		// The section exists on the strength of the past list alone, so the
		// header's anchor still has somewhere to land.
		$this->assertStringContainsString( 'id="my-events"', $output );
		$this->assertStringNotContainsString( 'My upcoming events', $output );
	}

	/**
	 * The front page lists the two most recent attended dates and links to the
	 * full list rather than showing it all (#2489).
	 */
	public function test_my_events_block_links_to_the_full_attended_list() {
		$this->attend_three_past_events();

		$output = do_blocks( '<!-- wp:wporg/my-events {"variant":"past"} /-->' );

		$this->assertStringContainsString( 'Newest meetup', $output );
		$this->assertStringContainsString( 'Middle meetup', $output );
		$this->assertStringNotContainsString( 'Oldest meetup', $output );
		$this->assertStringContainsString( home_url( '/attended-events/' ), $output );
	}

	/**
	 * An unpublished event doesn't take one of the two places. The list is
	 * filled from the dates the member can still open, and links to the full
	 * list only when there are more of those.
	 */
	public function test_my_events_block_fills_the_attended_list_past_an_unpublished_event() {
		$this->attend_three_past_events();

		$newest_id = get_posts(
			array(
				'post_type' => 'gatherpress_event',
				'title'     => 'Newest meetup',
				'fields'    => 'ids',
			)
		)[0];

		wp_update_post(
			array(
				'ID'          => $newest_id,
				'post_status' => 'draft',
			)
		);

		$output = do_blocks( '<!-- wp:wporg/my-events {"variant":"past"} /-->' );

		$this->assertStringNotContainsString( 'Newest meetup', $output );
		$this->assertStringContainsString( 'Middle meetup', $output );
		$this->assertStringContainsString( 'Oldest meetup', $output );
		$this->assertStringNotContainsString( home_url( '/attended-events/' ), $output );
	}

	/**
	 * Logs in a member who attended three past events, a week apart.
	 */
	private function attend_three_past_events(): void {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$author_id = self::factory()->user->create();

		foreach ( array( 'Newest', 'Middle', 'Oldest' ) as $index => $title ) {
			$event_id = self::factory()->post->create(
				array(
					'post_type'   => 'gatherpress_event',
					'post_status' => 'publish',
					'post_title'  => "$title meetup",
					'post_author' => $author_id,
				)
			);

			$days_ago = 7 * ( $index + 1 );
			( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
				array(
					'post_id'        => $event_id,
					'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( "-$days_ago days" ) ),
					'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( "-$days_ago days +2 hours" ) ),
					'timezone'       => 'UTC',
				)
			);

			( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $member_id, 'attending' );
		}

		wp_set_current_user( $member_id );
	}

	/**
	 * A long-standing member's upcoming event is still listed (#2056).
	 *
	 * The candidate query was capped at 100 comments, and `get_comments()`
	 * orders by date descending -- so the cap fell on the member's *oldest*
	 * RSVPs, which is exactly where an RSVP made early to an event still to
	 * come lives. The block exists so a member can confirm their event is
	 * listed, and this was the case where it silently was not.
	 */
	public function test_my_events_block_lists_an_early_rsvp_past_the_old_cap() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		$upcoming_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'The event booked long ago',
				'post_author' => self::factory()->user->create(),
			)
		);

		( new \GatherPress\Core\Event\Event( $upcoming_id ) )->save_datetimes(
			array(
				'post_id'        => $upcoming_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+30 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+30 days +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		// The RSVP that has to survive: made first, so it is the oldest.
		( new \GatherPress\Core\Rsvp\Rsvp( $upcoming_id ) )->save( $member_id, 'attending' );

		// Then more than the old cap's worth of newer ones, to push it out.
		for ( $i = 0; $i < 105; $i++ ) {
			$past_id = self::factory()->post->create(
				array(
					'post_type'   => 'gatherpress_event',
					'post_status' => 'publish',
					'post_author' => self::factory()->user->create(),
				)
			);

			( new \GatherPress\Core\Event\Event( $past_id ) )->save_datetimes(
				array(
					'post_id'        => $past_id,
					'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '-7 days' ) ),
					'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '-7 days +2 hours' ) ),
					'timezone'       => 'UTC',
				)
			);

			( new \GatherPress\Core\Rsvp\Rsvp( $past_id ) )->save( $member_id, 'attending' );
		}

		$output = do_blocks( '<!-- wp:wporg/my-events /-->' );

		$this->assertStringContainsString( 'My upcoming events', $output );
		$this->assertStringContainsString( 'The event booked long ago', $output );
	}

	/**
	 * The block writes its dates the way the group chose, and names the zone.
	 *
	 * The event page, the event cards and the event emails all honour the
	 * group's date and time format (#2033) and show the timezone (#2021). This
	 * block hard-coded `M j, Y · g:i A` and showed no zone, so it was the one
	 * surface that disagreed with the rest of the site -- and a member reading
	 * a list that can mix events in different zones had no way to tell which
	 * was which.
	 */
	public function test_my_events_block_uses_the_groups_date_format_and_names_the_zone() {
		update_option( \WordCamp\Groups\Frontend\Event_Date_Format\DATE_OPTION, 'Y-m-d' );
		update_option( \WordCamp\Groups\Frontend\Event_Date_Format\TIME_OPTION, 'H:i' );

		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'A meetup in Brisbane',
				'post_author' => $member_id,
			)
		);

		( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				// Wall-clock time in Brisbane, which is UTC+10 year round.
				'datetime_start' => gmdate( 'Y-m-d', strtotime( '+7 days' ) ) . ' 18:30:00',
				'datetime_end'   => gmdate( 'Y-m-d', strtotime( '+7 days' ) ) . ' 20:30:00',
				'timezone'       => 'Australia/Brisbane',
			)
		);

		$output = do_blocks( '<!-- wp:wporg/my-events /-->' );

		$this->assertStringContainsString(
			gmdate( 'Y-m-d', strtotime( '+7 days' ) ) . ' · 18:30 AEST',
			$output,
			"The card should read the group's format, in the event's own zone."
		);
		$this->assertStringNotContainsString( '6:30 PM', $output, 'The hard-coded format should be gone.' );

		delete_option( \WordCamp\Groups\Frontend\Event_Date_Format\DATE_OPTION );
		delete_option( \WordCamp\Groups\Frontend\Event_Date_Format\TIME_OPTION );
	}

	/**
	 * A group that has chosen no format keeps the card's own wording, still
	 * with the zone named.
	 */
	public function test_my_events_block_falls_back_to_its_own_format() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member_id );

		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'A meetup with no chosen format',
				'post_author' => $member_id,
			)
		);

		( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d', strtotime( '+7 days' ) ) . ' 18:30:00',
				'datetime_end'   => gmdate( 'Y-m-d', strtotime( '+7 days' ) ) . ' 20:30:00',
				'timezone'       => 'Australia/Brisbane',
			)
		);

		$output = do_blocks( '<!-- wp:wporg/my-events /-->' );

		$this->assertStringContainsString(
			gmdate( 'M j, Y', strtotime( '+7 days' ) ) . ' · 6:30 PM AEST',
			$output
		);
	}

	/**
	 * With both lists populated, upcoming comes first: what the member has to
	 * turn up to outranks what they have already done.
	 */
	public function test_my_events_block_puts_upcoming_before_attended() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		wp_set_current_user( $member_id );

		foreach ( array(
			'+7 days' => 'Still to come', '-7 days' => 'Already had',
		) as $offset => $title ) {
			$event_id = self::factory()->post->create(
				array(
					'post_type'   => 'gatherpress_event',
					'post_status' => 'publish',
					'post_title'  => $title,
					'post_author' => self::factory()->user->create(),
				)
			);

			( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
				array(
					'post_id'        => $event_id,
					'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( $offset ) ),
					'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( $offset . ' +2 hours' ) ),
					'timezone'       => 'UTC',
				)
			);

			( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $member_id, 'attending' );
		}

		$output = do_blocks( '<!-- wp:wporg/my-events /-->' );

		$this->assertLessThan(
			strpos( $output, 'Recently attended' ),
			strpos( $output, 'My upcoming events' ),
			'The upcoming list should render above the attended one.'
		);
		$this->assertLessThan(
			strpos( $output, 'Already had' ),
			strpos( $output, 'Still to come' ),
			'Each event should sit under its own heading.'
		);
	}

	/**
	 * The group home splits the block in two (#2406): each instance shows one
	 * list, and only one of them carries the header link's anchor.
	 */
	public function test_my_events_block_shows_one_list_per_instance() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		wp_set_current_user( $member_id );

		$this->create_attended_event( $member_id, '-7 days', 'Already had' );

		$past_only = do_blocks( '<!-- wp:wporg/my-events {"variant":"past"} /-->' );

		$this->assertStringContainsString( 'Already had', $past_only );
		$this->assertStringContainsString( 'id="my-events"', $past_only, 'With nothing upcoming, the past list carries the anchor.' );
		$this->assertSame( '', trim( do_blocks( '<!-- wp:wporg/my-events {"variant":"upcoming"} /-->' ) ) );

		$this->create_attended_event( $member_id, '+7 days', 'Still to come' );

		$upcoming = do_blocks( '<!-- wp:wporg/my-events {"variant":"upcoming"} /-->' );
		$past     = do_blocks( '<!-- wp:wporg/my-events {"variant":"past"} /-->' );

		$this->assertStringContainsString( 'Still to come', $upcoming );
		$this->assertStringNotContainsString( 'Already had', $upcoming );
		$this->assertStringContainsString( 'id="my-events"', $upcoming );

		$this->assertStringContainsString( 'Already had', $past );
		$this->assertStringNotContainsString( 'Still to come', $past );
		$this->assertStringNotContainsString( 'id="my-events"', $past, 'The anchor must not appear twice on the page.' );
	}

	/**
	 * Creates a one-off event at an offset from now and RSVPs the member to it.
	 */
	private function create_attended_event( int $member_id, string $offset, string $title ): int {
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => $title,
				'post_author' => self::factory()->user->create(),
			)
		);

		( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( $offset ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( $offset . ' +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $member_id, 'attending' );

		return $event_id;
	}

	/**
	 * An RSVP outlives the event's published status — unpublish an event and
	 * the member still has a row pointing at it. The date drops out, and so
	 * does the heading it was the only entry under: a heading standing over
	 * an empty list reads as a rendering fault.
	 */
	public function test_my_events_block_drops_a_heading_left_with_no_events() {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		wp_set_current_user( $member_id );

		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'publish',
				'post_title'  => 'Withdrawn from view',
				'post_author' => self::factory()->user->create(),
			)
		);

		( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+7 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+7 days +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->save( $member_id, 'attending' );

		wp_update_post(
			array(
				'ID'          => $event_id,
				'post_status' => 'draft',
			)
		);

		$this->assertSame( '', trim( do_blocks( '<!-- wp:wporg/my-events /-->' ) ) );
	}

	/**
	 * Empty news blocks leave no heading or wrapper markup.
	 */
	public function test_group_news_block_is_hidden_without_posts() {
		$existing_posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		foreach ( $existing_posts as $post_id ) {
			wp_delete_post( $post_id, true );
		}

		$this->assertSame( '', trim( do_blocks( '<!-- wp:wporg/group-news /-->' ) ) );
	}

	/**
	 * Published posts render their title and excerpt in the News section.
	 */
	public function test_group_news_block_renders_published_posts() {
		self::factory()->post->create(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'A group update',
				'post_excerpt' => 'What the group has been working on.',
			)
		);

		$output = do_blocks( '<!-- wp:wporg/group-news /-->' );

		$this->assertStringContainsString( '<h2 class="wporg-section-heading wporg-group-news__heading">News</h2>', $output );
		$this->assertStringContainsString( 'A group update', $output );
		$this->assertStringContainsString( 'What the group has been working on.', $output );
	}

	/**
	 * Creates a published page and renders it through the page-content block.
	 *
	 * @param string $slug    Page slug, unique per test to dodge path caching.
	 * @param string $content Block markup for the page content.
	 * @param bool   $excerpt Whether to render the block in excerpt mode.
	 * @param array  $args    Extra arguments for the target page.
	 * @return string Rendered block output.
	 */
	private function render_page_content_block( string $slug, string $content, bool $excerpt = true, array $args = array() ): string {
		self::factory()->post->create(
			array_merge(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_name'    => $slug,
					'post_title'   => 'About',
					'post_content' => $content,
				),
				$args
			)
		);

		$attributes = wp_json_encode(
			array(
				'slug'    => $slug,
				'heading' => 'About this group',
				'excerpt' => $excerpt,
			)
		);

		return do_blocks( "<!-- wp:wporg/page-content {$attributes} /-->" );
	}

	/**
	 * Excerpt mode shows at most three paragraphs, with a "Read more" link
	 * pointing at the page whenever content was held back.
	 */
	public function test_page_content_excerpt_caps_paragraph_count() {
		$paragraphs = '';
		foreach ( range( 1, 5 ) as $n ) {
			$paragraphs .= "<!-- wp:paragraph --><p>Paragraph number {$n}.</p><!-- /wp:paragraph -->";
		}

		$output = $this->render_page_content_block( 'about-cap', $paragraphs );

		$this->assertStringContainsString( 'Paragraph number 3.', $output );
		$this->assertStringNotContainsString( 'Paragraph number 4.', $output );
		$this->assertStringContainsString( 'Read more', $output );
		$this->assertStringContainsString( 'about-cap', $output );
	}

	/**
	 * The teaser is a strict prefix: it stops at the first non-prose block
	 * instead of skipping it and stitching later paragraphs together.
	 */
	public function test_page_content_excerpt_stops_at_first_non_prose_block() {
		$content = '<!-- wp:paragraph --><p>Opening prose.</p><!-- /wp:paragraph -->'
			. '<!-- wp:image --><figure class="wp-block-image"><img src="https://example.com/group.jpg" alt=""/></figure><!-- /wp:image -->'
			. '<!-- wp:paragraph --><p>Prose after the image.</p><!-- /wp:paragraph -->';

		$output = $this->render_page_content_block( 'about-prefix', $content );

		$this->assertStringContainsString( 'Opening prose.', $output );
		$this->assertStringNotContainsString( '<img', $output );
		$this->assertStringNotContainsString( 'Prose after the image.', $output );
		$this->assertStringContainsString( 'Read more', $output );
	}

	/**
	 * A heading before any prose is the page's own title; the block heading
	 * already labels the section, so the duplicate is dropped without
	 * counting as truncation.
	 */
	public function test_page_content_excerpt_skips_leading_heading() {
		$content = '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">About Our Group</h1><!-- /wp:heading -->'
			. '<!-- wp:paragraph --><p>The only paragraph.</p><!-- /wp:paragraph -->';

		$output = $this->render_page_content_block( 'about-heading', $content );

		$this->assertStringNotContainsString( 'About Our Group', $output );
		$this->assertStringNotContainsString( '<h1', $output );
		$this->assertStringContainsString( 'The only paragraph.', $output );
		$this->assertStringNotContainsString( 'Read more', $output );
	}

	/**
	 * A short all-prose page renders in full with no "Read more" link.
	 */
	public function test_page_content_excerpt_short_page_renders_fully() {
		$content = '<!-- wp:paragraph --><p>First short paragraph.</p><!-- /wp:paragraph -->'
			. '<!-- wp:paragraph --><p>Second short paragraph.</p><!-- /wp:paragraph -->';

		$output = $this->render_page_content_block( 'about-short', $content );

		$this->assertStringContainsString( 'First short paragraph.', $output );
		$this->assertStringContainsString( 'Second short paragraph.', $output );
		$this->assertStringNotContainsString( 'Read more', $output );
	}

	/**
	 * An explicit "More" block is the organizer's own cut point and
	 * overrides the paragraph/character heuristics.
	 */
	public function test_page_content_excerpt_respects_more_block() {
		$content = '<!-- wp:paragraph --><p>Before the cut.</p><!-- /wp:paragraph -->'
			. '<!-- wp:more --><!--more--><!-- /wp:more -->'
			. '<!-- wp:paragraph --><p>After the cut.</p><!-- /wp:paragraph -->';

		$output = $this->render_page_content_block( 'about-more', $content );

		$this->assertStringContainsString( 'Before the cut.', $output );
		$this->assertStringNotContainsString( 'After the cut.', $output );
		$this->assertStringContainsString( 'Read more', $output );
	}

	/**
	 * The character budget cuts at a block boundary: a paragraph that would
	 * push the teaser past the budget is held back whole, never split.
	 */
	public function test_page_content_excerpt_applies_character_budget() {
		$long    = str_repeat( 'Many words about the group. ', 30 ); // ~840 chars.
		$content = '<!-- wp:paragraph --><p>A short opener.</p><!-- /wp:paragraph -->'
			. "<!-- wp:paragraph --><p>{$long}</p><!-- /wp:paragraph -->";

		$output = $this->render_page_content_block( 'about-budget', $content );

		$this->assertStringContainsString( 'A short opener.', $output );
		$this->assertStringNotContainsString( 'Many words about the group.', $output );
		$this->assertStringContainsString( 'Read more', $output );
	}

	/**
	 * A page with no leading prose (e.g. it opens with an image) falls back
	 * to the section heading and a "Read more" link instead of vanishing or
	 * leaking the media into the teaser.
	 */
	public function test_page_content_excerpt_media_only_page_falls_back_to_read_more() {
		$content = '<!-- wp:image --><figure class="wp-block-image"><img src="https://example.com/group.jpg" alt=""/></figure><!-- /wp:image -->';

		$output = $this->render_page_content_block( 'about-media', $content );

		$this->assertStringNotContainsString( '<img', $output );
		$this->assertStringContainsString( 'About this group', $output );
		$this->assertStringContainsString( 'Read more', $output );
	}

	/**
	 * Without the excerpt attribute the block still renders the page
	 * verbatim — headings, media, and all.
	 */
	public function test_page_content_full_mode_renders_everything() {
		$content = '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">About Our Group</h1><!-- /wp:heading -->'
			. '<!-- wp:image --><figure class="wp-block-image"><img src="https://example.com/group.jpg" alt=""/></figure><!-- /wp:image -->'
			. '<!-- wp:paragraph --><p>Full-page prose.</p><!-- /wp:paragraph -->';

		// Full mode runs `the_content`, and several wc-post-types callbacks
		// on that filter reach into the theme-templates mu-plugin, which this
		// suite does not load (see test-rest-api-session-speakers for the
		// same constraint). Hooks are restored automatically after the test.
		global $wp_filter;
		foreach ( $wp_filter['the_content']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				$target   = is_array( $function ) ? $function[0] : null;
				if ( $target instanceof \WordCamp_Post_Types_Plugin || 'WordCamp_Post_Types_Plugin' === $target ) {
					remove_filter( 'the_content', $function, $priority );
				}
			}
		}

		$output = $this->render_page_content_block( 'about-full', $content, false );

		$this->assertStringContainsString( 'About Our Group', $output );
		$this->assertStringContainsString( '<img', $output );
		$this->assertStringContainsString( 'Full-page prose.', $output );
		$this->assertStringNotContainsString( 'Read more', $output );
	}

	/**
	 * A password-protected target page is not rendered by the block. The
	 * password gate lives in `get_the_content()` rather than in the
	 * `the_content` filter, so rendering the stored content has to repeat
	 * the check.
	 */
	public function test_page_content_excerpt_hides_password_protected_page() {
		$content = '<!-- wp:paragraph --><p>Staged copy that is not public yet.</p><!-- /wp:paragraph -->';

		$output = $this->render_page_content_block(
			'about-protected-excerpt',
			$content,
			true,
			array( 'post_password' => 'hunter2' )
		);

		$this->assertStringNotContainsString( 'Staged copy that is not public yet.', $output );
		$this->assertSame( '', trim( $output ) );
	}

	/**
	 * Full mode applies the same gate as excerpt mode.
	 */
	public function test_page_content_full_mode_hides_password_protected_page() {
		$content = '<!-- wp:paragraph --><p>Staged copy that is not public yet.</p><!-- /wp:paragraph -->';

		$output = $this->render_page_content_block(
			'about-protected-full',
			$content,
			false,
			array( 'post_password' => 'hunter2' )
		);

		$this->assertStringNotContainsString( 'Staged copy that is not public yet.', $output );
		$this->assertSame( '', trim( $output ) );
	}

	/**
	 * Organizers keep the heading and the edit link for a password-protected
	 * page, matching the missing- and draft-page states, with a notice in
	 * place of the content. The body itself still stays hidden.
	 */
	public function test_page_content_password_protected_page_offers_edit_link_to_organizers() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$content = '<!-- wp:paragraph --><p>Staged copy that is not public yet.</p><!-- /wp:paragraph -->';

		$output = $this->render_page_content_block(
			'about-protected-organizer',
			$content,
			true,
			array( 'post_password' => 'hunter2' )
		);

		wp_set_current_user( 0 );

		$this->assertStringNotContainsString( 'Staged copy that is not public yet.', $output );
		$this->assertStringContainsString( 'About this group', $output );
		$this->assertStringContainsString( 'wporg-page-content__edit', $output );
		$this->assertStringContainsString( 'This content is password-protected.', $output );
	}

	/**
	 * A visitor who has entered the page's password still sees the content,
	 * the same way they would on the page itself.
	 */
	public function test_page_content_renders_for_visitor_holding_the_password() {
		$content = '<!-- wp:paragraph --><p>Staged copy that is not public yet.</p><!-- /wp:paragraph -->';

		// Core matches the cookie against the password with phpass, the same
		// way `wp-login.php?action=postpass` writes it.
		require_once ABSPATH . WPINC . '/class-phpass.php';
		$hasher = new \PasswordHash( 8, true );

		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = $hasher->HashPassword( 'hunter2' );

		$output = $this->render_page_content_block(
			'about-protected-unlocked',
			$content,
			true,
			array( 'post_password' => 'hunter2' )
		);

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertStringContainsString( 'Staged copy that is not public yet.', $output );
	}

	/**
	 * A draft target page (e.g. the About draft seeded during provisioning)
	 * stays invisible to visitors, while organizers get an edit link to the
	 * existing draft — not a create link that would duplicate the slug.
	 */
	public function test_page_content_draft_page_offers_edit_link_to_organizers() {
		$draft_id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_name'    => 'about-draft',
				'post_title'   => 'About',
				'post_content' => '<!-- wp:paragraph --><p>Seeded example prose.</p><!-- /wp:paragraph -->',
			)
		);

		$attributes = wp_json_encode(
			array(
				'slug'    => 'about-draft',
				'heading' => 'About this group',
				'excerpt' => true,
			)
		);
		$markup     = "<!-- wp:wporg/page-content {$attributes} /-->";

		$this->assertSame( '', trim( do_blocks( $markup ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$organizer_output = do_blocks( $markup );
		wp_set_current_user( 0 );

		$this->assertStringContainsString( 'Finish the draft', $organizer_output );
		$this->assertStringContainsString( 'action=edit', $organizer_output );
		$this->assertStringContainsString( 'post=' . $draft_id, $organizer_output );
		$this->assertStringNotContainsString( 'post-new.php', $organizer_output );
		$this->assertStringNotContainsString( 'Seeded example prose.', $organizer_output );
	}

	/**
	 * The organizer-only "Edit this content" link sits in one row with the
	 * section heading; visitors get the heading alone.
	 */
	public function test_page_content_edit_link_shares_the_heading_row() {
		$content = '<!-- wp:paragraph --><p>Header row paragraph.</p><!-- /wp:paragraph -->';

		$visitor_output = $this->render_page_content_block( 'about-header', $content );
		$this->assertStringNotContainsString( 'wporg-page-content__edit', $visitor_output );
		$this->assertStringContainsString( 'wporg-page-content__header', $visitor_output );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$attributes       = wp_json_encode(
			array(
				'slug'    => 'about-header',
				'heading' => 'About this group',
				'excerpt' => true,
			)
		);
		$organizer_output = do_blocks( "<!-- wp:wporg/page-content {$attributes} /-->" );

		wp_set_current_user( 0 );

		$header_start = strpos( $organizer_output, 'wporg-page-content__header' );
		$header_end   = strpos( $organizer_output, '</div>', $header_start );
		$header_row   = substr( $organizer_output, $header_start, $header_end - $header_start );

		$this->assertStringContainsString( 'About this group', $header_row );
		$this->assertStringContainsString( 'wporg-page-content__edit', $header_row );
		$this->assertStringContainsString( 'Edit this content', $header_row );
	}

	/**
	 * Create a published event with the given number of attendees.
	 *
	 * @param int   $attendees Number of attending users to create.
	 * @param array $args      Extra post arguments.
	 *
	 * @return int Event post ID.
	 */
	private function create_event_with_attendees( int $attendees, array $args = array() ): int {
		$event_id = self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => 'gatherpress_event',
					'post_status' => 'publish',
					'post_title'  => 'Attendee List Event',
				),
				$args
			)
		);

		$rsvp = new \GatherPress\Core\Rsvp\Rsvp( $event_id );
		for ( $i = 1; $i <= $attendees; $i++ ) {
			$user_id = self::factory()->user->create( array( 'display_name' => "Listed Attendee {$i}" ) );
			$rsvp->save( $user_id, 'attending' );
		}

		return $event_id;
	}

	/**
	 * Every attendee is listed with a profile link, under a heading that
	 * carries the count.
	 */
	public function test_event_attendees_lists_attendees_with_profile_links() {
		$event_id = $this->create_event_with_attendees( 3 );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-attendees /-->' );

		$this->assertStringContainsString( 'Attendees (3)', $output );
		$this->assertSame( 3, substr_count( $output, 'class="wporg-event-attendees__item"' ) );
		$this->assertStringContainsString( 'Listed Attendee 1', $output );
		$this->assertStringContainsString( 'Listed Attendee 3', $output );

		// Same link the sidebar modal uses for each attendee.
		$records = ( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->responses()['attending']['records'];
		$this->assertStringContainsString( 'href="' . esc_url( $records[0]['profile'] ) . '"', $output );
		$this->assertStringNotContainsString( 'wporg-event-attendees__more', $output );
	}

	/**
	 * With nobody attending, the section stays hidden; the sidebar already
	 * covers the empty state. It is still in the page so the first RSVP,
	 * made without a reload, has somewhere to appear (#2451).
	 */
	public function test_event_attendees_is_hidden_without_attendees() {
		$event_id = $this->create_event_with_attendees( 0 );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-attendees /-->' );

		$tags = new \WP_HTML_Tag_Processor( $output );
		$this->assertTrue( $tags->next_tag( 'section' ) );
		$this->assertNotNull( $tags->get_attribute( 'hidden' ) );
		$this->assertSame( (string) $event_id, $tags->get_attribute( 'data-post-id' ) );
		$this->assertSame( 'Attendees (%s)', $tags->get_attribute( 'data-heading-format' ) );
		$this->assertStringNotContainsString( 'wporg-event-attendees__item', $output );
	}

	/**
	 * Past events say "Attended" rather than "Attendees".
	 */
	public function test_event_attendees_uses_past_tense_for_past_events() {
		$event_id = $this->create_event_with_attendees( 1 );

		( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '-7 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '-7 days +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-attendees /-->' );

		$this->assertStringContainsString( 'Attended (1)', $output );
	}

	/**
	 * Once anyone is checked in on a past event, "Attended" lists only the
	 * people checked in, so the no-shows aren't credited.
	 */
	public function test_event_attendees_follows_check_ins_on_past_events() {
		$event_id = $this->create_event_with_attendees( 3 );

		( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '-7 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '-7 days +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		$records = ( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->responses()['attending']['records'];
		$came    = $records[1]['name'];
		\WordCamp\Groups\Frontend\Check_In\set_checked_in( get_comment( (int) $records[1]['commentId'] ), true );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-attendees /-->' );

		$this->assertStringContainsString( 'Attended (1)', $output );
		$this->assertSame( 1, substr_count( $output, 'class="wporg-event-attendees__item"' ) );
		$this->assertStringContainsString( $came, $output );
		$this->assertStringNotContainsString( $records[0]['name'], $output );
	}

	/**
	 * Move an event a week into the past.
	 *
	 * @param int $event_id Event post ID.
	 */
	private function move_event_to_the_past( int $event_id ): void {
		( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '-7 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '-7 days +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);
	}

	/**
	 * Check in the second of an event's attending RSVPs, and no one else.
	 *
	 * @param int $event_id Event post ID.
	 */
	private function check_in_second_attendee( int $event_id ): void {
		$records = ( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->responses()['attending']['records'];
		\WordCamp\Groups\Frontend\Check_In\set_checked_in( get_comment( (int) $records[1]['commentId'] ), true );
	}

	/**
	 * A past event's RSVP card says how many attended, and with check-ins it
	 * is the same number as the "Attended" list below it (#2501).
	 */
	public function test_event_rsvp_says_attended_on_past_events() {
		$event_id = $this->create_event_with_attendees( 3 );
		$this->move_event_to_the_past( $event_id );
		$this->check_in_second_attendee( $event_id );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		$this->assertSame( 1, preg_match( '/<button[^>]*wporg-event-rsvp__summary.*?<\/button>/s', $output, $summary ) );
		$this->assertSame( '1 attended View attendees', trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $summary[0] ) ) ) );
		// The context's label table still carries the upcoming-event formats; only what's shown counts.
		$this->assertStringNotContainsString( 'going', wp_strip_all_tags( $output ) );
		$this->assertStringContainsString( 'Attended (1)', do_blocks( '<!-- wp:wporg/event-attendees /-->' ) );

		// The view module re-renders the count line from these on hydration.
		$tags = new \WP_HTML_Tag_Processor( $output );
		$tags->next_tag();
		$context = json_decode( (string) $tags->get_attribute( 'data-wp-context' ), true );
		$this->assertTrue( $context['isPast'] );
		$this->assertSame( 1, $context['attendingCount'] );
		$this->assertSame( '%s attended', $context['labels']['countPastSingular'] );
	}

	/**
	 * Without check-ins every attending RSVP counts, for an attendee too: a
	 * past event has no "You and N others" to offer.
	 */
	public function test_event_rsvp_counts_rsvps_on_past_events_without_check_ins() {
		$event_id = $this->create_event_with_attendees( 2 );
		$this->move_event_to_the_past( $event_id );

		$attendee = ( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->responses()['attending']['records'][0]['userId'];
		wp_set_current_user( (int) $attendee );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		wp_set_current_user( 0 );

		$this->assertStringContainsString( '2 attended', wp_strip_all_tags( $output ) );
		$this->assertStringNotContainsString( 'You and', wp_strip_all_tags( $output ) );
	}

	/**
	 * A past event nobody came to has no count line, rather than an
	 * invitation to RSVP.
	 */
	public function test_event_rsvp_hides_the_count_on_past_events_nobody_attended() {
		$event_id = $this->create_event_with_attendees( 0 );
		$this->move_event_to_the_past( $event_id );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		$this->assertStringNotContainsString( 'wporg-event-rsvp__summary', $output );
		$this->assertStringNotContainsString( 'Be the first', wp_strip_all_tags( $output ) );
	}

	/**
	 * An event card says how many attended a past event, counted like the
	 * event's own list, and drops GatherPress's script so it stays that way.
	 */
	public function test_rsvp_count_says_attended_on_past_events() {
		$event_id = $this->create_event_with_attendees( 3 );
		$this->move_event_to_the_past( $event_id );

		global $post;
		$post = get_post( $event_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$before = do_blocks( '<!-- wp:gatherpress/rsvp-count {"fontSize":"small"} /-->' );
		$this->check_in_second_attendee( $event_id );
		$after = do_blocks( '<!-- wp:gatherpress/rsvp-count {"fontSize":"small"} /-->' );

		wp_reset_postdata();

		$this->assertSame( '3 attended', trim( wp_strip_all_tags( $before ) ) );
		$this->assertSame( '1 attended', trim( wp_strip_all_tags( $after ) ) );
		$this->assertStringContainsString( 'has-small-font-size', $after );
		$this->assertStringNotContainsString( 'data-wp-interactive', $after );
		$this->assertStringNotContainsString( 'data-counts', $after );
	}

	/**
	 * A canceled past event didn't happen, so nothing says anyone attended it.
	 */
	public function test_canceled_past_events_say_nobody_attended() {
		$event_id = $this->create_event_with_attendees( 3 );
		$this->move_event_to_the_past( $event_id );
		( new \GatherPress\Core\Event\Status( $event_id ) )->set( 'canceled' );

		global $post;
		$post = get_post( $event_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );
		$card = do_blocks( '<!-- wp:gatherpress/rsvp-count /-->' );
		wp_reset_postdata();

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$rsvp = do_blocks( '<!-- wp:wporg/event-rsvp /-->' );

		$this->assertSame( '', trim( $card ) );
		$this->assertStringNotContainsString( 'wporg-event-rsvp__summary', $rsvp );
		$this->assertStringNotContainsString( 'attended', wp_strip_all_tags( $rsvp ) );
	}

	/**
	 * An upcoming event's card keeps GatherPress's own count.
	 */
	public function test_rsvp_count_is_untouched_on_upcoming_events() {
		$event_id = $this->create_event_with_attendees( 2 );

		( new \GatherPress\Core\Event\Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( '+7 days' ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( '+7 days +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		global $post;
		$post = get_post( $event_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$output = do_blocks( '<!-- wp:gatherpress/rsvp-count /-->' );

		wp_reset_postdata();

		$this->assertStringContainsString( 'data-wp-interactive="gatherpress"', $output );
		$this->assertStringNotContainsString( 'attended', $output );
	}

	/**
	 * Past the first 12, attendees move behind a "Show all" disclosure, and
	 * every attendee is still in the page exactly once.
	 */
	public function test_event_attendees_puts_overflow_behind_a_disclosure() {
		$event_id = $this->create_event_with_attendees( 14 );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-attendees /-->' );

		$this->assertSame( 14, substr_count( $output, 'class="wporg-event-attendees__item"' ) );
		$this->assertStringContainsString( 'Show all 14 attendees', $output );

		$details = substr( $output, strpos( $output, '<details' ) );
		$this->assertSame( 2, substr_count( $details, 'class="wporg-event-attendees__item"' ) );
	}

	/**
	 * Drafts don't list anyone.
	 */
	public function test_event_attendees_renders_nothing_for_unpublished_events() {
		$event_id = $this->create_event_with_attendees( 1, array( 'post_status' => 'draft' ) );

		// A draft 404s for a visitor, so point the global post at it directly
		// to make the block reach its own status check.
		global $post;
		$post = get_post( $event_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );

		$output = do_blocks( '<!-- wp:wporg/event-attendees /-->' );

		wp_reset_postdata();

		$this->assertStringNotContainsString( 'Listed Attendee 1', $output );
	}

	/**
	 * The list follows the event's password gate, including with the
	 * visitor-settable `preview` query var.
	 */
	public function test_event_attendees_hides_attendees_behind_the_password_gate() {
		$event_id = $this->create_event_with_attendees( 1, array( 'post_password' => 'secret-pass' ) );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$this->assertStringNotContainsString( 'Listed Attendee 1', do_blocks( '<!-- wp:wporg/event-attendees /-->' ) );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event&preview=1" ) );
		$this->assertTrue( is_preview() );
		$this->assertStringNotContainsString( 'Listed Attendee 1', do_blocks( '<!-- wp:wporg/event-attendees /-->' ) );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );

		require_once ABSPATH . WPINC . '/class-phpass.php';
		$hasher                                 = new \PasswordHash( 8, true );
		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = $hasher->HashPassword( 'secret-pass' );

		$unlocked = do_blocks( '<!-- wp:wporg/event-attendees /-->' );

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );

		$this->assertStringContainsString( 'Listed Attendee 1', $unlocked );
	}

	/**
	 * Registration answers are organizer-only; the public list must never
	 * print them, even for an organizer.
	 */
	public function test_event_attendees_never_prints_registration_answers() {
		$event_id = $this->create_event_with_attendees( 1 );

		\WordCamp\Groups\Frontend\RSVP_Questions\save_questions(
			$event_id,
			array(
				array(
					'label'    => 'Dietary needs',
					'required' => false,
				),
			)
		);
		$question = \WordCamp\Groups\Frontend\RSVP_Questions\get_questions( $event_id )[0];
		$records  = ( new \GatherPress\Core\Rsvp\Rsvp( $event_id ) )->responses()['attending']['records'];
		\WordCamp\Groups\Frontend\RSVP_Questions\save_answers(
			(int) $records[0]['commentId'],
			array( $question['id'] => 'Private answer text' )
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );
		$output = do_blocks( '<!-- wp:wporg/event-attendees /-->' );

		$this->assertStringContainsString( 'Listed Attendee 1', $output );
		$this->assertStringNotContainsString( 'Dietary needs', $output );
		$this->assertStringNotContainsString( 'Private answer text', $output );
	}
}
