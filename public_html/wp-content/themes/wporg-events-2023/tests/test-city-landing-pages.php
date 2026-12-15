<?php

namespace WordPressdotorg\Theme\Events_2023\Tests;

use WordCamp\Tests\Database_TestCase;
use function WordPressdotorg\Events_2023\{ is_city_landing_page, get_city_landing_sites };

defined( 'WPINC' ) || die();

require_once dirname( __DIR__ ) . '/inc/city-landing-pages.php';

/**
 * Tests for which requests are city landing pages, against the `/rome/2024/training/` site the base class creates.
 *
 * @group events-2023
 */
class Test_City_Landing_Pages extends Database_TestCase {
	/**
	 * Clear the request the tests write into the global `WP` object.
	 */
	public function tear_down() {
		global $wp;

		$wp->request    = '';
		$wp->query_vars = array();

		parent::tear_down();
	}

	/**
	 * Only `/city/` and `/city/<year or type>/` made of slug characters are landing pages.
	 *
	 * @dataProvider data_requests
	 *
	 * @covers \WordPressdotorg\Events_2023\is_city_landing_page
	 *
	 * @param string $request    The request path, as `WP::$request` holds it.
	 * @param bool   $is_landing Whether it should be a landing page.
	 */
	public function test_is_city_landing_page( $request, $is_landing ) {
		global $wp;

		$wp->request    = $request;
		$wp->query_vars = array( 'pagename' => $request );

		$this->assertSame( $is_landing, is_city_landing_page() );
	}

	/**
	 * Request paths and whether each is a landing page.
	 *
	 * @return array[]
	 */
	public function data_requests() {
		return array(
			'city'                  => array( 'rome', true ),
			'city and year'         => array( 'rome/2024', true ),
			'city and type'         => array( 'rome/training', true ),
			'unknown city'          => array( 'zzqxnotacity', false ),
			'wildcard city'         => array( '.*', false ),
			'dot wildcard'          => array( 'r.me', false ),
			'bracket city'          => array( 'r[o]me', false ),
			'unbalanced paren'      => array( '(', false ),
			'wildcard type'         => array( 'rome/.*', false ),
			'three parts'           => array( 'rome/a/b', false ),
			'trailing newline'      => array( "rome\n", false ),
		);
	}

	/**
	 * A landing page lists the city's sites, narrowed by year or type, and its parts are matched as text.
	 *
	 * @dataProvider data_landing_sites
	 *
	 * @covers \WordPressdotorg\Events_2023\get_city_landing_sites
	 *
	 * @param string $request_uri The landing page path.
	 * @param bool   $finds_rome  Whether it should list the Rome training site.
	 */
	public function test_get_city_landing_sites( $request_uri, $finds_rome ) {
		$rome     = (int) get_site_by_path( 'events.wordpress.test', '/rome/2024/training/' )->blog_id;
		$expected = $finds_rome ? array( $rome ) : array();

		$this->assertSame( $expected, array_map( 'intval', wp_list_pluck( get_city_landing_sites( $request_uri, 10 ), 'blog_id' ) ) );
	}

	/**
	 * Landing page paths and whether each lists the Rome training site.
	 *
	 * @return array[]
	 */
	public function data_landing_sites() {
		return array(
			'city'          => array( '/rome/', true ),
			'year'          => array( '/rome/2024/', true ),
			'other year'    => array( '/rome/2023/', false ),
			'type'          => array( '/rome/training/', true ),
			'other type'    => array( '/rome/contributor-day/', false ),
			'zero year'     => array( '/rome/0000/', false ),
			'wildcard type' => array( '/rome/.*/', false ),
			'wildcard city' => array( '/.*/', false ),
		);
	}
}
