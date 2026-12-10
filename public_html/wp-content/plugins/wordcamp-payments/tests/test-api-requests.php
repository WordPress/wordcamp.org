<?php

namespace WordCamp\Budgets\Tests;

use IXR_Error;
use WCP_Payment_Request;
use WordCamp\Budgets\Reimbursement_Requests;
use WordCamp\Budgets\Sponsor_Invoices;
use WPDieException;
use WP_UnitTestCase;
use wp_xmlrpc_server;

defined( 'WPINC' ) || die();

/**
 * Budget requests over XML-RPC and the REST API.
 *
 * The request post types, and the rules on who may change a request, load in the admin only. XML-RPC and REST API
 * requests don't load them, so these tests take them away first, as such a request would see it.
 *
 * @group budgets
 */
class Test_API_Requests extends WP_UnitTestCase {
	/** @var int A camp organizer: an Editor, who filed the requests. */
	protected static $organizer;

	/** @var int An Author on the camp's site. */
	protected static $author;

	/** @var int A network admin, who approved them. */
	protected static $network_admin;

	/** @var int[] An approved request of each type, keyed by post type. */
	protected static $requests = array();

	/** @var string[] The status each request was left in, keyed by post type. */
	protected static $statuses = array();

	/** @var int An ordinary blog post. */
	protected static $blog_post;

	/** @var array The registered post types, before a test took the budget ones away. */
	private $post_types;

