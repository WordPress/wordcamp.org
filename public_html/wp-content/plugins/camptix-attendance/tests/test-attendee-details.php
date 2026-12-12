<?php

defined( 'WPINC' ) || die();

/**
 * Tests for the optional ticket type and purchase date in the Attendance UI popup.
 *
 * @group camptix-attendance
 */
class Test_Attendee_Details extends WP_UnitTestCase {
	use CampTix_Root_Blog_Fixture;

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
	 * Create an attendee for a ticket, bought at the given GMT time.
	 *
	 * @param int    $ticket_id Ticket post ID.
	 * @param string $gmt       Purchase time, GMT.
	 *
	 * @return int
	 */
	protected function create_attendee( $ticket_id, $gmt = '2026-12-08 10:00:00' ) {
		$attendee_id = self::factory()->post->create( array(
			'post_type'     => 'tix_attendee',
			'post_status'   => 'publish',
			'post_date'     => get_date_from_gmt( $gmt ),
			'post_date_gmt' => $gmt,
		) );

		update_post_meta( $attendee_id, 'tix_ticket_id', $ticket_id );
		update_post_meta( $attendee_id, 'tix_first_name', 'Asha' );
		update_post_meta( $attendee_id, 'tix_last_name', 'K' );

		return $attendee_id;
	}

	/**
	 * Create a ticket with the given title.
	 *
	 * @param string $title Ticket title.
	 *
	 * @return int
	 */
	protected function create_ticket( $title = 'Student' ) {
		return self::factory()->post->create( array(
			'post_type'   => 'tix_ticket',
			'post_status' => 'publish',
			'post_title'  => $title,
		) );
	}

	/**
	 * Get an addon instance with the given details and questions turned on.
	 *
	 * @param array $details   Details to show.
	 * @param array $questions Question IDs to show.
	 *
	 * @return CampTix_Attendance
	 */
	protected function addon( $details = array(), $questions = array() ) {
		$addon            = new CampTix_Attendance();
		$addon->details   = $details;
		$addon->questions = $questions;

		return $addon;
	}

	/**
	 * Get the labels of an attendee's extras, in order.
	 *
	 * @param array $object The attendee object from _make_object().
	 *
	 * @return array
	 */
	protected function labels( $object ) {
		return wp_list_pluck( $object['extras'], 0 );
	}

	/**
	 * Nothing extra shows unless an organizer turns it on, including for options saved before this existed.
	 */
	public function test_details_off_by_default() {
		$addon  = new CampTix_Attendance();
		$object = $addon->_make_object( $this->create_attendee( $this->create_ticket() ) );

		$this->assertSame( array(), $addon->details );
		$this->assertNotContains( 'Ticket', $this->labels( $object ) );
		$this->assertNotContains( 'Purchased', $this->labels( $object ) );
	}

	/**
	 * The ticket type shows as the ticket's title.
	 */
	public function test_ticket_type_shown() {
		$object = $this->addon( array( 'ticket' ) )->_make_object( $this->create_attendee( $this->create_ticket( 'Student' ) ) );

		$this->assertSame( array( 'Ticket', 'Student' ), $object['extras'][0] );
	}

	/**
	 * The purchase date uses the site's date format.
	 */
	public function test_purchase_date_shown() {
		$object = $this->addon( array( 'date' ) )->_make_object( $this->create_attendee( $this->create_ticket(), '2026-12-08 10:00:00' ) );

		$this->assertSame(
			array( 'Purchased', wp_date( get_option( 'date_format' ), strtotime( '2026-12-08 10:00:00 GMT' ) ) ),
			$object['extras'][0]
		);
	}

	/**
	 * The details come first, then the chosen question answers in their usual order.
	 */
	public function test_details_come_before_questions() {
		$question_id = self::factory()->post->create( array(
			'post_type'   => 'tix_question',
			'post_status' => 'publish',
			'post_title'  => 'Bringing a laptop?',
		) );

		$attendee_id = $this->create_attendee( $this->create_ticket() );
		update_post_meta( $attendee_id, 'tix_questions', array( $question_id => 'Yes' ) );

		$object = $this->addon( array( 'ticket', 'date' ), array( $question_id ) )->_make_object( $attendee_id );

		$this->assertSame( array( 'Ticket', 'Purchased', 'Bringing a laptop?' ), $this->labels( $object ) );
	}

