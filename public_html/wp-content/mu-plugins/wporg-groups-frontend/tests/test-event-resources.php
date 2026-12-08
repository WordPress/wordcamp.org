<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Event\Event;
use WordPressdotorg\GatherPress_Recurring_Events\Context;
use WordPressdotorg\GatherPress_Recurring_Events\Database as Recurring_Events_Database;
use WordPressdotorg\GatherPress_Recurring_Events\Occurrences;
use WordPressdotorg\GatherPress_Recurring_Events\Plugin;
use WordPressdotorg\GatherPress_Recurring_Events\Rule;
use WP_REST_Request;

use function WordCamp\Groups\Frontend\Event_Resources\get_event_resources;
use function WordCamp\Groups\Frontend\Event_Resources\get_resources_to_show;
use function WordCamp\Groups\Frontend\Event_Resources\sanitize;
use function WordCamp\Groups\Frontend\Event_Resources\sanitize_recap;
use function WordCamp\Groups\Frontend\Event_Resources\sanitize_url;
use function WordCamp\Groups\Frontend\Event_Resources\set_event_resources;
use function WordCamp\Groups\Frontend\REST\create_event;
use function WordCamp\Groups\Frontend\REST\get_event_form_data;
use function WordCamp\Groups\Frontend\REST\save_draft;
use function WordCamp\Groups\Frontend\REST\update_event;

