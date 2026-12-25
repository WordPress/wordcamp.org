<?php

namespace WordPressdotorg\Theme\Events_2023\Tests;

use WordCamp\Tests\Database_TestCase;
use WP_UnitTest_Factory;
use function WordPressdotorg\Events_2023\{ add_city_landing_page_query_vars, add_landing_page_to_cache_key, get_city_landing_page_events, get_city_landing_page_title, get_city_landing_sites, get_events, is_city_landing_page, prime_query_cache, schedule_cron_jobs };
use function WordPressdotorg\MU_Plugins\Google_Map\get_cache_key;
use const WordPressdotorg\Events_2023\{ FILTER_SLUG, PLACEHOLDER_PAGE };

defined( 'WPINC' ) || die();

require_once __DIR__ . '/fixtures/google-map-cache.php';
require_once dirname( __DIR__ ) . '/inc/city-landing-pages.php';

/**
 * Tests for city landing pages, against `/rome/2024/training/` from the base class and the sites added here.
 *
 * @group events-2023
 */
class Test_City_Landing_Pages extends Database_TestCase {
	/**
	 * Sites added on top of the base class's.
	 *
	 * @var int[]
	 */
	protected static $extra_site_ids = array();

	/**
	 * The URLs of Rome's public camps, newest first.
	 */
	const ROME_CAMPS = array( 'https://events.wordpress.test/rome/2025/training-2/', 'https://events.wordpress.test/rome/2024/training/' );

	/**
	 * Add a suffixed Rome type, a city whose only type has digits, and camps in several statuses.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		parent::wpSetUpBeforeClass( $factory );

		foreach ( array( '/rome/2025/training-2/', '/milan/2025/wp20/' ) as $site_path ) {
			self::$extra_site_ids[] = $factory->blog->create( array(
				'domain'     => 'events.wordpress.test',
				'path'       => $site_path,
				'network_id' => EVENTS_NETWORK_ID,
			) );
		}

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );

		$camps = array(
			'/rome/2024/training/'          => 'wcpt-scheduled',
			'/milan/2025/wp20/'             => 'wcpt-scheduled',
			'/rome/2024/training/cancelled' => 'wcpt-cancelled',
			'/rome/2025/training-2/'        => 'wcpt-closed',
		);

		foreach ( $camps as $url_path => $status ) {
			$factory->post->create( array(
				'post_type'   => 'wordcamp',
				'post_status' => $status,
				'meta_input'  => array(
					'_site_id'                => get_site_by_path( 'events.wordpress.test', $url_path )->blog_id,
					'URL'                     => 'https://events.wordpress.test' . $url_path,
					'_venue_coordinates'      => array(
						'latitude'  => 41.9,
						'longitude' => 12.5,
					),
					'Start Date (YYYY-mm-dd)' => strtotime( '+1 month' ),
				),
			) );
		}

		restore_current_blog();
	}

	/**
	 * Delete the sites added here.
	 */
	public static function wpTearDownAfterClass() {
		foreach ( self::$extra_site_ids as $site_id ) {
			wp_delete_site( $site_id );
		}

		parent::wpTearDownAfterClass();
	}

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
	 * A landing page's map lists its city's public camps after the request is pointed at the placeholder page.
	 *
	 * @covers \WordPressdotorg\Events_2023\get_events
	 * @covers \WordPressdotorg\Events_2023\add_landing_page_to_cache_key
	 */
	public function test_landing_page_lists_city_events() {
		global $wp;

		self::factory()->post->create( array(
			'post_type'   => 'page',
			'post_name'   => PLACEHOLDER_PAGE,
			'post_status' => 'publish',
		) );
		add_filter( 'wp_using_themes', '__return_true' );

		$wp->request    = 'Rome';
		$wp->query_vars = array( 'pagename' => 'Rome' );
		add_city_landing_page_query_vars( $wp );

		$this->assertSame( PLACEHOLDER_PAGE, $wp->query_vars['pagename'] );
		$this->assertSame( self::ROME_CAMPS, wp_list_pluck( get_events( array() ), 'url' ) );
		$this->assertSame( '/rome/', add_landing_page_to_cache_key( array( 'filter_slug' => FILTER_SLUG ) )['landing_page'] );
	}