	/**
	 * A deleted ticket leaves the ticket line out instead of failing.
	 */
	public function test_missing_ticket_is_skipped() {
		$ticket_id   = $this->create_ticket();
		$attendee_id = $this->create_attendee( $ticket_id );
		wp_delete_post( $ticket_id, true );

		$object = $this->addon( array( 'ticket' ) )->_make_object( $attendee_id );

		$this->assertNotContains( 'Ticket', $this->labels( $object ) );
	}

	/**
	 * Ticket titles are decoded like question titles, since the template escapes them.
	 */
	public function test_ticket_title_decoded() {
		$object = $this->addon( array( 'ticket' ) )->_make_object( $this->create_attendee( $this->create_ticket( 'Students & Staff' ) ) );

		$this->assertSame( 'Students & Staff', $object['extras'][0][1] );
	}

	/**
	 * The choices load even when there's no secret link, e.g. after it expired, so saving Setup doesn't wipe them.
	 */
	public function test_details_load_without_secret() {
		global $camptix;

		$saved   = get_option( 'camptix_options' );
		$options = array(
			'attendance-secret'    => '',
			'attendance-details'   => array( 'ticket' ),
			'attendance-questions' => array( 123 ),
		);
		update_option( 'camptix_options', array_merge( (array) $saved, $options ) );
		$camptix->load_options();

		$addon = new CampTix_Attendance();
		$addon->camptix_init();

		update_option( 'camptix_options', $saved );
		$camptix->load_options();

		$this->assertSame( array( 'ticket' ), $addon->details );
		$this->assertSame( array( 123 ), $addon->questions );
	}

	/**
	 * The purchase date is the day in the site's timezone, like the rest of CampTix shows it.
	 */
	public function test_purchase_date_uses_site_timezone() {
		update_option( 'timezone_string', 'Asia/Kolkata' );
		update_option( 'date_format', 'F j, Y' );

		$object = $this->addon( array( 'date' ) )->_make_object( $this->create_attendee( $this->create_ticket(), '2026-12-08 20:00:00' ) );

		$this->assertSame( array( 'Purchased', 'December 9, 2026' ), $object['extras'][0] );
	}

	/**
	 * A missing GMT date (some imports) still shows a real date, not "false".
	 */
	public function test_purchase_date_without_gmt_date() {
		global $wpdb;

		update_option( 'date_format', 'F j, Y' );
		$attendee_id = $this->create_attendee( $this->create_ticket(), '2026-12-08 10:00:00' );
		$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => '0000-00-00 00:00:00' ), array( 'ID' => $attendee_id ) );
		clean_post_cache( $attendee_id );

		$object = $this->addon( array( 'date' ) )->_make_object( $attendee_id );

		$this->assertSame( array( 'Purchased', 'December 8, 2026' ), $object['extras'][0] );
	}

	/**
	 * Title filters get the ticket ID, like everywhere else in WordPress.
	 */
	public function test_ticket_title_filter_gets_id() {
		$ticket_id = $this->create_ticket( 'Student' );
		$filter    = function ( $title, $id ) {
			return $title . ' #' . $id;
		};
		add_filter( 'the_title', $filter, 10, 2 );

		$object = $this->addon( array( 'ticket' ) )->_make_object( $this->create_attendee( $ticket_id ) );

		remove_filter( 'the_title', $filter, 10 );
		$this->assertSame( 'Student #' . $ticket_id, $object['extras'][0][1] );
	}

	/**
	 * Only the known details are saved.
	 */
	public function test_sanitize_details() {
		$addon = new CampTix_Attendance();

		$input  = array(
			'attendance-enabled' => 1,
			'attendance-details' => array( 'ticket', 'evil', 'date' ),
		);
		$output = $addon->validate_options( array(), $input );
		$this->assertSame( array( 'ticket', 'date' ), $output['attendance-details'] );

		$input  = array(
			'attendance-enabled' => 1,
			'attendance-details' => 'ticket',
		);
		$output = $addon->validate_options( array(), $input );
		$this->assertSame( array( 'ticket' ), $output['attendance-details'] );

		$output = $addon->validate_options( array(), array( 'attendance-enabled' => 1 ) );
		$this->assertSame( array(), $output['attendance-details'] );

		// Saving another settings tab leaves the choice alone.
		$output = $addon->validate_options( array( 'attendance-details' => array( 'date' ) ), array( 'something-else' => 1 ) );
		$this->assertSame( array( 'date' ), $output['attendance-details'] );
	}
}
