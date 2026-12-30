<?php

namespace WordCamp\Budgets_Dashboard\Tests;

use Payment_Requests_Dashboard;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name can't be a placeholder.

/**
 * Tests for rebuilding the payments index.
 *
 * @group budgets-dashboard
 */
class Test_Payments_Index extends WP_UnitTestCase {
	/**
	 * @var int
	 */
	protected static $user_id;

	/**
	 * @var int[]
	 */
	protected static $request_ids;

	/**
	 * Set up shared fixtures for these tests.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		// `WCP_Payment_Request::save_payment()` needs a current user to log who made the change.
		self::$user_id = $factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( self::$user_id );

		self::$request_ids = $factory->post->create_many( 3, array( 'post_type' => 'wcp_payment_request' ) );

		Payment_Requests_Dashboard::upgrade(); // Create index table.
	}

	/**
	 * Start each test with an index that matches the requests.
	 */
	public function set_up() {
		global $wpdb;

		parent::set_up();

		wp_set_current_user( self::$user_id );

		$table_name = Payment_Requests_Dashboard::get_table_name();
		$wpdb->query( "DELETE FROM {$table_name}" );

		Payment_Requests_Dashboard::aggregate();
	}

	/**
	 * Get the index entry IDs for a request on the current site.
	 */
	protected function get_entry_ids( int $post_id ): array {
		global $wpdb;

		$table_name = Payment_Requests_Dashboard::get_table_name();

		return $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM {$table_name} WHERE blog_id = %d AND post_id = %d",
			get_current_blog_id(),
			$post_id
		) );
	}

	/**
	 * @covers Payment_Requests_Dashboard::aggregate
	 */
	public function test_rows_stay_searchable_during_a_rebuild(): void {
		global $wpdb;

		$table_name = Payment_Requests_Dashboard::get_table_name();
		$before     = array_map( array( $this, 'get_entry_ids' ), self::$request_ids );
		$counts     = array();

		// Count the rows each time the rebuild is about to write one.
		$count_rows = function ( $query ) use ( $wpdb, $table_name, &$counts, &$count_rows ) {
			if ( preg_match( "/^(INSERT INTO|UPDATE) `{$table_name}`/", $query ) ) {
				remove_filter( 'query', $count_rows );
				$counts[] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" );
				add_filter( 'query', $count_rows );
			}

			return $query;
		};

		add_filter( 'query', $count_rows );
		Payment_Requests_Dashboard::aggregate();
		remove_filter( 'query', $count_rows );

		$this->assertSame( array( 3, 3, 3 ), $counts );
		$this->assertSame( $before, array_map( array( $this, 'get_entry_ids' ), self::$request_ids ) );
	}

	/**
	 * @covers Payment_Requests_Dashboard::aggregate
	 */
	public function test_rebuild_adds_missing_rows_and_removes_stale_ones(): void {
		global $wpdb;

		$table_name                             = Payment_Requests_Dashboard::get_table_name();
		list( $missing, $duplicated, $trashed ) = self::$request_ids;

		$wpdb->delete( $table_name, array( 'post_id' => $missing ) );
		$wpdb->insert( $table_name, Payment_Requests_Dashboard::prepare_for_index( $duplicated ) );
		wp_trash_post( $trashed );

		Payment_Requests_Dashboard::aggregate();

		$this->assertCount( 1, $this->get_entry_ids( $missing ) );
		$this->assertCount( 1, $this->get_entry_ids( $duplicated ) );
		$this->assertCount( 0, $this->get_entry_ids( $trashed ) );
	}

	/**
	 * @covers Payment_Requests_Dashboard::aggregate
	 */
	public function test_rebuild_keeps_rows_added_while_it_runs(): void {
		global $wpdb;

		$table_name = Payment_Requests_Dashboard::get_table_name();
		$new_post   = 999999;

		// Stand in for a request that's saved after the rebuild has started.
		$add_row = function ( $query ) use ( $wpdb, $table_name, $new_post, &$add_row ) {
			if ( str_starts_with( $query, "UPDATE `{$table_name}`" ) ) {
				remove_filter( 'query', $add_row );
				$wpdb->insert(
					$table_name,
					array(
						'blog_id'  => get_current_blog_id(),
						'post_id'  => $new_post,
						'keywords' => '',
					)
				);
			}

			return $query;
		};

		add_filter( 'query', $add_row );
		Payment_Requests_Dashboard::aggregate();

		$this->assertCount( 1, $this->get_entry_ids( $new_post ) );
	}
}
