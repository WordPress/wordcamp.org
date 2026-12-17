<?php

namespace WordCamp\Groups\Tests;

use function WordCamp\Groups\Lead_Organizer\migrate_site;

defined( 'WPINC' ) || die();

require_once dirname( __DIR__, 2 ) . '/wporg-groups-frontend/tests/class-groups-testcase.php';

/**
 * @group groups
 */
class Test_Lead_Organizer extends Groups_TestCase {

	/**
	 * @var int
	 */
	private $site_id;

	/**
	 * Create a group site for each test.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->site_id = self::factory()->blog->create(
			array(
				'domain'     => 'events.wordpress.test',
				'path'       => '/group/lead-organizer-test/',
				'network_id' => GROUPS_NETWORK_ID,
			)
		);
	}

	/**
	 * Remove the group site.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['super_admins'] );
		wp_delete_site( $this->site_id );

		parent::tearDown();
	}

	/**
	 * Add a new user to the group with a role.
	 *
	 * @param string $role Role on the group.
	 * @param array  $args User fields.
	 */
	private function add_member( string $role, array $args = array() ): int {
		$user_id = self::factory()->user->create( $args );
		add_user_to_blog( $this->site_id, $user_id, $role );

		return $user_id;
	}

	/**
	 * A user's roles on the group.
	 *
	 * @param int $user_id User ID.
	 */
	private function roles( int $user_id ): array {
		return ( new \WP_User( $user_id, '', $this->site_id ) )->roles;
	}

	/**
	 * The migration leaves one lead, makes the other organizer administrators
	 * editors, keeps ops accounts as they are, and is safe to run again.
	 */
	public function test_migration_leaves_one_lead_and_keeps_ops_accounts() {
		$oldest  = $this->add_member( 'administrator' );
		$other   = $this->add_member( 'administrator' );
		$editor  = $this->add_member( 'editor' );
		$support = $this->add_member( 'administrator', array( 'user_login' => 'wordcamp' ) );
		$super   = $this->add_member( 'administrator' );

		$GLOBALS['super_admins'] = array( get_userdata( $super )->user_login ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$dry_run = migrate_site( $this->site_id, 0, true );

		$this->assertSame( $oldest, $dry_run['lead'] );
		$this->assertSame( array( $other ), $dry_run['demoted'] );
		$this->assertSame( array( 'administrator' ), $this->roles( $oldest ) );

		migrate_site( $this->site_id );

		$this->assertSame( array( 'lead_organizer' ), $this->roles( $oldest ) );
		$this->assertSame( array( 'editor' ), $this->roles( $other ) );
		$this->assertSame( array( 'editor' ), $this->roles( $editor ) );
		$this->assertSame( array( 'administrator' ), $this->roles( $support ) );
		$this->assertSame( array( 'administrator' ), $this->roles( $super ) );

		$this->assertSame( 'already has a lead organizer', migrate_site( $this->site_id )['skipped'] );

		// An organizer made administrator again is still demoted, with the lead kept.
		( new \WP_User( $other, '', $this->site_id ) )->set_role( 'administrator' );
		migrate_site( $this->site_id );

		$this->assertSame( array( 'lead_organizer' ), $this->roles( $oldest ) );
		$this->assertSame( array( 'editor' ), $this->roles( $other ) );
	}

	/**
	 * A lead named for the group wins over the oldest account.
	 */
	public function test_migration_uses_the_given_lead() {
		$admin  = $this->add_member( 'administrator' );
		$editor = $this->add_member( 'editor' );

		migrate_site( $this->site_id, $editor );

		$this->assertSame( array( 'lead_organizer' ), $this->roles( $editor ) );
		$this->assertSame( array( 'editor' ), $this->roles( $admin ) );
	}

	/**
	 * Ops hear about a lead who leaves the group without a transfer, but not
	 * when the whole group is deleted.
	 */
	public function test_removing_the_lead_alerts_ops() {
		$lead   = $this->add_member( 'lead_organizer' );
		$editor = $this->add_member( 'editor' );
		$alerts = array();

		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Capturing the warning under test.
			static function ( $errno, $errstr ) use ( &$alerts ) {
				$alerts[] = $errstr;
				return true;
			},
			E_USER_WARNING
		);

		remove_user_from_blog( $editor, $this->site_id );
		remove_user_from_blog( $lead, $this->site_id );

		add_user_to_blog( $this->site_id, $lead, 'lead_organizer' );
		wp_delete_site( $this->site_id );

		restore_error_handler();

		$this->assertCount( 1, $alerts );
		$this->assertStringContainsString( "Group site {$this->site_id} lost its lead organizer (user $lead)", $alerts[0] );
	}

	/**
	 * Only super admins see the role in wp-admin's role pickers.
	 */
	public function test_only_super_admins_can_assign_the_role() {
		require_once ABSPATH . 'wp-admin/includes/user.php';

		switch_to_blog( $this->site_id );

		wp_set_current_user( $this->add_member( 'administrator' ) );
		$this->assertArrayNotHasKey( 'lead_organizer', get_editable_roles() );

		$super = $this->add_member( 'administrator' );

		$GLOBALS['super_admins'] = array( get_userdata( $super )->user_login ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( $super );
		$this->assertArrayHasKey( 'lead_organizer', get_editable_roles() );

		restore_current_blog();
	}
}
