<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Event\Event;
use WP_REST_Request;
use WordPressdotorg\GatherPress_Recurring_Events\Admin as Recurring_Events_Admin;
use WordPressdotorg\GatherPress_Recurring_Events\Context;
use WordPressdotorg\GatherPress_Recurring_Events\Database as Recurring_Events_Database;
use WordPressdotorg\GatherPress_Recurring_Events\Occurrences;
use WordPressdotorg\GatherPress_Recurring_Events\Rule;

use function WordCamp\Groups\Frontend\Defaults\get_event_venue_post_id;
use function WordCamp\Groups\Frontend\REST\create_event;
use function WordCamp\Groups\Frontend\REST\event_args_schema;
use function WordCamp\Groups\Frontend\REST\get_group_info;
use function WordCamp\Groups\Frontend\REST\update_group_info;
use function WordCamp\Groups\Frontend\REST\get_event_form_data;
use function WordCamp\Groups\Frontend\REST\update_event;
use function WordCamp\Groups\Frontend\REST\save_draft;
use function WordCamp\Groups\Frontend\REST\publish_draft;
use function WordCamp\Groups\Frontend\REST\list_drafts;
use function WordCamp\Groups\Frontend\REST\publish_existing_event_permissions_check;
use function WordCamp\Groups\Frontend\REST\current_user_can_use_attachment;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * @group groups
 */
class Test_Groups_REST extends Groups_TestCase {

	/**
	 * Builds a POST /event request with the given params.
	 */
	private function event_request( array $params ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/wporg-groups/v1/event' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $request;
	}

	/**
	 * A minimal valid set of event params, for tests to override from.
	 */
	private function base_event_params(): array {
		return array(
			'title'      => 'Test Event',
			'date'       => current_datetime()->modify( '+1 week' )->format( 'Y-m-d' ),
			'time_start' => '18:00',
			'time_end'   => '20:00',
		);
	}

	/**
	 * Creates an event as a new editor with the base params plus overrides, and returns its ID.
	 */
	private function create_test_event( array $params ): int {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$response = create_event( $this->event_request( array_merge( $this->base_event_params(), $params ) ) );
		$this->assertNotWPError( $response );

		return (int) $response->get_data()['id'];
	}

	/**
	 * Saves an event through the edit endpoint with the base params plus overrides.
	 */
	private function update_test_event( int $event_id, array $params ): void {
		$request = $this->event_request( array_merge( $this->base_event_params(), $params ) );
		$request->set_param( 'id', $event_id );

		$this->assertNotWPError( update_event( $request ) );
	}

	/**
	 * Dispatches a JSON body through the full REST pipeline, the same way
	 * the frontend's `apiFetch()` does.
	 *
	 * Unlike `event_request()` (which builds a `WP_REST_Request` via
	 * `set_param()`), this goes through `rest_do_request()` /
	 * `WP_REST_Server::dispatch()`, which is what actually runs
	 * `sanitize_params()` / schema validation against the registered route
	 * args. A request built with `set_param()` alone skips that step
	 * entirely, so it can't catch a schema-validation bug like the one
	 * these tests exist to cover.
	 */
	private function dispatch_json_request( string $method, string $route, array $body ) {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );

