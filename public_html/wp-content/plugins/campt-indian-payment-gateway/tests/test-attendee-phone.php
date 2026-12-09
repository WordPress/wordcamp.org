<?php

namespace CampTix_Indian_Payments\Tests;

use Camptix_Indian_Payment_Methods;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

require_once WP_PLUGIN_DIR . '/camptix/tests/trait-wordcamp-root-blog.php';

/**
 * The attendee's phone number field.
 *
 * @group camptix
 * @group camptix-indian-payments
 */
class Test_Attendee_Phone extends WP_UnitTestCase {
	use \CampTix_Root_Blog_Fixture;

	/**
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::create_wordcamp_root_blog( $factory );
	}

	/**
	 * Tears down the shared fixtures created in wpSetUpBeforeClass().
	 */
	public static function wpTearDownAfterClass() {
		self::delete_wordcamp_root_blog();
	}

	/**
	 * Load the class that adds the field, if the plugin has not loaded it yet.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! class_exists( 'Camptix_Indian_Payment_Methods' ) ) {
			require_once dirname( __DIR__ ) . '/inc/class-camptix-payment-methods.php';
		}
	}

	/**
	 * Clear the submitted form.
	 */
	public function tear_down() {
		unset( $_POST['tix_attendee_info'] );

		parent::tear_down();
	}

	/**
	 * The phone number the ticket form submits for the first attendee.
	 *
	 * @param mixed $phone The submitted value.
	 *
	 * @return object The attendee object, after the field has been added to it.
	 */
	protected function submit_phone( $phone ) {
		$_POST['tix_attendee_info'][1]['phone'] = $phone;

		return Camptix_Indian_Payment_Methods::get_instance()->add_attendee_info( new \stdClass(), array(), 1 );
	}

	/**
	 * @covers Camptix_Indian_Payment_Methods::add_attendee_info
	 */
	public function test_ticket_form_keeps_the_number() {
		$this->assertSame( '+91 98765 43210', $this->submit_phone( ' +91 98765 43210 ' )->phone );
	}

	/**
	 * @covers Camptix_Indian_Payment_Methods::add_attendee_info
	 */
	public function test_ticket_form_saves_the_number_as_text() {
		$this->assertSame( '+91 98765 43210', $this->submit_phone( '<em>+91</em> 98765 43210' )->phone );
	}

	/**
	 * The form posts slashed values, like every other form.
	 *
	 * @covers Camptix_Indian_Payment_Methods::add_attendee_info
	 * @covers Camptix_Indian_Payment_Methods::save_attendee_info
	 */
	public function test_ticket_form_stores_the_number_as_typed() {
		$typed    = "+91 98765 43210 \\ Ana's desk";
		$attendee = self::factory()->post->create( array( 'post_type' => 'tix_attendee' ) );

		Camptix_Indian_Payment_Methods::get_instance()->save_attendee_info( $attendee, $this->submit_phone( wp_slash( $typed ) ) );

		$this->assertSame( $typed, get_post_meta( $attendee, 'tix_phone', true ) );
	}

	/**
	 * Instamojo adds no phone handling of its own.
	 *
	 * @covers Camptix_Indian_Payment_Methods::add_attendee_info
	 * @covers CampTix_Payment_Method_Instamojo::camptix_init
	 */
	public function test_ticket_form_saves_the_number_as_text_with_instamojo_enabled() {
		$gateway = new \CampTix_Payment_Method_Instamojo();
		$gateway->camptix_options['payment_methods']['instamojo'] = true;
		$gateway->camptix_init();

		$_POST['tix_attendee_info'][1]['phone'] = '<em>+91</em> 98765 43210';
		$attendee = apply_filters( 'camptix_form_register_complete_attendee_object', new \stdClass(), array(), 1 );

		$this->assertSame( '+91 98765 43210', $attendee->phone );
	}

	/**
	 * @covers Camptix_Indian_Payment_Methods::add_attendee_info
	 */
	public function test_ticket_form_ignores_a_number_that_is_not_text() {
		$this->assertSame( '', $this->submit_phone( array( '98765' ) )->phone );
	}

	/**
	 * Numbers stored before the form saved them as text print as text too.
	 *
	 * @covers Camptix_Indian_Payment_Methods::show_attendee_info
	 */
	public function test_attendee_screen_prints_the_number_as_text() {
		$attendee = self::factory()->post->create_and_get( array( 'post_type' => 'tix_attendee' ) );
		update_post_meta( $attendee->ID, 'tix_phone', '<em>+91</em> 98765 43210' );

		$rows = Camptix_Indian_Payment_Methods::get_instance()->show_attendee_info( array(), $attendee );

		$this->assertSame( '&lt;em&gt;+91&lt;/em&gt; 98765 43210', $rows[0][1] );
	}
}
