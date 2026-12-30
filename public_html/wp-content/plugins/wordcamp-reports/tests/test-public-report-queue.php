<?php
/**
 * Tests for how public report pages build uncached reports.
 *
 * @package WordCamp\Reports
 */

namespace WordCamp\Reports\Tests;

use WP_UnitTestCase;
use DateTime, DateInterval;
use WordCamp\Reports\Report\Base;
use WordCamp\Reports\Report\Ticket_Revenue;
use const WordCamp\Reports\CAPABILITY;

defined( 'WPINC' ) || die();

/**
 * @group wordcamp-reports
 *
 * @covers \WordCamp\Reports\Report\Base::get_public_report
 * @covers \WordCamp\Reports\Report\Base::build_queued_report
 */
class Test_Public_Report_Queue extends WP_UnitTestCase {
	/**
	 * Clear the cron queue.
	 */
	public function set_up() {
		parent::set_up();
		_set_cron_array( array() );
	}

	/**
	 * Get the arguments for a Ticket Revenue report for one month.
	 *
	 * @param int $month
	 *
	 * @return array
	 */
	protected function get_args( $month = 1 ) {
		return array(
			sprintf( '2019-%02d-01', $month ),
			sprintf( '2019-%02d-28', $month ),
			0,
			array(
				'earliest_start' => new DateTime( '2015-01-01' ),
				'max_interval'   => new DateInterval( 'P1Y' ),
			),
		);
	}

	/**
	 * Count the queued builds.
	 *
	 * @return int
	 */
	protected function count_queued() {
		$count = 0;

		foreach ( _get_cron_array() as $hooks ) {
			$count += count( $hooks[ Base::BUILD_HOOK ] ?? array() );
		}

		return $count;
	}

	/**
	 * An uncached report is queued once, and built by cron.
	 */
	public function test_uncached_report_is_queued_then_built() {
		$report = Ticket_Revenue::get_public_report( ...$this->get_args() );

		$this->assertContains( 'report_queued', $report->error->get_error_codes() );
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
		$this->assertSame( 1, $this->count_queued() );

		// Asking again doesn't queue it twice.
		Ticket_Revenue::get_public_report( ...$this->get_args() );
		$this->assertSame( 1, $this->count_queued() );

		// The test network has no indexed CampTix sites, which the report's query doesn't expect.
		$suppress = $GLOBALS['wpdb']->suppress_errors( true );
		do_action( Base::BUILD_HOOK, Ticket_Revenue::class, $this->get_args() );
		$GLOBALS['wpdb']->suppress_errors( $suppress );

		$report = Ticket_Revenue::get_public_report( ...$this->get_args() );
		$this->assertSame( array(), $report->error->get_error_codes() );
	}

	/**
	 * The queue has a limit.
	 */
	public function test_queue_is_capped() {
		for ( $month = 1; $month <= Base::MAX_QUEUED_BUILDS; $month++ ) {
			Ticket_Revenue::get_public_report( ...$this->get_args( $month ) );
		}

		$report = Ticket_Revenue::get_public_report( ...$this->get_args( 12 ) );

		$this->assertContains( 'report_busy', $report->error->get_error_codes() );
		$this->assertSame( Base::MAX_QUEUED_BUILDS, $this->count_queued() );
	}

	/**
	 * Users who can view reports still get them right away.
	 */
	public function test_report_viewer_is_not_queued() {
		$grant = function ( $allcaps ) {
			$allcaps[ CAPABILITY ] = true;
			return $allcaps;
		};
		add_filter( 'user_has_cap', $grant );
		wp_set_current_user( self::factory()->user->create() );

		$report = Ticket_Revenue::get_public_report( ...$this->get_args() );
		remove_filter( 'user_has_cap', $grant );

		$this->assertSame( array(), $report->error->get_error_codes() );
		$this->assertSame( 0, $this->count_queued() );
	}

	/**
	 * Cron only builds report classes.
	 */
	public function test_build_ignores_other_classes() {
		Base::build_queued_report( 'WP_Query', array() );
		Base::build_queued_report( Ticket_Revenue::class, 'not an array' );

		$this->assertTrue( true );
	}
}
