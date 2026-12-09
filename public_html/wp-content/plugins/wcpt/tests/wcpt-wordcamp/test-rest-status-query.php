<?php

namespace WordCamp\WCPT\Tests;
use WP_REST_Request;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * Which statuses the `wordcamps` collection may be queried by.
 *
 * @group wcpt
 */
class Test_REST_Status_Query extends WP_UnitTestCase {
	/**
	 * Reset the subroles global.
	 */
	public function set_up() {
		parent::set_up();

		$GLOBALS['wcorg_subroles'] = array();
		set_current_screen( 'front' );
	}

	/**
	 * Leave the global clean for whatever runs next.
	 */
	public function tear_down() {
		$GLOBALS['wcorg_subroles'] = array();

		parent::tear_down();
	}

	/**
	 * Query the collection by status.
	 *
	 * @param string $status The status.
	 *
	 * @return \WP_REST_Response
	 */
	protected function query( $status ) {
		$request = new WP_REST_Request( 'GET', '/wp/v2/wordcamps' );
		$request->set_param( 'status', $status );

		return rest_do_request( $request );
	}

	/**
	 * A Contributor on Central edits their own applications, but does not wrangle them.
	 *
	 * @covers WordCamp_REST_WordCamps_Controller::sanitize_post_statuses
	 */
	public function test_contributor_cannot_query_statuses_that_are_not_public() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );

		$this->assertTrue( current_user_can( 'edit_wordcamps' ), 'The fixture cannot edit WordCamps.' );

		$response = $this->query( 'wcpt-needs-vetting' );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_forbidden_status', $response->get_data()['data']['details']['status']['code'] );
	}

	/**
	 * @covers WordCamp_REST_WordCamps_Controller::sanitize_post_statuses
	 */
	public function test_wrangler_can_query_statuses_that_are_not_public() {
		$wrangler = self::factory()->user->create( array( 'role' => 'contributor' ) );

		$GLOBALS['wcorg_subroles'] = array( $wrangler => array( 'wordcamp_wrangler' ) );
		wp_set_current_user( $wrangler );

		$this->assertSame( 200, $this->query( 'wcpt-needs-vetting' )->get_status() );
	}

	/**
	 * A Central administrator sees every application in wp-admin too.
	 *
	 * @covers WordCamp_REST_WordCamps_Controller::sanitize_post_statuses
	 */
	public function test_administrator_can_query_statuses_that_are_not_public() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( 200, $this->query( 'wcpt-needs-vetting' )->get_status() );
	}

	/**
	 * An empty status means the public ones, on any screen.
	 *
	 * @covers WordCamp_REST_WordCamps_Controller::sanitize_post_statuses
	 */
	public function test_empty_status_means_the_public_statuses() {
		self::factory()->post->create( array(
			'post_type'   => WCPT_POST_TYPE_ID,
			'post_status' => 'wcpt-needs-vetting',
		) );
		self::factory()->post->create( array(
			'post_type'   => WCPT_POST_TYPE_ID,
			'post_status' => 'wcpt-scheduled',
		) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		set_current_screen( 'edit-wordcamp' );

		$response = $this->query( '' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, (int) $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * @covers WordCamp_REST_WordCamps_Controller::sanitize_post_statuses
	 */
	public function test_anyone_can_query_public_statuses() {
		$this->assertSame( 200, $this->query( 'wcpt-scheduled' )->get_status(), 'Logged out.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );

		$this->assertSame( 200, $this->query( 'wcpt-scheduled' )->get_status(), 'As a Contributor.' );
	}
}
