<?php

namespace WordCamp\List_Screens\Tests;
use WP_UnitTestCase;
use WPDieException;

defined( 'WPINC' ) || die();

/**
 * @group mu-plugins
 * @group list-screens
 */
class Test_List_Screens extends WP_UnitTestCase {
	/**
	 * Leave the request clean for whatever runs next.
	 */
	public function tear_down() {
		unset( $_GET['post_type'], $_POST['post_type'], $_REQUEST['post_type'], $GLOBALS['hook_suffix'] );
		set_current_screen( 'front' );

		parent::tear_down();
	}

	/**
	 * Load the posts list screen the way `wp-admin/admin.php` does.
	 *
	 * @param array $get  The query string.
	 * @param array $post The request body.
	 */
	protected function load_list_screen( $get, $post = array() ) {
		$_GET     = array_merge( $_GET, $get );
		$_POST    = array_merge( $_POST, $post );
		$_REQUEST = array_merge( $_REQUEST, $get, $post );

		$GLOBALS['hook_suffix'] = 'edit.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Stands in for the request's own script, unset in tear_down().
		set_current_screen();
		do_action( 'load-edit.php' );
	}

	/**
	 * @covers WordCamp\List_Screens\require_screen_post_type
	 */
	public function test_list_loads_for_its_post_type() {
		$this->load_list_screen( array( 'post_type' => 'page' ) );

		$this->assertSame( 'page', get_current_screen()->post_type );
	}

	/**
	 * @covers WordCamp\List_Screens\require_screen_post_type
	 */
	public function test_list_loads_without_a_post_type() {
		$this->load_list_screen( array() );

		$this->assertSame( 'post', get_current_screen()->post_type );
	}

	/**
	 * @covers WordCamp\List_Screens\require_screen_post_type
	 */
	public function test_list_refuses_a_different_post_type_in_the_body() {
		$this->expectException( WPDieException::class );

		$this->load_list_screen( array( 'post_type' => 'page' ), array( 'post_type' => 'post' ) );
	}

	/**
	 * @covers WordCamp\List_Screens\require_screen_post_type
	 */
	public function test_list_loads_with_the_same_post_type_in_the_body() {
		$this->load_list_screen( array( 'post_type' => 'page' ), array( 'post_type' => 'page' ) );

		$this->assertSame( 'page', get_current_screen()->post_type );
	}
}
