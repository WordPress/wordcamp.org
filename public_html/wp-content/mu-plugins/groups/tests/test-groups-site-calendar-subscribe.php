<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Calendar\External\Setup as Calendar_Setup;
use GatherPress\Core\Event\Event;
use WP_HTML_Tag_Processor;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/../../wporg-groups-frontend/tests/class-groups-testcase.php';
require_once __DIR__ . '/trait-groups-site-patterns.php';

/**
 * Coverage for the "Subscribe to calendar" links (#2503).
 *
 * The group home and the events archive link to GatherPress's iCal feed of
 * the event archive. Each group is its own site, so that feed is the group's
 * own calendar.
 *
 * @group groups
 */
class Test_Groups_Site_Calendar_Subscribe extends Groups_TestCase {
	use Groups_Site_Patterns;

	const PATTERN = SUT_WP_CONTENT_DIR . 'themes/groups-site/patterns/calendar-subscribe.php';

	/**
	 * The `$_SERVER['PHP_SELF']` before the test.
	 *
	 * @var string|null
	 */
	private $php_self;

	/**
	 * Register the theme's patterns, which aren't loaded in this suite.
	 *
	 * @param \WP_UnitTest_Factory $factory Shared fixture factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		parent::wpSetUpBeforeClass( $factory );

		self::register_groups_site_patterns();
	}

	/**
	 * Drop the patterns registered above.
	 */
	public static function wpTearDownAfterClass() {
		self::unregister_groups_site_patterns();

		parent::wpTearDownAfterClass();
	}

	/**
	 * Stand requests up on the front end. Another suite's bootstrap can leave
	 * a wp-admin `PHP_SELF` behind, and `WP::parse_request()` then ignores
	 * every pretty permalink. `go_to()` also drops the screen, and with no
	 * screen `is_admin()` is true in this suite, so `WP_Query` would list
	 * drafts the way the wp-admin Events screen does.
	 */
	protected function setUp(): void {
		parent::setUp();

		add_action(
			'parse_request',
			static function (): void {
				set_current_screen( 'front' );
			}
		);

		$this->php_self      = $_SERVER['PHP_SELF'] ?? null;
		$_SERVER['PHP_SELF'] = '/index.php';
	}

	/**
	 * Put `PHP_SELF` back.
	 */
	protected function tearDown(): void {
		if ( null === $this->php_self ) {
			unset( $_SERVER['PHP_SELF'] );
		} else {
			$_SERVER['PHP_SELF'] = $this->php_self;
		}

		parent::tearDown();
	}

	/**
	 * Render the pattern the way core does for the active theme.
	 *
	 * @return string The pattern's markup.
	 */
	private function render_pattern(): string {
		ob_start();
		include self::PATTERN;

		return (string) ob_get_clean();
	}

