<?php
/**
 * Tests for the report of applications per event.
 *
 * @package WordCamp\Open_Horizons
 */

declare( strict_types = 1 );

namespace WordCamp\Open_Horizons\Tests;

use WP_UnitTestCase;
use function WordCamp\Open_Horizons\get_report_rows;
use const WordCamp\Open_Horizons\POST_TYPE;

defined( 'WPINC' ) || die();

/**
 * @group open-horizons
 */
class Test_Report extends WP_UnitTestCase {
	/**
	 * Loads the report, which the plugin only loads in wp-admin.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		require_once dirname( __DIR__ ) . '/includes/report.php';
	}

	/**
	 * Each event's applications are counted by status, and only what was awarded to accepted and funded ones is
	 * added up.
	 */
	public function test_report_counts_applications_and_adds_up_awards(): void {
		$event_id = self::factory()->post->create(
			array(
				'post_type'  => 'wordcamp',
				'post_title' => 'WordCamp Asia 2027',
			)
		);

		$applications = array(
			'oh-received'  => '',
			'oh-accepted'  => '2500',
			'oh-funded'    => '1000.50',
			'oh-withdrawn' => '500',
		);

		foreach ( $applications as $status => $amount ) {
			self::factory()->post->create(
				array(
					'post_type'   => POST_TYPE,
					'post_status' => $status,
					'meta_input'  => array(
						'_oh_event_id'       => $event_id,
						'_oh_awarded_amount' => $amount,
					),
				)
			);
		}

		$this->assertSame(
			array(
				array( 'Event', 'Applications', 'Received', 'Reviewing', 'Accepted', 'Rejected', 'Funded', 'Withdrawn', 'Awarded (USD)' ),
				array( 'WordCamp Asia 2027', '4', '1', '0', '1', '0', '1', '1', '3500.50' ),
			),
			get_report_rows()
		);
	}
}
