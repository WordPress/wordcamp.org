<?php

namespace WordCamp\Tests;

use WP_UnitTestCase, WP_UnitTest_Factory;
use function WordCamp\QuickBooks\{ check_qbo_connection, check_qbo_connection_cron };

defined( 'WPINC' ) || die();

/**
 * Tests for the hourly check of the shared QuickBooks connection.
 *
 * @group mu-plugins
 * @group quickbooks
 */
class Test_QuickBooks_Connection_Check extends WP_UnitTestCase {
	const HOOK = 'check_qbo_connection_action';

	/**
	 * A site on the WordCamp network other than Central.
	 *
	 * @var int
	 */
	protected static $camp_id;

	/**
	 * A site on the Events network.
	 *
	 * @var int
	 */
	protected static $event_id;

	/**
	 * Whether this class created Central, and so has to delete it.
	 *
	 * @var bool
	 */
	protected static $created_central = false;

	/**
	 * Messages sent to Slack.
	 *
	 * @var array
	 */
	public static $slack_messages = array();

	/**
	 * Create the sites.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		if ( ! get_site( WORDCAMP_ROOT_BLOG_ID ) ) {
			$factory->blog->create( array(
				'blog_id'    => WORDCAMP_ROOT_BLOG_ID,
				'network_id' => WORDCAMP_NETWORK_ID,
			) );
			self::$created_central = true;
		}

		self::$camp_id  = $factory->blog->create( array( 'network_id' => WORDCAMP_NETWORK_ID ) );
		self::$event_id = $factory->blog->create( array( 'network_id' => EVENTS_NETWORK_ID ) );

		if ( ! function_exists( 'slack_dm' ) ) {
			require_once __DIR__ . '/mocks/slack-dm.php';
		}
	}

	/**
	 * Delete the sites.
	 */
	public static function wpTearDownAfterClass() {
		wp_delete_site( self::$camp_id );
		wp_delete_site( self::$event_id );

		if ( self::$created_central ) {
			wp_delete_site( WORDCAMP_ROOT_BLOG_ID );
		}
	}

	/**
	 * Start without messages.
	 */
	public function set_up() {
		parent::set_up();

		self::$slack_messages = array();
	}

	/**
	 * Go back to the original site, also when a test failed.
	 */
	public function tear_down() {
		while ( ms_is_switched() ) {
			restore_current_blog();
		}

		parent::tear_down();
	}

	/**
	 * The sites that must not check the connection.
	 *
	 * @return array
	 */
	public static function data_other_sites() {
		return array(
			'WordCamp network' => array( 'camp_id' ),
			'Events network'   => array( 'event_id' ),
		);
	}

	/**
	 * Central checks the connection every hour, and has one event however often it's visited.
	 *
	 * @covers \WordCamp\QuickBooks\check_qbo_connection_cron
	 */
	public function test_central_schedules_one_hourly_check() {
		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		wp_clear_scheduled_hook( self::HOOK );

		check_qbo_connection_cron();
		check_qbo_connection_cron();

		$this->assertSame( 'hourly', wp_get_schedule( self::HOOK ) );
		$this->assertSame( 1, wp_clear_scheduled_hook( self::HOOK ) );
	}

	/**
	 * No other site schedules the check.
	 *
	 * @dataProvider data_other_sites
	 *
	 * @covers \WordCamp\QuickBooks\check_qbo_connection_cron
	 *
	 * @param string $site Name of the property with the site ID.
	 */
	public function test_other_sites_do_not_schedule_the_check( $site ) {
		switch_to_blog( self::$$site );
		wp_clear_scheduled_hook( self::HOOK );

		check_qbo_connection_cron();

		$this->assertFalse( wp_next_scheduled( self::HOOK ) );
	}

	/**
	 * An event from before the check was limited to Central removes itself, without checking anything.
	 *
	 * @dataProvider data_other_sites
	 *
	 * @covers \WordCamp\QuickBooks\check_qbo_connection
	 *
	 * @param string $site Name of the property with the site ID.
	 */
	public function test_leftover_event_removes_itself( $site ) {
		switch_to_blog( self::$$site );
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::HOOK );
		$this->assertNotFalse( wp_next_scheduled( self::HOOK ) );

		check_qbo_connection();

		$this->assertFalse( wp_next_scheduled( self::HOOK ) );
		$this->assertSame( array(), self::$slack_messages );
	}

	/**
	 * Central keeps its event, and reports a connection that doesn't work once per check.
	 *
	 * There are no credentials in the test environment, so the client never has a valid token.
	 *
	 * @covers \WordCamp\QuickBooks\check_qbo_connection
	 */
	public function test_central_reports_a_broken_connection() {
		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		check_qbo_connection_cron();

		check_qbo_connection();

		$this->assertCount( 1, self::$slack_messages );
		$this->assertStringContainsString( 'QBO token may be invalid', self::$slack_messages[0] );
		$this->assertNotFalse( wp_next_scheduled( self::HOOK ) );
	}
}
