<?php

namespace WordCamp\Error_Handling\Tests;
use WP_UnitTestCase;
use function WordCamp\Error_Handling\{ get_destination_channels, handle_error, is_third_party_file };
use const WordCamp\Error_Handling\ERROR_RATE_LIMITING_DIR;

defined( 'WPINC' ) || die();

/**
 * @group mu-plugins
 * @group error-handler
 */
class Test_Error_Handling extends WP_UnitTestCase {
	/**
	 * The level `wp_debug_mode()` sets when `WP_DEBUG` is off. It leaves out notices and deprecations.
	 */
	const WP_DEBUG_OFF_LEVEL = E_CORE_ERROR | E_CORE_WARNING | E_COMPILE_ERROR | E_ERROR | E_WARNING | E_PARSE | E_USER_ERROR | E_USER_WARNING | E_RECOVERABLE_ERROR;

	/**
	 * The error level before the test.
	 *
	 * @var int
	 */
	protected $error_reporting;

	/**
	 * Rate-limiting records the test may have created.
	 *
	 * @var string[]
	 */
	protected $error_records = array();

	/**
	 * Remember the error level, which some tests change.
	 */
	public function set_up() {
		parent::set_up();

		$this->error_reporting = error_reporting();
	}

	/**
	 * Restore the error level and remove the test's rate-limiting records.
	 */
	public function tear_down() {
		error_reporting( $this->error_reporting );

		foreach ( $this->error_records as $record ) {
			wp_delete_file( $record );
		}

		parent::tear_down();
	}

	/**
	 * The rate-limiting record that `handle_error()` writes when it reports an error.
	 *
	 * @param int    $err_no
	 * @param string $file
	 * @param int    $line
	 *
	 * @return string
	 */
	protected function get_error_record_file( $err_no, $file, $line ) {
		$record = ERROR_RATE_LIMITING_DIR . '/' . substr( base64_encode( "$file-$line-$err_no" ), -254 );

		$this->error_records[] = $record;

		return $record;
	}