	/**
	 * Each landing page lists only the camps of the sites it covers.
	 *
	 * @dataProvider data_landing_page_events
	 *
	 * @covers \WordPressdotorg\Events_2023\get_city_landing_page_events
	 *
	 * @param string   $request_uri The landing page path.
	 * @param string[] $urls        The camp URLs it should list.
	 */
	public function test_get_city_landing_page_events( $request_uri, $urls ) {
		$this->assertSame( $urls, wp_list_pluck( get_city_landing_page_events( $request_uri ), 'url' ) );
	}

	/**
	 * Landing page paths and the camp URLs each lists.
	 *
	 * @return array[]
	 */
	public function data_landing_page_events() {
		return array(
			'city'          => array( '/rome/', self::ROME_CAMPS ),
			'type'          => array( '/rome/training/', self::ROME_CAMPS ),
			'year'          => array( '/rome/2024/', array( 'https://events.wordpress.test/rome/2024/training/' ) ),
			'numbered type' => array( '/milan/wp20/', array( 'https://events.wordpress.test/milan/2025/wp20/' ) ),
			'no sites'      => array( '/rome/2023/', array() ),
		);
	}

	/**
	 * Only `/city/` and `/city/<year or type>/` made of slug characters, with a site behind them, are landing pages.
	 *
	 * @dataProvider data_requests
	 *
	 * @covers \WordPressdotorg\Events_2023\is_city_landing_page
	 *
	 * @param string $request    The request path, as `WP::$request` holds it.
	 * @param bool   $is_landing Whether it should be a landing page.
	 */
	public function test_is_city_landing_page( $request, $is_landing ) {
		$this->set_request( $request );

		$this->assertSame( $is_landing, is_city_landing_page() );
	}

	/**
	 * A real page at a landing page path is shown instead, without hiding the landing pages below it.
	 *
	 * @covers \WordPressdotorg\Events_2023\is_city_landing_page
	 */
	public function test_real_page_wins() {
		self::factory()->post->create( array(
			'post_type'   => 'page',
			'post_name'   => 'rome',
			'post_status' => 'publish',
		) );

		$this->set_request( 'rome' );
		$this->assertFalse( is_city_landing_page() );

		$this->set_request( 'rome/2024' );
		$this->assertTrue( is_city_landing_page() );
	}

	/**
	 * Saving a camp on Central refreshes the landing pages that list it, and no others.
	 *
	 * @covers \WordCamp_Loader::refresh_city_landing_pages
	 * @covers \WordPressdotorg\Events_2023\prime_query_cache
	 */
	public function test_saving_a_camp_refreshes_its_landing_pages() {
		$hook    = 'events_landing_prime_query_cache';
		$site_id = (int) get_site_by_path( 'events.wordpress.test', '/rome/2025/training-2/' )->blog_id;

		switch_to_blog( EVENTS_ROOT_BLOG_ID );
		prime_query_cache();
		$this->assertSame( self::ROME_CAMPS, wp_list_pluck( $this->get_cached_events( '/rome/' ), 'url' ) );
		$this->assertCount( 1, $this->get_cached_events( '/milan/' ) );
		delete_transient( $this->get_landing_page_cache_key( '/milan/' ) );

		// Creating the camps scheduled refreshes too.
		wp_unschedule_hook( $hook );
		$this->assertFalse( wp_next_scheduled( $hook, array( $site_id ) ) );
		restore_current_blog();

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		$camp = get_wordcamps( array(
			'meta_key'   => '_site_id',
			'meta_value' => $site_id,
		) )[0];
		$year = gmdate( 'Y', $camp->meta['Start Date (YYYY-mm-dd)'][0] );
		wp_update_post( array(
			'ID'         => $camp->ID,
			'post_title' => 'WordPress Training Rome',
		) );
		$this->assertFalse( wp_next_scheduled( $hook, array( $site_id ) ), 'Not scheduled on Central.' );
		restore_current_blog();

		switch_to_blog( EVENTS_ROOT_BLOG_ID );
		$this->assertNotFalse( wp_next_scheduled( $hook, array( $site_id ) ) );
		do_action_ref_array( $hook, array( $site_id ) );

		foreach ( array( '/rome/', '/rome/2025/', '/rome/training/' ) as $page ) {
			$this->assertSame( "WordPress Training Rome $year", $this->get_cached_events( $page )[0]->title, $page );
		}

		$this->assertFalse( $this->get_cached_events( '/milan/' ), 'Other cities are left alone.' );
		restore_current_blog();
	}

