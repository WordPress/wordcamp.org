<?php

defined( 'WPINC' ) || die();

/**
 * Tests for saving when each attendee was checked in, through every write path.
 *
 * @group camptix-attendance
 * @group attendance-time
 * @group ajax
 */
class Test_Attendance_Time extends WP_Ajax_UnitTestCase {
	use CampTix_Root_Blog_Fixture;

	const SECRET = 'test-secret-1234567890abcdef1234';

	/**
	 * Provision central when the harness points at a blog the test install lacks.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		require_once WP_PLUGIN_DIR . '/camptix/addons/track-attendance.php';

		if ( ! get_site( WORDCAMP_ROOT_BLOG_ID ) ) {
			self::create_wordcamp_root_blog( $factory );
		}
	}

	/**
	 * Remove the root blog this class provisioned.
	 */
	public static function wpTearDownAfterClass() {
		if ( self::$wordcamp_root_blog_id ) {
			self::delete_wordcamp_root_blog();

			self::$wordcamp_root_blog_id = null;
		}
	}

	/**
	 * Create a published attendee.
	 *
	 * @return int
	 */
	protected function make_attendee() {
		return self::factory()->post->create( array(
			'post_type'   => 'tix_attendee',
			'post_status' => 'publish',
		) );
	}

	/**
	 * Assert that the attendee attended, at a time between then and now.
	 *
	 * @param int $started     Timestamp taken before the check-in.
	 * @param int $attendee_id
	 */
	protected function assertCheckedInSince( $started, $attendee_id ) {
		$attended_at = (int) get_post_meta( $attendee_id, 'tix_attended_at', true );

		$this->assertSame( '1', get_post_meta( $attendee_id, 'tix_attended', true ) );
		$this->assertGreaterThanOrEqual( $started, $attended_at );
		$this->assertLessThanOrEqual( time(), $attended_at );
	}

	/**
	 * Assert that neither attendance key is left.
	 *
	 * @param int $attendee_id
	 */
	protected function assertNotCheckedIn( $attendee_id ) {
		$this->assertFalse( metadata_exists( 'post', $attendee_id, 'tix_attended' ) );
		$this->assertFalse( metadata_exists( 'post', $attendee_id, 'tix_attended_at' ) );
	}

	/**
	 * Run an AJAX action.
	 *
	 * @param string $action
	 * @param array  $request
	 */
	protected function dispatch( $action, $request ) {
		$_REQUEST = array_merge( array( 'action' => $action ), $request );
		$_POST    = $_REQUEST;

		try {
			$this->_handleAjax( $action );
		} catch ( WPAjaxDieContinueException $e ) {
			// wp_send_json() dies with '' — expected.
			unset( $e );
		}

		$this->_last_response = '';
	}

	/**
	 * @covers CampTix_Plugin::set_attendance
	 */
	public function test_repeat_check_in_keeps_the_first_time() {
		$id = $this->make_attendee();

		CampTix_Plugin::set_attendance( $id, true );
		update_post_meta( $id, 'tix_attended_at', 1000 );
		CampTix_Plugin::set_attendance( $id, true );

		$this->assertSame( '1000', get_post_meta( $id, 'tix_attended_at', true ) );
	}

	/**
	 * Saving someone who checked in before times were saved must not invent one.
	 *
	 * @covers CampTix_Plugin::set_attendance
	 */
	public function test_earlier_check_in_stays_without_a_time() {
		$id = $this->make_attendee();
		update_post_meta( $id, 'tix_attended', true );

		CampTix_Plugin::set_attendance( $id, true );

		$this->assertFalse( metadata_exists( 'post', $id, 'tix_attended_at' ) );
	}

	/**
	 * Bulk check-in and the CSV import share this method.
	 *
	 * @covers CampTix_Attendance::set_attendance_for_ids
	 */
	public function test_bulk_and_import() {
		$addon   = new CampTix_Attendance();
		$id      = $this->make_attendee();
		$started = time();

		$addon->set_attendance_for_ids( array( $id ), true, 'import' );
		$this->assertCheckedInSince( $started, $id );

		$addon->set_attendance_for_ids( array( $id ), false, 'bulk' );
		$this->assertNotCheckedIn( $id );
	}

	/**
	 * A tap or scan in the Attendance UI.
	 *
	 * @covers CampTix_Attendance::_ajax_sync_model
	 */
	public function test_attendance_ui() {
		$addon         = new CampTix_Attendance();
		$addon->secret = self::SECRET;
		add_filter( 'wp_ajax_camptix-attendance', array( $addon, 'ajax_callback' ) );

		$this->_setRole( 'administrator' );

		$id      = $this->make_attendee();
		$started = time();
		$request = array(
			'camptix_secret'         => self::SECRET,
			'camptix_action'         => 'sync-model',
			'camptix_id'             => $id,
			'camptix_set_attendance' => 'true',
		);

		$this->dispatch( 'camptix-attendance', $request );
		$this->assertCheckedInSince( $started, $id );

		$request['camptix_set_attendance'] = 'false';
		$this->dispatch( 'camptix-attendance', $request );
		$this->assertNotCheckedIn( $id );
	}

	/**
	 * The checkbox on the attendee's edit screen.
	 *
	 * @covers CampTix_Track_Attendance::save_attendance_data
	 */
	public function test_edit_screen_checkbox() {
		$addon = new CampTix_Track_Attendance();
		$this->_setRole( 'administrator' );

		$id      = $this->make_attendee();
		$started = time();
		$_POST   = array(
			'_wpnonce'     => wp_create_nonce( 'update-post_' . $id ),
			'tix_attended' => 'on',
		);

		$addon->save_attendance_data( $id, get_post( $id ) );
		$this->assertCheckedInSince( $started, $id );

		unset( $_POST['tix_attended'] );
		$addon->save_attendance_data( $id, get_post( $id ) );
		$this->assertNotCheckedIn( $id );
	}

	/**
	 * The "Mark as attended" button in the Attendees list.
	 *
	 * @covers CampTix_Track_Attendance::bulk_mark_as_attended
	 */
	public function test_attendees_list_button() {
		$addon = new CampTix_Track_Attendance();
		add_action( 'wp_ajax_tix_mark_as_attended', array( $addon, 'bulk_mark_as_attended' ) );

		$this->_setRole( 'administrator' );

		$id      = $this->make_attendee();
		$started = time();

		$this->dispatch( 'tix_mark_as_attended', array(
			'attendee_id' => $id,
			'nonce'       => wp_create_nonce( 'tix_mark_attended_' . $id ),
		) );

		$this->assertCheckedInSince( $started, $id );
	}

	/**
	 * The export shows the time in the site's timezone, or nothing if none was saved.
	 *
	 * @covers CampTix_Track_Attendance::add_report_value_attended_at
	 */
	public function test_export_column() {
		update_option( 'timezone_string', 'Asia/Kolkata' );

		$addon = new CampTix_Track_Attendance();
		$id    = $this->make_attendee();

		$this->assertSame( '', $addon->add_report_value_attended_at( '', get_post( $id ) ) );

		$attended_at = gmmktime( 5, 0, 0, 3, 14, 2026 );
		update_post_meta( $id, 'tix_attended_at', $attended_at );

		$this->assertSame( '2026-03-14 10:30am', $addon->add_report_value_attended_at( '', get_post( $id ) ) );
	}
}
