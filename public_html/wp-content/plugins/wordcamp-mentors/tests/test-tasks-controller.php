<?php

namespace WordCamp\Mentors\Tests;

use WP_REST_Request;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * Tests for the REST API controller of the Planning Checklist's tasks.
 *
 * @group mentors
 */
class Test_Tasks_Controller extends WP_UnitTestCase {
	/**
	 * Log in as someone who can use the checklist.
	 */
	public function set_up() {
		parent::set_up();

		// The Groups suite loads this for every site, but it only runs on the Groups network in production.
		remove_filter( 'map_meta_cap', 'WordCamp\Groups\GatherPress_Tweaks\restrict_switch_themes' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Create a task that was last modified a while ago.
	 *
	 * @param int $age Seconds since the task was modified.
	 *
	 * @return int
	 */
	protected function create_task( $age ) {
		global $wpdb;

		$task_id = self::factory()->post->create( array(
			'post_type'   => 'wcm_task',
			'post_status' => 'wcm_task_incomplete',
		) );

		$modified_gmt = gmdate( 'Y-m-d H:i:s', time() - $age );

		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => get_date_from_gmt( $modified_gmt ),
				'post_modified_gmt' => $modified_gmt,
			),
			array( 'ID' => $task_id )
		);
		clean_post_cache( $task_id );

		return $task_id;
	}

	/**
	 * Request the list of tasks.
	 *
	 * @param array $params Query parameters.
	 *
	 * @return \WP_REST_Response
	 */
	protected function get_tasks( $params = array() ) {
		$request = new WP_REST_Request( 'GET', '/wp/v2/wcm_task' );
		$request->set_query_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * Only the recently modified tasks should be returned, whatever the site's timezone is.
	 *
	 * @dataProvider data_timezones
	 *
	 * @param string $timezone The site's timezone.
	 */
	public function test_modified_within( $timezone ) {
		update_option( 'timezone_string', $timezone );

		$old    = $this->create_task( 10 * MINUTE_IN_SECONDS );
		$recent = $this->create_task( MINUTE_IN_SECONDS );

		$this->assertEqualSets( array( $old, $recent ), wp_list_pluck( $this->get_tasks()->get_data(), 'id' ) );
		$this->assertSame(
			array( $recent ),
			wp_list_pluck( $this->get_tasks( array( 'modified_within' => 120 ) )->get_data(), 'id' )
		);
	}

	/**
	 * Data for `test_modified_within()`.
	 *
	 * @return array
	 */
	public function data_timezones() {
		return array(
			'UTC'          => array( 'UTC' ),
			'ahead of UTC' => array( 'Asia/Tokyo' ),
			'behind UTC'   => array( 'America/Los_Angeles' ),
		);
	}

	/**
	 * Changing an old task's status should bring it back into the recent ones, with who changed it.
	 */
	public function test_modified_within_includes_updated_task() {
		$task_id = $this->create_task( DAY_IN_SECONDS );

		$this->assertSame( array(), $this->get_tasks( array( 'modified_within' => 120 ) )->get_data() );

		$request = new WP_REST_Request( 'PATCH', "/wp/v2/wcm_task/$task_id" );
		$request->set_body_params( array( 'status' => 'wcm_task_complete' ) );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		$tasks = $this->get_tasks( array( 'modified_within' => 120 ) )->get_data();

		$this->assertSame( array( $task_id ), wp_list_pluck( $tasks, 'id' ) );
		$this->assertSame( 'wcm_task_complete', $tasks[0]['status'] );
		$this->assertSame( wp_get_current_user()->user_login, $tasks[0]['lastModifier'] );
	}

	/**
	 * The recent tasks need the same permission as the full list.
	 */
	public function test_modified_within_requires_permission() {
		$this->create_task( MINUTE_IN_SECONDS );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->get_tasks( array( 'modified_within' => 120 ) )->get_status() );
	}

	/**
	 * A window that isn't a positive number should be rejected, rather than returning the wrong tasks.
	 */
	public function test_modified_within_is_validated() {
		$this->assertSame( 400, $this->get_tasks( array( 'modified_within' => 0 ) )->get_status() );
		$this->assertSame( 400, $this->get_tasks( array( 'modified_within' => 'soon' ) )->get_status() );
	}
}