use const WordCamp\Groups\Frontend\Event_Resources\MAX_RECAP_LENGTH;
use const WordCamp\Groups\Frontend\Event_Resources\META_KEY;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * @group groups
 *
 * Covers the photos, recording, slides and recap of a past event (#2502):
 * saved from the event form, and shown on the event page once it has ended.
 */
class Test_Groups_Event_Resources extends Groups_TestCase {

	/**
	 * Resources as an organizer would fill them in.
	 */
	const RESOURCES = array(
		'album'     => 'https://photos.example.org/album/123',
		'recording' => 'https://wordpress.tv/2026/12/01/a-talk/',
		'slides'    => 'https://slides.example.org/deck',
		'recap'     => "Thirty people came.\nNext month: block themes.",
	);

	/**
	 * An organizer, who may create and publish events on this group.
	 *
	 * @var int
	 */
	private $editor_id;

	/**
	 * Creates the organizer each test acts as.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
	}

	/**
	 * Leaves no date of a series in context for the next test.
	 */
	protected function tearDown(): void {
		Context::set( null );

		parent::tearDown();
	}

	/**
	 * A minimal valid set of event params, at a new venue.
	 */
	private function base_event_params(): array {
		return array(
			'title'             => 'Resources Event',
			'date'              => current_datetime()->modify( '+1 week' )->format( 'Y-m-d' ),
			'time_start'        => '18:00',
			'time_end'          => '20:00',
			'new_venue_name'    => 'Campus Hall ' . uniqid(),
			'new_venue_address' => '1 University Road, Testville',
		);
	}

	/**
	 * A request run through the route's own schema, so `sanitize_callback`
	 * applies the way it does in a real request.
	 *
	 * @param array  $params Body params.
	 * @param string $route  Route.
	 */
	private function event_request( array $params, string $route = '/wporg-groups/v1/event' ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params( $params );
		$request->set_attributes( array( 'args' => \WordCamp\Groups\Frontend\REST\event_args_schema() ) );
		$request->sanitize_params();

		return $request;
	}

	/**
	 * Create a published event through the form's route, as the organizer.
	 *
	 * @param array $params Params to add to or override the defaults with.
	 */
	private function create_event( array $params = array() ): int {
		wp_set_current_user( $this->editor_id );

		$response = create_event( $this->event_request( array_merge( $this->base_event_params(), $params ) ) );

		$this->assertNotWPError( $response );

		return (int) $response->get_data()['id'];
	}

	/**
	 * Move an event to last week, or further back, so it has ended.
	 *
	 * @param int    $event_id Event post ID.
	 * @param string $start    When it started, relative to now.
	 */
	private function move_to_the_past( int $event_id, string $start = '-7 days' ): void {
		( new Event( $event_id ) )->save_datetimes(
			array(
				'post_id'        => $event_id,
				'datetime_start' => gmdate( 'Y-m-d H:i:00', strtotime( $start ) ),
				'datetime_end'   => gmdate( 'Y-m-d H:i:00', strtotime( "{$start} +2 hours" ) ),
				'timezone'       => 'UTC',
			)
		);
	}

	/**
	 * Render the block on an event's own page.
	 *
	 * @param int $event_id Event post ID.
	 */
	private function render_block( int $event_id ): string {
		$this->go_to( home_url( "?p={$event_id}&post_type=gatherpress_event" ) );

		return do_blocks( '<!-- wp:wporg/event-resources /-->' );
	}

	/**
	 * Only plain http(s) links are kept.
	 */
	public function test_sanitize_url_keeps_only_http_links() {
		$this->assertSame( 'https://wordpress.tv/talk/', sanitize_url( '  https://wordpress.tv/talk/ ' ) );
		$this->assertSame( 'http://example.org/a?b=1&c=2', sanitize_url( 'http://example.org/a?b=1&c=2' ) );

		foreach ( array( 'javascript:alert(1)', 'ftp://example.org/file', 'example.org/album', 'mailto:a@example.org', 'https://', '', array( 'https://example.org' ) ) as $bad ) {
			$this->assertSame( '', sanitize_url( $bad ), 'Should drop ' . wp_json_encode( $bad ) );
		}
	}

	/**
	 * The recap keeps its line breaks and anything shaped like a tag, and is capped by characters.
	 */
	public function test_sanitize_recap_keeps_plain_text() {
		$this->assertSame( "Thirty came\n\nPizza after", sanitize_recap( " Thirty came\r\n\n\n\nPizza after " ) );
		$this->assertSame( 'On the <details> element and <InnerBlocks />', sanitize_recap( 'On the <details> element and <InnerBlocks />' ) );
		$this->assertSame( 'A <style>b{}</style> tag', sanitize_recap( 'A <style>b{}</style> tag' ) );
		$this->assertSame( 'Under 30 <3 & over', sanitize_recap( 'Under 30 <3 & over' ) );
		$this->assertSame( MAX_RECAP_LENGTH, mb_strlen( sanitize_recap( str_repeat( 'é', MAX_RECAP_LENGTH + 50 ) ) ) );
	}

	/**
	 * Unknown keys go, missing ones are filled in, and running it again changes nothing.
	 */
	public function test_sanitize_keeps_only_the_known_fields() {
		$clean = sanitize(
			array(
				'album' => 'https://photos.example.org/1',
				'evil'  => 'https://example.org',
				'recap' => 'Fun',
			)
		);

		$this->assertSame(
			array(
				'album'     => 'https://photos.example.org/1',
				'recording' => '',
				'slides'    => '',
				'recap'     => 'Fun',
			),
			$clean
		);
		$this->assertSame( $clean, sanitize( $clean ) );
		$this->assertSame( '', implode( '', sanitize( 'not an array' ) ) );
	}

	/**
	 * A backslash in the recap survives the save.
	 */
	public function test_recap_keeps_backslashes() {
		$event_id = self::factory()->post->create( array( 'post_type' => 'gatherpress_event' ) );

		set_event_resources( $event_id, array( 'recap' => 'Talked about C:\\wp and N\\S' ) );

		$this->assertSame( 'Talked about C:\\wp and N\\S', get_event_resources( $event_id )['recap'] );
	}

	/**
	 * The form saves the resources, sanitized, and an empty set clears the meta.
	 */
	public function test_create_and_update_save_the_resources() {
		$event_id = $this->create_event(
			array(
				'resources' => array(
					'album'     => 'https://photos.example.org/1',
					'recording' => 'javascript:alert(1)',
					'recap'     => 'Good night',
				),
			)
		);

		$this->assertSame( 'https://photos.example.org/1', get_event_resources( $event_id )['album'] );
		$this->assertSame( '', get_event_resources( $event_id )['recording'] );
		$this->assertSame( 'Good night', get_event_resources( $event_id )['recap'] );

		$venue_id = \WordCamp\Groups\Frontend\Defaults\get_event_venue_post_id( $event_id );
		$params   = array_merge(
			$this->base_event_params(),
			array(
				'id'       => $event_id,
				'venue_id' => $venue_id,
			)
		);
		unset( $params['new_venue_name'], $params['new_venue_address'] );

		// Without the field, the resources are left alone.
		$this->assertNotWPError( update_event( $this->event_request( $params, "/wporg-groups/v1/event/{$event_id}" ) ) );
		$this->assertSame( 'https://photos.example.org/1', get_event_resources( $event_id )['album'] );

		// All empty clears them.
		$empty = array(
			'album'     => '',
			'recording' => '',
			'slides'    => '',
			'recap'     => '',
		);
		$this->assertNotWPError( update_event( $this->event_request( $params + array( 'resources' => $empty ), "/wporg-groups/v1/event/{$event_id}" ) ) );
		$this->assertSame( $empty, get_event_resources( $event_id ) );
		$this->assertFalse( metadata_exists( 'post', $event_id, META_KEY ) );
	}

	/**
	 * A draft saves the resources too.
	 */
	public function test_draft_saves_the_resources() {
		wp_set_current_user( $this->editor_id );

		$response = save_draft(
			$this->event_request(
				array(
					'title'     => 'Draft',
					'resources' => array( 'slides' => 'https://slides.example.org/x' ),
				),
				'/wporg-groups/v1/draft'
			)
		);

		$this->assertSame( 'https://slides.example.org/x', get_event_resources( (int) $response->get_data()['id'] )['slides'] );
	}

	/**
	 * The form reads them back when editing, but a copy starts without them:
	 * the next event has its own photos and recording.
	 */
	public function test_form_data_returns_the_resources_but_not_in_a_copy() {
		$event_id = $this->create_event( array( 'resources' => self::RESOURCES ) );

		$request = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$request->set_param( 'event_id', $event_id );
		$this->assertSame( self::RESOURCES, get_event_form_data( $request )->get_data()['fields']['resources'] );

		$request = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$request->set_param( 'template_id', $event_id );
		$request->set_param( 'copy', 1 );
		$this->assertSame( '', implode( '', get_event_form_data( $request )->get_data()['fields']['resources'] ) );

		$request = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$request->set_param( 'template_id', $event_id );
		$this->assertSame( '', implode( '', get_event_form_data( $request )->get_data()['fields']['resources'] ) );
	}

	/**
	 * Nothing shows before the event has ended, and then the links and the
	 * recap do, escaped, with the recap's line breaks.
	 */
	public function test_block_shows_only_once_the_event_has_ended() {
		$event_id = $this->create_event(
			array(
				'resources' => array(
					'album' => 'https://photos.example.org/1',
					'recap' => "<b>Thirty</b> came & stayed\nPizza \"after\"<script>alert(1)</script>",
				),
			)
		);
		wp_set_current_user( 0 );

		$this->assertNull( get_resources_to_show( $event_id ) );
		$this->assertSame( '', trim( $this->render_block( $event_id ) ) );

		$this->move_to_the_past( $event_id );
		$output = $this->render_block( $event_id );

		$this->assertStringContainsString( 'From this event', $output );
		$this->assertStringContainsString( 'href="https://photos.example.org/1"', $output );
		$this->assertStringContainsString( '>Photos</a>', $output );
		$this->assertStringNotContainsString( 'Recording', $output );
		$this->assertStringContainsString( '&lt;b&gt;Thirty&lt;/b&gt; came &amp; stayed<br>' . "\n" . 'Pizza &quot;after&quot;&lt;script&gt;', $output );
		$this->assertStringNotContainsString( '<b>', $output );
		$this->assertStringNotContainsString( '<script>', $output );
	}

	/**
	 * A past event with nothing added shows nothing.
	 */
	public function test_block_is_empty_without_resources() {
		$event_id = $this->create_event();
		$this->move_to_the_past( $event_id );
		wp_set_current_user( 0 );

		$this->assertSame( '', trim( $this->render_block( $event_id ) ) );
	}

	/**
	 * A password-protected event keeps its resources behind its password.
	 */
	public function test_block_is_hidden_behind_the_password() {
		$event_id = $this->create_event( array( 'resources' => self::RESOURCES ) );
		$this->move_to_the_past( $event_id );
		wp_update_post(
			array(
				'ID'            => $event_id,
				'post_password' => 'secret-pass',
			)
		);
		wp_set_current_user( 0 );

		$this->assertStringNotContainsString( 'photos.example.org', $this->render_block( $event_id ) );
	}

	/**
	 * Create a weekly series that started three weeks ago, and return its ID
	 * with its past dates, oldest first.
	 *
	 * @return array{0: int, 1: string[]}
	 */
	private function create_series(): array {
		Recurring_Events_Database::maybe_install();

		// The form only takes dates to come, so it's made a series that
		// started in the past afterwards.
		$event_id = $this->create_event();

		Plugin::with_schedule_unlocked(
			$event_id,
			function () use ( $event_id ) {
				$this->move_to_the_past( $event_id, '-22 days' );
				update_post_meta( $event_id, Rule::META_PREFIX . 'interval', 1 );
				update_post_meta( $event_id, Rule::META_PREFIX . 'weekdays', array( strtoupper( substr( gmdate( 'D', strtotime( '-22 days' ) ), 0, 2 ) ) ) );
				update_post_meta( $event_id, Rule::META_PREFIX . 'frequency', 'weekly' );
			}
		);
		Occurrences::project( $event_id );

		$past = wp_list_pluck( Occurrences::all( $event_id, 'past' ), 'recurrence_id' );
		sort( $past );
		$this->assertGreaterThanOrEqual( 3, count( $past ) );

		return array( $event_id, $past );
	}

	/**
	 * Save a series from the form opened on one of its dates, or on none.
	 *
	 * @param int    $event_id      Series post ID.
	 * @param string $recurrence_id Date the form was opened from, or `''`.
	 * @param array  $resources     Submitted resources.
	 * @return string The URL the form goes to next.
	 */
	private function save_series( int $event_id, string $recurrence_id, array $resources ): string {
		$form = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$form->set_param( 'event_id', $event_id );
		$fields = get_event_form_data( $form )->get_data()['fields'];

		$response = update_event(
			$this->event_request(
				array(
					'id'            => $event_id,
					'title'         => $fields['title'],
					'date'          => $fields['date'],
					'time_start'    => $fields['time_start'],
					'time_end'      => $fields['time_end'],
					'venue_id'      => $fields['venue_id'],
					'resources'     => $resources,
					'recurrence_id' => $recurrence_id,
				),
				"/wporg-groups/v1/event/{$event_id}"
			)
		);
		$this->assertNotWPError( $response );

		return $response->get_data()['permalink'];
	}

	/**
	 * Each date of a series has its own resources: what's added to one shows
	 * on that date's page only, and saving goes back to that page.
	 */
	public function test_series_keeps_resources_per_date() {
		list( $event_id, $past ) = $this->create_series();
		$start                   = get_post_meta( $event_id, 'gatherpress_datetime_start', true );

		$url = $this->save_series( $event_id, $past[1], self::RESOURCES );
		$this->assertSame( Context::occurrence_url( $event_id, $past[1] ), $url );
		$this->save_series( $event_id, $past[2], array( 'recap' => 'Another night' ) );

		$this->assertSame( $start, get_post_meta( $event_id, 'gatherpress_datetime_start', true ), 'The series keeps its start.' );
		$this->assertSame( self::RESOURCES, get_event_resources( $event_id, $past[1] ) );
		$this->assertSame( 'Another night', get_event_resources( $event_id, $past[2] )['recap'] );

		wp_set_current_user( 0 );
		$shown = array();
		foreach ( array( $past[0], $past[1], $past[2], Occurrences::select_for_series( $event_id )->recurrence_id ) as $date ) {
			Context::set( Occurrences::get( $event_id, $date ) );
			$shown[] = get_resources_to_show( $event_id )['recap'] ?? null;
		}
		$this->assertSame( array( null, self::RESOURCES['recap'], 'Another night', null ), $shown );

		// Clearing one date leaves the other's alone.
		Context::set( null );
		wp_set_current_user( $this->editor_id );
		$this->save_series( $event_id, $past[1], array() );
		$this->assertSame( '', get_event_resources( $event_id, $past[1] )['album'] );
		$this->assertSame( 'Another night', get_event_resources( $event_id, $past[2] )['recap'] );
	}

	/**
	 * A series' own URL shows its next date. The form opened there has no
	 * resources, so last night's photos can't end up on a date to come.
	 */
	public function test_series_date_to_come_takes_no_resources() {
		list( $event_id ) = $this->create_series();
		$next             = Occurrences::select_for_series( $event_id );

		$request = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$request->set_param( 'event_id', $event_id );
		$request->set_param( 'recurrence_id', $next->recurrence_id );
		$this->assertNull( get_event_form_data( $request )->get_data()['fields']['resources'] );

		// Saving still goes back to that date, and leaves the resources out.
		$url = $this->save_series( $event_id, $next->recurrence_id, self::RESOURCES );
		$this->assertSame( Context::occurrence_url( $event_id, $next->recurrence_id ), $url );
		$this->assertFalse( metadata_exists( 'post', $event_id, META_KEY ) );
	}

	/**
	 * Without one of its dates, as in the group settings, a series' form has
	 * no resources and saving it changes none.
	 */
	public function test_series_form_needs_a_date() {
		list( $event_id, $past ) = $this->create_series();
		$this->save_series( $event_id, $past[0], self::RESOURCES );

		$request = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$request->set_param( 'event_id', $event_id );
		$this->assertNull( get_event_form_data( $request )->get_data()['fields']['resources'] );

		$request->set_param( 'recurrence_id', '19990101T180000' );
		$this->assertNull( get_event_form_data( $request )->get_data()['fields']['resources'] );

		$request->set_param( 'recurrence_id', $past[0] );
		$this->assertSame( self::RESOURCES, get_event_form_data( $request )->get_data()['fields']['resources'] );

		foreach ( array( '', '19990101T180000' ) as $date ) {
			$url = $this->save_series( $event_id, $date, array( 'recap' => 'Lost' ) );
			$this->assertSame( get_permalink( $event_id ), $url );
		}
		$this->assertSame( array( $past[0] => self::RESOURCES ), get_post_meta( $event_id, META_KEY, true ) );
	}
}
