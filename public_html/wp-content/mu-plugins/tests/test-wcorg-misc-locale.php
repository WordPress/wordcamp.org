<?php

namespace WordCamp\Misc\Tests;
use Exception;
use WordCamp\Tests\Database_TestCase;
use WP_Locale_Switcher;

defined( 'WPINC' ) || die();

/**
 * Tests for switching languages while switching sites.
 *
 * @group mu-plugins
 * @group locale
 */
class Test_WCORG_Misc_Locale extends Database_TestCase {
	/** @var int The number of times the translations were reloaded. */
	protected $reloads = 0;

	/** @var string[] The `wordcamporg` mofiles that were requested. */
	protected $mofiles = array();

	/**
	 * Hook the callbacks up, and give a site another language than the current one.
	 */
	public function set_up() {
		parent::set_up();

		// Not in the bootstrap, because the other tests don't expect sites to switch languages.
		require_once dirname( __DIR__ ) . '/wcorg-misc.php';
		add_action( 'switch_blog', 'wcorg_switch_to_blog_locale', 10, 3 );
		add_action( 'change_locale', 'wcorg_load_wordcamp_textdomain' );

		// The fixtures created sites, which turns the callback off for the rest of the process.
		unset( $GLOBALS['wp_actions']['wp_initialize_site'] );

		update_blog_option( self::$slash_year_2016_site_id, 'WPLANG', 'de_DE' );
		update_blog_option( self::$slash_year_2016_site_id, 'blogname', 'WordCamp Vancouver' );

		$count_reload = function () {
			++$this->reloads;
		};
		add_action( 'change_locale', $count_reload );

		$record_mofile = function ( $domain, $mofile ) {
			if ( 'wordcamporg' === $domain ) {
				$this->mofiles[] = basename( $mofile );
			}
		};
		add_action( 'load_textdomain', $record_mofile, 10, 2 );
	}

	/**
	 * Undo a failed test's switches, so that they don't affect the next ones.
	 */
	public function tear_down() {
		restore_current_locale();

		parent::tear_down();
	}

	/**
	 * Create the `wordcamp` post for the site.
	 */
	protected function create_wordcamp( array $meta = array() ) {
		switch_to_blog( WORDCAMP_ROOT_BLOG_ID );

		$wordcamp = self::factory()->post->create_and_get( array(
			'post_type'  => 'wordcamp',
			'post_title' => 'WordCamp Zürich',
			'meta_input' => array_merge( array( '_site_id' => self::$slash_year_2016_site_id ), $meta ),
		) );

		restore_current_blog();

		return $wordcamp;
	}

	/**
	 * The language, and the number of sites that are still switched.
	 */
	protected function get_state(): array {
		return array(
			get_current_blog_id(),
			count( $GLOBALS['_wp_switched_stack'] ),
			determine_locale(),
			is_locale_switched(),
			__( 'Dashboard' ),
			$GLOBALS['wp_locale']->get_month( 5 ),
		);
	}

	/**
	 * Emails sent while looping through sites are in each site's language.
	 *
	 * @covers ::wcorg_switch_to_blog_locale
	 */
	public function test_switching_sites_switches_language() {
		$before = $this->get_state();

		switch_to_blog( self::$slash_year_2016_site_id );
		$this->assertSame( 'de_DE', determine_locale() );
		restore_current_blog();

		$this->assertSame( $before, $this->get_state() );
		$this->assertSame( 2, $this->reloads );
	}

	/**
	 * Helpers that only read data don't reload the translations.
	 *
	 * @covers ::wcorg_switch_to_blog_for_data
	 * @covers ::wcorg_restore_blog_after_data
	 */
	public function test_data_helpers_do_not_switch_language() {
		$site_id = self::$slash_year_2016_site_id;
		$before  = $this->get_state();

		$this->assertSame( 'WordCamp Vancouver', get_wordcamp_name( $site_id ) );
		$this->assertFalse( get_wordcamp_post( $site_id ) );

		$wordcamp = $this->create_wordcamp( array( 'Start Date (YYYY-mm-dd)' => strtotime( '2016-05-01' ) ) );

		$this->reloads = 0;

		$this->assertSame( 'WordCamp Zürich 2016', get_wordcamp_name( $site_id ) );
		$this->assertSame( $wordcamp->ID, get_wordcamp_post( $site_id )->ID );
		$this->assertEquals( $site_id, get_wordcamp_site_id( $wordcamp ) );
		$this->assertFalse( is_wordcamp_virtual( $wordcamp ) );

		// These return early.
		$this->assertSame( 0, get_wordcamp_offset( $wordcamp ) );
		$this->assertSame( 0, get_first_session_utc_start_time( $wordcamp->ID ) );

		$this->assertSame( 0, $this->reloads );
		$this->assertSame( $before, $this->get_state() );
	}

	/**
	 * Looking up the camp's name doesn't change the language of the email that it's for.
	 *
	 * @covers ::wcorg_switch_to_blog_for_data
	 */
	public function test_data_helpers_keep_the_language_of_a_switched_site() {
		$this->create_wordcamp();

		$before = $this->get_state();

		switch_to_blog( self::$slash_year_2016_site_id );
		$switched = $this->get_state();
		get_wordcamp_name();
		get_wordcamp_post();
		$this->assertSame( $switched, $this->get_state() );
		$this->assertSame( 'de_DE', determine_locale() );
		restore_current_blog();

		$this->assertSame( $before, $this->get_state() );
	}