		return rest_do_request( $request );
	}

	/**
	 * Stores the event's current schedule in `gatherpress_datetime`, as the
	 * block editor does for an event created or saved in wp-admin.
	 */
	private function add_block_editor_datetime( int $event_id ): void {
		$datetime = ( new \GatherPress\Core\Event\Event( $event_id ) )->get_datetime();

		update_post_meta(
			$event_id,
			'gatherpress_datetime',
			wp_slash(
				wp_json_encode(
					array(
						'dateTimeStart' => $datetime['datetime_start'],
						'dateTimeEnd'   => $datetime['datetime_end'],
						'timezone'      => $datetime['timezone'],
					)
				)
			)
		);
	}

	/**
	 * The frontend form exposes recurrence controls when the extension is active.
	 */
	public function test_event_form_exposes_recurrence_fields(): void {
		$response   = get_event_form_data( new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' ) );
		$recurrence = $response->get_data()['fields']['recurrence'];

		$this->assertTrue( $recurrence['available'] );
		$this->assertFalse( $recurrence['locked'] );
		$this->assertSame( '', $recurrence['frequency'] );
		$this->assertSame( 12, $recurrence['count'] );
		$this->assertTrue( rest_validate_value_from_schema( $recurrence, event_args_schema()['recurrence'], 'recurrence' ) );
	}

	/**
	 * Creating a recurring event through the frontend projects its occurrences.
	 */
	public function test_create_recurring_event_from_frontend(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$date    = gmdate( 'Y-m-d', strtotime( '+14 days' ) );
		$weekday = strtoupper( substr( gmdate( 'D', strtotime( $date ) ), 0, 2 ) );
		$params  = array_merge(
			$this->base_event_params(),
			array(
				'date'       => $date,
				'recurrence' => array(
					'frequency' => 'weekly',
					'interval'  => 1,
					'weekdays'  => array( $weekday ),
					'end_type'  => 'count',
					'count'     => 3,
				),
			)
		);

		Recurring_Events_Database::maybe_install();
		$response = create_event( $this->event_request( $params ) );

		$this->assertNotWPError( $response );
		$event_id = $response->get_data()['id'];
		$this->assertSame( 'weekly', get_post_meta( $event_id, Rule::META_PREFIX . 'frequency', true ) );
		$this->assertSame( 3, (int) get_post_meta( $event_id, Rule::META_PREFIX . 'count', true ) );
		$this->assertCount( 3, Occurrences::all( $event_id ) );
	}

	/**
	 * A monthly series repeats on its start date's day, even when the form
	 * still sends the day of a date it was moved off (#2227).
	 */
	public function test_monthly_series_repeats_on_the_start_day(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$start  = current_datetime()->modify( 'first day of +2 months' );
		$date   = $start->setDate( (int) $start->format( 'Y' ), (int) $start->format( 'n' ), 24 )->format( 'Y-m-d' );
		$params = array_merge(
			$this->base_event_params(),
			array(
				'date'       => $date,
				'recurrence' => array(
					'frequency'    => 'monthly',
					'interval'     => 1,
					'monthly_mode' => 'day',
					'monthly_day'  => 29,
					'end_type'     => 'count',
					'count'        => 3,
				),
			)
		);

		Recurring_Events_Database::maybe_install();
		$response = create_event( $this->event_request( $params ) );

		$this->assertNotWPError( $response );
		$event_id = $response->get_data()['id'];
		$this->assertSame( 24, (int) get_post_meta( $event_id, Rule::META_PREFIX . 'monthly_day', true ) );

		$days = array_map(
			static fn( $occurrence ): string => substr( $occurrence->datetime_start, 8, 2 ),
			Occurrences::all( $event_id )
		);
		$this->assertSame( array( '24', '24', '24' ), $days );
	}

	/**
	 * Occurrence navigation retains earlier upcoming dates.
	 */
	public function test_occurrence_navigation_retains_earlier_upcoming_dates(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$date    = gmdate( 'Y-m-d', strtotime( '+14 days' ) );
		$weekday = strtoupper( substr( gmdate( 'D', strtotime( $date ) ), 0, 2 ) );
		$params  = array_merge(
			$this->base_event_params(),
			array(
				'date'       => $date,
				'recurrence' => array(
					'frequency' => 'weekly',
					'interval'  => 1,
					'weekdays'  => array( $weekday ),
					'end_type'  => 'count',
					'count'     => 8,
				),
			)
		);

		Recurring_Events_Database::maybe_install();
		$response    = create_event( $this->event_request( $params ) );
		$event_id    = $response->get_data()['id'];
		$occurrences = Occurrences::all( $event_id );
		$compact     = Occurrences::around( $event_id, 6 );

		$this->assertSame(
			array_slice( wp_list_pluck( $occurrences, 'recurrence_id' ), 0, 6 ),
			wp_list_pluck( $compact, 'recurrence_id' )
		);

		Context::set( $occurrences[6] );
		$selector = Context::selector( $event_id );

		$this->assertStringContainsString( $occurrences[6]->recurrence_id, $selector );

		Context::set( null );
	}

	/**
	 * The occurrence nonce endpoint restores cookie authentication.
	 */
	public function test_occurrence_nonce_authenticates_current_user(): void {
		$user_id      = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$authenticate = static fn() => $user_id;

		// GatherPress restores the user only on a real POST, not a `_method` override.
		$method                    = $_SERVER['REQUEST_METHOD'] ?? null;
		$_SERVER['REQUEST_METHOD'] = 'POST';

		wp_set_current_user( 0 );
		add_filter( 'determine_current_user', $authenticate, 99 );
		$response = rest_do_request( new WP_REST_Request( 'POST', '/gpre/v1/event/20260817T100000/nonce' ) );
		remove_filter( 'determine_current_user', $authenticate, 99 );

		if ( null === $method ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $method;
		}

		wp_set_current_user( $user_id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNotFalse( wp_verify_nonce( $response->get_data()['nonce'], 'wp_rest' ) );
	}

	/**
	 * Draft autosaves retain recurrence data without locking the schedule.
	 */
	public function test_recurring_event_draft_round_trip(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$request = new WP_REST_Request( 'POST', '/wporg-groups/v1/draft' );
		$request->set_param( 'title', 'Recurring draft' );
		$request->set_param( 'date', gmdate( 'Y-m-d', strtotime( '+14 days' ) ) );
		$request->set_param( 'time_start', '18:00' );
		$request->set_param( 'time_end', '20:00' );
		$request->set_param(
			'recurrence',
			array(
				'frequency'  => 'monthly',
				'interval'   => 1,
				'end_type'   => 'count',
				'count'      => 4,
			)
		);

		$draft_id = save_draft( $request )->get_data()['id'];
		$load     = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$load->set_param( 'event_id', $draft_id );
		$fields = get_event_form_data( $load )->get_data()['fields'];

		$this->assertSame( 'monthly', $fields['recurrence']['frequency'] );
		$this->assertSame( 4, $fields['recurrence']['count'] );
		$this->assertFalse( $fields['recurrence']['locked'] );
	}

	/**
	 * A bare draft gets its recurrence from the registered meta defaults.
	 * The modal sends that back unchanged on publish, so it has to pass the
	 * endpoint's own schema.
	 */
	public function test_publish_draft_round_trips_default_recurrence(): void {
		// The test framework unregisters all meta keys after each test.
		Recurring_Events_Admin::register_meta();

		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$save = new WP_REST_Request( 'POST', '/wporg-groups/v1/draft' );
		$save->set_param( 'title', 'Bare draft' );
		$draft_id = save_draft( $save )->get_data()['id'];

		$load = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$load->set_param( 'event_id', $draft_id );
		$recurrence = get_event_form_data( $load )->get_data()['fields']['recurrence'];

		$this->assertTrue( rest_validate_value_from_schema( $recurrence, event_args_schema()['recurrence'], 'recurrence' ) );

		$response = $this->dispatch_json_request(
			'POST',
			"/wporg-groups/v1/draft/{$draft_id}/publish",
			array( 'recurrence' => $recurrence ) + $this->base_event_params()
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'publish', get_post_status( $draft_id ) );
	}

	/**
	 * A new event cannot be created with a past date.
	 */
	public function test_create_event_rejects_past_date() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$params         = $this->base_event_params();
		$params['date'] = current_datetime()->modify( '-1 day' )->format( 'Y-m-d' );

		$response = create_event( $this->event_request( $params ) );

		$this->assertWPError( $response );
		$this->assertSame( 'wporg_groups_past_event_date', $response->get_error_code() );
	}

	/**
	 * A draft whose date has passed cannot be published, and stays a draft
	 * so the organiser can correct the date and try again.
	 */
	public function test_publish_draft_rejects_past_date() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$save = new WP_REST_Request( 'POST', '/wporg-groups/v1/draft' );
		$save->set_param( 'title', 'Stale draft' );
		$draft_id = save_draft( $save )->get_data()['id'];

		$params         = $this->base_event_params();
		$params['id']   = $draft_id;
		$params['date'] = current_datetime()->modify( '-1 day' )->format( 'Y-m-d' );

		$response = publish_draft( $this->event_request( $params ) );

		$this->assertWPError( $response );
		$this->assertSame( 'wporg_groups_past_event_date', $response->get_error_code() );
		$this->assertSame( 'draft', get_post_status( $draft_id ) );
	}

	/**
	 * An event whose end time equals its start time is rejected.
	 */
	public function test_zero_length_event_rejected() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$params               = $this->base_event_params();
		$params['time_start'] = '18:00';
		$params['time_end']   = '18:00';

		$response = create_event( $this->event_request( $params ) );

		$this->assertWPError( $response );
		$this->assertSame( 'wporg_groups_bad_time_range', $response->get_error_code() );
	}

	/**
	 * 22:00 to 01:00 crosses midnight — the end date should roll to the
	 * next calendar day rather than being treated as a same-day, negative
	 * (and thus rejected) time range.
	 */
	public function test_overnight_event_rolls_end_date_to_next_day() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$event_date           = current_datetime()->modify( '+2 weeks' );
		$params               = $this->base_event_params();
		$params['date']       = $event_date->format( 'Y-m-d' );
		$params['time_start'] = '22:00';
		$params['time_end']   = '01:00';

		$response = create_event( $this->event_request( $params ) );
		$this->assertNotWPError( $response );

		$event_id = $response->get_data()['id'];
		$end      = get_post_meta( $event_id, 'gatherpress_datetime_end', true );

		$this->assertSame( $event_date->modify( '+1 day' )->format( 'Y-m-d' ) . ' 01:00:00', $end );
	}

	/**
	 * IDOR check: an author cannot edit another author's event.
	 */
	public function test_author_cannot_edit_another_authors_event() {
		$author_a = self::factory()->user->create( array( 'role' => 'author' ) );
		$author_b = self::factory()->user->create( array( 'role' => 'author' ) );

		wp_set_current_user( $author_a );
		$create_response = create_event( $this->event_request( $this->base_event_params() ) );
		$event_id        = $create_response->get_data()['id'];

		wp_set_current_user( $author_b );
		$request = $this->event_request( array( 'title' => 'HIJACKED' ) + $this->base_event_params() );
		$request->set_param( 'id', $event_id );

		$permission = publish_existing_event_permissions_check( $request );

		$this->assertFalse( $permission );
		$this->assertSame( 'Test Event', get_the_title( $event_id ), 'The original title must be untouched.' );
	}

	/**
	 * An author can edit an event they created.
	 */
	public function test_author_can_edit_own_event() {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author_id );

		$create_response = create_event( $this->event_request( $this->base_event_params() ) );
		$event_id        = $create_response->get_data()['id'];

		$request = $this->event_request( array( 'title' => 'Updated Title' ) + $this->base_event_params() );
		$request->set_param( 'id', $event_id );

		$this->assertTrue( publish_existing_event_permissions_check( $request ) );

		$response = update_event( $request );
		$this->assertNotWPError( $response );
		$this->assertSame( 'Updated Title', get_the_title( $event_id ) );
	}

	/**
	 * A published event with a past date remains editable.
	 */
	public function test_published_past_event_remains_editable() {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author_id );

		$create_response = create_event( $this->event_request( $this->base_event_params() ) );
		$this->assertNotWPError( $create_response );

		$event_id       = $create_response->get_data()['id'];
		$params         = array( 'title' => 'Updated Past Event' ) + $this->base_event_params();
		$params['date'] = current_datetime()->modify( '-1 day' )->format( 'Y-m-d' );
		$request        = $this->event_request( $params );
		$request->set_param( 'id', $event_id );

		$response = update_event( $request );

		$this->assertNotWPError( $response );
		$this->assertSame( 'Updated Past Event', get_the_title( $event_id ) );
	}

	/**
	 * Regression test for a production incident: editing an existing,
	 * non-recurring, published event failed with
	 * "Invalid parameter(s): recurrence".
	 *
	 * The frontend's save payload always included a `recurrence` key, even
	 * when its local state was still `null` (e.g. before the initial
	 * `GET /event-form-data` fetch had populated it). `apiFetch()` then
	 * serialized that as literal JSON `null`, but `recurrence`'s REST arg
	 * is typed strictly as `object` (`recurring_event_args_schema()`), and
	 * `object` schemas don't accept `null` — so the whole request was
	 * rejected before `update_event()` ever ran, even though every other
	 * field was valid and recurrence wasn't being changed at all. Fixed by
	 * having the frontend omit `recurrence` entirely on edit (recurrence
	 * is `required => false`, and is locked/uneditable after publish
	 * anyway) instead of ever sending it as `null`.
	 *
	 * None of the other `create_event()`/`update_event()` tests in this
	 * file would have caught this: they build requests with
	 * `WP_REST_Request::set_param()`, which skips `sanitize_params()` /
	 * schema validation entirely. This test dispatches through
	 * `rest_do_request()` instead, exercising the same validation path a
	 * real save from the browser hits.
	 */
	public function test_update_event_omitting_recurrence_succeeds(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$create = create_event( $this->event_request( $this->base_event_params() ) );
		$this->assertNotWPError( $create );
		$event_id = $create->get_data()['id'];

		$response = $this->dispatch_json_request(
			'POST',
			"/wporg-groups/v1/event/{$event_id}",
			array( 'title' => 'Edited Without Recurrence' ) + $this->base_event_params()
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Edited Without Recurrence', get_the_title( $event_id ) );
	}

	/**
	 * Pins the exact failure mode from the incident above: a literal JSON
	 * `null` for `recurrence` is rejected by schema validation, for the
	 * whole request, with `rest_invalid_param` / `recurrence` — never
	 * `wporg_groups_invalid_recurrence` (the app-level validator in
	 * `mu-plugins/groups/gatherpress-recurring-events.php`, which never
	 * even runs here). Frontend code must omit the key rather than send
	 * `null`.
	 */
	public function test_update_event_rejects_null_recurrence(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$create = create_event( $this->event_request( $this->base_event_params() ) );
		$this->assertNotWPError( $create );
		$event_id = $create->get_data()['id'];

		$response = $this->dispatch_json_request(
			'POST',
			"/wporg-groups/v1/event/{$event_id}",
			array( 'recurrence' => null ) + $this->base_event_params()
		);

		$this->assertSame( 400, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'rest_invalid_param', $data['code'] );
		$this->assertArrayHasKey( 'recurrence', $data['data']['params'] );
	}

	/**
	 * Creating an event is the other half of this "crucial functionality":
	 * confirms the full REST pipeline (schema validation included) accepts
	 * a real create payload with `recurrence` present, the way the
	 * frontend's create flow sends it.
	 */
	public function test_create_event_via_rest_dispatch(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$response = $this->dispatch_json_request(
			'POST',
			'/wporg-groups/v1/event',
			array(
				'recurrence' => array(
					'available' => true,
					'locked'    => false,
					'frequency' => '',
				),
			) + $this->base_event_params()
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$event_id = $response->get_data()['id'];
		$this->assertSame( 'gatherpress_event', get_post_type( $event_id ) );
		$this->assertSame( 'publish', get_post_status( $event_id ) );
	}

	/**
	 * A new venue's address is written to gatherpress_address meta, not
	 * post_content, so GatherPress's own geocode handler can pick it up.
	 */
	public function test_venue_address_written_to_meta_not_post_content() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$params                      = $this->base_event_params();
		$params['new_venue_name']    = 'Test Venue ' . uniqid();
		$params['new_venue_address'] = '123 Example St, Testville';

		$response = create_event( $this->event_request( $params ) );
		$this->assertNotWPError( $response );

		$event_id = $response->get_data()['id'];

		$venue_posts = get_posts(
			array(
				'post_type'      => 'gatherpress_venue',
				'title'          => $params['new_venue_name'],
				'posts_per_page' => 1,
			)
		);
		$this->assertNotEmpty( $venue_posts, 'A venue post should have been created.' );

		$venue_post_id = $venue_posts[0]->ID;
		$this->assertSame( $params['new_venue_address'], get_post_meta( $venue_post_id, 'gatherpress_address', true ) );
		$this->assertStringNotContainsString( $params['new_venue_address'], (string) get_post_field( 'post_content', $venue_post_id ) );

		$venue = new \GatherPress\Core\Venue\Venue( $venue_post_id );
		$term  = $venue->get_term();
		$this->assertNotNull( $term, 'assign_venue_to_event() should resolve a shadow taxonomy term for the venue.' );
		$this->assertTrue( has_term( $term->term_id, $venue->get_taxonomy(), $event_id ) );
	}

	/**
	 * A user can't set another user's private attachment as a featured image.
	 */
	public function test_featured_image_rejects_unreadable_attachment() {
		$owner_id     = self::factory()->user->create( array( 'role' => 'author' ) );
		$other_author = self::factory()->user->create( array( 'role' => 'author' ) );

		wp_set_current_user( $owner_id );
		$private_attachment_id = self::factory()->attachment->create_object(
			array(
				'file'        => 'private-image.jpg',
				'post_status' => 'private',
			)
		);

		wp_set_current_user( $other_author );
		$this->assertFalse( current_user_can_use_attachment( $private_attachment_id ) );
	}

	/**
	 * Save → list → update → publish should transition post_status correctly.
	 */
	public function test_draft_save_list_update_publish_flow() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );
		$event_date = current_datetime()->modify( '+1 month' )->format( 'Y-m-d' );

		// Save a partial draft (title only).
		$save_request = new WP_REST_Request( 'POST', '/wporg-groups/v1/draft' );
		$save_request->set_param( 'title', 'Draft Test' );
		$save_response = save_draft( $save_request );
		$draft_id      = $save_response->get_data()['id'];

		$this->assertSame( 'draft', get_post_status( $draft_id ) );

		// List drafts.
		$list_response = list_drafts();
		$listed_ids    = wp_list_pluck( $list_response->get_data(), 'id' );
		$this->assertContains( $draft_id, $listed_ids );

		// Update with full details.
		$update_request = new WP_REST_Request( 'POST', '/wporg-groups/v1/draft/' . $draft_id );
		$update_request->set_param( 'id', $draft_id );
		$update_request->set_param( 'title', 'Draft Test (updated)' );
		$update_request->set_param( 'date', $event_date );
		$update_request->set_param( 'time_start', '19:00' );
		$update_request->set_param( 'time_end', '21:00' );
		save_draft( $update_request );

		$this->assertSame( 'draft', get_post_status( $draft_id ) );
		$this->assertSame( 'Draft Test (updated)', get_the_title( $draft_id ) );

		// Publish.
		$publish_request = new WP_REST_Request( 'POST', '/wporg-groups/v1/draft/' . $draft_id . '/publish' );
		$publish_request->set_param( 'id', $draft_id );
		$publish_request->set_param( 'title', 'Draft Now Published' );
		$publish_request->set_param( 'date', $event_date );
		$publish_request->set_param( 'time_start', '19:00' );
		$publish_request->set_param( 'time_end', '21:00' );
		$publish_response = publish_draft( $publish_request );

		$this->assertNotWPError( $publish_response );
		$this->assertSame( 'publish', get_post_status( $draft_id ) );
	}

	/**
	 * The About tab shows the group name and tagline as typed: WordPress stores both HTML-escaped.
	 */
	public function test_group_info_decodes_name_and_tagline() {
		update_option( 'blogname', "Tom's Builders & Co" );
		update_option( 'blogdescription', "Builders & engineers. Everyone's welcome." );

		$data = get_group_info()->get_data();

		$this->assertSame( "Tom's Builders & Co", $data['title'] );
		$this->assertSame( "Builders & engineers. Everyone's welcome.", $data['description'] );
	}

	/**
	 * A country code that no longer resolves still reports the stored location.
	 *
	 * The settings form is built from this response, so collapsing it to `null`
	 * would leave the location unselected and let the next save of any other
	 * field wipe the city and country.
	 */
	public function test_group_info_reports_location_with_unrecognized_country() {
		$site_id = get_current_blog_id();

		update_site_meta( $site_id, 'wporg_group_location_type', 'physical' );
		update_site_meta( $site_id, 'wporg_group_location_city', 'İstanbul' );
		update_site_meta( $site_id, 'wporg_group_location_country', 'ZZ' );

		$this->assertSame( '', wcorg_get_country_name_from_code( 'ZZ' ), 'ZZ is expected to be an unrecognized code.' );

		$location = get_group_info()->get_data()['location'];

		$this->assertSame(
			array(
				'type'        => 'physical',
				'city'        => 'İstanbul',
				'countryCode' => 'ZZ',
			),
			$location
		);
	}

	/**
	 * A block the editor cannot render never reaches `post_content` (#2042).
	 *
	 * The editor's `allowedBlockTypes` only ever constrained what the UI would
	 * *insert*, and `wp_kses_post()` -- the only thing the server ran -- knows
	 * nothing about block names: a block delimiter is an HTML comment, which
	 * kses passes through untouched. So anything POSTing this route directly
	 * could store a block the editor has no way to show, and then
	 * `extract_description_blocks()` hid it on load while `build_post_content()`
	 * re-appended it on save -- exactly the "cannot see it, cannot remove it"
	 * the issue describes.
	 */
	public function test_event_description_drops_blocks_the_editor_cannot_render() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$description = implode(
			"\n\n",
			array(
				'<!-- wp:paragraph --><p>Kept.</p><!-- /wp:paragraph -->',
				'<!-- wp:embed {"url":"https://example.org/x"} --><figure class="wp-block-embed"></figure><!-- /wp:embed -->',
				'<!-- wp:html --><div>raw</div><!-- /wp:html -->',
			)
		);

		$response = create_event(
			$this->event_request( $this->base_event_params() + array( 'description' => $description ) )
		);

		$this->assertNotWPError( $response );

		$content = (string) get_post_field( 'post_content', (int) $response->get_data()['id'] );

		$this->assertStringContainsString( 'wp:paragraph', $content );
		$this->assertStringContainsString( 'Kept.', $content );
		$this->assertStringNotContainsString( 'wp:embed', $content );
		$this->assertStringNotContainsString( 'wp:html', $content );
	}

	/**
	 * A disallowed block nested inside an allowed container comes out too.
	 *
	 * `core/group` and `core/columns` are on the allowed list and carry inner
	 * blocks, so filtering only the top level would let a container smuggle
	 * anything at all back in.
	 */
	public function test_event_description_filters_nested_blocks() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$description = '<!-- wp:group --><div class="wp-block-group">'
			. '<!-- wp:paragraph --><p>Inside.</p><!-- /wp:paragraph -->'
			. '<!-- wp:embed {"url":"https://example.org/x"} --><figure></figure><!-- /wp:embed -->'
			. '</div><!-- /wp:group -->';

		$response = create_event(
			$this->event_request( $this->base_event_params() + array( 'description' => $description ) )
		);

		$this->assertNotWPError( $response );

		$content = (string) get_post_field( 'post_content', (int) $response->get_data()['id'] );

		$this->assertStringContainsString( 'wp:group', $content );
		$this->assertStringContainsString( 'Inside.', $content );
		$this->assertStringNotContainsString( 'wp:embed', $content );
	}

	/**
	 * A description that is plain HTML rather than blocks survives.
	 *
	 * The block filter is about block *names*; what may be in the markup is
	 * `wp_kses_post()`'s question, and it has already answered it. Dropping
	 * unnamed content here would have silently emptied any description that
	 * was never blocks to begin with.
	 */
	public function test_event_description_keeps_plain_html() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$response = create_event(
			$this->event_request(
				$this->base_event_params() + array( 'description' => '<p>Just some markup.</p>' )
			)
		);

		$this->assertNotWPError( $response );

		$this->assertStringContainsString(
			'Just some markup.',
			(string) get_post_field( 'post_content', (int) $response->get_data()['id'] )
		);
	}

	/**
	 * Editing an event still preserves the GatherPress metadata blocks the
	 * editor never sees -- the filter must not take those with it.
	 */
	public function test_event_description_edit_preserves_metadata_blocks() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$response = create_event(
			$this->event_request(
				$this->base_event_params() + array( 'description' => '<!-- wp:paragraph --><p>First.</p><!-- /wp:paragraph -->' )
			)
		);
		$this->assertNotWPError( $response );
		$event_id = (int) $response->get_data()['id'];

		wp_update_post(
			array(
				'ID'           => $event_id,
				'post_content' => (string) get_post_field( 'post_content', $event_id )
					. "\n\n" . '<!-- wp:gatherpress/rsvp /-->',
			)
		);

		$update = new WP_REST_Request( 'POST', '/wporg-groups/v1/event/' . $event_id );
		foreach ( $this->base_event_params() + array(
			'id'          => $event_id,
			'description' => '<!-- wp:paragraph --><p>Second.</p><!-- /wp:paragraph -->',
		) as $key => $value ) {
			$update->set_param( $key, $value );
		}

		$this->assertNotWPError( update_event( $update ) );

		$content = (string) get_post_field( 'post_content', $event_id );

		$this->assertStringContainsString( 'Second.', $content );
		$this->assertStringNotContainsString( 'First.', $content );
		$this->assertStringContainsString( 'wp:gatherpress/rsvp', $content );
	}

	/**
	 * GatherPress 0.36.0 snaps an "All day" event to midnight on every save.
	 * The form always sends times, so the flag must not survive its save.
	 */
	public function test_update_event_clears_all_day_flag() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$response = create_event( $this->event_request( $this->base_event_params() ) );
		$this->assertNotWPError( $response );
		$event_id = (int) $response->get_data()['id'];

		update_post_meta( $event_id, 'gatherpress_is_all_day', true );

		$update = $this->event_request( $this->base_event_params() + array( 'id' => $event_id ) );
		$this->assertNotWPError( update_event( $update ) );

		$this->assertFalse( metadata_exists( 'post', $event_id, 'gatherpress_is_all_day' ) );
		$this->assertStringEndsWith(
			'18:00:00',
			( new \GatherPress\Core\Event\Event( $event_id ) )->get_datetime()['datetime_start']
		);
	}

	/**
	 * GatherPress rebuilds an event's schedule from `gatherpress_datetime` on
	 * every save, so a date changed in the form must still be there after a
	 * later save made somewhere else, such as wp-admin.
	 */
	public function test_updated_schedule_survives_a_later_save() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$response = create_event( $this->event_request( $this->base_event_params() ) );
		$this->assertNotWPError( $response );
		$event_id = (int) $response->get_data()['id'];
		$this->add_block_editor_datetime( $event_id );

		$new_date = current_datetime()->modify( '+3 weeks' )->format( 'Y-m-d' );
		$update   = $this->event_request(
			array(
				'id'         => $event_id,
				'date'       => $new_date,
				'time_start' => '09:00',
				'time_end'   => '10:00',
			) + $this->base_event_params()
		);
		$this->assertNotWPError( update_event( $update ) );

		wp_update_post(
			array(
				'ID'           => $event_id,
				'post_excerpt' => 'Edited somewhere else.',
			)
		);

		$this->assertSame(
			$new_date . ' 09:00:00',
			( new \GatherPress\Core\Event\Event( $event_id ) )->get_datetime()['datetime_start']
		);
	}

	/**
	 * Same as above for a draft, which is saved through its own path.
	 */
	public function test_draft_schedule_survives_a_later_save() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$request = new WP_REST_Request( 'POST', '/wporg-groups/v1/draft' );
		$request->set_param( 'title', 'Draft with dates' );
		$request->set_param( 'date', current_datetime()->modify( '+1 month' )->format( 'Y-m-d' ) );
		$request->set_param( 'time_start', '19:00' );
		$request->set_param( 'time_end', '21:00' );
		$draft_id = (int) save_draft( $request )->get_data()['id'];
		$this->add_block_editor_datetime( $draft_id );

		$new_date = current_datetime()->modify( '+5 weeks' )->format( 'Y-m-d' );
		$update   = new WP_REST_Request( 'POST', '/wporg-groups/v1/draft/' . $draft_id );
		$update->set_param( 'id', $draft_id );
		$update->set_param( 'title', 'Draft with dates' );
		$update->set_param( 'date', $new_date );
		$update->set_param( 'time_start', '08:00' );
		$update->set_param( 'time_end', '09:00' );
		save_draft( $update );

		wp_update_post(
			array(
				'ID'           => $draft_id,
				'post_excerpt' => 'Edited somewhere else.',
			)
		);

		$this->assertSame(
			$new_date . ' 08:00:00',
			( new \GatherPress\Core\Event\Event( $draft_id ) )->get_datetime()['datetime_start']
		);
	}

	/**
	 * An event saved only through the form keeps no `gatherpress_datetime`:
	 * GatherPress falls back to the fields the form writes, so it needs none.
	 */
	public function test_form_does_not_add_block_editor_datetime() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$response = create_event( $this->event_request( $this->base_event_params() ) );
		$this->assertNotWPError( $response );
		$event_id = (int) $response->get_data()['id'];

		$update = $this->event_request( $this->base_event_params() + array( 'id' => $event_id ) );
		$this->assertNotWPError( update_event( $update ) );

		$this->assertSame( '', get_post_meta( $event_id, 'gatherpress_datetime', true ) );
	}

	/**
	 * Saving an unrelated field leaves a location with a stale country intact.
	 */
	public function test_group_info_update_without_location_preserves_stale_country() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$site_id = get_current_blog_id();

		update_site_meta( $site_id, 'wporg_group_location_type', 'physical' );
		update_site_meta( $site_id, 'wporg_group_location_city', 'İstanbul' );
		update_site_meta( $site_id, 'wporg_group_location_country', 'ZZ' );

		$request = new WP_REST_Request( 'POST', '/wporg-groups/v1/group-info' );
		$request->set_param( 'description', 'A new tagline.' );

		$response = update_group_info( $request );

		$this->assertNotWPError( $response );
		$this->assertSame( 'physical', get_site_meta( $site_id, 'wporg_group_location_type', true ) );
		$this->assertSame( 'İstanbul', get_site_meta( $site_id, 'wporg_group_location_city', true ) );
		$this->assertSame( 'ZZ', get_site_meta( $site_id, 'wporg_group_location_country', true ) );
	}

	/**
	 * A group that meets both in person and online shows both.
	 */
	public function test_group_info_update_saves_in_person_and_online_group() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$location = array(
			'type'        => 'hybrid',
			'city'        => 'Geneva, Lausanne',
			'countryCode' => 'CH',
		);

		$this->assertSame( $location, $this->save_group_location( $location ) );
		$this->assertStringContainsString(
			'Geneva, Lausanne, Switzerland · Online',
			do_blocks( '<!-- wp:wporg/group-location /-->' )
		);

		$location['type'] = 'physical';

		$this->assertSame( $location, $this->save_group_location( $location ) );
		$this->assertStringNotContainsString( 'Online', do_blocks( '<!-- wp:wporg/group-location /-->' ) );
	}

	/**
	 * Save a location the way the settings form does, and return what the form would load next.
	 */
	private function save_group_location( array $location ): array {
		$request = new WP_REST_Request( 'POST', '/wporg-groups/v1/group-info' );
		$request->set_param( 'location', $location );

		$this->assertNotWPError( update_group_info( $request ) );

		return get_group_info()->get_data()['location'];
	}

	/**
	 * A stale country code cannot be saved back; the write path still validates.
	 */
	public function test_group_info_update_rejects_unrecognized_country() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$request = new WP_REST_Request( 'POST', '/wporg-groups/v1/group-info' );
		$request->set_param(
			'location',
			array(
				'type'        => 'physical',
				'city'        => 'İstanbul',
				'countryCode' => 'ZZ',
			)
		);

		$response = update_group_info( $request );

		$this->assertWPError( $response );
		$this->assertSame( 'wporg_groups_invalid_country', $response->get_error_code() );
	}

	/**
	 * A tag-shaped event title is stored as text, not as markup.
	 *
	 * The `sanitize_text_field()` on the `title` arg is not the last word — see
	 * `wcorg_sanitize_plain_text()` for why. It matters for this field in particular because
	 * `core/post-title` emits `get_the_title()` straight into element content without running
	 * `wp_kses_post()` over it, so whatever is stored here is what renders.
	 */
	public function test_event_title_is_stored_as_text(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$response = $this->dispatch_json_request(
			'POST',
			'/wporg-groups/v1/event',
			array( 'title' => 'Meetup< a href="https://example.org" >click here< /a >' ) + $this->base_event_params()
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$stored = (string) get_post_field( 'post_title', $response->get_data()['id'], 'raw' );

		$this->assertStringNotContainsString( '<a', $stored );
		$this->assertStringNotContainsString( '<', $stored );
		$this->assertStringContainsString( '&lt; a href=', $stored );
	}

	/**
	 * Editing an existing event goes through the same write, so it gets the same treatment.
	 */
	public function test_event_update_title_is_stored_as_text(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$create   = $this->dispatch_json_request( 'POST', '/wporg-groups/v1/event', $this->base_event_params() );
		$event_id = $create->get_data()['id'];

		$response = $this->dispatch_json_request(
			'POST',
			"/wporg-groups/v1/event/{$event_id}",
			array( 'title' => 'Meetup< a href="https://example.org" >click here< /a >' ) + $this->base_event_params()
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertStringNotContainsString( '<', (string) get_post_field( 'post_title', $event_id, 'raw' ) );
	}

	/**
	 * `resolve_venue_id()` writes the submitted venue name to a venue's `post_title`, so it needs it too.
	 */
	public function test_new_venue_name_is_stored_as_text(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$response = $this->dispatch_json_request(
			'POST',
			'/wporg-groups/v1/event',
			array(
				'new_venue_name' => 'Community Hall< a href="https://example.org" >click here< /a >',
			) + $this->base_event_params()
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$venue_id = get_event_venue_post_id( (int) $response->get_data()['id'] );
		$this->assertGreaterThan( 0, $venue_id, 'A venue post should have been created.' );

		$stored = (string) get_post_field( 'post_title', $venue_id, 'raw' );

		$this->assertStringNotContainsString( '<', $stored );
		$this->assertStringContainsString( '&lt; a href=', $stored );
	}

	/**
	 * WordPress unslashes what it saves, which would eat the backslashes in a namespace or a path.
	 *
	 * @dataProvider data_event_save_routes
	 */
	public function test_saving_an_event_keeps_backslashes( string $route ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$response = $this->dispatch_json_request(
			'POST',
			$route,
			array(
				'title'             => 'Intro to \WP_Query',
				'description'       => '<!-- wp:code --><pre class="wp-block-code"><code>use WordCamp\Groups\Frontend;</code></pre><!-- /wp:code -->',
				'new_venue_name'    => 'Room 4\B',
				'new_venue_address' => '12\3 Example St',
			) + $this->base_event_params()
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$event_id = (int) $response->get_data()['id'];
		$venue_id = get_event_venue_post_id( $event_id );

		$this->assertSame( 'Intro to \WP_Query', get_post_field( 'post_title', $event_id, 'raw' ) );
		$this->assertStringContainsString( 'use WordCamp\Groups\Frontend;', get_post_field( 'post_content', $event_id, 'raw' ) );
		$this->assertSame( 'Room 4\B', get_post_field( 'post_title', $venue_id, 'raw' ) );
		$this->assertSame( '12\3 Example St', get_post_meta( $venue_id, 'gatherpress_address', true ) );
	}

	/**
	 * The routes that save an event's title and description.
	 */
	public function data_event_save_routes(): array {
		return array(
			'event' => array( '/wporg-groups/v1/event' ),
			'draft' => array( '/wporg-groups/v1/draft' ),
		);
	}

	/**
	 * Blocks added in wp-admin are kept when the event is edited on the front end, and their attributes
	 * escape `--` as `\u002d\u002d`.
	 */
	public function test_editing_an_event_keeps_escaped_block_attributes(): void {
		$event_id = $this->create_test_event( array() );
		$block    = '<!-- wp:social-link {"url":"https://example.org/a\u002d\u002db","service":"chain"} /-->';

		wp_update_post(
			array(
				'ID'           => $event_id,
				'post_content' => wp_slash( $block ),
			)
		);
		$this->assertSame( $block, get_post_field( 'post_content', $event_id, 'raw' ), 'Fixture precondition: the attribute is escaped.' );

		$this->update_test_event( $event_id, array( 'title' => 'New title' ) );

		$this->assertStringContainsString( $block, get_post_field( 'post_content', $event_id, 'raw' ) );
	}

	/**
	 * Autosaved drafts write a title too, so they get the same treatment.
	 */
	public function test_draft_title_is_stored_as_text(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$response = $this->dispatch_json_request(
			'POST',
			'/wporg-groups/v1/draft',
			array( 'title' => 'Draft< a href="https://example.org" >click here< /a >' )
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$draft_id = $response->get_data()['id'];
		$this->assertStringNotContainsString( '<', (string) get_post_field( 'post_title', $draft_id, 'raw' ) );

		// The draft picker reads this listing, and its `html_entity_decode()` is the one operation that could
		// undo the encoding. That's fine — the value is only ever used as a React `<option>` label, i.e. as
		// text — but the decoded value must still not be a real tag.
		$listed  = wp_list_filter( list_drafts()->get_data(), array( 'id' => $draft_id ) );
		$decoded = reset( $listed )['title'];

		$this->assertStringNotContainsString( '<a', $decoded );
		$this->assertStringContainsString( '< a href=', $decoded );
	}

	/**
	 * A title that only looks tag-ish stays readable.
	 *
	 * Covered for the helper itself in `Test_Helpers_Misc`, but pinned here too because this is the
	 * value an organizer actually types, and the whole write path runs between the two.
	 */
	public function test_event_title_keeps_angle_brackets_used_as_prose(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$response = $this->dispatch_json_request(
			'POST',
			'/wporg-groups/v1/event',
			array( 'title' => 'Hall < 100 > seats' ) + $this->base_event_params()
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$stored = (string) get_post_field( 'post_title', $response->get_data()['id'], 'raw' );

		$this->assertSame( 'Hall < 100 > seats', html_entity_decode( $stored ) );
	}

	/**
	 * The form pre-fills with what the organizer typed, not with the stored encoding.
	 *
	 * `/event-form-data` feeds a text input, so it decodes like the other two read sites,
	 * `list_drafts()` and the venue list. Without this, reopening an event shows
	 * `Hall &lt; 100 &gt; seats` in the title field.
	 */
	public function test_event_form_data_title_is_decoded(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$response = $this->dispatch_json_request(
			'POST',
			'/wporg-groups/v1/event',
			array( 'title' => 'Hall < 100 > seats' ) + $this->base_event_params()
		);
		$event_id = (int) $response->get_data()['id'];

		$request = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$request->set_param( 'event_id', $event_id );

		$this->assertSame( 'Hall < 100 > seats', get_event_form_data( $request )->get_data()['fields']['title'] );

		// Round-tripping that value back through the write path must land on the same
		// bytes — a decode that widened the input would show up here as double encoding.
		$stored_before = (string) get_post_field( 'post_title', $event_id, 'raw' );

		$this->dispatch_json_request(
			'POST',
			"/wporg-groups/v1/event/{$event_id}",
			array( 'title' => 'Hall < 100 > seats' ) + $this->base_event_params()
		);

		$this->assertSame( $stored_before, (string) get_post_field( 'post_title', $event_id, 'raw' ) );
	}

	/**
	 * The form marks a published event's recurrence as locked. The frontend relies on this flag to leave
	 * recurrence out of the edit payload.
	 */
	public function test_event_form_locks_recurrence_for_published_event(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$event_id = create_event( $this->event_request( $this->base_event_params() ) )->get_data()['id'];

		$load = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$load->set_param( 'event_id', $event_id );
		$recurrence = get_event_form_data( $load )->get_data()['fields']['recurrence'];

		$this->assertTrue( $recurrence['locked'] );
	}

	/**
	 * An online event can be created without an online event link.
	 */
	public function test_create_online_event_without_link(): void {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );

		$params = array_merge(
			$this->base_event_params(),
			array(
				'is_online'         => true,
				'online_event_link' => '',
			)
		);

		$response = create_event( $this->event_request( $params ) );

		$this->assertNotWPError( $response );
		$event_id = $response->get_data()['id'];
		$this->assertSame( '', (string) get_post_meta( $event_id, 'gatherpress_online_event_link', true ) );
	}

	/**
	 * A hybrid event keeps both its physical venue and the online sentinel, and the
	 * edit form reads both back.
	 */
	public function test_hybrid_event_keeps_venue_and_online_state(): void {
		$event_id = $this->create_test_event(
			array(
				'new_venue_name'    => 'Hybrid Hall',
				'is_online'         => true,
				'online_event_link' => 'https://meet.example.org/hybrid',
			)
		);

		$load = new WP_REST_Request( 'GET', '/wporg-groups/v1/event-form-data' );
		$load->set_param( 'event_id', $event_id );
		$fields = get_event_form_data( $load )->get_data()['fields'];

		$this->assertGreaterThan( 0, $fields['venue_id'] );
		$this->assertTrue( $fields['is_online'] );
		$this->assertSame( 'https://meet.example.org/hybrid', $fields['online_event_link'] );
	}

	/**
	 * Switching a hybrid event to online-only drops its physical venue but keeps it online.
	 */
	public function test_hybrid_to_online_only_drops_venue(): void {
		$event_id = $this->create_test_event(
			array(
				'new_venue_name'    => 'Hybrid Hall',
				'is_online'         => true,
				'online_event_link' => 'https://meet.example.org/hybrid',
			)
		);

		$this->update_test_event(
			$event_id,
			array(
				'is_online'         => true,
				'online_event_link' => 'https://meet.example.org/hybrid',
			)
		);

		$this->assertSame( 0, get_event_venue_post_id( $event_id ) );
		$this->assertTrue( ( new Event( $event_id ) )->is_online() );
	}

	/**
	 * Turning an online event offline removes the sentinel term and its link.
	 */
	public function test_switching_event_offline_clears_online_state(): void {
		$event_id = $this->create_test_event(
			array(
				'is_online'         => true,
				'online_event_link' => 'https://meet.example.org/coffee',
			)
		);
		$this->assertTrue( ( new Event( $event_id ) )->is_online() );

		$this->update_test_event( $event_id, array( 'is_online' => false ) );

		$this->assertFalse( ( new Event( $event_id ) )->is_online() );
		$this->assertSame( '', (string) get_post_meta( $event_id, 'gatherpress_online_event_link', true ) );
	}

	/**
	 * Clearing the link field on an online event removes the saved link, even though
	 * `Event::set_online()` on its own would keep it.
	 */
	public function test_clearing_online_link_removes_saved_link(): void {
		$event_id = $this->create_test_event(
			array(
				'is_online'         => true,
				'online_event_link' => 'https://meet.example.org/coffee',
			)
		);

		$this->update_test_event(
			$event_id,
			array(
				'is_online'         => true,
				'online_event_link' => '',
			)
		);

		$this->assertTrue( ( new Event( $event_id ) )->is_online() );
		$this->assertSame( '', (string) get_post_meta( $event_id, 'gatherpress_online_event_link', true ) );
	}
}
