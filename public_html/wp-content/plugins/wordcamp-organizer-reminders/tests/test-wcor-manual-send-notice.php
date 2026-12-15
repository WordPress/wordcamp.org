<?php

namespace WordCamp\Organizer_Reminders\Tests;

use ReflectionMethod;
use WCOR_Reminder;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * The notice shown after a reminder is sent manually from its edit screen.
 *
 * @group organizer-reminders
 */
class Test_WCOR_Manual_Send_Notice extends WP_UnitTestCase {
	/**
	 * The mailer in place before the test replaced it.
	 *
	 * @var object
	 */
	protected $original_mailer;

	/**
	 * A reminder.
	 *
	 * @var \WP_Post
	 */
	protected $reminder;

	/**
	 * The WordCamp it is sent for.
	 *
	 * @var \WP_Post
	 */
	protected $wordcamp;

	/**
	 * Replace the mailer with one that reports success without sending anything.
	 */
	public function set_up() {
		parent::set_up();

		$this->original_mailer = $GLOBALS['WCOR_Mailer'];

		$GLOBALS['WCOR_Mailer'] = new class() {
			/**
			 * The posts it was asked to send for.
			 *
			 * @var \WP_Post[]
			 */
			public $sent_for = array();

			/**
			 * Report the email as sent.
			 *
			 * @param \WP_Post $email    The reminder.
			 * @param \WP_Post $wordcamp The WordCamp it is sent for.
			 *
			 * @return bool
			 */
			public function send_manual_email( $email, $wordcamp ) {
				$this->sent_for[] = $wordcamp;

				return true;
			}
		};

		$this->reminder = self::factory()->post->create_and_get( array( 'post_type' => WCOR_Reminder::AUTOMATED_POST_TYPE_SLUG ) );
		$this->wordcamp = self::factory()->post->create_and_get( array(
			'post_type'  => 'wordcamp',
			'post_title' => 'WordCamp Lisbon',
		) );
	}

	/**
	 * Put the mailer back.
	 */
	public function tear_down() {
		$GLOBALS['WCOR_Mailer'] = $this->original_mailer;
		unset( $_COOKIE[ LOGGED_IN_COOKIE ], $_COOKIE['wcor_manual_email_sent'] );

		parent::tear_down();
	}

	/**
	 * Send the reminder manually, the way `save_post()` does.
	 *
	 * @param int|string|null $wordcamp_id The selected WordCamp. Defaults to the test's WordCamp.
	 */
	protected function send( $wordcamp_id = null ) {
		$method = new ReflectionMethod( WCOR_Reminder::class, 'send_manual_email' );
		$method->invoke(
			$GLOBALS['WCOR_Reminder'],
			$this->reminder,
			array(
				'wcor_manually_send'          => 'on',
				'wcor_manually_send_wordcamp' => $wordcamp_id ?? $this->wordcamp->ID,
			)
		);
	}

	/**
	 * Make the request come from one of the user's login sessions.
	 *
	 * @param int    $user_id The user.
	 * @param string $token   The session.
	 */
	protected function use_session( $user_id, $token ) {
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, time() + HOUR_IN_SECONDS, 'logged_in', $token );
	}

	/**
	 * The admin notices for the current user.
	 *
	 * @return string
	 */
	protected function get_notices() {
		ob_start();
		$GLOBALS['WCOR_Reminder']->admin_notices();

		return ob_get_clean();
	}

	/**
	 * @covers WCOR_Reminder::admin_notices
	 */
	public function test_sender_sees_the_notice_once() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->send();

		$this->assertStringContainsString( 'The e-mail was sent successfully to the recipient(s) for WordCamp Lisbon.', $this->get_notices() );
		$this->assertSame( '', $this->get_notices(), 'The notice was shown twice.' );
	}

	/**
	 * @covers WCOR_Reminder::admin_notices
	 */
	public function test_other_users_do_not_see_the_notice() {
		$sender = self::factory()->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $sender );
		$this->send();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( '', $this->get_notices() );

		wp_set_current_user( $sender );
		$this->assertStringContainsString( 'WordCamp Lisbon', $this->get_notices() );
	}

	/**
	 * @covers WCOR_Reminder::admin_notices
	 */
	public function test_the_senders_other_sessions_do_not_see_the_notice() {
		$sender = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $sender );

		$this->use_session( $sender, 'first' );
		$this->send();

		$this->use_session( $sender, 'second' );
		$this->assertSame( '', $this->get_notices() );

		$this->use_session( $sender, 'first' );
		$this->assertStringContainsString( 'WordCamp Lisbon', $this->get_notices() );
	}

	/**
	 * The notice used to come from a cookie.
	 *
	 * @covers WCOR_Reminder::admin_notices
	 */
	public function test_notice_does_not_come_from_a_cookie() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_COOKIE['wcor_manual_email_sent'] = '1:' . $this->wordcamp->ID;

		$this->assertSame( '', $this->get_notices() );
	}

	/**
	 * Saving with "Select a WordCamp" still chosen sends nothing.
	 *
	 * @covers WCOR_Reminder::send_manual_email
	 */
	public function test_nothing_is_sent_without_a_wordcamp() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$GLOBALS['post'] = $this->reminder; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The edit screen sets it.

		$this->send( '' );
		$this->send( $this->reminder->ID );

		$this->assertSame( array(), $GLOBALS['WCOR_Mailer']->sent_for );
		$this->assertSame( '', $this->get_notices() );
	}

	/**
	 * @covers WCOR_Reminder::admin_notices
	 */
	public function test_notice_names_only_a_wordcamp() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		set_transient(
			WCOR_Reminder::get_manual_send_result_key(),
			array(
				'sent'        => true,
				'wordcamp_id' => $this->reminder->ID,
			),
			MINUTE_IN_SECONDS
		);

		$this->assertSame( '', $this->get_notices() );
	}

	/**
	 * @covers WCOR_Reminder::admin_notices
	 */
	public function test_notice_needs_the_reminder_capability() {
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		wp_set_current_user( $contributor );

		set_transient(
			WCOR_Reminder::get_manual_send_result_key(),
			array(
				'sent'        => true,
				'wordcamp_id' => $this->wordcamp->ID,
			),
			MINUTE_IN_SECONDS
		);

		$this->assertSame( '', $this->get_notices() );
	}
}
