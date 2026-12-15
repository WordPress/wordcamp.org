<?php

defined( 'WPINC' ) || die();

require_once __DIR__ . '/trait-wordcamp-root-blog.php';

/**
 * Who can change an attendee's status from the edit screens.
 *
 * @covers CampTix_Plugin::keep_attendee_status_on_edit_screens
 */
class Test_CampTix_Attendee_Status extends WP_UnitTestCase {
	use CampTix_Root_Blog_Fixture;

	/**
	 * @var int
	 */
	protected $attendee_id;

	/**
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::create_wordcamp_root_blog( $factory );
	}

	/**
	 * Tears down the shared fixtures created in wpSetUpBeforeClass().
	 */
	public static function wpTearDownAfterClass() {
		self::delete_wordcamp_root_blog();
	}

	/**
	 * A pending attendee, and a site administrator who is not a network admin.
	 */
	public function set_up() {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->attendee_id = self::factory()->post->create( array(
			'post_type'   => 'tix_attendee',
			'post_status' => 'pending',
		) );
	}

	/**
	 * Reset the request.
	 */
	public function tear_down() {
		unset( $_REQUEST['action'], $_REQUEST['bulk_edit'] );

		parent::tear_down();
	}

	/**
	 * Save the attendee with a new status, as the given screen would.
	 *
	 * @param string $action The `action` the screen sends, or '' for none.
	 * @param string $status The status sent.
	 */
	protected function save_status( $action, $status ) {
		if ( $action ) {
			$_REQUEST['action'] = $action;
		}

		wp_update_post( array(
			'ID'          => $this->attendee_id,
			'post_status' => $status,
		) );

		clean_post_cache( $this->attendee_id );

		return get_post_status( $this->attendee_id );
	}

	/**
	 * The edit screen, Quick Edit and autosave keep the status for a site administrator.
	 *
	 * @dataProvider data_edit_screen_actions
	 *
	 * @param string $action The `action` the screen sends.
	 */
	public function test_edit_screens_keep_status_for_site_admin( $action ) {
		$this->assertFalse( current_user_can( 'manage_sites' ) );

		$this->assertSame( 'pending', $this->save_status( $action, 'publish' ) );
	}

	/**
	 * The save actions of the edit screens.
	 *
	 * @return array
	 */
	public function data_edit_screen_actions() {
		return array(
			'edit screen' => array( 'editpost' ),
			'quick edit'  => array( 'inline-save' ),
			'autosave'    => array( 'heartbeat' ),
		);
	}

	/**
	 * Bulk Edit keeps the status for a site administrator.
	 */
	public function test_bulk_edit_keeps_status_for_site_admin() {
		$_REQUEST['bulk_edit'] = 'Update';

		$this->assertSame( 'pending', $this->save_status( 'edit', 'publish' ) );
	}

	/**
	 * A network admin can change the status from the edit screen.
	 */
	public function test_edit_screen_changes_status_for_network_admin() {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );

		$this->assertSame( 'publish', $this->save_status( 'editpost', 'publish' ) );
	}

	/**
	 * Status changes outside the edit screens, like payments and refunds, go through.
	 */
	public function test_other_paths_change_status() {
		$this->assertSame( 'publish', $this->save_status( '', 'publish' ) );
		$this->assertSame( 'refund', $this->save_status( '', 'refund' ) );
	}

	/**
	 * Trashing still works for a site administrator.
	 */
	public function test_trash_is_not_affected() {
		wp_trash_post( $this->attendee_id );
		clean_post_cache( $this->attendee_id );

		$this->assertSame( 'trash', get_post_status( $this->attendee_id ) );
	}
}
