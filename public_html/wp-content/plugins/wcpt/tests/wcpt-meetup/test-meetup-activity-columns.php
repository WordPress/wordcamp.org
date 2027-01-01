<?php

namespace WordCamp\WCPT\Tests;

use Meetup_Admin;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * Tests for the Meetup Tracker's Last Meetup and Number of Events columns.
 *
 * @group wcpt
 */
class Test_Meetup_Activity_Columns extends WP_UnitTestCase {
	/**
	 * Instance under test.
	 *
	 * @var Meetup_Admin
	 */
	protected $admin;

	/**
	 * Load an admin instance on the tracker list screen.
	 */
	public function set_up() {
		parent::set_up();

		$this->admin = new Meetup_Admin();
		set_current_screen( 'edit-wp_meetup' );
	}

	/**
	 * Restore the screen and remove the sort filter.
	 */
	public function tear_down() {
		set_current_screen( 'front' );
		remove_filter( 'posts_orderby', array( $this->admin, 'order_by_activity' ) );

		parent::tear_down();
	}

	/**
	 * Create a tracker record, optionally with meetup.com data.
	 *
	 * @param string $last  Last event date.
	 * @param int    $count Number of past events.
	 * @return int
	 */
	protected function create_tracker( $last = '', $count = null ) {
		$post_id = self::factory()->post->create( array( 'post_type' => 'wp_meetup' ) );

		if ( $last ) {
			update_post_meta( $post_id, 'Last meetup on', strtotime( $last ) );
			update_post_meta( $post_id, 'Number of past meetups', $count );
		}

		return $post_id;
	}

	/**
	 * Run the list table's query as the main query.
	 *
	 * @param string $orderby Column.
	 * @param string $order   Direction.
	 * @return int[]
	 */
	protected function get_sorted_ids( $orderby, $order ) {
		global $wp_the_query;

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- `is_main_query()` compares with this global.
		$previous     = $wp_the_query;
		$wp_the_query = new \WP_Query();
		$ids          = $wp_the_query->query(
			array(
				'post_type'   => 'wp_meetup',
				'post_status' => 'any',
				'fields'      => 'ids',
				'orderby'     => $orderby,
				'order'       => $order,
			)
		);
		$wp_the_query = $previous;
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited

		return $ids;
	}

	/**
	 * A group still on meetup.com shows the synced values.
	 */
	public function test_activity_comes_from_meetup_com_data() {
		$post_id = $this->create_tracker( '2026-03-04 12:00:00 UTC', 7 );

		$this->assertSame(
			array(
				'last_meetup'  => strtotime( '2026-03-04 12:00:00 UTC' ),
				'meetup_count' => 7,
			),
			Meetup_Admin::get_activity( $post_id )
		);
	}

	/**
	 * A record that was never synced has no values.
	 */
	public function test_activity_is_empty_without_data() {
		$this->assertSame(
			array(
				'last_meetup'  => '',
				'meetup_count' => '',
			),
			Meetup_Admin::get_activity( $this->create_tracker() )
		);
	}

	/**
	 * A group on GatherPress shows its site stats, not the older values.
	 */
	public function test_migrated_group_uses_its_site_stats() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Group sites need multisite.' );
		}

		self::factory()->network->create(
			array(
				'domain'     => 'events.wordpress.test',
				'path'       => '/group/',
				'network_id' => GROUPS_NETWORK_ID,
			)
		);
		$site_id = self::factory()->blog->create(
			array(
				'domain'     => 'events.wordpress.test',
				'path'       => '/group/joinville/',
				'network_id' => GROUPS_NETWORK_ID,
			)
		);
		update_site_meta(
			$site_id,
			Meetup_Admin::GROUP_STATS_KEY,
			array(
				'last_event_at'     => '2026-11-02 18:00:00',
				'past_events_count' => 12,
			)
		);

		$post_id = $this->create_tracker( '2025-01-01', 3 );
		update_post_meta( $post_id, Meetup_Admin::GROUP_SITE_ID_KEY, $site_id );

		$this->assertSame(
			array(
				'last_meetup'  => strtotime( '2026-11-02 18:00:00 UTC' ),
				'meetup_count' => 12,
			),
			Meetup_Admin::get_activity( $post_id )
		);
	}

	/**
	 * Both columns sort, with unknown values last.
	 */
	public function test_sorting_lists_records_without_data_last() {
		$older = $this->create_tracker( '2025-01-01', 40 );
		$none  = $this->create_tracker();
		$newer = $this->create_tracker( '2026-06-01', 2 );

		$this->assertSame( array( $newer, $older, $none ), $this->get_sorted_ids( 'last_meetup', 'DESC' ) );
		$this->assertSame( array( $older, $newer, $none ), $this->get_sorted_ids( 'last_meetup', 'ASC' ) );
		$this->assertSame( array( $older, $newer, $none ), $this->get_sorted_ids( 'meetup_count', 'DESC' ) );
		$this->assertSame( array( $newer, $older, $none ), $this->get_sorted_ids( 'meetup_count', 'ASC' ) );
	}
}
