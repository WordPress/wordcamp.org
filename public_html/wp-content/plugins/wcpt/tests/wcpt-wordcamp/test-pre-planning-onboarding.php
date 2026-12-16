<?php

namespace WordCamp\WCPT\Tests;

use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * Tests for adding a lead organizer to Central when their camp moves to In Pre-Planning.
 *
 * @group wcpt
 */
class Test_Pre_Planning_Onboarding extends WP_UnitTestCase {
	/**
	 * The organizer named on the edit screen.
	 *
	 * @var \WP_User
	 */
	protected $organizer;

	/**
	 * Act as a wrangler, and create the organizer as a network user with no role here.
	 */
	public function set_up() {
		parent::set_up();

		global $wcorg_subroles;

		$wcorg_subroles = array();

		$wrangler = self::factory()->user->create();
		grant_super_admin( $wrangler );
		wp_set_current_user( $wrangler );

		$this->organizer = self::factory()->user->create_and_get( array( 'user_login' => 'leadorganizer' ) );

		remove_user_from_blog( $this->organizer->ID, get_current_blog_id() );

		$_POST['wcpt_wordpress_org_username'] = 'leadorganizer';
	}

	/**
	 * Clean up the request and the global.
	 */
	public function tear_down() {
		global $wcorg_subroles;

		$wcorg_subroles = array();
		unset( $_POST['wcpt_wordpress_org_username'] );

		parent::tear_down();
	}

	/**
	 * Move a new application to In Pre-Planning, the way a save does.
	 */
	protected function approve_for_pre_planning() {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => WCPT_POST_TYPE_ID,
				'post_status' => 'wcpt-needs-pre-plann',
			)
		);

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'wcpt-pre-planning',
			)
		);
	}

	/**
	 * The organizer joins Central as a Contributor, and gets the reminder.
	 *
	 * @covers WordCamp_Admin::add_organizer_to_central
	 */
	public function test_organizer_is_added_as_contributor() {
		$before = did_action( 'wcor_organizer_added_to_central' );

		$this->approve_for_pre_planning();

		$this->assertSame( array( 'contributor' ), get_userdata( $this->organizer->ID )->roles );
		$this->assertGreaterThan( $before, did_action( 'wcor_organizer_added_to_central' ) );
	}

	/**
	 * A member of Central whose role can't write posts is made a Contributor.
	 *
	 * @dataProvider data_roles_below_contributor
	 *
	 * @covers WordCamp_Admin::add_organizer_to_central
	 *
	 * @param string $role     The organizer's role on Central, or '' for none.
	 * @param array  $subroles The organizer's subroles.
	 */
	public function test_member_below_contributor_is_made_contributor( $role, $subroles ) {
		global $wcorg_subroles;

		add_user_to_blog( get_current_blog_id(), $this->organizer->ID, 'subscriber' );
		( new \WP_User( $this->organizer->ID ) )->set_role( $role );

		$wcorg_subroles[ $this->organizer->ID ] = $subroles;

		$this->assertTrue( is_user_member_of_blog( $this->organizer->ID, get_current_blog_id() ) );

		$this->approve_for_pre_planning();

		$this->assertSame( array( 'contributor' ), get_userdata( $this->organizer->ID )->roles );
	}

	/**
	 * Roles on Central below Contributor.
	 *
	 * @return array
	 */
	public function data_roles_below_contributor() {
		return array(
			'subscriber'                      => array( 'subscriber', array() ),
			'no role'                         => array( '', array() ),
			'subscriber with a wrangler role' => array( 'subscriber', array( 'wordcamp_wrangler' ) ),
		);
	}

	/**
	 * With no matching account, no reminder is sent.
	 *
	 * @covers WordCamp_Admin::add_organizer_to_central
	 */
	public function test_unknown_username_sends_no_reminder() {
		$_POST['wcpt_wordpress_org_username'] = 'nosuchorganizer';

		$before = did_action( 'wcor_organizer_added_to_central' );

		$this->approve_for_pre_planning();

		$this->assertSame( $before, did_action( 'wcor_organizer_added_to_central' ) );
	}

	/**
	 * An organizer whose role on Central can already write posts keeps it, and still gets the reminder.
	 *
	 * @dataProvider data_roles_that_write_posts
	 *
	 * @covers WordCamp_Admin::add_organizer_to_central
	 *
	 * @param string[] $roles The organizer's roles on Central.
	 */
	public function test_existing_role_is_kept( $roles ) {
		add_user_to_blog( get_current_blog_id(), $this->organizer->ID, $roles[0] );

		$organizer = new \WP_User( $this->organizer->ID );

		foreach ( array_slice( $roles, 1 ) as $role ) {
			$organizer->add_role( $role );
		}

		$before = did_action( 'wcor_organizer_added_to_central' );

		$this->approve_for_pre_planning();

		$this->assertSame( $roles, array_values( get_userdata( $this->organizer->ID )->roles ) );
		$this->assertGreaterThan( $before, did_action( 'wcor_organizer_added_to_central' ) );
	}

	/**
	 * Roles on Central that can write posts.
	 *
	 * @return array
	 */
	public function data_roles_that_write_posts() {
		return array(
			'contributor'           => array( array( 'contributor' ) ),
			'author'                => array( array( 'author' ) ),
			'editor'                => array( array( 'editor' ) ),
			'administrator'         => array( array( 'administrator' ) ),
			'subscriber and editor' => array( array( 'subscriber', 'editor' ) ),
		);
	}
}
