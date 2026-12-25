<?php

namespace WordCamp\Coming_Soon_Page\Tests;

use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * @group coming-soon-page
 *
 * @covers WCCSP_Settings::clear_static_page_cache
 */
class Test_Page_Cache extends WP_UnitTestCase {
	/**
	 * Load the Super Cache stand-in.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		require_once __DIR__ . '/stub-super-cache.php';
	}

	/**
	 * Start each test with saved settings and nothing cleared.
	 */
	public function set_up() {
		parent::set_up();

		update_option( 'wccsp_settings', array( 'enabled' => 'off' ) );
		$GLOBALS['wccsp_test_cleared_sites'] = array();
	}

	/**
	 * Clean up the recorded calls.
	 */
	public function tear_down() {
		unset( $GLOBALS['wccsp_test_cleared_sites'] );

		parent::tear_down();
	}

	/**
	 * Turning the page on or off clears this site only. A site ID of 0 would clear every site.
	 */
	public function test_change_clears_only_the_current_site() {
		update_option( 'wccsp_settings', array( 'enabled' => 'on' ) );
		$this->assertSame( array( get_current_blog_id() ), $GLOBALS['wccsp_test_cleared_sites'] );

		update_option( 'wccsp_settings', array( 'enabled' => 'off' ) );
		$this->assertSame( array( get_current_blog_id(), get_current_blog_id() ), $GLOBALS['wccsp_test_cleared_sites'] );
	}

	/**
	 * Saving the same settings again clears nothing.
	 */
	public function test_unchanged_settings_clear_nothing() {
		update_option( 'wccsp_settings', array( 'enabled' => 'off' ) );

		$this->assertSame( array(), $GLOBALS['wccsp_test_cleared_sites'] );
	}

	/**
	 * Settings changed from another site clear the site they belong to.
	 */
	public function test_switched_site_clears_the_switched_site() {
		$site_id = self::factory()->blog->create();

		switch_to_blog( $site_id );
		add_option( 'wccsp_settings', array( 'enabled' => 'on' ) );
		update_option( 'wccsp_settings', array( 'enabled' => 'off' ) );
		restore_current_blog();

		$this->assertNotSame( get_current_blog_id(), $site_id );
		$this->assertSame( array( $site_id ), $GLOBALS['wccsp_test_cleared_sites'] );
	}
}