	/**
	 * A regular switch inside of a data switch still changes the language, and changes it back.
	 *
	 * @covers ::wcorg_switch_to_blog_for_data
	 */
	public function test_regular_switch_inside_data_switch() {
		$before = $this->get_state();

		wcorg_switch_to_blog_for_data( WORDCAMP_ROOT_BLOG_ID );

		switch_to_blog( self::$slash_year_2016_site_id );
		$this->assertSame( 'de_DE', determine_locale() );
		restore_current_blog();

		$this->assertSame( $before[2], determine_locale() );
		wcorg_restore_blog_after_data();

		$this->assertSame( $before, $this->get_state() );
	}

	/**
	 * An error during a data switch doesn't stop later switches from changing the language.
	 *
	 * @covers ::wcorg_switch_to_blog_for_data
	 */
	public function test_error_during_data_switch() {
		$throw = function () {
			throw new Exception( 'Switch failed' );
		};

		add_action( 'switch_blog', $throw );

		try {
			wcorg_switch_to_blog_for_data( WORDCAMP_ROOT_BLOG_ID );
			$this->fail( 'The exception should not be swallowed.' );
		} catch ( Exception $exception ) {
			$this->assertSame( 'Switch failed', $exception->getMessage() );
		}

		remove_action( 'switch_blog', $throw );

		switch_to_blog( self::$slash_year_2016_site_id );
		$this->assertSame( 'de_DE', determine_locale() );
		restore_current_blog();
	}

	/**
	 * The first load uses the page's language, and the user's on English sites.
	 *
	 * @covers ::wcorg_load_wordcamp_textdomain
	 *
	 * @dataProvider data_initial_textdomain
	 */
	public function test_initial_textdomain( string $site_locale, string $user_locale, bool $is_admin, string $expected ) {
		// The Groups network shows its front end in the user's language, but the other networks don't.
		remove_all_filters( 'determine_locale' );
		add_filter( 'locale', fn() => $site_locale );
		wp_set_current_user( self::factory()->user->create( array( 'locale' => $user_locale ) ) );
		set_current_screen( $is_admin ? 'dashboard' : 'front' );

		$this->mofiles = array();
		wcorg_load_wordcamp_textdomain();

		$this->assertSame( array( "wordcamporg-$expected.mo" ), $this->mofiles );
	}

	/**
	 * Test cases for `test_initial_textdomain()`.
	 */
	public function data_initial_textdomain(): array {
		return array(
			'front end, English user'       => array( 'de_DE', 'en_US', false, 'de_DE' ),
			'front end, same language'      => array( 'de_DE', 'de_DE', false, 'de_DE' ),
			'front end, two languages'      => array( 'de_DE', 'es_ES', false, 'de_DE' ),
			'front end of an English site'  => array( 'en_US', 'es_ES', false, 'es_ES' ),
			'wp-admin, English user'        => array( 'de_DE', 'en_US', true, 'en_US' ),
			'wp-admin, two languages'       => array( 'de_DE', 'es_ES', true, 'es_ES' ),
			'wp-admin of an English site'   => array( 'en_US', 'es_ES', true, 'es_ES' ),
		);
	}

	/**
	 * The `wordcamporg` strings end up in the same language that they did when `get_wordcamp_post()` reloaded them.
	 *
	 * It runs on `init`, in `disable_jetpack_spam_delete()`.
	 *
	 * @covers ::wcorg_load_wordcamp_textdomain
	 * @covers ::get_wordcamp_post
	 *
	 * @dataProvider data_front_end_textdomain
	 */
	public function test_front_end_textdomain_after_init( string $site_locale, string $user_locale, string $expected ) {
		$original_switcher = $GLOBALS['wp_locale_switcher'];

		// The Groups network shows its front end in the user's language, but the other networks don't.
		remove_all_filters( 'determine_locale' );
		add_filter( 'locale', fn() => $site_locale );
		wp_set_current_user( self::factory()->user->create( array( 'locale' => $user_locale ) ) );
		set_current_screen( 'front' );

		// Like a real request, where the switcher is created after the site's language is known.
		$GLOBALS['wp_locale_switcher'] = new WP_Locale_Switcher();
		$GLOBALS['wp_locale_switcher']->init();

		$this->mofiles = array();
		wcorg_load_wordcamp_textdomain();
		get_wordcamp_post();

		$GLOBALS['wp_locale_switcher'] = $original_switcher;

		$this->assertSame( "wordcamporg-$expected.mo", end( $this->mofiles ) );
	}

	/**
	 * Test cases for `test_front_end_textdomain_after_init()`.
	 */
	public function data_front_end_textdomain(): array {
		return array(
			'English user'          => array( 'de_DE', 'en_US', 'de_DE' ),
			'two languages'         => array( 'de_DE', 'es_ES', 'de_DE' ),
			'English site'          => array( 'en_US', 'es_ES', 'es_ES' ),
			'English site and user' => array( 'en_US', 'en_US', 'en_US' ),
		);
	}
}
