<?php

defined( 'WPINC' ) || die();

/**
 * Tests for saving the Tickets > Setup options.
 *
 * @covers CampTix_Admin_Setup::is_setup_save
 * @covers CampTix_Admin_Setup::validate_options
 * @covers CampTix_Payment_Method::_camptix_validate_options
 */
class Test_CampTix_Setup_Options extends WP_UnitTestCase {
	/**
	 * @var CampTix_Plugin
	 */
	protected $camptix;

	/**
	 * @var int
	 */
	protected static $admin_id;

	/**
	 * @var int
	 */
	protected static $editor_id;

	/**
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$admin_id  = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$editor_id = $factory->user->create( array( 'role' => 'editor' ) );
	}

	/**
	 * Start each test from known options, with the setting registered.
	 */
	public function set_up() {
		parent::set_up();

		$this->camptix = $GLOBALS['camptix'];

		update_option(
			'camptix_options',
			array_merge(
				$this->camptix->get_default_options(),
				array(
					'payment_options_stripe'         => array( 'api_predef' => 'existing-account' ),
					'email_template_single_purchase' => 'Custom purchase email',
				)
			)
		);
		$this->camptix->load_options();

		// As `CampTix_Admin_Setup::admin_init()` registers it.
		register_setting( 'camptix_options', 'camptix_options', array( $this->camptix->admin_setup, 'validate_options' ) );
	}

	/**
	 * Reset the request and the cached options.
	 */
	public function tear_down() {
		unregister_setting( 'camptix_options', 'camptix_options' );

		$_POST = array();
		wp_set_current_user( 0 );

		parent::tear_down();

		$this->camptix->load_options();
	}

	/**
	 * Save the options the way `options.php` does, with the current request's fields in `$_POST`.
	 *
	 * @param bool $with_nonce Whether the request carries the Setup form's nonce.
	 *
	 * @return array The stored options.
	 */
	protected function save_options( $with_nonce ) {
		if ( $with_nonce ) {
			$_POST['_wpnonce'] = wp_create_nonce( 'camptix_options-options' );
		}

		$_POST['camptix_payment_options_stripe'] = array(
			'api_predef'     => 'none',
			'api_secret_key' => 'sk_test_new',
			'api_public_key' => 'pk_test_new',
		);

		update_option( 'camptix_options', get_option( 'camptix_options' ) );

		return get_option( 'camptix_options' );
	}

	/**
	 * A Setup save stores the payment method settings.
	 */
	public function test_payment_settings_are_saved_from_the_setup_screen() {
		wp_set_current_user( self::$admin_id );

		$this->assertTrue( current_user_can( $this->camptix->caps['manage_options'] ) );

		$options = $this->save_options( true );

		$this->assertSame( 'sk_test_new', $options['payment_options_stripe']['api_secret_key'] );
		$this->assertSame( 'pk_test_new', $options['payment_options_stripe']['api_public_key'] );
		$this->assertSame( '', $options['payment_options_stripe']['api_predef'] );
	}

	/**
	 * Payment method settings change only with the Setup form's nonce.
	 */
	public function test_payment_settings_need_the_setup_screen_nonce() {
		wp_set_current_user( self::$admin_id );

		$options = $this->save_options( false );

		$this->assertSame( array( 'api_predef' => 'existing-account' ), $options['payment_options_stripe'] );
	}

	/**
	 * A nonce for another settings form isn't a Setup save.
	 */
	public function test_payment_settings_ignore_a_nonce_for_another_form() {
		wp_set_current_user( self::$admin_id );

		$_POST['_wpnonce'] = wp_create_nonce( 'general-options' );
		$options           = $this->save_options( false );

		$this->assertSame( array( 'api_predef' => 'existing-account' ), $options['payment_options_stripe'] );
	}

	/**
	 * @dataProvider data_users_who_cannot_manage_camptix
	 *
	 * @param string $user Which user to save as.
	 */
	public function test_payment_settings_need_the_manage_options_capability( $user ) {
		wp_set_current_user( 'editor' === $user ? self::$editor_id : 0 );

		$this->assertFalse( current_user_can( $this->camptix->caps['manage_options'] ) );

		// A nonce is valid for whoever created it, so this one passes `wp_verify_nonce()` for this user.
		$options = $this->save_options( true );

		$this->assertSame( array( 'api_predef' => 'existing-account' ), $options['payment_options_stripe'] );
	}

	/**
	 * @return array
	 */
	public function data_users_who_cannot_manage_camptix() {
		return array(
			'logged out' => array( 'none' ),
			'editor'     => array( 'editor' ),
		);
	}

	/**
	 * A Setup save without payment fields keeps the payment settings.
	 */
	public function test_saving_without_payment_fields_keeps_payment_settings() {
		wp_set_current_user( self::$admin_id );

		$_POST['_wpnonce'] = wp_create_nonce( 'camptix_options-options' );
		update_option( 'camptix_options', get_option( 'camptix_options' ) );

		$this->assertSame(
			array( 'api_predef' => 'existing-account' ),
			get_option( 'camptix_options' )['payment_options_stripe']
		);
	}

	/**
	 * The Setup form's Reset Default button resets the e-mail templates.
	 */
	public function test_email_templates_reset_from_the_setup_screen() {
		wp_set_current_user( self::$admin_id );

		$_POST['tix-reset-templates'] = 'Reset Default';
		$options                      = $this->save_options( true );

		$this->assertArrayNotHasKey( 'email_template_single_purchase', $options );
	}

	/**
	 * @dataProvider data_users_who_cannot_manage_camptix
	 *
	 * @param string $user Which user to save as.
	 */
	public function test_email_templates_reset_only_from_the_setup_screen( $user ) {
		wp_set_current_user( 'editor' === $user ? self::$editor_id : 0 );

		$_POST['tix-reset-templates'] = 'Reset Default';
		$options                      = $this->save_options( true );

		$this->assertSame( 'Custom purchase email', $options['email_template_single_purchase'] );
	}

	/**
	 * Resetting the e-mail templates needs the Setup form's nonce.
	 */
	public function test_email_templates_reset_needs_the_setup_screen_nonce() {
		wp_set_current_user( self::$admin_id );

		$_POST['tix-reset-templates'] = 'Reset Default';
		$options                      = $this->save_options( false );

		$this->assertSame( 'Custom purchase email', $options['email_template_single_purchase'] );
	}

	/**
	 * Only a string nonce is checked.
	 */
	public function test_non_string_nonce_is_not_a_setup_save() {
		wp_set_current_user( self::$admin_id );

		$_POST['_wpnonce'] = array( wp_create_nonce( 'camptix_options-options' ) );

		$this->assertFalse( $this->camptix->admin_setup->is_setup_save() );
	}
}
