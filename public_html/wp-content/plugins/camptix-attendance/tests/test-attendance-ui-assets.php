<?php

defined( 'WPINC' ) || die();

/**
 * Tests for the scripts the Attendance UI loads.
 *
 * @group camptix-attendance
 */
class Test_Attendance_UI_Assets extends WP_UnitTestCase {
	/**
	 * Scripts registry to put back after each test.
	 *
	 * @var WP_Scripts
	 */
	protected $original_scripts;

	/**
	 * Styles registry to put back after each test.
	 *
	 * @var WP_Styles
	 */
	protected $original_styles;

	/**
	 * Start with nothing enqueued.
	 */
	public function set_up() {
		parent::set_up();

		$this->original_scripts = $GLOBALS['wp_scripts'] ?? null;
		$this->original_styles  = $GLOBALS['wp_styles'] ?? null;
		$GLOBALS['wp_scripts']  = new WP_Scripts();
		$GLOBALS['wp_styles']   = new WP_Styles();
	}

	/**
	 * Restore the script and style registries.
	 */
	public function tear_down() {
		$GLOBALS['wp_scripts'] = $this->original_scripts;
		$GLOBALS['wp_styles']  = $this->original_styles;

		parent::tear_down();
	}

	/**
	 * Render the Attendance UI page.
	 *
	 * @param bool $qr_enabled
	 *
	 * @return string
	 */
	protected function render_page( $qr_enabled ) {
		$addon             = new CampTix_Attendance();
		$addon->qr_enabled = $qr_enabled;
		$template          = $addon->setup_attendance_ui( '' );

		$_GET['camptix-attendance'] = 'secret';

		ob_start();
		require $template;
		$page = ob_get_clean();

		unset( $_GET['camptix-attendance'] );

		return $page;
	}

	/**
	 * @covers CampTix_Attendance::setup_attendance_ui
	 */
	public function test_no_scanner_or_sounds_when_scanning_is_off() {
		$page = $this->render_page( false );

		$this->assertStringContainsString( 'assets/attendance-ui.js', $page );
		$this->assertStringContainsString( 'assets/jquery.fastbutton.js', $page );
		$this->assertStringNotContainsString( 'html5-qrcode.min.js', $page );
		$this->assertStringNotContainsString( 'attendance-ui-sounds.js', $page );
	}

	/**
	 * The app needs the scanner library right away, but must not wait for the sounds.
	 *
	 * @covers CampTix_Attendance::setup_attendance_ui
	 */
	public function test_scanner_blocks_and_sounds_are_async_when_scanning_is_on() {
		$page = $this->render_page( true );

		$this->assertLessThan( strpos( $page, 'assets/attendance-ui.js' ), strpos( $page, 'html5-qrcode.min.js' ) );

		$async = array();
		$tags  = new WP_HTML_Tag_Processor( $page );

		while ( $tags->next_tag( 'script' ) ) {
			$async[ $tags->get_attribute( 'id' ) ?? '' ] = (bool) $tags->get_attribute( 'async' );
		}

		$this->assertFalse( $async['html5-qr-scanner-js'] );
		$this->assertFalse( $async['camptix-attendance-ui-js'] );
		$this->assertTrue( $async['camptix-attendance-ui-sounds-js'] );
	}
}
