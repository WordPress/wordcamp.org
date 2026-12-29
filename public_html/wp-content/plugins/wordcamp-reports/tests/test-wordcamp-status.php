<?php
/**
 * Tests for the WordCamp Status report.
 *
 * @package WordCamp\Reports
 */

namespace WordCamp\Reports\Tests;

use WP_UnitTestCase;
use WordCamp\Reports\Report\WordCamp_Status;

defined( 'WPINC' ) || die();

require_once dirname( __DIR__, 2 ) . '/camptix/tests/trait-wordcamp-root-blog.php';

/**
 * @group wordcamp-reports
 *
 * @covers \WordCamp\Reports\Report\WordCamp_Status::get_data
 */
class Test_WordCamp_Status extends WP_UnitTestCase {
	use \CampTix_Root_Blog_Fixture;

	/**
	 * Create Central, which has the `wordcamp` posts.
	 *
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::create_wordcamp_root_blog( $factory );
	}

	/**
	 * Remove Central.
	 */
	public static function wpTearDownAfterClass() {
		self::delete_wordcamp_root_blog();
	}

	/**
	 * Run each test on Central.
	 */
	public function set_up() {
		parent::set_up();

		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );
	}

	/**
	 * Switch back from Central.
	 */
	public function tear_down() {
		restore_current_blog();

		parent::tear_down();
	}

	/**
	 * Create a camp whose status changed in February 2019.
	 *
	 * @param string $title      The post's title.
	 * @param string $start_date When the camp starts, or an empty string if it isn't known.
	 * @param int    $site_id    The camp's site, or 0 if it isn't connected to one.
	 * @param string $url        The camp's URL.
	 * @param string $post_date  When the post was created.
	 *
	 * @return int
	 */
	protected function create_camp( $title, $start_date, $site_id = 0, $url = '', $post_date = '2019-01-01 00:00:00' ) {
		$camp_id = self::factory()->post->create(
			array(
				'post_type'   => WCPT_POST_TYPE_ID,
				'post_status' => 'wcpt-scheduled',
				'post_title'  => $title,
				'post_date'   => $post_date,
			)
		);

		// Creating the camp can log a status change, and set defaults.
		foreach ( array_keys( get_post_meta( $camp_id ) ) as $key ) {
			delete_post_meta( $camp_id, $key );
		}

		$meta = array(
			'_site_id'                => $site_id,
			'Start Date (YYYY-mm-dd)' => strtotime( $start_date ),
			'URL'                     => $url,
			'_status_change'          => array(
				'timestamp' => strtotime( '2019-02-10 12:00:00 UTC' ),
				'user_id'   => 0,
				'message'   => 'Needs Schedule &rarr; WordCamp Scheduled',
			),
		);

		foreach ( array_filter( $meta ) as $key => $value ) {
			add_post_meta( $camp_id, $key, $value );
		}

		return $camp_id;
	}

	/**
	 * Get the names in the report for February 2019.
	 *
	 * @return string[] The names, keyed by post ID.
	 */
	protected function get_reported_names() {
		$report = new WordCamp_Status( '2019-02-01', '2019-02-28', '', array( 'cache_data' => false ) );
		$data   = $report->get_data();

		$this->assertSame( array(), $report->error->get_error_codes() );

		return wp_list_pluck( $data, 'name' );
	}

	/**
	 * Every camp has the name that `get_wordcamp_name()` gives its site.
	 */
	public function test_names_match_the_name_of_the_site() {
		$undated  = self::factory()->blog->create( array( 'title' => 'Undated Site' ) );
		$url_only = self::factory()->blog->create(
			array(
				'domain' => 'url-only.wordcamp.test',
				'path'   => '/2019/',
				'title'  => 'URL Only Site',
			)
		);

		// The sites with IDs in the 900,000s don't exist.
		$expected = array(
			$this->create_camp( 'WordCamp Zürich &amp; Co', '2019-06-01', 900001 ) => 'WordCamp Zürich &amp; Co 2019',
			$this->create_camp( 'WordCamp 2019 Paris', '2019-06-01', 900002 ) => 'WordCamp 2019 Paris',
			$this->create_camp( 'WordCamp Undated', '', $undated ) => 'Undated Site',
			$this->create_camp( 'WordCamp URL Only', '2019-06-01', 0, 'https://url-only.wordcamp.test/2019/' ) => 'URL Only Site',
			$this->create_camp( 'WordCamp No Site', '2019-06-01' ) => 'WordCamp No Site',
		);

		$this->assertSame( $url_only, get_wordcamp_site_id( get_post( array_search( 'URL Only Site', $expected, true ) ) ) );
		$this->assertEquals( $expected, $this->get_reported_names() );
	}

	/**
	 * Camps that share a site all have the name of the newest one, even if that one isn't in the report.
	 */
	public function test_camps_that_share_a_site_have_the_same_name() {
		$site   = self::factory()->blog->create();
		$older  = $this->create_camp( 'WordCamp Older', '2019-06-01', $site, '', '2018-01-01 00:00:00' );
		$newest = $this->create_camp( 'WordCamp Newest', '2017-06-01', $site, '', '2018-06-01 00:00:00' );
		$names  = $this->get_reported_names();

		$this->assertArrayNotHasKey( $newest, $names );
		$this->assertSame( 'WordCamp Newest 2017', $names[ $older ] );
	}

	/**
	 * Camps aren't looked up one by one to get their names.
	 */
	public function test_names_do_not_need_a_query_per_camp() {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->create_camp( "WordCamp City $i", '2019-06-01', 900010 + $i );
		}

		$lookups = 0;
		$count   = function ( $query ) use ( &$lookups ) {
			$lookups += (int) str_contains( $query, "'_site_id'" );

			return $query;
		};

		add_filter( 'query', $count );
		$names = $this->get_reported_names();
		remove_filter( 'query', $count );

		$this->assertCount( 3, $names );
		$this->assertSame( 1, $lookups );
	}
}