	/**
	 * Saving a camp whose site is on the WordCamp network schedules nothing.
	 *
	 * @covers \WordCamp_Loader::refresh_city_landing_pages
	 */
	public function test_saving_a_wordcamp_network_camp_schedules_nothing() {
		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		self::factory()->post->create( array(
			'post_type'  => 'wordcamp',
			'meta_input' => array( '_site_id' => self::$slash_year_2020_site_id ),
		) );
		restore_current_blog();

		switch_to_blog( EVENTS_ROOT_BLOG_ID );
		$this->assertFalse( wp_next_scheduled( 'events_landing_prime_query_cache', array( self::$slash_year_2020_site_id ) ) );
		restore_current_blog();
	}

	/**
	 * Saving a camp that has no site yet schedules nothing, even from the Events network.
	 *
	 * @covers \WordCamp_Loader::refresh_city_landing_pages
	 */
	public function test_saving_a_camp_without_a_site_schedules_nothing() {
		$hook = 'events_landing_prime_query_cache';

		switch_to_blog( EVENTS_ROOT_BLOG_ID );
		wp_unschedule_hook( $hook );
		self::factory()->post->create( array( 'post_type' => 'wordcamp' ) );
		$this->assertFalse( wp_next_scheduled( $hook, array( EVENTS_ROOT_BLOG_ID ) ) );
		restore_current_blog();
	}

	/**
	 * A stored hourly event is replaced by a single twice-daily one.
	 *
	 * @covers \WordPressdotorg\Events_2023\schedule_cron_jobs
	 */
	public function test_stored_hourly_event_becomes_twice_daily() {
		$hook = 'events_landing_prime_query_cache';

		wp_clear_scheduled_hook( $hook );
		wp_schedule_event( time() + 60, 'hourly', $hook );
		schedule_cron_jobs();
		schedule_cron_jobs();

		$this->assertSame( array( 'twicedaily' ), array_column( array_merge( ...array_values( array_column( _get_cron_array(), $hook ) ) ), 'schedule' ) );
	}

	/**
	 * The events cached for a landing page.
	 *
	 * @return array|false
	 */
	protected function get_cached_events( string $page ) {
		return get_transient( $this->get_landing_page_cache_key( $page ) );
	}

	/**
	 * The cache key that `prime_query_cache()` uses for a landing page.
	 */
	protected function get_landing_page_cache_key( string $page ): string {
		return get_cache_key( array(
			'filter_slug'     => FILTER_SLUG,
			'start_timestamp' => 0,
			'end_timestamp'   => 0,
			'landing_page'    => $page,
		) );
	}

