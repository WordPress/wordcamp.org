<?php

namespace WordCamp\Security\Tests;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * @group mu-plugins
 * @group security
 */
class Test_Security extends WP_UnitTestCase {
	/**
	 * Parse requests without serving them: serving one ends the run.
	 */
	public function set_up() {
		parent::set_up();

		remove_action( 'parse_request', 'rest_api_loaded' );

		// `go_to()` in earlier tests replaces `$wp`, dropping the query var `init` added.
		$GLOBALS['wp']->add_query_var( 'rest_route' );
	}

	/**
	 * Leave the request clean for whatever runs next.
	 */
	public function tear_down() {
		unset( $_GET['rest_route'] );
		set_current_screen( 'front' );

		parent::tear_down();
	}

	/**
	 * Parse a request for a REST route, as `wp()` does.
	 *
	 * @return array The query variables.
	 */
	protected function parse_rest_request() {
		$_GET['rest_route'] = '/wp/v2/posts';

		$GLOBALS['wp']->parse_request();

		return $GLOBALS['wp']->query_vars;
	}

	/**
	 * @covers WordCamp\Security\serve_rest_requests_from_front_end
	 */
	public function test_front_end_serves_rest_requests() {
		set_current_screen( 'front' );

		$this->assertSame( '/wp/v2/posts', $this->parse_rest_request()['rest_route'] ?? null );
	}

	/**
	 * @covers WordCamp\Security\serve_rest_requests_from_front_end
	 */
	public function test_admin_screens_do_not_serve_rest_requests() {
		set_current_screen( 'edit-post' );

		$this->assertArrayNotHasKey( 'rest_route', $this->parse_rest_request() );
	}
}
