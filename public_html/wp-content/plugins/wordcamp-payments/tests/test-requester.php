<?php

namespace WordCamp\Budgets\Tests;

use WP_UnitTestCase;
use WordCamp_Budgets;

defined( 'WPINC' ) || die();

/**
 * Who a vendor payment or reimbursement request belongs to after it is saved.
 *
 * @group budgets
 */
class Test_Requester extends WP_UnitTestCase {
	/**
	 * The organizer who made the requests.
	 *
	 * @var int
	 */
	protected static $requester_id;

	/**
	 * An Editor on the same site.
	 *
	 * @var int
	 */
	protected static $editor_id;

	/**
	 * A trusted deputy.
	 *
	 * @var int
	 */
	protected static $deputy_id;

	/**
	 * A super admin.
	 *
	 * @var int
	 */
	protected static $super_admin_id;

	/**
	 * Create the shared users.
	 *
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$requester_id   = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$editor_id      = $factory->user->create( array( 'role' => 'editor' ) );
		self::$deputy_id      = $factory->user->create( array( 'role' => 'subscriber' ) );
		self::$super_admin_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Hook the plugin up the way `bootstrap.php` does in the admin.
	 *
	 * The `save_post` handlers check a nonce and `wp_die()` without one, so they're detached. `WP_UnitTestCase`
	 * restores the hooks after each test.
	 */
	public function set_up() {
		parent::set_up();

		$GLOBALS['trusted_deputies'] = array( self::$deputy_id );                                     // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Unset in tear_down().
		$GLOBALS['super_admins']     = array( get_userdata( self::$super_admin_id )->user_login ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Unset in tear_down().

		new WordCamp_Budgets();

		remove_action( 'save_post', 'WordCamp\Budgets\Reimbursement_Requests\save_request', 10 );
		remove_action( 'save_post', 'WordCamp\Budgets\Sponsor_Invoices\save_invoice', 10 );
		remove_action( 'save_post', array( $GLOBALS['wcp_payment_request'], 'save_payment' ), 10 );

		require_once ABSPATH . 'wp-admin/includes/post.php';
	}

	/**
	 * Drop the deputy and super admin lists set in `set_up()`, and the request.
	 */
	public function tear_down() {
		unset( $GLOBALS['trusted_deputies'], $GLOBALS['super_admins'], $GLOBALS['post'], $_REQUEST['bulk_edit'] );

		parent::tear_down();
	}

	/**
	 * A stored request, made by the requester.
	 *
	 * @param string $post_type The request post type.
	 * @param string $status    The request status.
	 *
	 * @return int
	 */
	protected function create_request( $post_type, $status = 'draft' ) {
		return self::factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => $status,
				'post_author' => self::$requester_id,
				'post_title'  => 'Venue deposit',
			)
		);
	}

	/**
	 * Save a request through the edit screen's handler, naming another author.
	 *
	 * @param int      $post_id   The request.
	 * @param int|null $author_id The author the form names, or null for a form with no author field.
	 */
	protected function save_with_author( $post_id, $author_id ) {
		$post = get_post( $post_id );
		$form = array(
			'post_ID'              => $post_id,
			'post_type'            => $post->post_type,
			'post_title'           => $post->post_title,
			'post_status'          => $post->post_status,
			'original_post_status' => $post->post_status,
			'post_author_override' => $author_id,
			'user_ID'              => get_current_user_id(),
			'wcb-save-draft'       => 1,
		);

		edit_post( array_filter( $form, static fn( $value ) => null !== $value ) );
	}

	/**
	 * @return array
	 */
	public function data_request_types_and_editors() {
		$cases = array();

		foreach ( array( 'wcp_payment_request', 'wcb_reimbursement' ) as $post_type ) {
			foreach ( array( 'draft', 'wcb-incomplete' ) as $status ) {
				foreach ( array( 'editor', 'deputy' ) as $editor ) {
					$cases[ "$post_type, $status, $editor" ] = array( $post_type, $status, $editor );
				}
			}

			// Past draft, only network admins can edit a request.
			$cases[ "$post_type, wcb-pending-approval, deputy" ] = array( $post_type, 'wcb-pending-approval', 'deputy' );
		}

		return $cases;
	}

	/**
	 * Saving someone else's request keeps them as its author.
	 *
	 * @dataProvider data_request_types_and_editors
	 *
	 * @param string $post_type The request post type.
	 * @param string $status    The request status.
	 * @param string $editor    Which fixture saves it.
	 */
	public function test_saving_another_users_request_keeps_its_author( $post_type, $status, $editor ) {
		$request_id = $this->create_request( $post_type, $status );
		$editor_id  = 'editor' === $editor ? self::$editor_id : self::$deputy_id;

		wp_set_current_user( $editor_id );
		$this->assertTrue( current_user_can( 'edit_post', $request_id ), 'The fixture cannot edit the request.' );

		$this->save_with_author( $request_id, $editor_id );

		$this->assertSame( self::$requester_id, (int) get_post_field( 'post_author', $request_id ) );

		$GLOBALS['post'] = get_post( $request_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Unset in tear_down().
		$this->assertFalse( current_user_can( 'view_wordcamp_payment_details' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Granted in WordCamp_Budgets::user_can_view_payment_details().
	}

	/**
	 * Bulk edit keeps the author too.
	 *
	 * @dataProvider data_request_types
	 *
	 * @param string $post_type The request post type.
	 */
	public function test_bulk_edit_keeps_the_author( $post_type ) {
		$request_id = $this->create_request( $post_type );

		wp_set_current_user( self::$deputy_id );
		$_REQUEST['bulk_edit'] = 'Update';

		$result = bulk_edit_posts(
			array(
				'post_type'   => $post_type,
				'post'        => array( $request_id ),
				'post_author' => self::$deputy_id,
				'_status'     => -1,
			)
		);

		$this->assertContains( $request_id, $result['updated'], 'The bulk edit did not save the request.' );
		$this->assertSame( self::$requester_id, (int) get_post_field( 'post_author', $request_id ) );
	}

	/**
	 * A super admin can hand a request to someone else.
	 *
	 * @dataProvider data_request_types
	 *
	 * @param string $post_type The request post type.
	 */
	public function test_super_admin_can_change_the_author( $post_type ) {
		$request_id = $this->create_request( $post_type );

		wp_set_current_user( self::$super_admin_id );
		$this->assertTrue( is_super_admin(), 'The fixture is not a super admin.' );

		$this->save_with_author( $request_id, self::$editor_id );

		$this->assertSame( self::$editor_id, (int) get_post_field( 'post_author', $request_id ) );
	}

	/**
	 * A save with no author field, which core gives to the user saving, keeps the author, and so does a direct update.
	 *
	 * @dataProvider data_request_types
	 *
	 * @param string $post_type The request post type.
	 */
	public function test_saves_without_the_edit_form_keep_the_author( $post_type ) {
		$request_id = $this->create_request( $post_type );

		wp_set_current_user( self::$editor_id );

		$this->save_with_author( $request_id, null );
		$this->assertSame( self::$requester_id, (int) get_post_field( 'post_author', $request_id ), 'No author field.' );

		wp_update_post(
			array(
				'ID'          => $request_id,
				'post_author' => self::$editor_id,
			)
		);
		$this->assertSame( self::$requester_id, (int) get_post_field( 'post_author', $request_id ), 'Direct update.' );
	}

	/**
	 * The requester's own saves are unaffected.
	 *
	 * @dataProvider data_request_types
	 *
	 * @param string $post_type The request post type.
	 */
	public function test_requester_saves_keep_the_requester( $post_type ) {
		$request_id = $this->create_request( $post_type );

		wp_set_current_user( self::$requester_id );

		$this->save_with_author( $request_id, self::$requester_id );

		$this->assertSame( self::$requester_id, (int) get_post_field( 'post_author', $request_id ) );
	}

	/**
	 * Other post types are left alone.
	 */
	public function test_other_post_types_can_change_author() {
		$post_id = self::factory()->post->create( array( 'post_author' => self::$requester_id ) );

		wp_set_current_user( self::$editor_id );

		$this->save_with_author( $post_id, self::$editor_id );

		$this->assertSame( self::$editor_id, (int) get_post_field( 'post_author', $post_id ) );
	}

	/**
	 * @return array
	 */
	public function data_request_types() {
		return array(
			'vendor payment' => array( 'wcp_payment_request' ),
			'reimbursement'  => array( 'wcb_reimbursement' ),
		);
	}

	/**
	 * The requester is kept on every request, not only where the admin screens load.
	 */
	public function test_requester_is_kept_wherever_requests_are_saved() {
		$this->assertSame( 10, has_filter( 'wp_insert_post_data', 'WordCamp\Budgets\Privacy\keep_requester' ) );
	}
}
