<?php

namespace WordCamp\Groups\Tests;

use WP_Error;

use function WordCamp\Groups\Site_Provisioning\create_group_site;
use function WordCamp\Groups\Site_Provisioning\parse_utc_offset;

defined( 'WPINC' ) || die();

require_once dirname( __DIR__, 2 ) . '/wporg-groups-frontend/tests/class-groups-testcase.php';

/**
 * @group groups
 */
class Test_Group_Site_Provisioning extends Groups_TestCase {

	/**
	 * @var int
	 */
	protected static $organizer_id;

	/**
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		parent::wpSetUpBeforeClass( $factory );

		self::$organizer_id = $factory->user->create( array( 'user_login' => 'grouporganizer' ) );
	}

	/**
	 * Happy path: a valid request creates a fully configured Group site.
	 */
	public function test_creates_configured_group_site() {
		$site_id = create_group_site( 'Narnia WordPress Meetup', 'narnia', 'grouporganizer', 'Australia/Brisbane' );

		$this->assertIsInt( $site_id );

		$site = get_site( $site_id );
		$this->assertSame( 'events.wordpress.test', $site->domain );
		$this->assertSame( '/group/narnia/', $site->path );

		switch_to_blog( $site_id );

		$this->assertSame( 'groups-site', get_stylesheet() );
		$this->assertSame( 'Australia/Brisbane', get_option( 'timezone_string' ) );

		// Venue maps start on Google, not GatherPress's CARTO default.
		$this->assertSame( 'google', get_option( 'gatherpress_settings' )['map_platform'] ?? '' );
		if ( class_exists( \GatherPress\Core\Settings::class ) ) {
			$this->assertSame( 'google', \GatherPress\Core\Settings::get_instance()->get( 'map_platform' ) );
		}

		// The lead organizer, not an administrator: no wp-admin Settings,
		// Plugins, Users or Site Editor, but ownership transfer.
		$organizer = new \WP_User( self::$organizer_id );
		$this->assertSame( array( 'lead_organizer' ), $organizer->roles );
		$this->assertFalse( $organizer->has_cap( 'manage_options' ) );
		$this->assertFalse( $organizer->has_cap( 'list_users' ) );
		$this->assertTrue( $organizer->has_cap( 'edit_others_posts' ) );
		$this->assertFalse( $organizer->has_cap( 'edit_theme_options' ) );
		$this->assertTrue( $organizer->has_cap( 'transfer_group_ownership' ) );
		$this->assertSame( $organizer->user_email, get_option( 'admin_email' ) );

		$members_page = get_page_by_path( 'members' );
		$this->assertNotNull( $members_page );
		$this->assertSame( 'publish', $members_page->post_status );

		$contact_page = get_page_by_path( 'contact' );
		$this->assertSame( 'publish', $contact_page->post_status );
		$this->assertTrue( has_block( 'wporg/group-contact', $contact_page ) );

		// The About page is seeded as a draft: invisible to visitors until
		// published, but the organizer starts from example prose with an
		// editor's note at the end instead of a blank editor.
		$about_page = get_page_by_path( 'about' );
		$this->assertNotNull( $about_page );
		$this->assertSame( 'draft', $about_page->post_status );
		$this->assertSame( self::$organizer_id, (int) $about_page->post_author );
		$this->assertStringContainsString( 'all skill levels welcome', $about_page->post_content );
		$this->assertStringContainsString( '<em>Editor’s note:', $about_page->post_content );

		// The stock "Hello world!"/"Sample Page" boilerplate shouldn't survive --
		// a group site should start from the group template, not generic WP content.
		$this->assertNull( get_page_by_path( 'hello-world', OBJECT, 'post' ) );
		$this->assertNull( get_page_by_path( 'sample-page' ) );

		// Leaving `blogdescription` at its default is intentional -- it's
		// what triggers the existing "Set up your group" nudge in
		// `group-settings/render.php`.
		$this->assertSame( '', get_option( 'blogdescription' ) );

		restore_current_blog();
	}

	/**
	 * A slug that's already in use by another group is rejected, and no new
	 * site is created.
	 */
	public function test_rejects_duplicate_slug() {
		$existing_count = count( get_sites( array( 'network_id' => GROUPS_NETWORK_ID ) ) );

		$result = create_group_site( 'Duplicate Group', 'sunshine-coast-qld', 'grouporganizer' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'slug_taken', $result->get_error_code() );
		$this->assertCount( $existing_count, get_sites( array( 'network_id' => GROUPS_NETWORK_ID ) ) );
	}

	/**
	 * An unknown organizer username is rejected before any site is created.
	 */
	public function test_rejects_unknown_organizer() {
		$existing_count = count( get_sites( array( 'network_id' => GROUPS_NETWORK_ID ) ) );

		$result = create_group_site( 'Nowhere Group', 'nowhere', 'this-user-does-not-exist' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'organizer_not_found', $result->get_error_code() );
		$this->assertCount( $existing_count, get_sites( array( 'network_id' => GROUPS_NETWORK_ID ) ) );
	}

