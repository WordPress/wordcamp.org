<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Event\Status;
use GatherPress\Core\Rsvp\Rsvp;
use WordPressdotorg\GatherPress_Recurring_Events\Context;
use WordPressdotorg\GatherPress_Recurring_Events\Database as Recurring_Events_Database;
use WordPressdotorg\GatherPress_Recurring_Events\Occurrences;
use WordPressdotorg\GatherPress_Recurring_Events\Rule;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/../../wporg-groups-frontend/tests/class-groups-testcase.php';
require_once __DIR__ . '/trait-groups-site-patterns.php';

/**
 * The group home's "Upcoming events" section and the member's own list below it.
 *
 * @group groups
 */
class Test_Groups_Site_Upcoming_Events extends Groups_TestCase {
	use Groups_Site_Patterns;

	/**
	 * Load the theme, which isn't the active one in this suite.
	 *
	 * @param \WP_UnitTest_Factory $factory Shared fixture factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		parent::wpSetUpBeforeClass( $factory );

		require_once SUT_WP_CONTENT_DIR . 'themes/groups-site/functions.php';
		self::register_groups_site_patterns();
	}

	/**
	 * Drop the theme's patterns.
	 */
	public static function wpTearDownAfterClass() {
		self::unregister_groups_site_patterns();

		parent::wpTearDownAfterClass();
	}

	/**
	 * Re-add the theme's hooks: `WP_UnitTestCase` restores its hook snapshot after each test.
	 */
	protected function setUp(): void {
		parent::setUp();

		Recurring_Events_Database::maybe_install();
		set_current_screen( 'front' );

		add_filter( 'query_loop_block_query_vars', 'WordCamp\\Groups\\Site\\filter_next_event_queries', 10, 2 );
		add_action( 'loop_start', 'WordCamp\\Groups\\Site\\remember_listed_events' );
		add_filter( 'wporg_groups_frontend_my_upcoming_events', 'WordCamp\\Groups\\Site\\exclude_listed_events_from_my_events' );
		add_filter( 'render_block_core/query', 'WordCamp\\Groups\\Site\\hide_empty_more_events_section', 10, 2 );
		add_filter( 'render_block_core/query', 'WordCamp\\Groups\\Site\\hide_empty_other_events', 10, 2 );
	}

