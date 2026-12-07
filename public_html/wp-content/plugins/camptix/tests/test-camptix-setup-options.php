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
	 * A save of the Setup form keeps the stored version, with or without the form's nonce in the body.
	 *
	 * `options.php` passes the posted `camptix_options` array to `update_option()`, and takes the
	 * nonce from `$_REQUEST`, so the body may not carry it.
	 *
	 * @dataProvider data_posted_versions
	 *
	 * @param mixed $posted_version The version sent with the form.
	 * @param bool  $with_nonce     Whether the body carries the Setup form's nonce.
	 */
	public function test_setup_screen_keeps_the_stored_version( $posted_version, $with_nonce ) {
		wp_set_current_user( self::$admin_id );

		$version = get_option( 'camptix_options' )['version'];

		if ( $with_nonce ) {
			$_POST['_wpnonce'] = wp_create_nonce( 'camptix_options-options' );
		}

		$_POST['camptix_options'] = array(
			'event_name' => 'Renamed event',
			'version'    => 'next' === $posted_version ? $version + 1 : $posted_version,
		);

		update_option( 'camptix_options', $_POST['camptix_options'] );

		$this->assertSame( $version, get_option( 'camptix_options' )['version'] );
		$this->assertSame( 'Renamed event', get_option( 'camptix_options' )['event_name'] );
	}

	/**
	 * Versions sent with the Setup form.
	 *
	 * @return array
	 */
	public function data_posted_versions() {
		return array(
			'higher version, nonce in the body'    => array( 'next', true ),
			'higher version, no nonce in the body' => array( 'next', false ),
			'text, no nonce in the body'           => array( 'not-a-version', false ),
		);
	}

	/**
	 * A write during a Setup save keeps a version stored earlier in the same request.
	 *
	 * `upgrade()` stores the new version without refreshing the cached options `validate_options()` starts from.
	 *
	 * @dataProvider data_writes_after_an_upgrade
	 *
	 * @param bool $whole_option Whether the write passes the whole stored option, or only the form's fields.
	 */
	public function test_setup_save_keeps_a_version_stored_earlier_in_the_request( $whole_option ) {
		wp_set_current_user( self::$admin_id );

		// As `upgrade()` does: store a new version, and leave the cached options behind.
		$version = get_option( 'camptix_options' )['version'] + 1;

		update_option( 'camptix_options', array_merge( get_option( 'camptix_options' ), array( 'version' => $version ) ) );

		$_POST['camptix_options'] = array( 'event_name' => 'Renamed event' );

		$value = $whole_option ? array_merge( get_option( 'camptix_options' ), $_POST['camptix_options'] ) : $_POST['camptix_options'];

		update_option( 'camptix_options', $value );

		$this->assertSame( $version, get_option( 'camptix_options' )['version'] );
		$this->assertSame( 'Renamed event', get_option( 'camptix_options' )['event_name'] );
	}

	/**
	 * Writes of the option during a Setup save.
	 *
	 * @return array
	 */
	public function data_writes_after_an_upgrade() {
		return array(
			'the Setup form'               => array( false ),
			'another write in the request' => array( true ),
		);
	}

	/**
	 * A write of the whole option that doesn't come from the Setup form keeps the version it passes.
	 */
	public function test_version_is_stored_outside_the_setup_screen() {
		wp_set_current_user( self::$admin_id );

		$version = get_option( 'camptix_options' )['version'] + 1;

		update_option( 'camptix_options', array_merge( get_option( 'camptix_options' ), array( 'version' => $version ) ) );

		$this->assertSame( $version, get_option( 'camptix_options' )['version'] );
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
