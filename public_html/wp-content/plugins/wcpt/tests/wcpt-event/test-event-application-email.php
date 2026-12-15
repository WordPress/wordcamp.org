<?php

namespace WordCamp\WCPT\Tests;
use WordPress_Community\Applications\Event_Application;
use WordPress_Community\Applications\Events_Application;
use WordPress_Community\Applications\Meetup_Application;
use WordPress_Community\Applications\WordCamp_Application;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * Tests for the email address on application forms.
 *
 * @group wcpt
 * @group wcpt-application
 */
class Test_Event_Application_Email extends WP_UnitTestCase {

	/**
	 * Messages `wp_mail()` was asked to send.
	 *
	 * @var array[]
	 */
	protected $sent = array();

	/**
	 * Record outgoing mail instead of sending it.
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
	 * Each application form, with the name of its email field.
	 *
	 * @return array[]
	 */
	public function data_application_forms() {
		return array(
			'WordCamp' => array( WordCamp_Application::class, 'q_1079059_email' ),
			'Events'   => array( Events_Application::class, 'q_email' ),
			'Meetup'   => array( Meetup_Application::class, 'q_email' ),
		);
	}

	/**
	 * A complete submission for the given form, with the given email address.
	 *
	 * @param Event_Application $application The form.
	 * @param string            $email_field Name of its email field.
	 * @param string|array      $email       The address to submit.
	 *
	 * @return array
	 */
	protected function get_submission( $application, $email_field, $email ) {
		$user = self::factory()->user->create_and_get( array( 'user_login' => 'applicant' ) );
		$data = array();

		foreach ( $application->get_default_application_values() as $key => $default ) {
			$data[ $key ] = is_array( $default ) ? array() : 'Answer';
		}

		foreach ( array( 'q_1079074_first_name', 'q_first_name', 'q_name' ) as $field ) {
			$data[ $field ] = 'Ana';
		}

		foreach ( array( 'q_4236565_wporg_username', 'q_wporg_username' ) as $field ) {
			$data[ $field ] = $user->user_login;
		}

		$data[ $email_field ] = $email;

		return $data;
	}

	/**
	 * @dataProvider data_application_forms
	 *
	 * @covers WordPress_Community\Applications\WordCamp_Application::validate_data
	 * @covers WordPress_Community\Applications\Events_Application::validate_data
	 * @covers WordPress_Community\Applications\Meetup_Application::validate_data
	 *
	 * @param string $class_name  The form's class.
	 * @param string $email_field Name of its email field.
	 */
	public function test_validate_data_accepts_one_address( $class_name, $email_field ) {
		$application = new $class_name();
		$result      = $application->validate_data( $this->get_submission( $application, $email_field, 'ana@example.org' ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'ana@example.org', $result[ $email_field ] );
	}

	/**
	 * @dataProvider data_application_forms
	 *
	 * @covers WordPress_Community\Applications\WordCamp_Application::validate_data
	 * @covers WordPress_Community\Applications\Events_Application::validate_data
	 * @covers WordPress_Community\Applications\Meetup_Application::validate_data
	 *
	 * @param string $class_name  The form's class.
	 * @param string $email_field Name of its email field.
	 */
	public function test_validate_data_accepts_an_address_as_the_form_posts_it( $class_name, $email_field ) {
		$application = new $class_name();
		$result      = $application->validate_data( $this->get_submission( $application, $email_field, wp_slash( "ana.o'neil@example.org" ) ) );

		$this->assertIsArray( $result );
	}

	/**
	 * @dataProvider data_application_forms
	 *
	 * @covers WordPress_Community\Applications\WordCamp_Application::validate_data
	 * @covers WordPress_Community\Applications\Events_Application::validate_data
	 * @covers WordPress_Community\Applications\Meetup_Application::validate_data
	 *
	 * @param string $class_name  The form's class.
	 * @param string $email_field Name of its email field.
	 */
	public function test_validate_data_rejects_a_list_of_addresses( $class_name, $email_field ) {
		$application = new $class_name();
		$result      = $application->validate_data( $this->get_submission( $application, $email_field, array( 'ana@example.org', 'ben@example.org' ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_email', $result->get_error_code() );
	}

	/**
	 * @dataProvider data_application_forms
	 *
	 * @covers WordPress_Community\Applications\WordCamp_Application::validate_data
	 * @covers WordPress_Community\Applications\Events_Application::validate_data
	 * @covers WordPress_Community\Applications\Meetup_Application::validate_data
	 *
	 * @param string $class_name  The form's class.
	 * @param string $email_field Name of its email field.
	 */
	public function test_validate_data_rejects_several_addresses( $class_name, $email_field ) {
		$application = new $class_name();
		$result      = $application->validate_data( $this->get_submission( $application, $email_field, 'ana@example.org, ben@example.org' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_email', $result->get_error_code() );
	}

	/**
	 * @dataProvider data_application_forms
	 *
	 * @covers WordPress_Community\Applications\WordCamp_Application::validate_data
	 * @covers WordPress_Community\Applications\Events_Application::validate_data
	 * @covers WordPress_Community\Applications\Meetup_Application::validate_data
	 *
	 * @param string $class_name  The form's class.
	 * @param string $email_field Name of its email field.
	 */
	public function test_validate_data_rejects_text_that_is_not_an_address( $class_name, $email_field ) {
		$application = new $class_name();
		$result      = $application->validate_data( $this->get_submission( $application, $email_field, 'Ana from Lisbon' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_email', $result->get_error_code() );
	}

	/**
	 * @covers WordPress_Community\Applications\Event_Application::notify_applicant_application_received
	 */
	public function test_confirmation_goes_to_one_address() {
		( new WordCamp_Application() )->notify_applicant_application_received( 'ana@example.org', 'Lisbon' );

		$this->assertCount( 1, $this->sent );
		$this->assertSame( 'ana@example.org', $this->sent[0]['to'] );
	}

	/**
	 * @covers WordPress_Community\Applications\Event_Application::notify_applicant_application_received
	 */
	public function test_confirmation_is_not_sent_to_several_addresses() {
		( new WordCamp_Application() )->notify_applicant_application_received( 'ana@example.org, ben@example.org', 'Lisbon' );

		$this->assertCount( 0, $this->sent );
	}

	/**
	 * No stored address (the post was not created), or a list of them.
	 *
	 * @covers WordPress_Community\Applications\Event_Application::notify_applicant_application_received
	 */
	public function test_confirmation_is_not_sent_without_a_single_address() {
		( new WordCamp_Application() )->notify_applicant_application_received( null, 'Lisbon' );
		( new WordCamp_Application() )->notify_applicant_application_received( array( 'ana@example.org', 'ben@example.org' ), 'Lisbon' );

		$this->assertCount( 0, $this->sent );
	}

	/**
	 * The Meetup form reads its stored address back as a string, like the others.
	 *
	 * @covers WordPress_Community\Applications\Meetup_Application::get_organizer_email
	 */
	public function test_meetup_organizer_email_is_a_string() {
		$application       = new Meetup_Application();
		$application->post = self::factory()->post->create_and_get( array( 'post_type' => Meetup_Application::POST_TYPE ) );
		add_post_meta( $application->post->ID, 'Email', 'ana@example.org' );

		$this->assertSame( 'ana@example.org', $application->get_organizer_email() );
	}
}
