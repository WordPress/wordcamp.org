<?php

defined( 'WPINC' ) || die();

/**
 * Tests for the sync-stats endpoint behind the check-in count in the Attendance UI header.
 *
 * @group camptix-attendance
 * @group ajax
 */
class Test_Checkin_Stats extends WP_Ajax_UnitTestCase {
	use CampTix_Root_Blog_Fixture;

	const SECRET = 'test-secret-1234567890abcdef1234';

	/**
	 * The addon instance under test.
	 *
	 * @var CampTix_Attendance
	 */
	protected $addon;

	/**
	 * Provision central when the harness points at a blog the test install lacks.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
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
	 * Register the AJAX handler on a fresh addon instance with a known secret.
	 */
	public function set_up() {
		parent::set_up();

		$this->addon         = new CampTix_Attendance();
		$this->addon->secret = self::SECRET;

		add_filter( 'wp_ajax_camptix-attendance', array( $this->addon, 'ajax_callback' ) );
		add_filter( 'wp_ajax_nopriv_camptix-attendance', array( $this->addon, 'ajax_callback' ) );
	}

	/**
	 * Detach the AJAX handlers registered in set_up().
	 */
	public function tear_down() {
		remove_filter( 'wp_ajax_camptix-attendance', array( $this->addon, 'ajax_callback' ) );
		remove_filter( 'wp_ajax_nopriv_camptix-attendance', array( $this->addon, 'ajax_callback' ) );

		parent::tear_down();
	}

	/**
	 * Ask for the stats and return the decoded JSON response.
	 *
	 * @param string $secret The secret to send.
	 *
	 * @return array
	 */
	protected function request_stats( $secret = self::SECRET ) {
		$_REQUEST = array(
			'action'         => 'camptix-attendance',
			'camptix_secret' => $secret,
			'camptix_action' => 'sync-stats',
		);

		$_GET = $_REQUEST;

		try {
			$this->_handleAjax( 'camptix-attendance' );
		} catch ( WPAjaxDieContinueException $e ) {
			// wp_send_json() dies with '' — expected.
			unset( $e );
		} catch ( WPAjaxDieStopException $e ) {
			// A hard die (e.g. secret mismatch returns nothing) — also fine.
			unset( $e );
		}

		return json_decode( $this->_last_response, true ) ?: array();
	}

	/**
	 * Create an attendee.
	 *
	 * @param string $status   Post status.
	 * @param bool   $attended Whether they've been checked in.
	 *
	 * @return int
	 */
	protected function create_attendee( $status, $attended = false ) {
		$attendee_id = self::factory()->post->create( array(
			'post_type'   => 'tix_attendee',
			'post_status' => $status,
		) );

		if ( $attended ) {
			update_post_meta( $attendee_id, 'tix_attended', true );
		}

		return $attendee_id;
	}

	/**
	 * Only valid (published) tickets count, both as checked in and in the total.
	 */
	public function test_stats_count_only_published_attendees() {
		$this->_setRole( 'administrator' );

		$this->create_attendee( 'publish', true );
		$this->create_attendee( 'publish' );
		$this->create_attendee( 'publish' );
		$this->create_attendee( 'cancel', true );
		$this->create_attendee( 'refund' );
		$this->create_attendee( 'pending' );

		$response = $this->request_stats();

		$this->assertTrue( $response['success'] );
		$this->assertSame( 1, $response['data']['attended'] );
		$this->assertSame( 3, $response['data']['total'] );
	}

	/**
	 * An event with no attendees reports zeros.
	 */
	public function test_stats_with_no_attendees() {
		$this->_setRole( 'administrator' );

		$response = $this->request_stats();

		$this->assertTrue( $response['success'] );
		$this->assertSame( 0, $response['data']['attended'] );
		$this->assertSame( 0, $response['data']['total'] );
	}

	/**
	 * A wrong secret gets nothing back.
	 */
	public function test_stats_requires_secret() {
		$this->_setRole( 'administrator' );

		$this->create_attendee( 'publish', true );

		$response = $this->request_stats( 'wrong-secret' );

		$this->assertSame( array(), $response );
	}

	/**
	 * Volunteers use the secret link without logging in, so the count has to work for them.
	 */
	public function test_stats_works_logged_out() {
		$this->create_attendee( 'publish', true );
		$this->create_attendee( 'publish' );

		$response = $this->request_stats();

		$this->assertTrue( $response['success'] );
		$this->assertSame( 1, $response['data']['attended'] );
		$this->assertSame( 2, $response['data']['total'] );
	}
}