	/**
	 * Errors silenced with the `@` operator aren't reported.
	 *
	 * @covers WordCamp\Error_Handling\handle_error
	 *
	 * @dataProvider data_handle_error
	 */
	public function test_silenced_errors_are_not_reported( $level, $err_no, $line ) {
		$file   = WP_PLUGIN_DIR . '/wcpt/wcpt-admin.php';
		$record = $this->get_error_record_file( $err_no, $file, $line );

		error_reporting( $level );
		@handle_error( $err_no, 'An error silenced with @', $file, $line ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Silencing is what this tests.

		$this->assertFileDoesNotExist( $record );
	}

	/**
	 * Errors that aren't silenced are reported, including the types the error level leaves out.
	 *
	 * @covers WordCamp\Error_Handling\handle_error
	 *
	 * @dataProvider data_handle_error
	 */
	public function test_errors_are_reported( $level, $err_no, $line ) {
		$file   = WP_PLUGIN_DIR . '/wcpt/wcpt-admin.php';
		$record = $this->get_error_record_file( $err_no, $file, $line );

		error_reporting( $level );
		handle_error( $err_no, 'An error', $file, $line );

		$this->assertFileExists( $record );
	}

	/**
	 * Errors aren't reported while the error level is `0`.
	 *
	 * @covers WordCamp\Error_Handling\handle_error
	 */
	public function test_errors_are_not_reported_at_level_zero() {
		$file   = WP_PLUGIN_DIR . '/wcpt/wcpt-admin.php';
		$record = $this->get_error_record_file( E_WARNING, $file, 90004 );

		error_reporting( 0 );
		handle_error( E_WARNING, 'An error at level 0', $file, 90004 );

		$this->assertFileDoesNotExist( $record );
	}

	/**
	 * Test cases for test_silenced_errors_are_not_reported() and test_errors_are_reported().
	 *
	 * @return array
	 */
	public function data_handle_error() {
		return array(
			'WP_DEBUG on, warning'      => array( E_ALL, E_WARNING, 90001 ),
			'WP_DEBUG off, warning'     => array( self::WP_DEBUG_OFF_LEVEL, E_WARNING, 90002 ),
			'WP_DEBUG off, deprecation' => array( self::WP_DEBUG_OFF_LEVEL, E_USER_DEPRECATED, 90003 ),
		);
	}

	/**
	 * PHP 8 doesn't silence fatal errors with the `@` operator, so they're reported.
	 *
	 * @covers WordCamp\Error_Handling\handle_error
	 *
	 * @dataProvider data_fatal_errors
	 */
	public function test_fatal_errors_inside_silenced_code_are_reported( $level, $err_no, $line ) {
		$file   = WP_PLUGIN_DIR . '/wcpt/wcpt-admin.php';
		$record = $this->get_error_record_file( $err_no, $file, $line );

		error_reporting( $level );
		@handle_error( $err_no, 'A fatal error inside @', $file, $line ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Silencing is what this tests.

		$this->assertFileExists( $record );
	}

	/**
	 * Test cases for test_fatal_errors_inside_silenced_code_are_reported().
	 *
	 * @return array
	 */
	public function data_fatal_errors() {
		return array(
			'WP_DEBUG on, user error'  => array( E_ALL, E_USER_ERROR, 90011 ),
			'WP_DEBUG off, user error' => array( self::WP_DEBUG_OFF_LEVEL, E_USER_ERROR, 90012 ),
			'WP_DEBUG off, error'      => array( self::WP_DEBUG_OFF_LEVEL, E_ERROR, 90013 ),
		);
	}

	/**
	 * @covers WordCamp\Error_Handling\is_third_party_file
	 *
	 * @dataProvider data_is_third_party_file
	 */
	public function test_is_third_party_file( $file, $expected ) {
		$actual = is_third_party_file( $file );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Test cases for test_is_third_party_file().
	 *
	 * @return array
	 */
	public function data_is_third_party_file() {
		// Be careful to use trailing slashes correctly, see the note in `is_third_party_file()`.

		return array(
			/*
			 * Third party code.
			 */
			'xmlrpc' => array(
				ABSPATH . 'xmlrpc.php',
				true,
			),

			'core `wp-*.php` root file' => array(
				ABSPATH . 'wp-cron.php',
				true,
			),

			'core admin' => array(
				ABSPATH . 'wp-admin/includes/class-wp-site-health.php',
				true,
			),

			'core include' => array(
				ABSPATH . 'wp-includes/SimplePie/Registry.php',
				true,
			),

			'core-themes' => array(
				WP_CONTENT_DIR . '/themes/twentytwenty/functions.php',
				true,
			),

			'camptix-paystack' => array(
				WP_PLUGIN_DIR . '/camptix-paystack/includes/class-paystack.php',
				true,
			),

			/*
			 * Exceptions.
			 */
			"`index.php` could be Core's front controller, or our wrapper" => array(
				ABSPATH . 'index.php',
				false,
			),

			'gutenberg errors are sent to a special channel' => array(
				WP_PLUGIN_DIR . '/gutenberg/build/block-library/blocks/latest-posts.php',
				false,
			),

			'jetpack errors are sent to a special channel' => array(
				WP_PLUGIN_DIR . '/jetpack/jetpack.php',
				false,
			),

			/*
			 * WordCamp code.
			 */
			'wp-config.php' => array(
				ABSPATH . 'wp-config.php',
				false,
			),

			'cron mu-plugin' => array(
				SUT_WPMU_PLUGIN_DIR . '/cron.php',
				false,
			),

			'wcpt' => array(
				WP_PLUGIN_DIR . '/wcpt/wcpt-admin.php',
				false,
			),

			'campsite' => array(
				WP_CONTENT_DIR . '/themes/campsite-2017/functions.php',
				false,
			),
		);
	}

	/**
	 * @covers WordCamp\Error_Handling\get_destination_channels
	 *
	 * @dataProvider data_get_destination_channels
	 */
	public function test_get_destination_channels( $file, $environment, $is_fatal_error, $expected ) {
		$actual = get_destination_channels( $file, $environment, $is_fatal_error );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Test cases for test_get_destination_channels().
	 *
	 * @return array
	 */
	public function data_get_destination_channels() {
		return array(
			'production | jetpack | warning - only jetpack channel' => array(
				WP_PLUGIN_DIR . '/jetpack/jetpack.php',
				'production',
				false,
				array( WORDCAMP_LOGS_JETPACK_SLACK_CHANNEL ),
			),

			'production | gutenberg | warning - only gutenberg channel' => array(
				WP_PLUGIN_DIR . '/gutenberg/build/block-library/blocks/latest-posts.php',
				'production',
				false,
				array( WORDCAMP_LOGS_GUTENBERG_SLACK_CHANNEL ),
			),

			'production | jetpack | fatal - both channels' => array(
				WP_PLUGIN_DIR . '/jetpack/jetpack.php',
				'production',
				true,
				array( WORDCAMP_LOGS_JETPACK_SLACK_CHANNEL, WORDCAMP_LOGS_SLACK_CHANNEL ),
			),

			'production | custom | warning - main channel' => array(
				WP_PLUGIN_DIR . '/wcpt/wcpt-admin.php',
				'production',
				false,
				array( WORDCAMP_LOGS_SLACK_CHANNEL ),
			),

			'production | custom | fatal - main channel' => array(
				WP_PLUGIN_DIR . '/wcpt/wcpt-admin.php',
				'production',
				true,
				array( WORDCAMP_LOGS_SLACK_CHANNEL ),
			),

			'development | gutenberg | warning - ignored' => array(
				WP_PLUGIN_DIR . '/gutenberg/build/block-library/blocks/latest-posts.php',
				'development',
				false,
				array(),
			),

			'development | custom | warning - DM' => array(
				WP_PLUGIN_DIR . '/wcpt/wcpt-admin.php',
				'development',
				false,
				array( SANDBOX_SLACK_USERNAME ),
			),

			'local | custom | fatal - ignored' => array(
				WP_PLUGIN_DIR . '/wcpt/wcpt-admin.php',
				'local',
				true,
				array(),
			),
		);
	}
}