	/**
	 * Create a published event, or a weekly series when it has more than one date.
	 *
	 * @param string $title The event title.
	 * @param int    $days  Days from now the event starts.
	 * @param int    $dates How many weekly dates it has.
	 */
	private function create_event( string $title, int $days, int $dates = 1 ): int {
		$start    = strtotime( "+{$days} days" );
		$event_id = self::factory()->post->create(
			array(
				'post_type'   => 'gatherpress_event',
				'post_status' => 'draft',
				'post_title'  => $title,
			)
		);

		( new Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:s', $start ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:s', $start + HOUR_IN_SECONDS ),
				'timezone'       => 'UTC',
			)
		);

		if ( $dates > 1 ) {
			update_post_meta( $event_id, Rule::META_PREFIX . 'frequency', 'weekly' );
			update_post_meta( $event_id, Rule::META_PREFIX . 'interval', 1 );
			update_post_meta( $event_id, Rule::META_PREFIX . 'weekdays', array( strtoupper( substr( gmdate( 'D', $start ), 0, 2 ) ) ) );
			update_post_meta( $event_id, Rule::META_PREFIX . 'end_type', 'count' );
			update_post_meta( $event_id, Rule::META_PREFIX . 'count', $dates );
		}

		wp_publish_post( $event_id );

		return $event_id;
	}

	/**
	 * Render the section as the front page has it, then "My upcoming events".
	 *
	 * @return array{card: string, grid: string, mine: string} The wide card, the rest of the section, and the member's list.
	 */
	private function render_home(): array {
		$sections = array_filter(
			$this->find_blocks_by_class( $this->parse_groups_site_template( 'templates/front-page.html' ), 'groups-site-section' ),
			static fn( array $block ): bool => 'upcoming' === ( $block['attrs']['anchor'] ?? '' )
		);
		$this->assertCount( 1, $sections, 'front-page.html no longer has its "Upcoming events" section.' );

		$section = render_block( reset( $sections ) );
		$parts   = explode( 'groups-site-other-events', $section, 2 );

		return array(
			'card' => $parts[0],
			'grid' => $parts[1] ?? '',
			'mine' => do_blocks( '<!-- wp:wporg/my-events {"variant":"upcoming"} /-->' ),
		);
	}

	/**
	 * Log in a member of the group.
	 */
	private function log_in_member(): int {
		$member_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		add_user_to_blog( get_current_blog_id(), $member_id, 'subscriber' );
		wp_set_current_user( $member_id );

		return $member_id;
	}

	/**
	 * Each event shows once: the next one in the wide card, the others in the
	 * grid with the member's status, and only what's left in the member's list.
	 */
	public function test_each_event_shows_once_with_the_members_status() {
		$canceled = $this->create_event( 'Canceled Meetup', 1 );
		wp_set_object_terms( $canceled, Status::STATUS_CANCELED, '_gatherpress_event_status' );
		$next    = $this->create_event( 'Next Meetup', 2 );
		$waiting = $this->create_event( 'Full Meetup', 3 );
		$this->create_event( 'Other Meetup', 4 );
		$later = $this->create_event( 'Later Meetup', 5 );

		$member_id = $this->log_in_member();
		wp_update_post(
			array(
				'ID'          => $this->create_event( 'Meetup They Only Created', 6 ),
				'post_author' => $member_id,
			)
		);
		( new Rsvp( $next ) )->save( $member_id, 'attending' );
		update_post_meta( $waiting, 'gatherpress_capacity', 1 );
		( new Rsvp( $waiting ) )->save( self::factory()->user->create(), 'attending' );
		( new Rsvp( $waiting ) )->save( $member_id, 'waiting_list' );
		( new Rsvp( $later ) )->save( $member_id, 'attending' );

		$home = $this->render_home();

		$this->assertStringContainsString( 'Next Meetup', $home['card'] );
		$this->assertStringContainsString( 'wporg-event-rsvp__button', $home['card'] );
		$this->assertStringNotContainsString( 'Canceled Meetup', $home['card'] );

		$this->assertStringNotContainsString( 'Next Meetup', $home['grid'] );
		$this->assertMatchesRegularExpression( '/Full Meetup.*on the waiting list.*Other Meetup/s', $home['grid'] );
		$this->assertSame( 1, substr_count( $home['grid'], 'groups-site-event-my-status__badge' ) );
		$this->assertStringNotContainsString( 'No upcoming events yet', $home['grid'] );

		$this->assertSame( 1, substr_count( $home['mine'], 'class="wporg-my-events__card"' ) );
		$this->assertStringContainsString( 'Later Meetup', $home['mine'] );
	}

	/**
	 * A series is featured by its next date that's still on. Its other dates
	 * stay out of the grid, but a member attending one still finds it in their list.
	 */
	public function test_series_shows_its_next_date_once() {
		$series_id = $this->create_event( 'Weekly Meetup', 1, 4 );
		$this->create_event( 'Other Meetup', 10 );

		$dates = array_column( Occurrences::all( $series_id ), 'recurrence_id' );
		Occurrences::set_status( $series_id, $dates[0], 'cancelled' );

		$member_id = $this->log_in_member();
		foreach ( array( $dates[1], $dates[2] ) as $date ) {
			Context::set( Occurrences::get( $series_id, $date ) );
			( new Rsvp( $series_id ) )->save( $member_id, 'attending' );
		}
		Context::set( null );

		$home = $this->render_home();

		$this->assertStringContainsString( 'Weekly Meetup', $home['card'] );
		$this->assertStringContainsString( gmdate( 'M j, Y', strtotime( '+8 days' ) ), $home['card'] );

		$this->assertStringContainsString( 'Other Meetup', $home['grid'] );
		$this->assertStringNotContainsString( 'Weekly Meetup', $home['grid'] );

		$this->assertSame( 1, substr_count( $home['mine'], 'class="wporg-my-events__card"' ) );
		$this->assertStringContainsString( gmdate( 'M j, Y', strtotime( '+15 days' ) ), $home['mine'] );
	}

	/**
	 * A group with no events says so. A canceled event alone is listed without
	 * the wide card, and the only event has no empty grid under it.
	 */
	public function test_single_event_and_no_events() {
		$this->assertStringContainsString( 'No upcoming events yet', $this->render_home()['grid'] );

		$canceled = $this->create_event( 'Canceled Meetup', 1 );
		wp_set_object_terms( $canceled, Status::STATUS_CANCELED, '_gatherpress_event_status' );
		$home = $this->render_home();

		$this->assertStringNotContainsString( 'groups-site-next-event-card', $home['card'] );
		$this->assertStringContainsString( 'Canceled Meetup', $home['grid'] );
		$this->assertStringNotContainsString( 'No upcoming events yet', $home['grid'] );
		wp_delete_post( $canceled, true );

		$this->create_event( 'Only Meetup', 2 );
		$home = $this->render_home();

		$this->assertStringContainsString( 'Only Meetup', $home['card'] );
		$this->assertSame( '', $home['grid'] );
	}
}