	/**
	 * An empty/unsanitizable slug is rejected before any site is created.
	 */
	public function test_rejects_invalid_slug() {
		$result = create_group_site( 'No Slug Group', '!!!', 'grouporganizer' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_slug', $result->get_error_code() );
	}

	/**
	 * A timezone that isn't a real PHP timezone identifier is rejected before
	 * any site is created.
	 */
	public function test_rejects_invalid_timezone() {
		$existing_count = count( get_sites( array( 'network_id' => GROUPS_NETWORK_ID ) ) );

		$result = create_group_site( 'Bad Timezone Group', 'bad-timezone', 'grouporganizer', 'Not/A_Real_Zone' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_timezone', $result->get_error_code() );
		$this->assertCount( $existing_count, get_sites( array( 'network_id' => GROUPS_NETWORK_ID ) ) );
	}

	/**
	 * A manual offset from the "Manual Offsets" group of the dropdown is
	 * stored the way core's General Settings stores it.
	 */
	public function test_saves_manual_utc_offset() {
		$site_id = create_group_site( 'Offset Group', 'offset-group', 'grouporganizer', 'UTC-5' );

		$this->assertIsInt( $site_id );

		switch_to_blog( $site_id );

		$this->assertSame( '', get_option( 'timezone_string' ) );
		$this->assertEquals( -5, get_option( 'gmt_offset' ) );
		$this->assertSame( '-05:00', wp_timezone_string() );

		restore_current_blog();
	}

	/**
	 * Every manual offset `wp_timezone_choice()` renders is accepted.
	 */
	public function test_parses_every_offset_core_offers() {
		preg_match_all( '/value="(UTC[+-][^"]*)"/', wp_timezone_choice( '' ), $matches );

		$this->assertNotEmpty( $matches[1] );

		foreach ( $matches[1] as $value ) {
			$this->assertNotNull( parse_utc_offset( $value ), $value );
		}
	}

	/**
	 * @dataProvider data_parse_utc_offset
	 *
	 * @param string     $value
	 * @param float|null $expected
	 */
	public function test_parse_utc_offset( $value, $expected ) {
		$this->assertSame( $expected, parse_utc_offset( $value ) );
	}

	/**
	 * @return array
	 */
	public function data_parse_utc_offset() {
		return array(
			'negative whole hour'  => array( 'UTC-5', -5.0 ),
			'positive half hour'   => array( 'UTC+5.5', 5.5 ),
			'quarter hour'         => array( 'UTC+13.75', 13.75 ),
			'upper bound'          => array( 'UTC+14', 14.0 ),
			'lower bound'          => array( 'UTC-12', -12.0 ),
			'beyond upper bound'   => array( 'UTC+15', null ),
			'beyond lower bound'   => array( 'UTC-13', null ),
			'odd fraction'         => array( 'UTC+5.3', null ),
			'named zone'           => array( 'America/New_York', null ),
			'plain UTC'            => array( 'UTC', null ),
			'trailing junk'        => array( 'UTC-5; DROP', null ),
			'empty'                => array( '', null ),
		);
	}

	/**
	 * An out-of-range offset is rejected rather than stored.
	 */
	public function test_rejects_out_of_range_offset() {
		$result = create_group_site( 'Far Offset Group', 'far-offset', 'grouporganizer', 'UTC+20' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_timezone', $result->get_error_code() );
	}

	/**
	 * Filter installed languages to include Polish during provisioning tests.
	 *
	 * @return string[]
	 */
	public function filter_installed_polish(): array {
		return array( 'pl_PL' );
	}

	/**
	 * A valid installed site language is persisted to `WPLANG` on the new group site.
	 */
	public function test_saves_site_language_when_provided() {
		add_filter( 'get_available_languages', array( $this, 'filter_installed_polish' ) );

		try {
			$site_id = create_group_site( 'Olsztyn WordPress Community', 'olsztyn-wordpress', 'grouporganizer', 'Europe/Warsaw', 'pl_PL' );
		} finally {
			remove_filter( 'get_available_languages', array( $this, 'filter_installed_polish' ) );
		}

		$this->assertIsInt( $site_id );

		switch_to_blog( $site_id );
		$this->assertSame( 'pl_PL', get_option( 'WPLANG' ) );
		restore_current_blog();
	}

	/**
	 * `en_US` normalizes to an empty `WPLANG` option, matching core's General Settings.
	 */
	public function test_normalizes_en_us_to_empty_wplang() {
		$site_id = create_group_site( 'English Group', 'english-group', 'grouporganizer', 'UTC', 'en_US' );

		$this->assertIsInt( $site_id );

		switch_to_blog( $site_id );
		$this->assertSame( '', get_option( 'WPLANG' ) );
		restore_current_blog();
	}

	/**
	 * An uninstalled or unrecognized site language is rejected before creating any site.
	 */
	public function test_rejects_invalid_site_language() {
		$existing_count = count( get_sites( array( 'network_id' => GROUPS_NETWORK_ID ) ) );

		$result = create_group_site( 'Bad Language Group', 'bad-language', 'grouporganizer', 'UTC', 'xx_INVALID' );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_site_language', $result->get_error_code() );
		$this->assertCount( $existing_count, get_sites( array( 'network_id' => GROUPS_NETWORK_ID ) ) );
	}
}
