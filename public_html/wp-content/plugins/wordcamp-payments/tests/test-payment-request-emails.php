<?php

namespace WordCamp\Budgets\Tests;

use ReflectionMethod;
use WP_UnitTestCase;
use WCP_Payment_Request;

defined( 'WPINC' ) || die();

/**
 * The emails a vendor payment request sends its requester.
 *
 * @group budgets
 */
class Test_Payment_Request_Emails extends WP_UnitTestCase {
	/**
	 * The organizer who made the request.
	 *
	 * @var int
	 */
	protected static $requester_id;

	/**
	 * The emails `wp_mail()` was asked to send, as its arguments.
	 *
	 * @var array[]
	 */
	protected $sent = array();

	/**
	 * Create the requester.
	 *
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$requester_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Catch outgoing email instead of sending it. `WP_UnitTestCase` removes the filter after each test.
	 */
	public function set_up() {
		parent::set_up();

		$this->sent = array();

		add_filter(
			'pre_wp_mail',
			function ( $short_circuit, $atts ) {
				$this->sent[] = $atts;
				return true;
			},
			10,
			2
		);
	}

	/**
	 * Mark a request incomplete with these notes, saved the way the status metabox saves them.
	 *
	 * @param string $notes The notes as typed.
	 *
	 * @return array The email that was sent.
	 */
	protected function send_incomplete_email( $notes ) {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => WCP_Payment_Request::POST_TYPE,
				'post_status' => 'wcb-incomplete',
				'post_author' => self::$requester_id,
				'post_title'  => 'Venue deposit',
			)
		);

		update_post_meta( $post_id, '_wcp_incomplete_notes', wp_kses( $notes, wp_kses_allowed_html( 'strip' ) ) );

		$notify = new ReflectionMethod( WCP_Payment_Request::class, 'notify_requester_request_incomplete' );
		$notify->invoke( $GLOBALS['wcp_payment_request'], $post_id );

		$this->assertCount( 1, $this->sent );

		return $this->sent[0];
	}

	/**
	 * The notes read as typed in the plain-text email, not as HTML entities (#614).
	 */
	public function test_incomplete_email_shows_notes_as_typed() {
		$email = $this->send_incomplete_email( 'This payment doesn\'t include the $1000 deposit & "late" fee' );

		$this->assertStringContainsString(
			'The reason for this is: This payment doesn\'t include the $1000 deposit & "late" fee',
			$email['message']
		);
		$this->assertStringNotContainsString( '&#039;', $email['message'] );
		$this->assertStringNotContainsString( '&amp;', $email['message'] );
	}

	/**
	 * Markup in the notes doesn't reach the email; its text does.
	 */
	public function test_incomplete_email_leaves_out_markup() {
		$email = $this->send_incomplete_email( 'Attach the <strong>signed</strong> invoice' );

		$this->assertStringContainsString( 'The reason for this is: Attach the signed invoice', $email['message'] );
	}
}