	/**
	 * Set the request and the query vars that the page rewrite rule gives it.
	 *
	 * @param string $request The request path, as `WP::$request` holds it.
	 */
	protected function set_request( $request ) {
		global $wp;

		$wp->request    = $request;
		$wp->query_vars = preg_match( '#^(.+?)/([0-9]+)$#', $request, $matches )
			? array(
				'pagename' => $matches[1], 'page' => $matches[2],
			)
			: array( 'pagename' => $request );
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
			'city of numbered type' => array( 'milan', true ),
			'year without a site'   => array( 'rome/2023', false ),
			'type without a site'   => array( 'rome/anything', false ),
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
	 * @param string   $request_uri The landing page path.
	 * @param string[] $paths       The site paths it should list, newest first.
	 */
	public function test_get_city_landing_sites( $request_uri, $paths ) {
		$sites = get_city_landing_sites( $request_uri, 10 );

		$this->assertSame( $paths, array_map( fn( $site ) => get_site( $site->blog_id )->path, $sites ) );
	}

	/**
	 * Landing page paths and the site paths each lists.
	 *
	 * @return array[]
	 */
	public function data_landing_sites() {
		return array(
			'city'          => array( '/rome/', array( '/rome/2025/training-2/', '/rome/2024/training/' ) ),
			'year'          => array( '/rome/2024/', array( '/rome/2024/training/' ) ),
			'other year'    => array( '/rome/2023/', array() ),
			'type'          => array( '/rome/training/', array( '/rome/2025/training-2/', '/rome/2024/training/' ) ),
			'suffixed type' => array( '/rome/training-2/', array( '/rome/2025/training-2/' ) ),
			'other type'    => array( '/rome/contributor-day/', array() ),
			'zero year'     => array( '/rome/0000/', array() ),
			'wildcard type' => array( '/rome/.*/', array() ),
			'wildcard city' => array( '/.*/', array() ),
		);
	}

	/**
	 * City landing page requests produce a readable title for the city, year, or type.
	 *
	 * @dataProvider data_landing_page_titles
	 *
	 * @covers \WordPressdotorg\Events_2023\get_city_landing_page_title
	 *
	 * @param string $request  The request path.
	 * @param string $expected The formatted page title.
	 */
	public function test_get_city_landing_page_title( $request, $expected ) {
		$this->assertSame( $expected, get_city_landing_page_title( $request ) );
	}

	/**
	 * Request paths and their expected formatted landing page titles.
	 *
	 * @return array[]
	 */
	public function data_landing_page_titles() {
		return array(
			'city'             => array( 'rome', 'Events in Rome' ),
			'uppercase city'   => array( 'Rome', 'Events in Rome' ),
			'multi-word city'  => array( 'new-york', 'Events in New York' ),
			'underscored city' => array( 'new_york', 'Events in New York' ),
			'city and year'    => array( 'rome/2024', 'Events in Rome (2024)' ),
			'city and type'    => array( 'rome/training', 'Events in Rome: Training' ),
			'suffixed type'    => array( 'rome/training-2', 'Events in Rome: Training' ),
			'hyphenated type'  => array( 'new-york/contributor-day', 'Events in New York: Contributor Day' ),
			'wp acronym'       => array( 'milan/wp20', 'Events in Milan: WP20' ),
			'wp word'          => array( 'new-york/wp-day', 'Events in New York: WP Day' ),
			'invalid request'  => array( 'rome/a/b', '' ),
		);
	}

	/**
	 * The placeholder page and document title hooks use the dynamic city title on landing requests only.
	 *
	 * @covers \WordPressdotorg\Events_2023\filter_city_landing_page_title
	 * @covers \WordPressdotorg\Events_2023\filter_city_landing_document_title
	 */
	public function test_title_filters() {
		$placeholder_id = self::factory()->post->create( array(
			'post_type'   => 'page',
			'post_name'   => PLACEHOLDER_PAGE,
			'post_title'  => 'City Landing Page',
			'post_status' => 'publish',
		) );

		$other_page_id = self::factory()->post->create( array(
			'post_type'   => 'page',
			'post_name'   => 'about',
			'post_title'  => 'About',
			'post_status' => 'publish',
		) );

		$this->set_request( 'rome/2024' );

		$this->assertSame( 'Events in Rome (2024)', get_the_title( $placeholder_id ) );
		$this->assertSame( 'About', get_the_title( $other_page_id ) );
		$this->assertStringStartsWith( 'Events in Rome (2024)', wp_get_document_title() );

		// Visiting the placeholder page directly is not a city landing page, so its own title stays intact.
		$this->set_request( PLACEHOLDER_PAGE );

		$this->assertSame( 'City Landing Page', get_the_title( $placeholder_id ) );
		$this->assertStringNotContainsString( 'Events in', wp_get_document_title() );
	}
}
