<?php

defined( 'WPINC' ) || die();

require_once __DIR__ . '/trait-wordcamp-root-blog.php';

/**
 * Resetting an attendee's edit link.
 *
 * @group camptix
 */
class Test_CampTix_Reset_Edit_Token extends WP_UnitTestCase {
	use CampTix_Root_Blog_Fixture;

	/**
	 * Saving an attendee looks up the central site, so provision it.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::create_wordcamp_root_blog( $factory );
	}

	/**
	 * Remove the central site.
	 */
	public static function wpTearDownAfterClass() {
		self::delete_wordcamp_root_blog();
	}

	/**
	 * Remove the request data the tests set.
	 */
	public function tear_down() {
		$_POST = array();

		parent::tear_down();
	}

	/**
	 * Save an attendee as the given role, with the reset button pressed or not.
	 *
	 * @param string $role  User role.
	 * @param bool   $reset Whether the button was pressed.
	 *
	 * @return string The edit token after saving.
	 */
	protected function save_as( $role, $reset ) {
		global $camptix;

		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		$attendee_id = self::factory()->post->create( array( 'post_type' => 'tix_attendee' ) );
		update_post_meta( $attendee_id, 'tix_edit_token', 'oldtoken' );

		$_POST = array( '_wpnonce' => wp_create_nonce( 'update-post_' . $attendee_id ) );
		if ( $reset ) {
			$_POST['tix_reset_edit_token'] = '1';
		}

		$camptix->save_attendee_post( $attendee_id );

		return get_post_meta( $attendee_id, 'tix_edit_token', true );
	}

	/**
	 * The button gives an organizer a new token.
	 */
	public function test_organizer_can_reset_the_token() {
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $this->save_as( 'administrator', true ) );
	}

	/**
	 * A plain save, or a user who can't manage attendees, keeps the token.
	 */
	public function test_token_is_kept_otherwise() {
		$this->assertSame( 'oldtoken', $this->save_as( 'administrator', false ) );
		$this->assertSame( 'oldtoken', $this->save_as( 'editor', true ) );
	}
}