	/**
	 * Create an event starting at some offset from now.
	 *
	 * @param string $start  A `strtotime()` offset, e.g. `+7 days`.
	 * @param array  $fields Post fields to override.
	 *
	 * @return int The event's post ID.
	 */
	private function create_event( string $start, array $fields = array() ): int {
		$event_id = self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => 'gatherpress_event',
					'post_status' => 'publish',
				),
				$fields
			)
		);

		( new Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', strtotime( $start ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', strtotime( $start . ' +2 hours' ) ),
				'timezone'       => 'UTC',
			)
		);

		return $event_id;
	}

	/**
	 * Every link points at the event archive's iCal feed: Google Calendar's asks
	 * to add it, the calendar app's opens it over `webcal://`, and the button
	 * copies its plain address.
	 */
	public function test_pattern_links_the_event_archive_ical_feed() {
		$this->set_permalink_structure( '/%postname%/' );

		$feed_url = get_post_type_archive_feed_link( 'gatherpress_event', 'ical' );
		$this->assertSame( 'http://events.wordpress.test/group/sunshine-coast-qld/event/feed/ical/', $feed_url );

		$processor = new WP_HTML_Tag_Processor( $this->render_pattern() );
		$this->assertTrue( $processor->next_tag( 'a' ) );
		$this->assertSame(
			'https://www.google.com/calendar/render?cid=webcal%3A%2F%2Fevents.wordpress.test%2Fgroup%2Fsunshine-coast-qld%2Fevent%2Ffeed%2Fical%2F',
			$processor->get_attribute( 'href' )
		);
		$this->assertTrue( $processor->next_tag( 'a' ) );
		$this->assertSame( 'webcal://events.wordpress.test/group/sunshine-coast-qld/event/feed/ical/', $processor->get_attribute( 'href' ) );
		$this->assertTrue( $processor->next_tag( array( 'class_name' => 'groups-site-calendar-subscribe__copy' ) ) );
		$this->assertSame( $feed_url, $processor->get_attribute( 'data-url' ) );
		$this->assertStringContainsString( $feed_url, $processor->get_attribute( 'data-failed' ) );
		$this->assertTrue( $processor->get_attribute( 'hidden' ), 'The button needs JavaScript, so it starts hidden.' );
	}

	/**
	 * The past events view hands out the same address as the others.
	 */
	public function test_pattern_leaves_the_past_view_off_the_address() {
		$this->set_permalink_structure( '/%postname%/' );

		add_filter( 'post_type_archive_feed_link', static fn( $link ) => add_query_arg( 'type', 'past', $link ), 20 );
		$markup = $this->render_pattern();

		$this->assertStringContainsString( 'href="webcal://events.wordpress.test/group/sunshine-coast-qld/event/feed/ical/"', $markup );
		$this->assertStringNotContainsString( 'type=past', $markup );
	}

	/**
	 * The links survive a Site Editor save by someone without
	 * `unfiltered_html`, which runs the inlined pattern through kses.
	 */
	public function test_links_survive_a_filtered_template_save() {
		$this->set_permalink_structure( '/%postname%/' );

		$markup = $this->render_pattern();
		$saved  = wp_unslash( wp_filter_post_kses( wp_slash( $markup ) ) );

		$this->assertStringContainsString( 'cid=webcal%3A%2F%2Fevents.wordpress.test', $saved );
		$this->assertStringContainsString( 'href="webcal://events.wordpress.test/group/sunshine-coast-qld/event/feed/ical/"', $saved );
		$this->assertStringContainsString( 'data-url="http://events.wordpress.test/group/sunshine-coast-qld/event/feed/ical/"', $saved );
		$this->assertStringContainsString( '<button type="button">', $saved );
	}

	/**
	 * The address routes to GatherPress's iCal feed of the event archive,
	 * rather than to a 404, so nothing on the groups network turns it off.
	 */
	public function test_feed_address_routes_to_the_ical_feed() {
		$this->set_permalink_structure( '/%postname%/' );

		$this->go_to( get_post_type_archive_feed_link( 'gatherpress_event', 'ical' ) );

		$this->assertFalse( is_404() );
		$this->assertTrue( is_feed( 'ical' ) );
		$this->assertTrue( is_post_type_archive( 'gatherpress_event' ) );
		$this->assertSame( 'ical', get_query_var( Calendar_Setup::QUERY_VAR ) );
	}

	/**
	 * The group home and the events archive both show them.
	 *
	 * @dataProvider data_templates
	 *
	 * @param string $template The template, relative to the theme.
	 */
	public function test_templates_show_the_links( string $template ) {
		$found = $this->find_blocks_by_class( $this->parse_groups_site_template( $template ), 'groups-site-calendar-subscribe' );

		$this->assertSame( array( 'core/group' ), array_column( $found, 'blockName' ), "{$template} has no Subscribe to calendar links." );
	}

	/**
	 * On the group home they sit in the sidebar, not among the events.
	 */
	public function test_group_home_shows_the_links_in_the_sidebar() {
		$sidebar = $this->find_blocks_by_class( $this->parse_groups_site_template( 'templates/front-page.html' ), 'groups-site-sidebar' );

		$this->assertCount( 1, $this->find_blocks_by_class( $sidebar, 'groups-site-calendar-subscribe' ) );
	}

	/**
	 * The templates with the links.
	 */
	public function data_templates(): array {
		return array(
			'group home'     => array( 'templates/front-page.html' ),
			'events archive' => array( 'templates/archive-gatherpress_event.html' ),
		);
	}

	/**
	 * The feed lists this group's upcoming, published, public events: not a
	 * draft, a private or password-protected event, an ended one, or another
	 * group's.
	 */
	public function test_feed_lists_only_this_groups_upcoming_public_events() {
		$listed    = $this->create_event( '+7 days', array( 'post_title' => 'Listed meetup' ) );
		$draft     = $this->create_event( '+7 days', array( 'post_status' => 'draft' ) );
		$private   = $this->create_event( '+7 days', array( 'post_status' => 'private' ) );
		$protected = $this->create_event(
			'+7 days',
			array(
				'post_title'    => 'Protected meetup',
				'post_password' => 'secret-pass',
			)
		);
		$ended     = $this->create_event( '-7 days' );

		$other_site = self::factory()->blog->create(
			array(
				'domain'     => 'events.wordpress.test',
				'path'       => '/group/other-group/',
				'network_id' => GROUPS_NETWORK_ID,
			)
		);
		switch_to_blog( $other_site );
		\GatherPress\Core\Setup::get_instance()->check_plugin_version();
		$this->create_event( '+7 days', array( 'post_title' => 'Other group meetup' ) );
		restore_current_blog();

		wp_set_current_user( 0 );
		$this->go_to( add_query_arg( 'post_type', 'gatherpress_event', home_url( '/?feed=ical' ) ) );

		$this->assertTrue( is_feed( 'ical' ) );

		$body = Calendar_Setup::get_instance()->get_ics_body();

		$this->assertStringContainsString( 'UID:gatherpress_' . $listed . "\r\n", $body );
		$this->assertStringContainsString( 'SUMMARY:Listed meetup', $body );

		foreach ( array( $draft, $private, $protected, $ended ) as $left_out ) {
			$this->assertStringNotContainsString( 'UID:gatherpress_' . $left_out . "\r\n", $body );
		}

		$this->assertStringNotContainsString( 'Protected meetup', $body );
		$this->assertStringNotContainsString( 'Other group meetup', $body );
		// The other site's event can share a post ID with one here, so only
		// its title tells it apart.
		$this->assertSame( 1, substr_count( $body, 'BEGIN:VEVENT' ) );

		wp_delete_site( $other_site );
	}
}
