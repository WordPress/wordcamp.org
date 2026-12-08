<?php

namespace WordCamp\Budgets\Tests;

use WordCamp_Budgets;
use WP_Query;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * Tests for which budget rows an admin list query returns.
 *
 * @group budgets
 */
class Test_List_Scope extends WP_UnitTestCase {

	/**
	 * Run list queries as an admin screen.
	 */
	public function set_up() {
		parent::set_up();

		set_current_screen( 'edit-post' );
		new WordCamp_Budgets();
	}

	/**
	 * Restore the main query and the screen.
	 */
	public function tear_down() {
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the main query.
		set_current_screen( 'front' );

		parent::tear_down();
	}

	/**
	 * Run a main admin query for vendor payments.
	 *
	 * @param array $query_vars Extra query vars.
	 *
	 * @return int[] The post IDs returned.
	 */
	protected function list_payment_requests( $query_vars ) {
		$query = new WP_Query();

		$GLOBALS['wp_the_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tear_down().

		$query->query(
			array_merge(
				array(
					'post_type'   => 'wcp_payment_request',
					'post_status' => 'draft',
				),
				$query_vars
			)
		);

		return wp_list_pluck( $query->posts, 'ID' );
	}

	/**
	 * Create a draft vendor payment as its requester.
	 *
	 * @return int The post ID.
	 */
	protected function create_request() {
		$requester = self::factory()->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $requester );

		return self::factory()->post->create(
			array(
				'post_type'   => 'wcp_payment_request',
				'post_status' => 'draft',
				'post_author' => $requester,
			)
		);
	}

	/**
	 * @return array
	 */
	public function data_post_id_query_vars() {
		return array(
			'p'             => array( 'p' ),
			'page_id'       => array( 'page_id' ),
			'attachment_id' => array( 'attachment_id' ),
			'subpost_id'    => array( 'subpost_id' ),
		);
	}

	/**
	 * A user without access to the Budget screens gets no rows, even when the request names one.
	 *
	 * @dataProvider data_post_id_query_vars
	 *
	 * @param string $query_var The query var carrying the ID.
	 */
	public function test_a_post_id_in_the_request_lists_nothing_without_access( $query_var ) {
		$request = $this->create_request();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );

		$this->assertFalse( current_user_can( WordCamp_Budgets::VIEWER_CAP ), 'The fixture can access the Budget screens.' );
		$this->assertSame( array(), $this->list_payment_requests( array( $query_var => $request ) ) );
	}

	/**
	 * A user with access still gets the row.
	 */
	public function test_a_post_id_in_the_request_lists_the_row_with_access() {
		$request = $this->create_request();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( array( $request ), $this->list_payment_requests( array( 'subpost_id' => $request ) ) );
	}
}
