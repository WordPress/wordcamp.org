<?php

defined( 'WPINC' ) || die();

require_once __DIR__ . '/trait-wordcamp-root-blog.php';

/**
 * An answer of "0" is a real answer, not a missing one.
 */
class Test_CampTix_Zero_Answer extends WP_UnitTestCase {
	use CampTix_Root_Blog_Fixture;

	/**
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::create_wordcamp_root_blog( $factory );
	}

	/**
	 * Remove the root blog.
	 */
	public static function wpTearDownAfterClass() {
		self::delete_wordcamp_root_blog();
	}

	/**
	 * Create a ticket with one text question and an attendee who answered it.
	 *
	 * @param bool $required Whether the question is required.
	 *
	 * @return array Ticket ID, question ID, attendee ID.
	 */
	protected function create_attendee( $required = true ) {
		$ticket   = self::factory()->post->create( array(
			'post_type' => 'tix_ticket', 'post_status' => 'publish',
		) );
		$question = self::factory()->post->create( array(
			'post_type' => 'tix_question', 'post_status' => 'publish',
		) );

		update_post_meta( $question, 'tix_type', 'text' );
		update_post_meta( $question, 'tix_required', $required );
		add_post_meta( $ticket, 'tix_question_id', $question );
		update_post_meta( $ticket, 'tix_questions_order', array( $question ) );

		$attendee = self::factory()->post->create( array(
			'post_type' => 'tix_attendee', 'post_status' => 'publish',
		) );
		update_post_meta( $attendee, 'tix_ticket_id', $ticket );
		update_post_meta( $attendee, 'tix_edit_token', 'abc123' );
		update_post_meta( $attendee, 'tix_questions', array( $question => '10' ) );

		return array( $ticket, $question, $attendee );
	}

	/**
	 * Submit the edit-attendee form with one answer.
	 *
	 * @return array The answers stored afterwards.
	 */
	protected function submit_edit_form( $attendee, $question, $answer ) {
		global $camptix, $post;

		$post = get_post( self::factory()->post->create() );

		// CampTix sets this while it handles the page request. The form blanks the page content without it.
		self::set_shortcode_string( '[camptix]' );

		$_GET['tix_action']            = 'edit_attendee';
		$_REQUEST['tix_edit_token']    = 'abc123';
		$_REQUEST['tix_attendee_id']   = $attendee;
		$_POST['tix_attendee_save']    = '1';
		$_POST['tix_ticket_info']      = array(
			'first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.org',
		);
		$_POST['tix_ticket_questions'] = array(
			$question => $answer, 'privacy' => 'Yes',
		);

		ob_start();
		$camptix->form_edit_attendee();
		ob_end_clean();

		return (array) get_post_meta( $attendee, 'tix_questions', true );
	}

	/**
	 * Set CampTix's shortcode string, which it normally sets while it handles the page request.
	 *
	 * @param string|null $value The shortcode string.
	 */
	protected static function set_shortcode_string( $value ) {
		global $camptix;

		$property = new ReflectionProperty( $camptix, 'shortcode_str' );
		$property->setAccessible( true );
		$property->setValue( $camptix, $value );
	}

	/**
	 * Clean up the request globals the forms read.
	 */
	public function tear_down() {
		unset( $_GET['tix_action'], $_REQUEST['tix_edit_token'], $_REQUEST['tix_attendee_id'], $_POST['tix_attendee_save'], $_POST['tix_ticket_info'], $_POST['tix_ticket_questions'] );
		self::set_shortcode_string( null );

		parent::tear_down();
	}

	/**
	 * @dataProvider data_answers
	 */
	public function test_edit_form_accepts_answer_to_required_question( $answer ) {
		list( , $question, $attendee ) = $this->create_attendee();

		$answers = $this->submit_edit_form( $attendee, $question, $answer );

		$this->assertSame( $answer, $answers[ $question ] );
	}

	/**
	 * Answers to a required question.
	 *
	 * @return array
	 */
	public function data_answers() {
		return array(
			'zero'      => array( '0' ),
			'non-zero'  => array( '5' ),
		);
	}

	/**
	 * A blank answer to a required question is still rejected.
	 */
	public function test_edit_form_still_rejects_empty_answer_to_required_question() {
		list( , $question, $attendee ) = $this->create_attendee();

		$answers = $this->submit_edit_form( $attendee, $question, '  ' );

		$this->assertSame( '10', $answers[ $question ] );
	}

	/**
	 * @dataProvider data_segment_ops
	 */
	public function test_segment_text_operators_handle_zero( $op, $value, $expected ) {
		global $camptix;

		list( , $question, $attendee ) = $this->create_attendee();

		$segment = $camptix->get_segment(
			'and',
			array(
				array(
					'field' => 'tix-question-' . $question, 'op' => $op, 'value' => $value,
				),
			)
		);

		$this->assertSame( $expected, in_array( $attendee, $segment, true ) );
	}

	/**
	 * Segment operators, the value, and whether the attendee (answer "10") is in the segment.
	 *
	 * @return array
	 */
	public function data_segment_ops() {
		// The stored answer is "10".
		return array(
			'contains 0'              => array( 'contains', '0', true ),
			'contains 2'              => array( 'contains', '2', false ),
			'does not contain 0'      => array( 'does not contain', '0', false ),
			'does not contain 2'      => array( 'does not contain', '2', true ),
			'starts with 1'           => array( 'starts with', '1', true ),
			'starts with 0'           => array( 'starts with', '0', false ),
			'does not start with 0'   => array( 'does not start with', '0', true ),
			'does not start with 1'   => array( 'does not start with', '1', false ),
			'is 0'                    => array( 'is', '0', false ),
			'is not 0'                => array( 'is not', '0', true ),
			'contains empty'          => array( 'contains', '', false ),
		);
	}
}