	/**
	 * Create the users and their requests.
	 *
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		global $wpdb;

		self::$organizer     = $factory->user->create( array(
			'role'       => 'editor',
			'user_login' => 'xmlrpc-organizer',
			'user_pass'  => 'xmlrpc-organizer',
		) );
		self::$author        = $factory->user->create( array(
			'role'       => 'author',
			'user_login' => 'xmlrpc-author',
			'user_pass'  => 'xmlrpc-author',
		) );
		self::$network_admin = $factory->user->create( array(
			'role'       => 'administrator',
			'user_login' => 'xmlrpc-network-admin',
			'user_pass'  => 'xmlrpc-network-admin',
		) );

		self::$statuses = array(
			Reimbursement_Requests\POST_TYPE => 'wcb-approved',
			WCP_Payment_Request::POST_TYPE   => 'wcb-approved',
			Sponsor_Invoices\POST_TYPE       => 'wcbsi_approved',
		);

		foreach ( self::$statuses as $post_type => $status ) {
			$request_id = $factory->post->create( array(
				'post_author' => self::$organizer,
				'post_title'  => 'Venue deposit',
			) );

			// Filing and approving aren't under test, so skip the screens that do them.
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_type'   => $post_type,
					'post_status' => $status,
				),
				array( 'ID' => $request_id )
			);
			clean_post_cache( $request_id );

			self::$requests[ $post_type ] = $request_id;
		}

		self::$blog_post = $factory->post->create( array(
			'post_author' => self::$organizer,
			'post_title'  => 'Call for speakers',
		) );
	}

	/**
	 * Name the network admin.
	 */
	public function set_up() {
		parent::set_up();

		$GLOBALS['super_admins'] = array( 'xmlrpc-network-admin' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Unset in tear_down().
		$this->post_types        = $GLOBALS['wp_post_types'];
	}

	/**
	 * Put the post types back. The hooks are restored by the parent.
	 */
	public function tear_down() {
		$GLOBALS['wp_post_types'] = $this->post_types; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring it.
		unset( $GLOBALS['super_admins'] );

		parent::tear_down();
	}

	/**
	 * Take away what only the admin loads: the request post types and their capability rules.
	 */
	private function leave_out_admin_files() {
		foreach ( array_keys( self::$requests ) as $post_type ) {
			unset( $GLOBALS['wp_post_types'][ $post_type ] );
		}

		remove_filter( 'map_meta_cap', array( $GLOBALS['wcp_payment_request'], 'modify_capabilities' ) );
		remove_filter( 'map_meta_cap', 'WordCamp\Budgets\Reimbursement_Requests\modify_capabilities' );
		remove_filter( 'map_meta_cap', 'WordCamp\Budgets\Sponsor_Invoices\modify_capabilities' );
	}

	/**
	 * Build the server for a request that hasn't loaded the admin-only budget files.
	 *
	 * @return wp_xmlrpc_server
	 */
	private function get_xmlrpc_server() {
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';

		$this->leave_out_admin_files();

		return new wp_xmlrpc_server();
	}

	/**
	 * An unattached file the Author uploaded.
	 *
	 * @return int
	 */
	private function create_authors_file() {
		return self::factory()->attachment->create( array(
			'post_author'    => self::$author,
			'post_title'     => 'Venue photo',
			'post_mime_type' => 'image/jpeg',
			'file'           => 'venue-photo.jpg',
		) );
	}

	/**
	 * Every budget post type.
	 *
	 * @return array
	 */
	public function data_budget_post_types() {
		return array(
			'reimbursement request'  => array( Reimbursement_Requests\POST_TYPE ),
			'vendor payment request' => array( WCP_Payment_Request::POST_TYPE ),
			'sponsor invoice'        => array( Sponsor_Invoices\POST_TYPE ),
		);
	}

	/**
	 * Neither the organizer nor a network admin can read, edit, publish or delete a budget request there.
	 *
	 * @dataProvider data_budget_post_types
	 *
	 * @param string $post_type
	 */
	public function test_budget_requests_are_left_out( $post_type ) {
		// Core notes a capability check on a post of a type that isn't registered.
		$this->setExpectedIncorrectUsage( 'map_meta_cap' );

		$server     = $this->get_xmlrpc_server();
		$request_id = self::$requests[ $post_type ];

		foreach ( array( 'xmlrpc-organizer', 'xmlrpc-network-admin' ) as $login ) {
			$calls = array(
				'wp.getPost'     => $server->wp_getPost( array( 1, $login, $login, $request_id ) ),
				'mt.publishPost' => $server->mt_publishPost( array( $request_id, $login, $login ) ),
				'wp.deletePost'  => $server->wp_deletePost( array( 1, $login, $login, $request_id ) ),
			);

			foreach ( $calls as $method => $result ) {
				$this->assertInstanceOf( IXR_Error::class, $result, "$method as $login" );
				$this->assertSame( 401, $result->code, "$method as $login" );
			}
		}

		wp_set_current_user( self::$organizer );

		foreach ( array( 'read_post', 'read_page', 'edit_post', 'edit_page', 'delete_post', 'delete_page', 'publish_post' ) as $capability ) {
			$this->assertFalse( current_user_can( $capability, $request_id ), $capability );
		}

		$request = get_post( $request_id );

		$this->assertSame( 'Venue deposit', $request->post_title );
		$this->assertSame( self::$statuses[ $post_type ], $request->post_status );
	}

	/**
	 * `wp.editPost` is refused on a budget request.
	 *
	 * @dataProvider data_budget_post_types
	 *
	 * @param string $post_type
	 */
	public function test_budget_requests_are_not_edited( $post_type ) {
		$server     = $this->get_xmlrpc_server();
		$request_id = self::$requests[ $post_type ];

		try {
			$server->wp_editPost( array( 1, 'xmlrpc-organizer', 'xmlrpc-organizer', $request_id, array( 'post_title' => 'Changed' ) ) );
			$this->fail( 'The request was edited.' );
		} catch ( WPDieException $exception ) {
			$this->assertSame( 'Sorry, you are not allowed to edit this post.', $exception->getMessage() );
		}

		$this->assertSame( 'Venue deposit', get_post( $request_id )->post_title );
	}

	/**
	 * A budget request's autosave is left out with it.
	 *
	 * @dataProvider data_budget_post_types
	 *
	 * @param string $post_type
	 */
	public function test_budget_request_autosaves_are_left_out( $post_type ) {
		$request_id  = self::$requests[ $post_type ];
		$autosave_id = self::factory()->post->create( array(
			'post_type'   => 'revision',
			'post_status' => 'inherit',
			'post_parent' => $request_id,
			'post_name'   => "$request_id-autosave-v1",
			'post_title'  => 'Venue deposit, edited',
			'post_author' => self::$organizer,
		) );

		// Core notes a capability check on a post of a type that isn't registered.
		$this->setExpectedIncorrectUsage( 'map_meta_cap' );

		$server = $this->get_xmlrpc_server();
		$result = $server->wp_getPost( array( 1, 'xmlrpc-organizer', 'xmlrpc-organizer', $autosave_id ) );

		$this->assertInstanceOf( IXR_Error::class, $result );
		$this->assertSame( 401, $result->code );

		$this->expectException( WPDieException::class );
		$server->wp_editPost( array( 1, 'xmlrpc-organizer', 'xmlrpc-organizer', $autosave_id, array( 'post_title' => 'Changed' ) ) );
	}

	/**
	 * A file can't be moved onto a budget request over XML-RPC.
	 *
	 * @dataProvider data_budget_post_types
	 *
	 * @param string $post_type
	 */
	public function test_files_are_not_moved_onto_budget_requests_over_xmlrpc( $post_type ) {
		$file_id = $this->create_authors_file();
		$server  = $this->get_xmlrpc_server();

		$server->wp_editPost( array( 1, 'xmlrpc-author', 'xmlrpc-author', $file_id, array( 'post_parent' => self::$requests[ $post_type ] ) ) );

		$this->assertSame( 0, wp_get_post_parent_id( $file_id ) );
		$this->assertFalse( \WordCamp\Budgets\Privacy\is_budget_file( $file_id ) );
	}

	/**
	 * Neither the organizer nor a network admin can work with a budget request through the REST API.
	 *
	 * @dataProvider data_budget_post_types
	 *
	 * @param string $post_type
	 */
	public function test_budget_requests_are_left_out_of_rest( $post_type ) {
		// Core notes a capability check on a post of a type that isn't registered.
		$this->setExpectedIncorrectUsage( 'map_meta_cap' );

		$request_id = self::$requests[ $post_type ];
		$this->leave_out_admin_files();

		wp_set_current_user( self::$organizer );

		$upload = new \WP_REST_Request( 'POST', '/wp/v2/media' );
		$upload->set_param( 'post', $request_id );
		$upload->set_header( 'Content-Type', 'image/jpeg' );
		$upload->set_header( 'Content-Disposition', 'attachment; filename=receipt.jpg' );
		$upload->set_body( 'not really a photo' );

		$response = rest_do_request( $upload );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_cannot_edit', $response->get_data()['code'] );

		foreach ( array( self::$organizer, self::$network_admin ) as $user_id ) {
			wp_set_current_user( $user_id );
			add_filter( 'wp_is_rest_endpoint', '__return_true' );

			foreach ( array( 'read_post', 'edit_post', 'delete_post', 'publish_post' ) as $capability ) {
				$this->assertFalse( current_user_can( $capability, $request_id ), "$capability for user $user_id" );
			}

			remove_filter( 'wp_is_rest_endpoint', '__return_true' );
		}
	}

	/**
	 * A file can't be moved onto a budget request through the REST API.
	 *
	 * @dataProvider data_budget_post_types
	 *
	 * @param string $post_type
	 */
	public function test_files_are_not_moved_onto_budget_requests_over_rest( $post_type ) {
		$file_id = $this->create_authors_file();
		$this->leave_out_admin_files();

		wp_set_current_user( self::$author );

		$update = new \WP_REST_Request( 'POST', "/wp/v2/media/$file_id" );
		$update->set_param( 'post', self::$requests[ $post_type ] );

		$response = rest_do_request( $update );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, wp_get_post_parent_id( $file_id ) );
		$this->assertFalse( \WordCamp\Budgets\Privacy\is_budget_file( $file_id ) );
	}

