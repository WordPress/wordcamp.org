<?php
/**
 * Tests for the Meetup Status report.
 *
 * @package WordCamp\Reports
 */

namespace WordCamp\Reports\Tests;

use WP_UnitTestCase;
use WordCamp\Reports\Report\Meetup_Status;

defined( 'WPINC' ) || die();

/**
 * @group wordcamp-reports
 *
 * @covers \WordCamp\Reports\Report\Meetup_Status::get_data
 */
class Test_Meetup_Status extends WP_UnitTestCase {
	/**
	 * Create a meetup whose status changed.
	 *
	 * @param string $key  The key of the status log's searchable copy.
	 * @param string $date When the status changed.
	 *
	 * @return int
	 */
	protected function create_meetup( $key, $date ) {
		$timestamp = strtotime( $date . ' 12:00:00 UTC' );
		$meetup_id = self::factory()->post->create(
			array(
				'post_type'   => WCPT_MEETUP_SLUG,
				'post_status' => 'wcpt-mtp-active',
			)
		);

		add_post_meta(
			$meetup_id,
			'_status_change',
			array(
				'timestamp' => $timestamp,
				'user_id'   => 0,
				'message'   => 'Needs Vetting &rarr; Active in the Chapter',
			)
		);
		add_post_meta( $meetup_id, $key, $timestamp );

		return $meetup_id;
	}

	/**
	 * Only meetups with a status log inside the range are reported.
	 */
	public function test_reports_meetups_with_status_changes_in_range() {
		$key = '_status_change_log_' . WCPT_MEETUP_SLUG . ' 1';

		$first = $this->create_meetup( $key, '2019-02-01' );
		$last  = $this->create_meetup( $key, '2019-02-28' );
		$this->create_meetup( $key, '2019-01-31' );
		$this->create_meetup( $key, '2019-03-01' );
		$this->create_meetup( '_status_change_log_wordcamp 1', '2019-02-10' );
		$this->create_meetup( 'x' . substr( $key, 1 ), '2019-02-10' );

		$report = new Meetup_Status( '2019-02-01', '2019-02-28', 'any', array( 'cache_data' => false ) );
		$ids    = array_keys( $report->get_data() );

		$this->assertSame( array(), $report->error->get_error_codes() );
		$this->assertEqualSets( array( $first, $last ), $ids );
	}
}
