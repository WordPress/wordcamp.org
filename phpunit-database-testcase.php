<?php

namespace WordCamp\Tests;
use WP_UnitTestCase, WP_UnitTest_Factory;

/**
 * Provides a mock WordCamp.org network of sites to test against.
 *
 * Test classes that need to interact with the database should extend this class, instead of extending
 * `WP_UnitTestCase` directly.
 *
 * Other test cases should extend `WP_UnitTestCase` directly, to avoid the performance delays that this
 * introduces.
 */
class Database_TestCase extends WP_UnitTestCase {
	protected static $central_site_id;
	protected static $events_root_site_id;
	protected static $wordcamp_root_site_id;
	protected static $year_dot_2018_site_id;
	protected static $year_dot_2019_site_id;
	protected static $slash_year_2016_site_id;
	protected static $slash_year_2018_dev_site_id;
	protected static $slash_year_2020_site_id;
	protected static $yearless_site_id;
	protected static $slash_year_with_yearless_site_id;
	protected static $events_rome_training_site_id;

	/**
	 * Whether to create the WordCamp/Events sites beyond the two network roots.
	 *
	 * Creating and deleting them costs about half a second per test class, so subclasses that don't use them should
	 * set this to false.
	 *
	 * @var bool
	 */
	protected static $create_event_sites = true;

	/**
	 * Create sites we'll need for the tests.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		ms_upload_constants();

		global $wpdb;
		// Reset the sites table, so the IDs are predictable. WordPress doesn't respect network_id=1.
		$wpdb->query( "TRUNCATE TABLE $wpdb->site" );
		$wpdb->query( "TRUNCATE TABLE $wpdb->sitemeta" );

		$factory->network->create( array(
			'domain'           => 'wordcamp.test',
			'path'              => '/',
			'subdomain_install' => true,
			'network_id'        => WORDCAMP_NETWORK_ID,
		) );
		$factory->network->create( array(
			'domain'     => 'events.wordpress.test',
			'path'       => '/',
			'network_id' => EVENTS_NETWORK_ID,
		) );

		self::$wordcamp_root_site_id = $factory->blog->create( array(
			'domain'     => 'wordcamp.test',
			'path'       => '/',
			'blog_id'    => WORDCAMP_ROOT_BLOG_ID,
			'network_id' => WORDCAMP_NETWORK_ID,
		) );

		self::$events_root_site_id = $factory->blog->create( array(
			'domain'     => 'events.wordpress.test',
			'path'       => '/',
			'blog_id'    => EVENTS_ROOT_BLOG_ID,
			'network_id' => EVENTS_NETWORK_ID,
		) );

		if ( ! static::$create_event_sites ) {
			return;
		}

		self::$central_site_id = $factory->blog->create( array(
			'domain'     => 'central.wordcamp.test',
			'path'       => '/',
			'network_id' => WORDCAMP_NETWORK_ID,
		) );

		self::$year_dot_2018_site_id = $factory->blog->create( array(
			'domain'     => '2018.seattle.wordcamp.test',
			'path'       => '/',
			'network_id' => WORDCAMP_NETWORK_ID,
		) );

		self::$year_dot_2019_site_id = $factory->blog->create( array(
			'domain'     => '2019.seattle.wordcamp.test',
			'path'       => '/',
			'network_id' => WORDCAMP_NETWORK_ID,
		) );

		self::$slash_year_2016_site_id = $factory->blog->create( array(
			'domain'     => 'vancouver.wordcamp.test',
			'path'       => '/2016/',
			'network_id' => WORDCAMP_NETWORK_ID,
		) );

		self::$slash_year_2018_dev_site_id = $factory->blog->create( array(
			'domain'     => 'vancouver.wordcamp.test',
			'path'       => '/2018-developers/',
			'network_id' => WORDCAMP_NETWORK_ID,
		) );

		self::$slash_year_2020_site_id = $factory->blog->create( array(
			'domain'     => 'vancouver.wordcamp.test',
			'path'       => '/2020/',
			'network_id' => WORDCAMP_NETWORK_ID,
		) );

		// Sites like this are old edge cases from before a consistent structure was enforced.
		self::$yearless_site_id = $factory->blog->create( array(
			'domain'     => 'japan.wordcamp.test',
			'path'       => '/',
			'network_id' => WORDCAMP_NETWORK_ID,
		) );

		// Sites like this are newer and conform to the existing structure, but share a domain with a site that doesn't.
		self::$slash_year_with_yearless_site_id = $factory->blog->create( array(
			'domain'     => 'japan.wordcamp.test',
			'path'       => '/2021/',
			'network_id' => WORDCAMP_NETWORK_ID,
		) );

		self::$events_rome_training_site_id = $factory->blog->create( array(
			'domain'     => 'events.wordpress.test',
			'path'       => '/rome/2024/training/',
			'network_id' => EVENTS_NETWORK_ID,
		) );

		// Simulate renamed sites by adding old_home_url blogmeta.
		add_site_meta( self::$slash_year_2020_site_id, 'old_home_url', 'https://vancouver.wordcamp.test/2019/' );
		add_site_meta( self::$events_rome_training_site_id, 'old_home_url', 'https://events.wordpress.test/rome/2023/training/' );
	}

	/**
	 * Create a camp on Central for the given site.
	 *
	 * @param int    $site_id
	 * @param string $status
	 * @param string $site_key The meta key that links the site.
	 */
	protected function create_camp( $site_id, $status = 'wcpt-cancelled', $site_key = '_site_id' ) {
		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
		self::factory()->post->create( array(
			'post_type'   => 'wordcamp',
			'post_status' => $status,
			'meta_input'  => array( $site_key => $site_id ),
		) );
		wp_cache_delete( 'cancelled_site_ids', 'site-options' );
		restore_current_blog();
	}

	/**
	 * Revert the persistent changes from `wpSetUpBeforeClass()` that won't be automatically cleaned up.
	 */
	public static function wpTearDownAfterClass() {
		global $wpdb;

		wp_delete_site( self::$wordcamp_root_site_id );
		wp_delete_site( self::$events_root_site_id );

		if ( static::$create_event_sites ) {
			wp_delete_site( self::$central_site_id );
			wp_delete_site( self::$year_dot_2018_site_id );
			wp_delete_site( self::$year_dot_2019_site_id );
			wp_delete_site( self::$slash_year_2016_site_id );
			wp_delete_site( self::$slash_year_2018_dev_site_id );
			wp_delete_site( self::$slash_year_2020_site_id );
			wp_delete_site( self::$yearless_site_id );
			wp_delete_site( self::$slash_year_with_yearless_site_id );
			wp_delete_site( self::$events_rome_training_site_id );
		}

		foreach ( [ WORDCAMP_NETWORK_ID, EVENTS_NETWORK_ID ] as $network_id ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE site_id = %d", $network_id ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->site}     WHERE id      = %d", $network_id ) );
		}
	}
}
