<?php

namespace WordPressdotorg\Theme\Events_2023\Tests;

use WP_UnitTestCase;

defined( 'WPINC' ) || die();

require_once dirname( __DIR__ ) . '/inc/scripts.php';

/**
 * Where the page prints the map and event list scripts.
 *
 * @group events-2023
 */
class Test_Scripts extends WP_UnitTestCase {
	/**
	 * The scripts registered before the test.
	 *
	 * @var \WP_Scripts|null
	 */
	protected $original_scripts;

	/**
	 * Start with fresh scripts.
	 */
	public function set_up() {
		parent::set_up();

		$this->original_scripts = $GLOBALS['wp_scripts'] ?? null;

		unset( $GLOBALS['wp_scripts'] );
	}

	/**
	 * Restore the original scripts.
	 */
	public function tear_down() {
		$GLOBALS['wp_scripts'] = $this->original_scripts; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		parent::tear_down();
	}

	/**
	 * React and the scripts that need it are printed in the footer.
	 */
	public function test_view_scripts_do_not_block_first_paint() {
		$react        = array( 'react', 'react-dom', 'react-jsx-runtime' );
		$view_scripts = array( 'wporg-google-map-view-script', 'wporg-event-list-view-script-2' );

		// Gutenberg registers React for the header.
		foreach ( $react as $handle ) {
			wp_deregister_script( $handle );
			wp_register_script( $handle, "https://example.org/$handle.js", array(), '1', false );
		}

		foreach ( $view_scripts as $handle ) {
			wp_enqueue_script( $handle, "https://example.org/$handle.js", array( ...$react, 'wp-i18n' ), '1', array( 'strategy' => 'defer' ) );
		}

		do_action( 'wp_enqueue_scripts' );

		$head   = get_echo( array( wp_scripts(), 'do_head_items' ) );
		$footer = get_echo( array( wp_scripts(), 'do_footer_items' ) );

		foreach ( array( ...$react, ...$view_scripts ) as $handle ) {
			$this->assertStringNotContainsString( "id=\"$handle-js\"", $head );
			$this->assertStringContainsString( "id=\"$handle-js\"", $footer );
		}
	}
}