	/**
	 * Other posts are still available over XML-RPC.
	 */
	public function test_other_posts_are_unaffected() {
		$server = $this->get_xmlrpc_server();
		$post   = $server->wp_getPost( array( 1, 'xmlrpc-organizer', 'xmlrpc-organizer', self::$blog_post ) );

		$this->assertIsArray( $post );
		$this->assertSame( 'Call for speakers', $post['post_title'] );

		$this->assertTrue( $server->wp_editPost( array( 1, 'xmlrpc-organizer', 'xmlrpc-organizer', self::$blog_post, array( 'post_title' => 'Call for volunteers' ) ) ) );
		$this->assertSame( 'Call for volunteers', get_post( self::$blog_post )->post_title );

		$this->assertTrue( $server->wp_deletePost( array( 1, 'xmlrpc-organizer', 'xmlrpc-organizer', self::$blog_post ) ) );
	}

	/**
	 * Requests outside XML-RPC keep the admin's rules.
	 */
	public function test_admin_rules_are_unaffected() {
		wp_set_current_user( self::$network_admin );

		foreach ( self::$requests as $request_id ) {
			$this->assertTrue( current_user_can( 'edit_post', $request_id ) );
			$this->assertTrue( current_user_can( 'delete_post', $request_id ) );
		}
	}
}
