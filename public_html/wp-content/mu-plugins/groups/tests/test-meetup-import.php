<?php

namespace WordCamp\Groups\Tests;

use GatherPress\Core\Event\Event;
use GatherPress\Core\Venue\Venue;
use WordCamp\Groups\Meetup_Import;
use WordCamp\Groups\Meetup_Import\Welcome_Email;
use WordCamp\Groups\Messaging;
use WordPressdotorg\GatherPress_Recurring_Events\Database;
use WordPressdotorg\GatherPress_Recurring_Events\Rule;
use WPDieException;

defined( 'WPINC' ) || die();

require_once dirname( __DIR__, 2 ) . '/wporg-groups-frontend/tests/class-groups-testcase.php';

/**
 * @group groups
 */
class Test_Meetup_Import extends Groups_TestCase {

	/**
	 * Group site the tests import into.
	 *
	 * @var int
	 */
	protected $site_id = 0;

	/**
	 * More group sites a test imports into, removed after it.
	 *
	 * @var int[]
	 */
	protected $other_site_ids = array();

	/**
	 * Emails captured during the current test, via `pre_wp_mail`.
	 *
	 * @var array
	 */
	protected $sent_mail = array();

	/**
	 * Create a group site with working GatherPress tables, and capture mail.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->site_id = self::factory()->blog->create(
			array(
				'domain'     => 'events.wordpress.test',
				'path'       => '/group/greenfield/',
				'network_id' => GROUPS_NETWORK_ID,
			)
		);

		$this->on_site(
			static function () {
				\GatherPress\Core\Setup::get_instance()->check_plugin_version();
			}
		);

		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );

		// Defaults for the requests every form submission makes. Tests that
		// care about one return their own from a later-priority callback.
		add_filter(
			'wcorg_meetup_import_pre_fetch_group',
			function () {
				return $this->raw_group();
			},
			5
		);
		add_filter( 'wcorg_meetup_import_pre_fetch_organizers', '__return_empty_array', 5 );
		add_filter( 'wcorg_meetup_import_pre_fetch_connection_member', '__return_empty_string', 5 );
		add_filter( 'wcorg_meetup_import_pre_fetch_rsvps', '__return_empty_array', 5 );

		// `raw_group()` has a photo; without this, importing it downloads from Meetup.
		add_filter(
			'wcorg_meetup_import_pre_sideload_photo',
			static function () {
				return new \WP_Error( 'photo_download_stubbed', 'Photo downloads are stubbed in tests.' );
			},
			5
		);
	}

	/**
	 * Remove the site, filters, and request globals.
	 */
	protected function tearDown(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
		remove_all_filters( 'wcorg_meetup_import_pre_fetch' );
		remove_all_filters( 'wcorg_meetup_import_pre_fetch_members' );
		remove_all_filters( 'wcorg_meetup_import_pre_sideload_photo' );
		remove_all_filters( 'wcorg_meetup_import_pre_fetch_group' );
		remove_all_filters( 'wcorg_meetup_import_pre_fetch_organizers' );
		remove_all_filters( 'wcorg_meetup_import_pre_fetch_rsvps' );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		Meetup_Import\with_site(
			GROUPS_ROOT_BLOG_ID,
			static function () {
				wp_clear_scheduled_hook( Meetup_Import\SWEEP_HOOK );
			}
		);
		Meetup_Import\release_lock();

		foreach ( Meetup_Import\get_jobs() as $job ) {
			Meetup_Import\cancel_job( (int) $job['site_id'] );
		}

		unset( $GLOBALS['super_admins'] );
		delete_site_option( Messaging\JOBS_OPTION );
		delete_site_option( Messaging\SUMMARY_OPTION );
		wp_clear_scheduled_hook( Messaging\CRON_HOOK );

		foreach ( array_merge( array( $this->site_id ), $this->other_site_ids ) as $site_id ) {
			wp_delete_site( $site_id );
		}

		$this->other_site_ids = array();

		$this->sent_mail = array();

		parent::tearDown();
	}

	/**
	 * Record an outgoing email instead of sending it.
	 *
	 * @param null|bool $short_circuit Short-circuit value.
	 * @param array     $atts          `wp_mail()` arguments.
	 */
	public function capture_mail( $short_circuit, $atts ) {
		$this->sent_mail[] = $atts;

		return true;
	}

	/**
	 * Another group site, with working GatherPress tables.
	 */
	protected function create_other_site(): int {
		$site_id = self::factory()->blog->create(
			array(
				'domain'     => 'events.wordpress.test',
				'path'       => '/group/other-' . count( $this->other_site_ids ) . '/',
				'network_id' => GROUPS_NETWORK_ID,
			)
		);

		switch_to_blog( $site_id );
		\GatherPress\Core\Setup::get_instance()->check_plugin_version();
		restore_current_blog();

		$this->other_site_ids[] = $site_id;

		return $site_id;
	}

	/**
	 * Treat the rest of the test as an admin-ajax request, with `wp_die()` throwing as usual.
	 */
	protected function as_ajax_request(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
	}

	/**
	 * Make a site's stored job look like it was last saved some time ago.
	 *
	 * @param int $site_id Group site.
	 * @param int $seconds How long ago.
	 */
	protected function age_job( int $site_id, int $seconds ): void {
		$job            = Meetup_Import\get_job( $site_id );
		$job['updated'] = time() - $seconds;

		update_site_option( Meetup_Import\job_option( $site_id ), $job );
	}

	/**
	 * Run a callback on the test group site.
	 *
	 * @param callable $callback What to run there.
	 * @return mixed
	 */
	protected function on_site( callable $callback ) {
		switch_to_blog( $this->site_id );

		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * A Meetup group node, as `fetch_group()` returns it.
	 *
	 * @param array $overrides Fields to replace.
	 */
	protected function raw_group( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'            => '26903462',
				'name'          => 'Western Mass WordPress Meetups',
				'urlname'       => 'wma-wordpress-meetup',
				'description'   => "We're a group of local WordPress users.\n\nJoin us!",
				'city'          => 'Greenfield',
				'country'       => 'us',
				'foundedDate'   => '2017-06-01T10:00:00-04:00',
				'keyGroupPhoto' => array(
					'id'         => '480000001',
					'highResUrl' => 'https://secure.meetupstatic.com/photos/event/1/2/3/4/highres_480000001.jpeg',
				),
			),
			$overrides
		);
	}

	/**
	 * A Meetup event node shaped like `Meetup_Client::get_group_events()` returns.
	 *
	 * @param array $overrides Fields to replace.
	 */
	protected function raw_event( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'          => '315889305',
				'title'       => 'Greenfield WordPress Meetup - General Q&A',
				'description' => "Come join us!\n\nBring a project.",
				'eventUrl'    => 'https://www.meetup.com/wma-wordpress-meetup/events/315889305/',
				'status'      => 'ACTIVE',
				'dateTime'    => '2026-11-11T18:00:00-05:00',
				'endTime'     => '2026-11-11T20:00:00-05:00',
				'duration'    => 7200,
				'eventType'   => 'PHYSICAL',
				'howToFindUs' => 'Room E103',
				'group'       => array( 'timezone' => 'America/New_York' ),
				'venues'      => array(
					array(
						'id'         => '27654321',
						'name'       => 'Greenfield Community College',
						'address'    => '1 College Dr',
						'city'       => 'Greenfield',
						'state'      => 'MA',
						'postalCode' => '01301',
						'country'    => 'us',
					),
				),
			),
			$overrides
		);
	}

	/**
	 * The imported event post for a Meetup ID, in any status.
	 *
	 * @param string $meetup_id Meetup event ID.
	 */
	protected function find_event( string $meetup_id ): ?\WP_Post {
		return $this->on_site(
			static function () use ( $meetup_id ) {
				return Meetup_Import\find_imported_post( Event::POST_TYPE, Meetup_Import\EVENT_ID_META, $meetup_id );
			}
		);
	}

	/**
	 * Count posts of a type on the test site, in any status.
	 *
	 * @param string $post_type Post type.
	 */
	protected function count_posts( string $post_type ): int {
		return $this->on_site(
			static function () use ( $post_type ) {
				return count(
					get_posts(
						array(
							'post_type'      => $post_type,
							'post_status'    => 'any,trash',
							'posts_per_page' => -1,
							'fields'         => 'ids',
						)
					)
				);
			}
		);
	}

	/**
	 * @dataProvider data_parse_group_urlname
	 *
	 * @param string $input    What an admin pastes.
	 * @param string $expected The urlname.
	 */
	public function test_parse_group_urlname( string $input, string $expected ) {
		$this->assertSame( $expected, Meetup_Import\parse_group_urlname( $input ) );
	}

	/**
	 * Inputs for `test_parse_group_urlname()`.
	 */
	public function data_parse_group_urlname(): array {
		return array(
			'bare urlname'     => array( 'wma-wordpress-meetup', 'wma-wordpress-meetup' ),
			'group url'        => array( 'https://www.meetup.com/wma-wordpress-meetup/', 'wma-wordpress-meetup' ),
			'event url'        => array( 'https://www.meetup.com/wma-wordpress-meetup/events/315889299/', 'wma-wordpress-meetup' ),
			'no scheme'        => array( 'meetup.com/wma-wordpress-meetup', 'wma-wordpress-meetup' ),
			'query string'     => array( 'https://www.meetup.com/wma-wordpress-meetup?utm=x', 'wma-wordpress-meetup' ),
			'other domain'     => array( 'https://example.com/wma-wordpress-meetup/', '' ),
			'invalid chars'    => array( 'foo bar', '' ),
			'empty'            => array( '', '' ),
			'localized url pl' => array( 'https://www.meetup.com/pl-PL/wma-wordpress-meetup/', 'wma-wordpress-meetup' ),
			'localized url de' => array( 'https://www.meetup.com/de-DE/wma-wordpress-meetup/events/315889299/', 'wma-wordpress-meetup' ),
			'localized url es'              => array( 'https://www.meetup.com/es/wma-wordpress-meetup/', 'wma-wordpress-meetup' ),
			'localized url pt'              => array( 'https://meetup.com/pt-BR/rio-wordpress', 'rio-wordpress' ),
			'two-letter group with subpage' => array( 'https://www.meetup.com/wp/events/123/', 'wp' ),
			'two-letter group bare'         => array( 'https://www.meetup.com/wp/', 'wp' ),
			'two-letter group in localized' => array( 'https://www.meetup.com/pl-PL/wp/events/123/', 'wp' ),
			'meetup page url events'        => array( 'https://www.meetup.com/events/123/', '' ),
			'meetup page url members'       => array( 'https://www.meetup.com/members/123/', '' ),
			'bare meetup page name'         => array( 'events', '' ),
		);
	}

	/**
	 * A physical event maps to local times in the group's timezone, with its venue.
	 */
	public function test_normalize_physical_event() {
		$event = Meetup_Import\normalize_event( $this->raw_event() );

		$this->assertSame( '315889305', $event['meetup_id'] );
		$this->assertSame( 'America/New_York', $event['timezone'] );
		$this->assertSame( '2026-11-11 18:00:00', $event['start'] );
		$this->assertSame( '2026-11-11 20:00:00', $event['end'] );
		$this->assertFalse( $event['is_online'] );
		$this->assertSame( '27654321', $event['venue']['meetup_id'] );
		$this->assertSame( 'Greenfield Community College', $event['venue']['name'] );
		$this->assertSame( '1 College Dr, Greenfield, MA 01301, US', $event['venue']['address'] );
		$this->assertStringContainsString( '<p>Bring a project.</p>', $event['description'] );
		$this->assertStringContainsString( 'How to find us: Room E103', $event['description'] );
	}

	/**
	 * Meetup's offset is converted, not trusted as the group's local time.
	 */
	public function test_normalize_converts_to_group_timezone() {
		$event = Meetup_Import\normalize_event(
			$this->raw_event(
				array(
					'dateTime' => '2026-11-11T23:00:00Z',
					'endTime'  => '2026-11-12T01:00:00Z',
				)
			)
		);

		$this->assertSame( '2026-11-11 18:00:00', $event['start'] );
		$this->assertSame( '2026-11-11 20:00:00', $event['end'] );
	}

	/**
	 * Without an end time, the duration (in seconds after the client's back-compat) is used.
	 */
	public function test_normalize_falls_back_to_duration() {
		$event = Meetup_Import\normalize_event(
			$this->raw_event(
				array(
					'endTime'  => null,
					'duration' => 5400,
				)
			)
		);

		$this->assertSame( '2026-11-11 19:30:00', $event['end'] );
	}

	/**
	 * An online event drops Meetup's placeholder venue.
	 */
	public function test_normalize_online_event_ignores_placeholder_venue() {
		$event = Meetup_Import\normalize_event(
			$this->raw_event(
				array(
					'eventType' => 'ONLINE',
					'venues'    => array(
						array(
							'id'   => (string) Meetup_Import\ONLINE_VENUE_ID,
							'name' => 'Online event',
						),
					),
				)
			)
		);

		$this->assertTrue( $event['is_online'] );
		$this->assertNull( $event['venue'] );
	}

	/**
	 * A hybrid event is online and keeps its physical venue.
	 */
	public function test_normalize_hybrid_event() {
		$event = Meetup_Import\normalize_event( $this->raw_event( array( 'eventType' => 'HYBRID' ) ) );

		$this->assertTrue( $event['is_online'] );
		$this->assertSame( '27654321', $event['venue']['meetup_id'] );
	}

	/**
	 * Markup from Meetup is run through `wp_kses_post()`.
	 */
	public function test_normalize_sanitizes_description() {
		$event = Meetup_Import\normalize_event(
			$this->raw_event( array( 'description' => 'Hi <script>alert(1)</script><strong>there</strong>' ) )
		);

		$this->assertStringNotContainsString( '<script', $event['description'] );
		$this->assertStringContainsString( '<strong>there</strong>', $event['description'] );
	}

	/**
	 * Happy path: events land published, dated today, with datetimes, venue,
	 * and source meta, and without notifying anyone.
	 */
	public function test_import_publishes_events() {
		$events = array( Meetup_Import\normalize_event( $this->raw_event() ) );

		$this->watch_publish_notifications();

		try {
			$results = Meetup_Import\import_events( $this->site_id, $events );
		} finally {
			$queued = $this->stop_watching_publish_notifications();
		}

		$this->assertSame( array(), $queued );

		$this->assertSame( 'created', $results[0]['status'] );

		$post = $this->find_event( '315889305' );
		$this->assertNotNull( $post );
		$this->assertSame( 'publish', $post->post_status );
		$this->assertLessThanOrEqual( time(), strtotime( $post->post_date_gmt . ' UTC' ) );
		$this->assertSame( array(), $this->sent_mail );
		// Core's kses title filter stores `&` as `&amp;`, as it does for titles typed in the frontend.
		$this->assertSame( 'Greenfield WordPress Meetup - General Q&A', html_entity_decode( $post->post_title ) );

		$this->on_site(
			function () use ( $post ) {
				$this->assertSame( '2026-11-11 18:00:00', get_post_meta( $post->ID, 'gatherpress_datetime_start', true ) );
				$this->assertSame( '2026-11-11 20:00:00', get_post_meta( $post->ID, 'gatherpress_datetime_end', true ) );
				$this->assertSame(
					'https://www.meetup.com/wma-wordpress-meetup/events/315889305/',
					get_post_meta( $post->ID, Meetup_Import\EVENT_URL_META, true )
				);

				$venue_post = Meetup_Import\find_imported_post( Venue::POST_TYPE, Meetup_Import\VENUE_ID_META, '27654321' );
				$this->assertNotNull( $venue_post );
				$this->assertSame( '1 College Dr, Greenfield, MA 01301, US', get_post_meta( $venue_post->ID, 'gatherpress_address', true ) );

				$term = ( new Venue( $venue_post->ID ) )->get_term();
				$this->assertTrue( has_term( $term->term_id, $term->taxonomy, $post->ID ) );
				$this->assertEmpty( get_post_meta( $post->ID, 'gatherpress_online_event_link', true ) );
			}
		);

		$this->assertSame( array(), $this->sent_mail );
	}

	/**
	 * An imported event is filed under the group site's language, as a new
	 * event from the form would be, not the language of the site cron runs on.
	 */
	public function test_import_sets_site_language() {
		global $wpdb;

		// `update_option()` drops a locale whose language pack isn't installed.
		$wpdb->replace(
			$wpdb->get_blog_prefix( $this->site_id ) . 'options',
			array(
				'option_name'  => 'WPLANG',
				'option_value' => 'es_ES',
				'autoload'     => 'on',
			)
		);
		$this->on_site( 'wp_cache_flush' );

		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_event() ) ) );

		$post = $this->find_event( '315889305' );

		$this->assertSame( 'es', $this->on_site( fn() => \WordCamp\Groups\Frontend\Event_Language\get_event_language( $post->ID ) ) );
	}

	/**
	 * As in the form, the language of the group's last published event wins
	 * over the site's.
	 */
	public function test_import_follows_last_event_language() {
		$this->on_site(
			function () {
				$previous = self::factory()->post->create(
					array(
						'post_type'   => Event::POST_TYPE,
						'post_status' => 'publish',
					)
				);

				\WordCamp\Groups\Frontend\Event_Language\set_event_language( $previous, 'fr' );
			}
		);

		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_event() ) ) );

		$post = $this->find_event( '315889305' );

		$this->assertSame( 'fr', $this->on_site( fn() => \WordCamp\Groups\Frontend\Event_Language\get_event_language( $post->ID ) ) );
	}

	/**
	 * Preview a group from `$country` into the test site, and return the job.
	 *
	 * @param string $country Meetup's country code for the group, lowercase.
	 */
	protected function preview_from_country( string $country ): array {
		add_filter(
			'wcorg_meetup_import_pre_fetch_group',
			function () use ( $country ) {
				return $this->raw_group( array( 'country' => $country ) );
			}
		);
		$this->fake_events( array( $this->raw_event() ) );

		Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );

		return Meetup_Import\get_job( $this->site_id );
	}

	/**
	 * A new group site has no language of its own, so the preview suggests the
	 * main language of the group's country (#2365). San Jose's group is in
	 * Costa Rica and runs in Spanish, but its events all came in as English.
	 */
	public function test_preview_suggests_the_countrys_language() {
		$job = $this->preview_from_country( 'cr' );

		$this->assertSame( 'ready', $job['status'] );
		$this->assertSame(
			array(
				'code'   => 'es',
				'source' => 'country',
			),
			$job['plan']['language']
		);
	}

	/**
	 * The site's own language comes before the country's: its last published
	 * event's, else its `WPLANG`.
	 */
	public function test_preview_suggests_the_sites_language_first() {
		global $wpdb;

		// `update_option()` drops a locale whose language pack isn't installed.
		$wpdb->replace(
			$wpdb->get_blog_prefix( $this->site_id ) . 'options',
			array(
				'option_name'  => 'WPLANG',
				'option_value' => 'fr_FR',
				'autoload'     => 'on',
			)
		);
		$this->on_site( 'wp_cache_flush' );

		$this->assertSame(
			array(
				'code'   => 'fr',
				'source' => 'site',
			),
			$this->preview_from_country( 'cr' )['plan']['language']
		);

		Meetup_Import\cancel_job( $this->site_id );
		$this->on_site(
			function () {
				$previous = self::factory()->post->create(
					array(
						'post_type'   => Event::POST_TYPE,
						'post_status' => 'publish',
					)
				);

				\WordCamp\Groups\Frontend\Event_Language\set_event_language( $previous, 'de' );
			}
		);

		$this->assertSame(
			array(
				'code'   => 'de',
				'source' => 'events',
			),
			$this->preview_from_country( 'cr' )['plan']['language']
		);
	}

	/**
	 * Without a country, or one CLDR has no language for, it's English.
	 *
	 * @dataProvider data_unknown_countries
	 *
	 * @param string $country Meetup's country code.
	 */
	public function test_preview_falls_back_to_english( string $country ) {
		$this->assertSame(
			array(
				'code'   => 'en',
				'source' => 'default',
			),
			$this->preview_from_country( $country )['plan']['language']
		);
	}

	/**
	 * Inputs for test_preview_falls_back_to_english().
	 */
	public function data_unknown_countries(): array {
		return array(
			'none'       => array( '' ),
			'not a code' => array( 'c<r' ),
			'unknown'    => array( 'zz' ),
		);
	}

	/**
	 * The events an import creates get the language picked on the preview;
	 * without a valid pick, the preview's suggestion.
	 *
	 * @dataProvider data_picked_languages
	 *
	 * @param string $picked   What the preview posted.
	 * @param string $expected The new event's language.
	 */
	public function test_import_uses_the_language_picked_on_the_preview( string $picked, string $expected ) {
		$job = $this->preview_from_country( 'cr' );

		Meetup_Import\confirm_job( $this->site_id, $job['id'], $picked );
		$this->run_batches();

		$post = $this->find_event( '315889305' );

		$this->assertSame( 'done', Meetup_Import\get_job( $this->site_id )['status'] );
		$this->assertSame( $expected, $this->on_site( fn() => \WordCamp\Groups\Frontend\Event_Language\get_event_language( $post->ID ) ) );
	}

	/**
	 * Inputs for test_import_uses_the_language_picked_on_the_preview().
	 */
	public function data_picked_languages(): array {
		return array(
			'picked'     => array( 'pt', 'pt' ),
			'not picked' => array( '', 'es' ),
			'not a code' => array( 'xx-bogus', 'es' ),
			'markup'     => array( '<b>en</b>', 'es' ),
		);
	}

	/**
	 * A job previewed before the suggestion existed imports as it always did,
	 * with what the event form would prefill.
	 */
	public function test_import_without_a_suggestion_uses_the_forms_default() {
		$job = $this->preview_from_country( 'cr' );

		unset( $job['plan']['language'] );
		Meetup_Import\save_job( $job );

		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();

		$post = $this->find_event( '315889305' );

		$this->assertSame( 'en', $this->on_site( fn() => \WordCamp\Groups\Frontend\Event_Language\get_event_language( $post->ID ) ) );
	}

	/**
	 * The preview offers the suggestion in a select sent with the Import
	 * button, and says where it came from.
	 */
	public function test_preview_shows_the_suggested_language() {
		$job = $this->preview_from_country( 'cr' );

		ob_start();
		Meetup_Import\render_job( $job );
		$html = ob_get_clean();

		$start       = strpos( $html, '<form id="wporg-meetup-import-confirm"' );
		$import_form = substr( $html, $start, strpos( $html, '</form>', $start ) - $start );

		$this->assertNotFalse( $start );
		$this->assertStringContainsString( 'value="Import"', $import_form );
		$this->assertMatchesRegularExpression( '/<select [^>]*name="language" form="wporg-meetup-import-confirm"/', $html, 'The select is sent with the Import form.' );
		$this->assertMatchesRegularExpression( '/<option value="es"\s+selected=\'selected\'>/', $html );
		$this->assertSame( 1, preg_match_all( "/selected='selected'/", $html ) );
		$this->assertStringContainsString( 'Guessed from the group&#039;s country (Costa Rica)', $html );
	}

	/**
	 * The Import button sends the picked language along; a value that isn't a
	 * string falls back to the suggestion.
	 *
	 * @dataProvider data_posted_languages
	 *
	 * @param mixed  $posted   `$_POST['language']`.
	 * @param string $expected The job's language.
	 */
	public function test_handle_confirm_takes_the_language( $posted, string $expected ) {
		$job = $this->preview_from_country( 'cr' );

		$GLOBALS['super_admins'] = array( 'meetupimporter' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( self::factory()->user->create( array( 'user_login' => 'meetupimporter' ) ) );

		$_POST['site_id']     = (string) $this->site_id;
		$_POST['job_id']      = $job['id'];
		$_POST['language']    = $posted;
		$_REQUEST['_wpnonce'] = wp_create_nonce( Meetup_Import\CONFIRM_ACTION );

		try {
			$location = $this->catch_redirect( 'WordCamp\Groups\Meetup_Import\handle_confirm' );
		} finally {
			unset( $GLOBALS['super_admins'], $_POST['site_id'], $_POST['job_id'], $_POST['language'], $_REQUEST['_wpnonce'] );
		}

		$job = Meetup_Import\get_job( $this->site_id );

		$this->assertStringContainsString( 'notice=confirmed', $location );
		$this->assertSame( 'importing', $job['status'] );
		$this->assertSame( $expected, $job['language'] );
	}

	/**
	 * Inputs for test_handle_confirm_takes_the_language().
	 */
	public function data_posted_languages(): array {
		return array(
			'picked'   => array( 'pt', 'pt' ),
			'an array' => array( array( 'pt' ), 'es' ),
		);
	}

	/**
	 * Running the same import twice creates nothing new.
	 */
	public function test_rerun_is_idempotent() {
		add_filter( 'wcorg_meetup_import_publish_upcoming', '__return_false' );

		$events = array(
			Meetup_Import\normalize_event( $this->raw_event() ),
			Meetup_Import\normalize_event( $this->raw_event( array(
				'id' => '315889306', 'dateTime' => '2026-12-09T18:00:00-05:00', 'endTime' => '2026-12-09T20:00:00-05:00',
			) ) ),
		);

		Meetup_Import\import_events( $this->site_id, $events );
		$results = Meetup_Import\import_events( $this->site_id, $events );

		$this->assertSame( array( 'updated', 'updated' ), wp_list_pluck( $results, 'status' ) );
		$this->assertSame( 2, $this->count_posts( Event::POST_TYPE ) );
		// Both events share one Meetup venue.
		$this->assertSame( 1, $this->count_posts( Venue::POST_TYPE ) );
	}

	/**
	 * A draft picks up a date change made on Meetup.
	 */
	public function test_rerun_refreshes_draft() {
		add_filter( 'wcorg_meetup_import_publish_upcoming', '__return_false' );

		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_event() ) ) );

		$moved = $this->raw_event(
			array(
				'title'    => 'Moved meetup',
				'dateTime' => '2026-11-18T18:00:00-05:00',
				'endTime'  => '2026-11-18T20:00:00-05:00',
			)
		);
		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $moved ) ) );

		$post = $this->find_event( '315889305' );
		$this->assertSame( 'Moved meetup', $post->post_title );
		$this->assertSame(
			'2026-11-18 18:00:00',
			$this->on_site(
				static function () use ( $post ) {
					return get_post_meta( $post->ID, 'gatherpress_datetime_start', true );
				}
			)
		);
	}

	/**
	 * A draft keeps its language when a rerun refreshes it, whatever language
	 * the rerun picked, as the preview says (#2365).
	 */
	public function test_rerun_keeps_a_drafts_language() {
		add_filter( 'wcorg_meetup_import_publish_upcoming', '__return_false' );

		$events = array( Meetup_Import\normalize_event( $this->raw_event() ) );

		Meetup_Import\import_events( $this->site_id, $events, false, false, 'es' );
		$results = Meetup_Import\import_events( $this->site_id, $events, false, false, 'pt' );

		$post = $this->find_event( '315889305' );

		$this->assertSame( array( 'updated' ), wp_list_pluck( $results, 'status' ) );
		$this->assertSame( 'es', $this->on_site( fn() => \WordCamp\Groups\Frontend\Event_Language\get_event_language( $post->ID ) ) );
	}

	/**
	 * Once published or trashed, the organizer owns the event: reruns leave it alone.
	 *
	 * @dataProvider data_owned_statuses
	 *
	 * @param string $status Post status the organizer moved it to.
	 */
	public function test_rerun_skips_owned_events( string $status ) {
		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_event() ) ) );

		$post = $this->find_event( '315889305' );
		$this->on_site(
			static function () use ( $post, $status ) {
				wp_update_post(
					array(
						'ID'          => $post->ID,
						'post_status' => $status,
						'post_title'  => 'Organizer title',
					)
				);
			}
		);
		$this->sent_mail = array();

		$results = Meetup_Import\import_events(
			$this->site_id,
			array( Meetup_Import\normalize_event( $this->raw_event( array( 'title' => 'Meetup title' ) ) ) )
		);

		$this->assertSame( 'skipped', $results[0]['status'] );
		$this->assertSame( 'Organizer title', $this->find_event( '315889305' )->post_title );
		$this->assertSame( 1, $this->count_posts( Event::POST_TYPE ) );
		$this->assertSame( array(), $this->sent_mail );
	}

	/**
	 * Statuses for `test_rerun_skips_owned_events()`.
	 */
	public function data_owned_statuses(): array {
		return array(
			'published' => array( 'publish' ),
			'trashed'   => array( 'trash' ),
		);
	}

	/**
	 * Online events get the online term and no link.
	 */
	public function test_import_online_event() {
		$raw = $this->raw_event(
			array(
				'eventType' => 'ONLINE',
				'venues'    => array(),
			)
		);
		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $raw ) ) );

		$post = $this->find_event( '315889305' );

		$this->on_site(
			function () use ( $post ) {
				$taxonomy = \GatherPress\Core\Venue\Setup::get_instance()->taxonomy_for_event_post_type( Event::POST_TYPE );

				$this->assertTrue( has_term( 'online-event', $taxonomy, $post->ID ) );
				$this->assertEmpty( get_post_meta( $post->ID, 'gatherpress_online_event_link', true ) );
			}
		);
		$this->assertSame( 0, $this->count_posts( Venue::POST_TYPE ) );
	}

	/**
	 * The preview reports what would happen and writes nothing.
	 */
	public function test_plan_writes_nothing() {
		add_filter( 'wcorg_meetup_import_publish_upcoming', '__return_false' );

		$events = array( Meetup_Import\normalize_event( $this->raw_event() ) );

		$plan = Meetup_Import\plan_events( $this->site_id, $events );
		$this->assertSame( 'create', $plan[0]['status'] );
		$this->assertSame( 0, $this->count_posts( Event::POST_TYPE ) );

		Meetup_Import\import_events( $this->site_id, $events );
		$this->assertSame( 'update', Meetup_Import\plan_events( $this->site_id, $events )[0]['status'] );
	}

	/**
	 * Only live group sites can be imported into.
	 */
	public function test_rejects_invalid_target_sites() {
		$events = array( Meetup_Import\normalize_event( $this->raw_event() ) );

		$this->assertWPError( Meetup_Import\import_events( GROUPS_ROOT_BLOG_ID, $events ) );
		$this->assertWPError( Meetup_Import\import_events( 999999, $events ) );

		update_blog_status( $this->site_id, 'archived', 1 );
		$this->assertWPError( Meetup_Import\import_events( $this->site_id, $events ) );
		$this->assertSame( 0, $this->count_posts( Event::POST_TYPE ) );
	}

	/**
	 * The render is guarded too, not just the menu registration.
	 */
	public function test_render_requires_manage_sites() {
		wp_set_current_user( self::factory()->user->create() );

		$this->expectException( WPDieException::class );
		Meetup_Import\render_admin_page();
	}

	/**
	 * A past Meetup event, with Meetup's RSVP counts.
	 *
	 * @param array $overrides Fields to replace.
	 */
	protected function raw_past_event( array $overrides = array() ): array {
		return $this->raw_event(
			array_merge(
				array(
					'id'       => '300000001',
					'status'   => 'PAST',
					'dateTime' => '2025-03-12T18:00:00-04:00',
					'endTime'  => '2025-03-12T20:00:00-04:00',
					'rsvps'    => array(
						'yesCount'      => 14,
						'attendedCount' => 11,
					),
				),
				$overrides
			)
		);
	}

	/**
	 * Past events carry their status and Meetup's counts through normalization.
	 */
	public function test_normalize_past_event() {
		$event = Meetup_Import\normalize_event( $this->raw_past_event() );

		$this->assertTrue( $event['is_past'] );
		$this->assertSame( 14, $event['rsvp_yes'] );
		$this->assertSame( 11, $event['attended'] );
		$this->assertFalse( Meetup_Import\normalize_event( $this->raw_event() )['is_past'] );
	}

	/**
	 * Past events only come through when asked for.
	 */
	public function test_fetch_drops_past_events_unless_asked() {
		add_filter(
			'wcorg_meetup_import_pre_fetch',
			function () {
				return array( $this->raw_event(), $this->raw_past_event() );
			}
		);

		$this->assertSame( array( '315889305' ), wp_list_pluck( Meetup_Import\fetch_group_events( 'wma-wordpress-meetup' ), 'id' ) );
		$this->assertCount( 2, Meetup_Import\fetch_group_events( 'wma-wordpress-meetup', true ) );
	}

	/**
	 * Re-attach the new-event notification hook, which `Groups_TestCase`
	 * detaches for every test, and start from an empty queue.
	 */
	protected function watch_publish_notifications(): void {
		\WordCamp\Groups\Frontend\Notifications\pending_notification_queue( null, true );

		add_action( 'transition_post_status', 'WordCamp\Groups\Frontend\Notifications\schedule_new_event_notification', 10, 3 );
	}

	/**
	 * Detach the hook again and drain the queue, so nothing renders at shutdown.
	 *
	 * @return int[] Event IDs that were queued for a notification.
	 */
	protected function stop_watching_publish_notifications(): array {
		remove_action( 'transition_post_status', 'WordCamp\Groups\Frontend\Notifications\schedule_new_event_notification', 10 );

		return \WordCamp\Groups\Frontend\Notifications\pending_notification_queue( null, true );
	}

	/**
	 * A past event is published as history, with its counts, and emails nobody.
	 */
	public function test_import_publishes_past_event_silently() {
		$this->watch_publish_notifications();

		try {
			$results = Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_past_event() ) ) );
		} finally {
			$queued = $this->stop_watching_publish_notifications();
		}

		$this->assertSame( 'created', $results[0]['status'] );

		$post = $this->find_event( '300000001' );
		$this->assertSame( 'publish', $post->post_status );

		$this->on_site(
			function () use ( $post ) {
				$this->assertSame( '14', get_post_meta( $post->ID, Meetup_Import\RSVP_YES_META, true ) );
				$this->assertSame( '11', get_post_meta( $post->ID, Meetup_Import\ATTENDED_META, true ) );
				$this->assertSame( '2025-03-12 18:00:00', get_post_meta( $post->ID, 'gatherpress_datetime_start', true ) );
			}
		);

		$this->assertSame( array(), $queued );
		$this->assertSame( array(), $this->sent_mail );
	}

	/**
	 * Organizers publishing an imported upcoming draft still notifies members as usual.
	 */
	public function test_publishing_imported_draft_still_notifies() {
		add_filter( 'wcorg_meetup_import_publish_upcoming', '__return_false' );

		$this->watch_publish_notifications();

		try {
			Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_event() ) ) );
			$post = $this->find_event( '315889305' );

			// Importing the draft queues nothing...
			$this->assertSame( array(), \WordCamp\Groups\Frontend\Notifications\pending_notification_queue() );

			$this->on_site(
				static function () use ( $post ) {
					wp_update_post(
						array(
							'ID'          => $post->ID,
							'post_status' => 'publish',
						)
					);
				}
			);
		} finally {
			$queued = $this->stop_watching_publish_notifications();
		}

		// ...but the organizer publishing it notifies members as usual.
		$this->assertSame( array( $post->ID ), $queued );
	}

	/**
	 * A past event that's already on the site is never touched again.
	 */
	public function test_rerun_skips_imported_past_event() {
		$events = array( Meetup_Import\normalize_event( $this->raw_past_event() ) );

		Meetup_Import\import_events( $this->site_id, $events );
		$results = Meetup_Import\import_events( $this->site_id, $events );

		$this->assertSame( 'skipped', $results[0]['status'] );
		$this->assertSame( 1, $this->count_posts( Event::POST_TYPE ) );
	}

	/**
	 * A published past event imported without its photo gets it on a rerun,
	 * and nothing else about it changes.
	 */
	public function test_rerun_adds_missing_photo_to_published_event() {
		$events = array( Meetup_Import\normalize_event( $this->raw_past_event( array( 'featuredEventPhoto' => $this->raw_photo() ) ) ) );

		add_filter(
			'wcorg_meetup_import_pre_sideload_photo',
			static function () {
				return new \WP_Error( 'upload_error', 'Unable to create directory' );
			}
		);
		Meetup_Import\import_events( $this->site_id, $events );
		remove_all_filters( 'wcorg_meetup_import_pre_sideload_photo' );

		$post = $this->find_event( '300000001' );
		$this->assertSame( 'publish', $post->post_status );

		$plan = Meetup_Import\plan_events( $this->site_id, $events );
		$this->assertSame( 'photo', $plan[0]['status'] );

		$downloads = 0;
		$this->fake_photo_downloads( $downloads );
		$results = Meetup_Import\import_events( $this->site_id, $events );

		$after = $this->find_event( '300000001' );

		$this->assertSame( 'photo_added', $results[0]['status'] );
		$this->assertSame( 1, $downloads );
		$this->assertSame( $post->post_modified_gmt, $after->post_modified_gmt );
		$this->assertNotSame(
			0,
			$this->on_site(
				static function () use ( $after ) {
					return (int) get_post_thumbnail_id( $after->ID );
				}
			)
		);

		// Once it has one, the event is left alone again.
		$this->assertSame( 'skip', Meetup_Import\plan_events( $this->site_id, $events )[0]['status'] );
		$this->assertSame( 'skipped', Meetup_Import\import_events( $this->site_id, $events )[0]['status'] );
		$this->assertSame( 1, $downloads );
	}

	/**
	 * A published event an organizer has edited keeps the photo slot they left.
	 */
	public function test_rerun_leaves_edited_published_event_without_photo() {
		$events = array( Meetup_Import\normalize_event( $this->raw_past_event( array( 'featuredEventPhoto' => $this->raw_photo() ) ) ) );

		add_filter(
			'wcorg_meetup_import_pre_sideload_photo',
			static function () {
				return new \WP_Error( 'upload_error', 'Unable to create directory' );
			}
		);
		Meetup_Import\import_events( $this->site_id, $events );
		remove_all_filters( 'wcorg_meetup_import_pre_sideload_photo' );

		$post = $this->find_event( '300000001' );
		$this->on_site(
			static function () use ( $post ) {
				// Back-dated, so the edit lands on a different modified time.
				global $wpdb;
				$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2001-01-01 00:00:00' ), array( 'ID' => $post->ID ) );
				clean_post_cache( $post->ID );
			}
		);

		$downloads = 0;
		$this->fake_photo_downloads( $downloads );
		$results = Meetup_Import\import_events( $this->site_id, $events );

		$this->assertSame( 'skipped', $results[0]['status'] );
		$this->assertSame( 0, $downloads );
	}

	/**
	 * Once published, an imported event takes RSVPs through the same route as any other.
	 */
	public function test_published_imported_event_accepts_rsvp() {
		$start = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '+30 days' ) );
		$end   = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '+30 days 2 hours' ) );

		Meetup_Import\import_events(
			$this->site_id,
			array(
				Meetup_Import\normalize_event(
					$this->raw_event(
						array(
							'dateTime' => $start,
							'endTime'  => $end,
						)
					)
				),
			)
		);

		$post    = $this->find_event( '315889305' );
		$user_id = self::factory()->user->create();
		add_user_to_blog( $this->site_id, $user_id, 'subscriber' );

		$response = $this->on_site(
			static function () use ( $post, $user_id ) {
				wp_update_post(
					array(
						'ID'          => $post->ID,
						'post_status' => 'publish',
					)
				);

				wp_set_current_user( $user_id );

				$request = new \WP_REST_Request( 'POST', "/wporg-groups/v1/event/{$post->ID}/rsvp" );
				$request->set_param( 'status', 'attending' );

				return rest_get_server()->dispatch( $request );
			}
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$this->on_site(
			function () use ( $post, $user_id ) {
				$rsvp = ( new \GatherPress\Core\Rsvp\Rsvp( $post->ID ) )->get( $user_id );
				$this->assertSame( 'attending', $rsvp['status'] );
			}
		);
	}

	/**
	 * Count every user in the install, across all sites.
	 */
	protected function count_all_users(): int {
		return count(
			get_users(
				array(
					'blog_id' => 0,
					'fields'  => 'ids',
				)
			)
		);
	}

	/**
	 * Meetup members in each of the ways member matching can go.
	 *
	 * @return array{0: array, 1: int[]} Raw members, and the IDs of the users that exist.
	 */
	protected function setup_members(): array {
		$users = array(
			'match'   => self::factory()->user->create( array( 'user_email' => 'match@example.org' ) ),
			'already' => self::factory()->user->create( array( 'user_email' => 'already@example.org' ) ),
		);

		add_user_to_blog( $this->site_id, $users['already'], 'subscriber' );

		$raw = array(
			array(
				'id'    => 'm1',
				'email' => 'Match@Example.org',
			),
			array(
				'id'    => 'm2',
				'email' => 'already@example.org',
			),
			array(
				'id'    => 'm3',
				'email' => 'nobody@example.org',
			),
			array(
				'id'    => 'm4',
				'email' => '',
			),
			array( 'id' => 'm5' ),
		);

		return array( $raw, $users );
	}

	/**
	 * Matches join as Members with event emails off; nobody else gets an account.
	 */
	public function test_import_members() {
		list( $raw, $users ) = $this->setup_members();
		$user_count          = $this->count_all_users();

		$counts = Meetup_Import\import_members( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_member', $raw ) );

		$this->assertSame( 1, $counts['join'] );
		$this->assertSame( 1, $counts['already_member'] );
		$this->assertSame( 1, $counts['unmatched'] );
		$this->assertSame( 2, $counts['no_email'] );

		$this->assertTrue( is_user_member_of_blog( $users['match'], $this->site_id ) );
		$this->assertSame( array( 'subscriber' ), ( new \WP_User( $users['match'], '', $this->site_id ) )->roles );
		$this->assertSame( '0', get_user_meta( $users['match'], \WordCamp\Groups\Frontend\Notifications\get_scoped_opt_in_meta_key( $this->site_id ), true ) );

		// Organizers can tell imported members from ones who joined later.
		$this->assertSame(
			\WordCamp\Groups\Frontend\Member_Joined\SOURCE_IMPORT,
			$this->on_site(
				static function () use ( $users ) {
					return \WordCamp\Groups\Frontend\Member_Joined\get_join( $users['match'] )['source'] ?? '';
				}
			)
		);

		// The member who was already there keeps whatever they had chosen.
		$this->assertSame( '', get_user_meta( $users['already'], \WordCamp\Groups\Frontend\Notifications\get_scoped_opt_in_meta_key( $this->site_id ), true ) );

		$this->assertSame( $user_count, $this->count_all_users() );
		$this->assertSame( array(), $this->sent_mail );
	}

	/**
	 * Someone who leaves after being imported isn't added back by a rerun.
	 */
	public function test_member_who_left_is_not_re_added() {
		list( $raw, $users ) = $this->setup_members();
		$members             = array_map( 'WordCamp\Groups\Meetup_Import\normalize_member', $raw );

		Meetup_Import\import_members( $this->site_id, $members );
		remove_user_from_blog( $users['match'], $this->site_id );

		$counts = Meetup_Import\import_members( $this->site_id, $members );

		$this->assertSame( 0, $counts['join'] );
		$this->assertSame( 2, $counts['previously_imported'] );
		$this->assertFalse( is_user_member_of_blog( $users['match'], $this->site_id ) );
	}

	/**
	 * The member preview counts without adding anyone.
	 */
	public function test_plan_members_writes_nothing() {
		list( $raw, $users ) = $this->setup_members();

		$counts = Meetup_Import\plan_members( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_member', $raw ) );

		$this->assertSame( 1, $counts['join'] );
		$this->assertFalse( is_user_member_of_blog( $users['match'], $this->site_id ) );
		$this->assertSame( array(), (array) get_blog_option( $this->site_id, Meetup_Import\MEMBERS_OPTION, array() ) );
	}

	/**
	 * Only one request can hold the import lock at a time.
	 */
	public function test_lock_is_exclusive() {
		$this->assertTrue( Meetup_Import\acquire_lock() );
		$this->assertFalse( Meetup_Import\acquire_lock() );

		Meetup_Import\release_lock();
		$this->assertTrue( Meetup_Import\acquire_lock() );
	}

	/**
	 * The lock is one row for the whole network, whichever site the request is on.
	 */
	public function test_lock_is_network_wide() {
		$this->assertTrue( Meetup_Import\acquire_lock() );
		$this->assertFalse( $this->on_site( 'WordCamp\Groups\Meetup_Import\acquire_lock' ) );
	}

	/**
	 * A lock left behind by an import that died is taken over once it expires.
	 */
	public function test_stale_lock_is_taken_over() {
		global $wpdb;

		$this->assertTrue( Meetup_Import\acquire_lock() );

		$wpdb->update(
			Meetup_Import\lock_table(),
			array( 'option_value' => (string) ( time() - 1 ) ),
			array( 'option_name' => Meetup_Import\LOCK_OPTION )
		);

		$this->assertTrue( Meetup_Import\acquire_lock() );
		$this->assertFalse( Meetup_Import\acquire_lock() );
	}

	/**
	 * A featured photo as the Meetup API returns it.
	 *
	 * @param string $id  Meetup photo ID.
	 * @param string $url High-resolution URL.
	 */
	protected function raw_photo( string $id = '536071599', string $url = 'https://secure.meetupstatic.com/photos/event/7/b/6/f/highres_536071599.jpeg' ): array {
		return array(
			'id'         => $id,
			'highResUrl' => $url,
		);
	}

	/**
	 * Stand in for downloading photos, counting each download.
	 *
	 * @param int $downloads Incremented on every download.
	 */
	protected function fake_photo_downloads( int &$downloads ): void {
		add_filter(
			'wcorg_meetup_import_pre_sideload_photo',
			static function ( $attachment_id, $url, $post_id ) use ( &$downloads ) {
				++$downloads;

				return self::factory()->attachment->create_object(
					basename( $url ),
					$post_id,
					array(
						'post_mime_type' => 'image/jpeg',
						'post_type'      => 'attachment',
					)
				);
			},
			10,
			3
		);
	}

	/**
	 * Only photos on Meetup's own image host, over HTTPS, are kept.
	 *
	 * @dataProvider data_normalize_photo
	 *
	 * @param mixed $photo    `featuredEventPhoto` from the API.
	 * @param bool  $is_kept  Whether it should survive normalization.
	 */
	public function test_normalize_photo( $photo, bool $is_kept ) {
		$normalized = Meetup_Import\normalize_photo( $photo );

		if ( $is_kept ) {
			$this->assertSame( $photo['highResUrl'], $normalized['url'] );
			$this->assertSame( $photo['id'], $normalized['meetup_id'] );
		} else {
			$this->assertNull( $normalized );
		}
	}

	/**
	 * Inputs for `test_normalize_photo()`.
	 */
	public function data_normalize_photo(): array {
		return array(
			'meetup photo' => array(
				array(
					'id'         => '1',
					'highResUrl' => 'https://secure.meetupstatic.com/photos/event/highres_1.jpeg',
				),
				true,
			),
			'plain http' => array(
				array(
					'id'         => '1',
					'highResUrl' => 'http://secure.meetupstatic.com/photos/event/highres_1.jpeg',
				),
				false,
			),
			'other host' => array(
				array(
					'id'         => '1',
					'highResUrl' => 'https://example.org/highres_1.jpeg',
				),
				false,
			),
			'lookalike host' => array(
				array(
					'id'         => '1',
					'highResUrl' => 'https://meetupstatic.com.example.org/highres_1.jpeg',
				),
				false,
			),
			'missing url' => array(
				array( 'id' => '1' ),
				false,
			),
			'no photo' => array(
				null,
				false,
			),
		);
	}

	/**
	 * An event's Meetup photo becomes its featured image.
	 */
	public function test_import_sets_featured_image() {
		$downloads = 0;
		$this->fake_photo_downloads( $downloads );

		Meetup_Import\import_events(
			$this->site_id,
			array( Meetup_Import\normalize_event( $this->raw_event( array( 'featuredEventPhoto' => $this->raw_photo() ) ) ) )
		);

		$post = $this->find_event( '315889305' );

		$this->assertSame( 1, $downloads );
		$this->on_site(
			function () use ( $post ) {
				$thumbnail_id = get_post_thumbnail_id( $post->ID );

				$this->assertGreaterThan( 0, $thumbnail_id );
				$this->assertSame( '536071599', get_post_meta( $thumbnail_id, Meetup_Import\PHOTO_ID_META, true ) );
			}
		);
	}

	/**
	 * A cover photo shared by several events is downloaded once.
	 */
	public function test_shared_photo_is_downloaded_once() {
		$downloads = 0;
		$this->fake_photo_downloads( $downloads );

		Meetup_Import\import_events(
			$this->site_id,
			array(
				Meetup_Import\normalize_event( $this->raw_event( array( 'featuredEventPhoto' => $this->raw_photo() ) ) ),
				Meetup_Import\normalize_event(
					$this->raw_event(
						array(
							'id'                 => '315889306',
							'featuredEventPhoto' => $this->raw_photo(),
						)
					)
				),
			)
		);

		$first  = $this->find_event( '315889305' );
		$second = $this->find_event( '315889306' );

		$this->assertSame( 1, $downloads );
		$this->assertSame(
			$this->on_site(
				static function () use ( $first ) {
					return get_post_thumbnail_id( $first->ID );
				}
			),
			$this->on_site(
				static function () use ( $second ) {
					return get_post_thumbnail_id( $second->ID );
				}
			)
		);
	}

	/**
	 * Refreshing a draft keeps the image the organizer picked.
	 */
	public function test_refresh_keeps_organizer_image() {
		$downloads = 0;
		$this->fake_photo_downloads( $downloads );

		$events = array( Meetup_Import\normalize_event( $this->raw_event( array( 'featuredEventPhoto' => $this->raw_photo() ) ) ) );
		Meetup_Import\import_events( $this->site_id, $events );

		$post      = $this->find_event( '315889305' );
		$organizer = $this->on_site(
			static function () use ( $post ) {
				$attachment_id = self::factory()->attachment->create_object(
					'organizer.jpg',
					$post->ID,
					array(
						'post_mime_type' => 'image/jpeg',
						'post_type'      => 'attachment',
					)
				);
				set_post_thumbnail( $post->ID, $attachment_id );

				return $attachment_id;
			}
		);

		Meetup_Import\import_events( $this->site_id, $events );

		$this->assertSame(
			$organizer,
			$this->on_site(
				static function () use ( $post ) {
					return get_post_thumbnail_id( $post->ID );
				}
			)
		);
	}

	/**
	 * A photo that fails to download leaves the event imported, without an image.
	 */
	public function test_failed_photo_download_still_imports_event() {
		add_filter(
			'wcorg_meetup_import_pre_sideload_photo',
			static function () {
				return new \WP_Error( 'http_request_failed', 'Nope' );
			}
		);

		$results = Meetup_Import\import_events(
			$this->site_id,
			array( Meetup_Import\normalize_event( $this->raw_event( array( 'featuredEventPhoto' => $this->raw_photo() ) ) ) )
		);

		$post = $this->find_event( '315889305' );

		$this->assertSame( 'created', $results[0]['status'] );
		$this->assertStringContainsString( 'Nope', $results[0]['message'] );
		$this->assertStringContainsString( 'Nope', Meetup_Import\describe_status( $results[0]['status'], false, $results[0]['message'] ) );
		$this->assertSame(
			0,
			$this->on_site(
				static function () use ( $post ) {
					return (int) get_post_thumbnail_id( $post->ID );
				}
			)
		);
	}

	/**
	 * The Meetup ID is on an event and a venue from the moment they exist.
	 *
	 * Checked from `save_post`, the first point other code can see a new post:
	 * if the ID only arrived after, a run that died in between would leave
	 * something a rerun can't find, and it would be created twice.
	 */
	public function test_meetup_ids_are_saved_with_the_post() {
		$seen = array();

		$check = static function ( $post_id, $post ) use ( &$seen ) {
			$key                        = Venue::POST_TYPE === $post->post_type ? Meetup_Import\VENUE_ID_META : Meetup_Import\EVENT_ID_META;
			$seen[ $post->post_type ][] = get_post_meta( $post_id, $key, true );
		};

		add_action( 'save_post_' . Event::POST_TYPE, $check, 10, 2 );
		add_action( 'save_post_' . Venue::POST_TYPE, $check, 10, 2 );

		try {
			Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_event() ) ) );
		} finally {
			remove_action( 'save_post_' . Event::POST_TYPE, $check, 10 );
			remove_action( 'save_post_' . Venue::POST_TYPE, $check, 10 );
		}

		$this->assertSame( '315889305', $seen[ Event::POST_TYPE ][0] );
		$this->assertSame( '27654321', $seen[ Venue::POST_TYPE ][0] );
	}

	/**
	 * A past event an interrupted run left as a marked draft is finished by the next run.
	 */
	public function test_rerun_finishes_interrupted_past_event() {
		// What a run that died after creating the event, but before publishing it, leaves behind.
		$post_id = $this->on_site(
			static function () {
				return wp_insert_post(
					array(
						'post_type'   => Event::POST_TYPE,
						'post_status' => 'draft',
						'post_title'  => 'March meetup',
						'meta_input'  => array(
							Meetup_Import\EVENT_ID_META        => '300000001',
							Meetup_Import\PENDING_PUBLISH_META => 1,
							\WordCamp\Groups\Frontend\Notifications\PUBLISH_NOTIFICATION_SCHEDULED_META => 1,
						),
					)
				);
			}
		);

		$events = array( Meetup_Import\normalize_event( $this->raw_past_event() ) );

		$this->assertSame( 'create', Meetup_Import\plan_events( $this->site_id, $events )[0]['status'] );

		$this->watch_publish_notifications();

		try {
			Meetup_Import\import_events( $this->site_id, $events );
		} finally {
			$queued = $this->stop_watching_publish_notifications();
		}

		$this->assertSame( 1, $this->count_posts( Event::POST_TYPE ) );
		$this->assertSame( array(), $queued );

		$this->on_site(
			function () use ( $post_id ) {
				$this->assertSame( 'publish', get_post_status( $post_id ) );
				$this->assertSame( '', get_post_meta( $post_id, Meetup_Import\PENDING_PUBLISH_META, true ) );
				$this->assertSame( '2025-03-12 18:00:00', get_post_meta( $post_id, 'gatherpress_datetime_start', true ) );
			}
		);
	}

	/**
	 * An imported upcoming draft that has since happened stays a draft.
	 */
	public function test_draft_that_became_past_stays_draft() {
		add_filter( 'wcorg_meetup_import_publish_upcoming', '__return_false' );

		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_event() ) ) );

		$happened = $this->raw_event(
			array(
				'status'   => 'PAST',
				'dateTime' => '2025-11-11T18:00:00-05:00',
				'endTime'  => '2025-11-11T20:00:00-05:00',
			)
		);
		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $happened ) ) );

		$this->assertSame( 'draft', $this->find_event( '315889305' )->post_status );
	}

	/**
	 * A matched member is opted out before they become a member.
	 *
	 * If the run died between the two, the next run would see an existing
	 * member and leave them alone -- so the opt-out must already be there.
	 */
	public function test_member_is_opted_out_before_joining() {
		list( $raw, $users ) = $this->setup_members();
		$opt_in_at_join      = null;
		$key                 = \WordCamp\Groups\Frontend\Notifications\get_scoped_opt_in_meta_key( $this->site_id );

		$check = static function ( $user_id ) use ( $users, $key, &$opt_in_at_join ) {
			if ( $users['match'] === (int) $user_id ) {
				$opt_in_at_join = get_user_meta( $user_id, $key, true );
			}
		};

		add_action( 'add_user_to_blog', $check );

		try {
			Meetup_Import\import_members( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_member', $raw ) );
		} finally {
			remove_action( 'add_user_to_blog', $check );
		}

		$this->assertSame( '0', $opt_in_at_join );
	}

	/**
	 * Releasing leaves alone a lock that another import has since taken over.
	 */
	public function test_release_keeps_someone_elses_lock() {
		global $wpdb;

		$this->assertTrue( Meetup_Import\acquire_lock() );

		// Another import took the lock over after ours expired.
		$wpdb->update(
			Meetup_Import\lock_table(),
			array( 'option_value' => ( time() + 600 ) . ':someone-else' ),
			array( 'option_name' => Meetup_Import\LOCK_OPTION )
		);

		Meetup_Import\release_lock();

		$this->assertFalse( Meetup_Import\acquire_lock() );

		$wpdb->delete( Meetup_Import\lock_table(), array( 'option_name' => Meetup_Import\LOCK_OPTION ) );
	}

	/**
	 * Releasing twice -- once after the import, once at shutdown -- is harmless.
	 */
	public function test_release_is_safe_to_repeat() {
		$this->assertTrue( Meetup_Import\acquire_lock() );

		Meetup_Import\release_lock();
		Meetup_Import\release_lock();

		$this->assertTrue( Meetup_Import\acquire_lock() );
	}

	/**
	 * The About draft seeded by Add Group Site, untouched since.
	 */
	protected function seed_about_page(): int {
		return $this->on_site(
			static function () {
				return wp_insert_post(
					array(
						'post_type'    => 'page',
						'post_name'    => 'about',
						'post_title'   => 'About',
						'post_status'  => 'draft',
						'post_content' => '<!-- wp:paragraph --><p>Example text.</p><!-- /wp:paragraph -->',
					)
				);
			}
		);
	}

	/**
	 * Group details fill every gap on a fresh site.
	 */
	public function test_import_group_fills_gaps() {
		$downloads = 0;
		$this->fake_photo_downloads( $downloads );
		$about_id = $this->seed_about_page();

		$results = Meetup_Import\import_group( $this->site_id, Meetup_Import\normalize_group( $this->raw_group() ) );

		$this->assertSame(
			array(
				'location' => 'set',
				'about'    => 'set',
				'icon'     => 'set',
			),
			$results
		);

		$this->on_site(
			function () use ( $about_id ) {
				$this->assertSame(
					array(
						'type'        => 'physical',
						'city'        => 'Greenfield',
						'countryCode' => 'US',
					),
					\WordCamp\Groups\Frontend\Group_Location\get_location()
				);

				$about = get_post( $about_id );
				$this->assertSame( 'draft', $about->post_status );
				$this->assertStringContainsString( "<!-- wp:paragraph -->\n<p>Join us!</p>\n<!-- /wp:paragraph -->", $about->post_content );
				$this->assertStringNotContainsString( 'Example text', $about->post_content );

				$this->assertGreaterThan( 0, (int) get_option( 'site_icon' ) );
				$this->assertSame( 'wma-wordpress-meetup', get_option( Meetup_Import\GROUP_URLNAME_OPTION ) );
				$this->assertSame( '2017-06-01', get_option( Meetup_Import\FOUNDED_OPTION ) );
			}
		);
		$this->assertSame( 1, $downloads );
	}

	/**
	 * Anything the organizer has already set stays theirs.
	 */
	public function test_import_group_keeps_what_is_set() {
		$downloads = 0;
		$this->fake_photo_downloads( $downloads );
		$about_id = $this->seed_about_page();

		$this->on_site(
			static function () use ( $about_id ) {
				\WordCamp\Groups\Frontend\Group_Location\save_location( array( 'type' => 'online' ) );
				update_option( 'site_icon', 12345 );

				// The organizer edited the About page. Saving an unpublished
				// draft resets its post_date too, so only the revision tells.
				wp_update_post(
					array(
						'ID'           => $about_id,
						'post_content' => 'Our own story.',
					)
				);
			}
		);

		$results = Meetup_Import\import_group( $this->site_id, Meetup_Import\normalize_group( $this->raw_group() ) );

		$this->assertSame(
			array(
				'location' => 'kept',
				'about'    => 'kept',
				'icon'     => 'kept',
			),
			$results
		);

		$this->on_site(
			function () use ( $about_id ) {
				$this->assertSame( array( 'type' => 'online' ), \WordCamp\Groups\Frontend\Group_Location\get_location() );
				$this->assertSame( 'Our own story.', get_post( $about_id )->post_content );
				$this->assertSame( 12345, (int) get_option( 'site_icon' ) );
			}
		);
		$this->assertSame( 0, $downloads );
	}

	/**
	 * An icon the organizers removed on the settings screen stays removed (#2593).
	 */
	public function test_import_group_keeps_a_removed_icon_removed() {
		$downloads = 0;
		$this->fake_photo_downloads( $downloads );

		$this->on_site(
			static function () {
				update_option( \WordCamp\Groups\Frontend\REST\SITE_ICON_CHOSEN_OPTION, true );
			}
		);

		$results = Meetup_Import\import_group( $this->site_id, Meetup_Import\normalize_group( $this->raw_group() ) );

		$this->assertSame( 'kept', $results['icon'] );
		$this->on_site(
			function () {
				$this->assertSame( 0, (int) get_option( 'site_icon' ) );
			}
		);
		$this->assertSame( 0, $downloads );
	}

	/**
	 * The group preview writes nothing.
	 */
	public function test_plan_group_writes_nothing() {
		$downloads = 0;
		$this->fake_photo_downloads( $downloads );
		$about_id = $this->seed_about_page();

		$results = Meetup_Import\plan_group( $this->site_id, Meetup_Import\normalize_group( $this->raw_group() ) );

		$this->assertSame( 'set', $results['location'] );
		$this->on_site(
			function () use ( $about_id ) {
				$this->assertNull( \WordCamp\Groups\Frontend\Group_Location\get_location() );
				$this->assertStringContainsString( 'Example text', get_post( $about_id )->post_content );
				$this->assertSame( 0, (int) get_option( 'site_icon' ) );
			}
		);
		$this->assertSame( 0, $downloads );
	}

	/**
	 * A group Meetup knows no city for leaves the location unset.
	 */
	public function test_import_group_without_location() {
		$results = Meetup_Import\import_group(
			$this->site_id,
			Meetup_Import\normalize_group(
				$this->raw_group(
					array(
						'city'          => '',
						'description'   => '',
						'keyGroupPhoto' => null,
					)
				)
			)
		);

		$this->assertSame( 'missing', $results['location'] );
		$this->assertSame( 'missing', $results['about'] );
		$this->assertSame( 'missing', $results['icon'] );
	}

	/**
	 * A group photo that can't be saved leaves the icon unset, and says why.
	 */
	public function test_import_group_reports_why_icon_failed() {
		add_filter(
			'wcorg_meetup_import_pre_sideload_photo',
			static function () {
				return new \WP_Error( 'upload_error', 'Unable to create directory' );
			}
		);

		$results = Meetup_Import\import_group( $this->site_id, Meetup_Import\normalize_group( $this->raw_group() ) );

		$this->assertSame( 'failed', $results['icon'] );
		$this->assertSame( 'Unable to create directory', $results['icon_error'] );
		$this->assertSame(
			0,
			$this->on_site(
				static function () {
					return (int) get_option( 'site_icon' );
				}
			)
		);
		$this->assertContains(
			'Site icon: the group photo could not be imported (Unable to create directory).',
			Meetup_Import\describe_group_results( $results, false )
		);
	}

	/**
	 * Switched to a group site on an ms-files network, photos go to its
	 * `WP_CONTENT_DIR/blogs.dir` folder, not one under `ABSPATH`.
	 */
	public function test_switched_upload_dir_uses_blogs_dir() {
		add_filter( 'pre_site_option_ms_files_rewriting', '__return_true' );

		$uploads = $this->on_site(
			static function () {
				$siteurl = get_option( 'siteurl' );
				$fixed   = Meetup_Import\switched_upload_dir(
					array(
						'path'    => ABSPATH . 'wp-content/blogs.dir/1/files/2026/11',
						'url'     => 'https://example.org/wp-content/blogs.dir/1/files/2026/11',
						'subdir'  => '/2026/11',
						'basedir' => ABSPATH . 'wp-content/blogs.dir/1/files',
						'baseurl' => 'https://example.org/wp-content/blogs.dir/1/files',
						'error'   => false,
					)
				);

				return compact( 'fixed', 'siteurl' );
			}
		);

		$basedir = WP_CONTENT_DIR . '/blogs.dir/' . $this->site_id . '/files';

		$this->assertSame( $basedir, $uploads['fixed']['basedir'] );
		$this->assertSame( $basedir . '/2026/11', $uploads['fixed']['path'] );
		$this->assertSame( trailingslashit( $uploads['siteurl'] ) . 'files/2026/11', $uploads['fixed']['url'] );
	}

	/**
	 * Without ms-files rewriting, core's own paths are kept.
	 */
	public function test_switched_upload_dir_needs_ms_files() {
		$uploads = array(
			'path'    => '/x/2026/11',
			'url'     => 'https://example.org/x/2026/11',
			'subdir'  => '/2026/11',
			'basedir' => '/x',
			'baseurl' => 'https://example.org/x',
			'error'   => false,
		);

		add_filter( 'pre_site_option_ms_files_rewriting', '__return_zero' );
		$this->assertSame(
			$uploads,
			$this->on_site(
				static function () use ( $uploads ) {
					return Meetup_Import\switched_upload_dir( $uploads );
				}
			)
		);
	}

	/**
	 * A sideload that returns nothing, rather than an error, still reports a failure.
	 */
	public function test_photo_sideload_without_error_still_fails() {
		add_filter( 'wcorg_meetup_import_pre_sideload_photo', '__return_zero' );

		$result = $this->on_site(
			function () {
				return Meetup_Import\find_or_sideload_photo( Meetup_Import\normalize_photo( $this->raw_photo() ), 0 );
			}
		);

		$this->assertWPError( $result );
		$this->assertSame( 'photo_failed', $result->get_error_code() );
	}

	/**
	 * Meetup organizers in each of the ways organizer matching can go.
	 *
	 * @return array{0: array, 1: int[]} Raw organizer edges, and the users.
	 */
	protected function setup_organizers(): array {
		$users = array(
			'organizer' => self::factory()->user->create( array( 'user_email' => 'organizer@example.org' ) ),
			'coorg'     => self::factory()->user->create( array( 'user_email' => 'coorg@example.org' ) ),
			'admin'     => self::factory()->user->create( array( 'user_email' => 'siteadmin@example.org' ) ),
			'asst'      => self::factory()->user->create( array( 'user_email' => 'asst@example.org' ) ),
		);

		add_user_to_blog( $this->site_id, $users['coorg'], 'subscriber' );
		add_user_to_blog( $this->site_id, $users['admin'], 'administrator' );

		$edge = static function ( string $id, string $email, string $role ): array {
			return array(
				'metadata' => array( 'role' => $role ),
				'node'     => array(
					'id'    => $id,
					'email' => $email,
				),
			);
		};

		$raw = array(
			$edge( 'l1', 'organizer@example.org', 'ORGANIZER' ),
			$edge( 'l2', 'coorg@example.org', 'COORGANIZER' ),
			$edge( 'l3', 'siteadmin@example.org', 'COORGANIZER' ),
			$edge( 'l4', 'asst@example.org', 'ASST_ORGANIZER' ),
			$edge( 'l5', 'nobody@example.org', 'COORGANIZER' ),
			$edge( 'l6', '', 'EVENT_ORGANIZER' ),
			$edge( 'l7', 'member@example.org', 'MEMBER' ),
		);

		return array( $raw, $users );
	}

	/**
	 * Organizers get the matching role; nobody is demoted or made an administrator.
	 */
	public function test_import_organizers() {
		list( $raw, $users ) = $this->setup_organizers();

		$counts = Meetup_Import\import_organizers( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_organizer', $raw ) );

		$this->assertSame( 2, $counts['added'] );
		$this->assertSame( 1, $counts['promoted'] );
		$this->assertSame( 1, $counts['kept'] );
		$this->assertSame( 1, $counts['unmatched'] );
		$this->assertSame( 1, $counts['no_email'] );

		$roles = function ( int $user_id ): array {
			return ( new \WP_User( $user_id, '', $this->site_id ) )->roles;
		};

		$this->assertSame( array( 'editor' ), $roles( $users['organizer'] ) );
		$this->assertSame( array( 'editor' ), $roles( $users['coorg'] ) );
		$this->assertSame( array( 'administrator' ), $roles( $users['admin'] ) );
		$this->assertSame( array( 'author' ), $roles( $users['asst'] ) );

		// Added organizers are opted out of event emails like any imported member.
		$this->assertSame( '0', get_user_meta( $users['organizer'], \WordCamp\Groups\Frontend\Notifications\get_scoped_opt_in_meta_key( $this->site_id ), true ) );
		$this->assertSame( array(), $this->sent_mail );
	}

	/**
	 * The organizer preview changes no roles.
	 */
	public function test_plan_organizers_writes_nothing() {
		list( $raw, $users ) = $this->setup_organizers();

		$counts = Meetup_Import\plan_organizers( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_organizer', $raw ) );

		$this->assertSame( 2, $counts['added'] );
		$this->assertFalse( is_user_member_of_blog( $users['organizer'], $this->site_id ) );
		$this->assertSame( array( 'subscriber' ), ( new \WP_User( $users['coorg'], '', $this->site_id ) )->roles );
	}

	/**
	 * Matched hosts join the group if needed and are credited on the event.
	 */
	public function test_import_credits_hosts() {
		$host  = self::factory()->user->create( array( 'user_email' => 'host@example.org' ) );
		$event = $this->raw_event(
			array(
				'eventHosts' => array(
					array( 'member' => array( 'email' => 'Host@Example.org' ) ),
					array( 'member' => array( 'email' => 'stranger@example.org' ) ),
				),
			)
		);

		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $event ) ), true );

		$post = $this->find_event( '315889305' );

		$this->assertTrue( is_user_member_of_blog( $host, $this->site_id ) );
		$this->assertSame( '0', get_user_meta( $host, \WordCamp\Groups\Frontend\Notifications\get_scoped_opt_in_meta_key( $this->site_id ), true ) );
		$this->assertSame(
			array( $host ),
			$this->on_site(
				static function () use ( $post ) {
					return array_map( 'intval', (array) get_post_meta( $post->ID, \WordCamp\Groups\Frontend\Event_Hosts\META_KEY, true ) );
				}
			)
		);
	}

	/**
	 * Hosts aren't touched without the matching box, and an organizer's choice survives a refresh.
	 */
	public function test_hosts_need_matching_and_respect_organizer() {
		$host  = self::factory()->user->create( array( 'user_email' => 'host@example.org' ) );
		$other = self::factory()->user->create();
		add_user_to_blog( $this->site_id, $other, 'subscriber' );

		$events = array(
			Meetup_Import\normalize_event( $this->raw_event( array( 'eventHosts' => array( array( 'member' => array( 'email' => 'host@example.org' ) ) ) ) ) ),
		);

		Meetup_Import\import_events( $this->site_id, $events );
		$this->assertFalse( is_user_member_of_blog( $host, $this->site_id ) );

		$post = $this->find_event( '315889305' );
		$this->on_site(
			static function () use ( $post, $other ) {
				\WordCamp\Groups\Frontend\Event_Hosts\set_event_hosts( $post->ID, array( $other ) );
			}
		);

		Meetup_Import\import_events( $this->site_id, $events, true );

		$this->assertSame(
			array( $other ),
			$this->on_site(
				static function () use ( $post ) {
					return array_map( 'intval', (array) get_post_meta( $post->ID, \WordCamp\Groups\Frontend\Event_Hosts\META_KEY, true ) );
				}
			)
		);
	}

	/**
	 * Meetup RSVPs in every status, from matched and unmatched people.
	 *
	 * @return array{0: array, 1: int[]} Raw RSVP nodes, and the users.
	 */
	protected function setup_rsvps(): array {
		$users = array(
			'yes'      => self::factory()->user->create( array( 'user_email' => 'yes@example.org' ) ),
			'no'       => self::factory()->user->create( array( 'user_email' => 'no@example.org' ) ),
			'waitlist' => self::factory()->user->create( array( 'user_email' => 'waitlist@example.org' ) ),
			'attended' => self::factory()->user->create( array( 'user_email' => 'attended@example.org' ) ),
			'maybe'    => self::factory()->user->create( array( 'user_email' => 'maybe@example.org' ) ),
		);

		$rsvp = static function ( string $email, string $status ): array {
			return array(
				'status'      => $status,
				'guestsCount' => 0,
				'member'      => array( 'email' => $email ),
			);
		};

		$raw = array(
			$rsvp( 'Yes@Example.org', 'YES' ),
			$rsvp( 'no@example.org', 'NO' ),
			$rsvp( 'waitlist@example.org', 'WAITLIST' ),
			$rsvp( 'attended@example.org', 'ATTENDED' ),
			$rsvp( 'maybe@example.org', 'MAYBE' ),
			$rsvp( 'nobody@example.org', 'YES' ),
			$rsvp( '', 'YES' ),
		);

		return array( $raw, $users );
	}

	/**
	 * RSVPs from matched people become real RSVPs, with attendance checked in, and email nobody.
	 */
	public function test_import_rsvps() {
		list( $raw, $users ) = $this->setup_rsvps();

		add_filter(
			'wcorg_meetup_import_pre_fetch_rsvps',
			static function () use ( $raw ) {
				return $raw;
			}
		);

		// The confirmation email this guards against has to be live for the
		// "emails nobody" check below to mean anything.
		$this->assertNotFalse( has_action( 'set_object_terms', 'WordCamp\\Groups\\Frontend\\RSVP_Confirmation\\send_confirmation' ) );

		// A past event, so it ends up published -- the case a confirmation email could go out for.
		$results = Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_past_event() ) ), true );

		$this->assertSame(
			array(
				'saved'      => 3,
				'checked_in' => 1,
				'unmatched'  => 2,
				'skipped'    => 2,
				'failed'     => 0,
			),
			$results[0]['rsvps']
		);

		$post = $this->find_event( '300000001' );
		$this->assertSame( 'publish', $post->post_status );

		$this->on_site(
			function () use ( $post, $users ) {
				$rsvp   = new \GatherPress\Core\Rsvp\Rsvp( $post->ID );
				$status = static function ( int $user_id ) use ( $rsvp ) {
					return $rsvp->get( $user_id )['status'] ?? null;
				};

				$this->assertSame( 'attending', $status( $users['yes'] ) );
				$this->assertSame( 'not_attending', $status( $users['no'] ) );
				// Never got a place, so on a past event they're left out.
				$this->assertNull( $status( $users['waitlist'] ) );
				$this->assertSame( 'attending', $status( $users['attended'] ) );
				$this->assertNull( $status( $users['maybe'] ) );

				$this->assertTrue( \WordCamp\Groups\Frontend\Check_In\is_checked_in( (int) $rsvp->get( $users['attended'] )['comment_id'] ) );
				$this->assertFalse( \WordCamp\Groups\Frontend\Check_In\is_checked_in( (int) $rsvp->get( $users['yes'] )['comment_id'] ) );
				$this->assertTrue( \WordCamp\Groups\Frontend\Check_In\event_has_check_ins( $post->ID ) );
			}
		);

		// RSVPing doesn't join anyone to the group.
		$this->assertFalse( is_user_member_of_blog( $users['yes'], $this->site_id ) );
		$this->assertSame( array(), $this->sent_mail );
	}

	/**
	 * Someone banned from the group isn't RSVPed by the import, however they answered on Meetup.com (#2395).
	 */
	public function test_import_skips_banned_people() {
		list( $raw, $users ) = $this->setup_rsvps();

		\WordCamp\Groups\Frontend\Member_Bans\ban( $users['yes'], 1, $this->site_id );

		add_filter(
			'wcorg_meetup_import_pre_fetch_rsvps',
			static function () use ( $raw ) {
				return $raw;
			}
		);

		$results = Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_past_event() ) ), true );

		$this->assertSame( 2, $results[0]['rsvps']['saved'] );
		$this->assertSame( 3, $results[0]['rsvps']['skipped'] );

		$post = $this->find_event( '300000001' );

		$this->on_site(
			function () use ( $post, $users ) {
				$this->assertNull( ( new \GatherPress\Core\Rsvp\Rsvp( $post->ID ) )->get( $users['yes'] )['status'] ?? null );
			}
		);
	}

	/**
	 * Everyone who went on Meetup is attending here too, past GatherPress's default capacity of 50.
	 */
	public function test_imported_rsvps_are_not_capped() {
		$raw = array();

		for ( $i = 1; $i <= 55; $i++ ) {
			self::factory()->user->create( array( 'user_email' => "member{$i}@example.org" ) );
			$raw[] = array(
				'status'      => 'YES',
				'guestsCount' => 0,
				'member'      => array( 'email' => "member{$i}@example.org" ),
			);
		}

		$this->fake_rsvps( $raw );

		// The suite drops registered meta after its first test. A real request
		// always has GatherPress's, with the capacity default from its settings.
		\GatherPress\Core\Event\Meta::get_instance()->register( \GatherPress\Core\Event\Event::POST_TYPE );

		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_past_event() ) ), true );

		$post      = $this->find_event( '300000001' );
		$responses = $this->on_site( static fn() => ( new \GatherPress\Core\Rsvp\Rsvp( $post->ID ) )->responses() );

		$this->assertSame( 55, $responses['attending']['count'] );
		$this->assertSame( 0, $responses['waiting_list']['count'] ?? 0 );
	}

	/**
	 * A user whose WordPress.org account was made after the import ran.
	 *
	 * @param string $email Their email.
	 */
	private function signs_up_later( string $email ): int {
		return self::factory()->user->create(
			array(
				'user_email'      => $email,
				'user_registered' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			)
		);
	}

	/**
	 * Feed `fetch_event_rsvps()` from a variable the test can change between runs.
	 *
	 * @param array $raw RSVP nodes, by reference.
	 */
	private function fake_rsvps( array &$raw ): void {
		add_filter(
			'wcorg_meetup_import_pre_fetch_rsvps',
			static function () use ( &$raw ) {
				return $raw;
			}
		);
	}

	/**
	 * The RSVP status a user has on an event, or null.
	 *
	 * @param int $post_id Event.
	 * @param int $user_id User.
	 */
	private function rsvp_status( int $post_id, int $user_id ): ?string {
		return $this->on_site(
			static function () use ( $post_id, $user_id ) {
				return ( new \GatherPress\Core\Rsvp\Rsvp( $post_id ) )->get( $user_id )['status'] ?? null;
			}
		);
	}

	/**
	 * A rerun adds the RSVPs of people who made an account since the import
	 * to a published event, and leaves everyone else's alone (#2334).
	 */
	public function test_rerun_backfills_rsvps_for_new_accounts() {
		list( $raw, $users ) = $this->setup_rsvps();
		$raw[]               = array(
			'status'      => 'ATTENDED',
			'guestsCount' => 0,
			'member'      => array( 'email' => 'late@example.org' ),
		);
		$this->fake_rsvps( $raw );

		$events = array( Meetup_Import\normalize_event( $this->raw_past_event() ) );
		$first  = Meetup_Import\import_events( $this->site_id, $events, true );
		$post   = $this->find_event( '300000001' );

		$this->assertSame( 'publish', $post->post_status );
		$this->assertSame( 3, $first[0]['rsvps']['unmatched'] );

		$late = $this->signs_up_later( 'late@example.org' );

		// Meetup now says yes for someone who already has an RSVP here; theirs stays.
		$raw[1]['status'] = 'YES';

		$results = Meetup_Import\import_events( $this->site_id, $events, true );

		$this->assertSame( 'backfilled', $results[0]['status'] );
		$this->assertSame(
			array(
				'rsvps'      => 1,
				'checked_in' => 1,
				'hosts'      => 0,
			),
			$results[0]['backfill']
		);
		$this->assertSame( 'attending', $this->rsvp_status( $post->ID, $late ) );
		$this->assertSame( 'not_attending', $this->rsvp_status( $post->ID, $users['no'] ) );
		$this->assertSame( $post->post_modified_gmt, $this->find_event( '300000001' )->post_modified_gmt );
		$this->assertSame( array(), $this->sent_mail );

		$this->assertSame(
			array(
				'events'     => 1,
				'rsvps'      => 1,
				'checked_in' => 1,
				'hosts'      => 0,
			),
			Meetup_Import\sum_backfill_counts( array_map( 'WordCamp\Groups\Meetup_Import\summarize_event_row', $results ) )
		);

		// They're in now; a third run has nobody new to add.
		$this->assertSame( 'skipped', Meetup_Import\import_events( $this->site_id, $events, true )[0]['status'] );
	}

	/**
	 * Someone whose account existed at import time, and so whose RSVP an
	 * organizer may have removed since, isn't brought back.
	 */
	public function test_rerun_does_not_restore_removed_rsvp() {
		list( $raw, $users ) = $this->setup_rsvps();
		$this->fake_rsvps( $raw );

		$events = array( Meetup_Import\normalize_event( $this->raw_past_event() ) );
		Meetup_Import\import_events( $this->site_id, $events, true );
		$post = $this->find_event( '300000001' );

		$this->on_site(
			static function () use ( $post, $users ) {
				$comment_id = ( new \GatherPress\Core\Rsvp\Rsvp( $post->ID ) )->get( $users['yes'] )['comment_id'];
				wp_delete_comment( $comment_id, true );
			}
		);

		$this->assertSame( 'skipped', Meetup_Import\import_events( $this->site_id, $events, true )[0]['status'] );
		$this->assertNull( $this->rsvp_status( $post->ID, $users['yes'] ) );
	}

	/**
	 * New hosts are added after the ones already there, and become members.
	 */
	public function test_rerun_merges_new_hosts() {
		$host = self::factory()->user->create( array( 'user_email' => 'host@example.org' ) );
		$raw  = array();
		$this->fake_rsvps( $raw );

		$events = array(
			Meetup_Import\normalize_event(
				$this->raw_past_event(
					array(
						'eventHosts' => array(
							array( 'member' => array( 'email' => 'host@example.org' ) ),
							array( 'member' => array( 'email' => 'cohost@example.org' ) ),
						),
					)
				)
			),
		);

		Meetup_Import\import_events( $this->site_id, $events, true );
		$post = $this->find_event( '300000001' );

		$cohost  = $this->signs_up_later( 'cohost@example.org' );
		$results = Meetup_Import\import_events( $this->site_id, $events, true );

		$this->assertSame( 'backfilled', $results[0]['status'] );
		$this->assertSame( 1, $results[0]['backfill']['hosts'] );
		$this->assertTrue( is_user_member_of_blog( $cohost, $this->site_id ) );
		$this->assertSame(
			array( $host, $cohost ),
			$this->on_site(
				static function () use ( $post ) {
					return array_map( 'intval', (array) get_post_meta( $post->ID, \WordCamp\Groups\Frontend\Event_Hosts\META_KEY, true ) );
				}
			)
		);
	}

	/**
	 * A host an organizer took off a published event stays off.
	 */
	public function test_rerun_does_not_restore_removed_host() {
		self::factory()->user->create( array( 'user_email' => 'host@example.org' ) );
		$raw = array();
		$this->fake_rsvps( $raw );

		$events = array(
			Meetup_Import\normalize_event( $this->raw_past_event( array( 'eventHosts' => array( array( 'member' => array( 'email' => 'host@example.org' ) ) ) ) ) ),
		);

		Meetup_Import\import_events( $this->site_id, $events, true );
		$post = $this->find_event( '300000001' );

		$this->on_site(
			static function () use ( $post ) {
				delete_post_meta( $post->ID, \WordCamp\Groups\Frontend\Event_Hosts\META_KEY );
			}
		);

		$this->assertSame( 'skipped', Meetup_Import\import_events( $this->site_id, $events, true )[0]['status'] );
		$this->assertSame(
			'',
			$this->on_site(
				static function () use ( $post ) {
					return get_post_meta( $post->ID, \WordCamp\Groups\Frontend\Event_Hosts\META_KEY, true );
				}
			)
		);
	}

	/**
	 * An event first imported without matching people has every account to
	 * match on a rerun with matching.
	 */
	public function test_rerun_matches_everyone_on_event_imported_without_matching() {
		list( $raw, $users ) = $this->setup_rsvps();
		$this->fake_rsvps( $raw );

		$events = array( Meetup_Import\normalize_event( $this->raw_past_event() ) );
		Meetup_Import\import_events( $this->site_id, $events );
		$post = $this->find_event( '300000001' );

		$results = Meetup_Import\import_events( $this->site_id, $events, true );

		$this->assertSame( 'backfilled', $results[0]['status'] );
		$this->assertSame( 3, $results[0]['backfill']['rsvps'] );
		$this->assertSame( 'attending', $this->rsvp_status( $post->ID, $users['yes'] ) );
		$this->assertSame( array(), $this->sent_mail );
	}

	/**
	 * Without the matching box, published events aren't looked at.
	 */
	public function test_rerun_without_matching_does_not_backfill() {
		$raw     = array();
		$fetched = 0;

		add_filter(
			'wcorg_meetup_import_pre_fetch_rsvps',
			static function () use ( &$fetched ) {
				++$fetched;
				return array();
			}
		);

		$events = array( Meetup_Import\normalize_event( $this->raw_past_event() ) );
		Meetup_Import\import_events( $this->site_id, $events );
		$results = Meetup_Import\import_events( $this->site_id, $events );

		$this->assertSame( 0, $fetched );
		$this->assertSame( 'skipped', $results[0]['status'] );
		$this->assertNull( $results[0]['backfill'] );
	}

	/**
	 * A GMT time some hours back, as WordPress stores dates.
	 *
	 * @param int $hours How long ago.
	 */
	private function hours_ago( int $hours ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS );
	}

	/**
	 * A user with a given account date.
	 *
	 * @param string $email      Email.
	 * @param string $registered GMT `Y-m-d H:i:s`.
	 */
	private function registered( string $email, string $registered ): int {
		return self::factory()->user->create(
			array(
				'user_email'      => $email,
				'user_registered' => $registered,
			)
		);
	}

	/**
	 * Set when an event's people were last matched.
	 *
	 * @param int    $post_id Event post ID.
	 * @param string $cutoff  GMT `Y-m-d H:i:s`.
	 */
	private function set_people_cutoff( int $post_id, string $cutoff ): void {
		$this->on_site(
			static function () use ( $post_id, $cutoff ) {
				update_post_meta( $post_id, Meetup_Import\PEOPLE_MATCHED_META, $cutoff );
			}
		);
	}

	/**
	 * Make an event look as an import before `PEOPLE_MATCHED_META` left it:
	 * no cutoff, imported (and last modified) at the given time.
	 *
	 * @param int    $post_id     Event post ID.
	 * @param string $imported_at GMT `Y-m-d H:i:s`.
	 */
	private function as_earlier_import( int $post_id, string $imported_at ): void {
		$this->on_site(
			static function () use ( $post_id, $imported_at ) {
				delete_post_meta( $post_id, Meetup_Import\PEOPLE_MATCHED_META );
				update_post_meta( $post_id, Meetup_Import\IMPORTED_MODIFIED_META, $imported_at );
				$GLOBALS['wpdb']->update(
					$GLOBALS['wpdb']->posts,
					array(
						'post_modified_gmt' => $imported_at,
						'post_modified'     => get_date_from_gmt( $imported_at ),
					),
					array( 'ID' => $post_id )
				);
				clean_post_cache( $post_id );
			}
		);
	}

	/**
	 * An event an earlier import published without matching people has no
	 * RSVPs or hosts, so everyone who matches now is added, however old their
	 * account.
	 */
	public function test_rerun_matches_everyone_on_earlier_import_without_people() {
		$raw = array(
			array(
				'status'      => 'ATTENDED',
				'guestsCount' => 0,
				'member'      => array( 'email' => 'early@example.org' ),
			),
		);
		$this->fake_rsvps( $raw );

		$events = array( Meetup_Import\normalize_event( $this->raw_past_event( array( 'eventHosts' => array( array( 'member' => array( 'email' => 'early@example.org' ) ) ) ) ) ) );
		Meetup_Import\import_events( $this->site_id, $events );
		$post = $this->find_event( '300000001' );
		$this->as_earlier_import( $post->ID, $this->hours_ago( 24 ) );

		$early = $this->registered( 'early@example.org', $this->hours_ago( 48 ) );

		$results = Meetup_Import\import_events( $this->site_id, $events, true );

		$this->assertSame( 'backfilled', $results[0]['status'] );
		$this->assertSame( 'attending', $this->rsvp_status( $post->ID, $early ) );
		$this->assertSame(
			array( $early ),
			array_map( 'intval', (array) $this->on_site( static fn() => get_post_meta( $post->ID, \WordCamp\Groups\Frontend\Event_Hosts\META_KEY, true ) ) )
		);
		$this->assertSame( array(), $this->sent_mail );
	}

	/**
	 * An event an earlier import matched people on keeps the time of that
	 * import as its cutoff, so an RSVP an organizer removed stays removed.
	 */
	public function test_rerun_keeps_import_cutoff_on_earlier_import_with_people() {
		$raw = array(
			array(
				'status'      => 'ATTENDED',
				'guestsCount' => 0,
				'member'      => array( 'email' => 'kept@example.org' ),
			),
			array(
				'status'      => 'ATTENDED',
				'guestsCount' => 0,
				'member'      => array( 'email' => 'removed@example.org' ),
			),
		);
		$this->fake_rsvps( $raw );

		$kept    = $this->registered( 'kept@example.org', $this->hours_ago( 48 ) );
		$removed = $this->registered( 'removed@example.org', $this->hours_ago( 48 ) );

		$events = array( Meetup_Import\normalize_event( $this->raw_past_event() ) );
		Meetup_Import\import_events( $this->site_id, $events, true );
		$post = $this->find_event( '300000001' );
		$this->as_earlier_import( $post->ID, $this->hours_ago( 24 ) );

		$this->on_site(
			static function () use ( $post, $removed ) {
				$rsvp = ( new \GatherPress\Core\Rsvp\Rsvp( $post->ID ) )->get( $removed );
				wp_delete_comment( $rsvp['comment_id'], true );
			}
		);

		$this->assertSame( 'skipped', Meetup_Import\import_events( $this->site_id, $events, true )[0]['status'] );
		$this->assertSame( 'attending', $this->rsvp_status( $post->ID, $kept ) );
		$this->assertNull( $this->rsvp_status( $post->ID, $removed ) );
	}

	/**
	 * Fixing a description's formatting re-records the import's modified
	 * date. The backfill's cutoff for an earlier import must not move with it,
	 * even when the formatting is fixed by a rerun without matching.
	 */
	public function test_fixing_formatting_does_not_move_backfill_cutoff() {
		$raw = array(
			array(
				'status'      => 'ATTENDED',
				'guestsCount' => 0,
				'member'      => array( 'email' => 'first@example.org' ),
			),
		);
		$this->fake_rsvps( $raw );
		$this->registered( 'first@example.org', $this->hours_ago( 48 ) );

		$event = Meetup_Import\normalize_event( $this->raw_past_event( array( 'description' => 'Come join us at **The Venue**.' ) ) );

		// As an import before Markdown was converted left it, with people matched.
		$unconverted                = $event;
		$unconverted['description'] = $unconverted['legacy_html'];
		Meetup_Import\import_events( $this->site_id, array( $unconverted ), true );
		$post = $this->find_event( '300000001' );
		$this->as_earlier_import( $post->ID, $this->hours_ago( 24 ) );

		$late = $this->registered( 'late@example.org', $this->hours_ago( 12 ) );

		$this->assertSame( 'reformatted', Meetup_Import\import_events( $this->site_id, array( $event ) )[0]['status'] );

		$raw[] = array(
			'status'      => 'ATTENDED',
			'guestsCount' => 0,
			'member'      => array( 'email' => 'late@example.org' ),
		);

		$this->assertSame( 'backfilled', Meetup_Import\import_events( $this->site_id, array( $event ), true )[0]['status'] );
		$this->assertSame( 'attending', $this->rsvp_status( $post->ID, $late ) );
	}

	/**
	 * A rerun that both fixes the formatting and backfills reports both.
	 */
	public function test_reformatted_row_keeps_backfill_counts() {
		$raw = array();
		$this->fake_rsvps( $raw );

		$event                      = Meetup_Import\normalize_event( $this->raw_past_event( array( 'description' => 'Come join us at **The Venue**.' ) ) );
		$unconverted                = $event;
		$unconverted['description'] = $unconverted['legacy_html'];
		Meetup_Import\import_events( $this->site_id, array( $unconverted ), true );
		$post = $this->find_event( '300000001' );
		$this->set_people_cutoff( $post->ID, $this->hours_ago( 24 ) );

		$late  = $this->registered( 'late@example.org', $this->hours_ago( 12 ) );
		$raw[] = array(
			'status'      => 'YES',
			'guestsCount' => 0,
			'member'      => array( 'email' => 'late@example.org' ),
		);

		$results = Meetup_Import\import_events( $this->site_id, array( $event ), true );

		$this->assertSame( 'reformatted', $results[0]['status'] );
		$this->assertSame( 1, $results[0]['backfill']['rsvps'] );
		$this->assertSame( 'attending', $this->rsvp_status( $post->ID, $late ) );
		$this->assertSame( 1, Meetup_Import\sum_backfill_counts( array_map( 'WordCamp\Groups\Meetup_Import\summarize_event_row', $results ) )['rsvps'] );
	}

	/**
	 * A failed fetch is reported, and the next run looks at the same people.
	 */
	public function test_failed_backfill_fetch_is_retried() {
		$raw = array();
		$this->fake_rsvps( $raw );

		$events = array( Meetup_Import\normalize_event( $this->raw_past_event() ) );
		Meetup_Import\import_events( $this->site_id, $events, true );
		$post = $this->find_event( '300000001' );

		// Matched a day ago, and they signed up since: after the failed run,
		// not after the next one would look.
		$this->set_people_cutoff( $post->ID, $this->hours_ago( 24 ) );
		$late = $this->registered( 'late@example.org', $this->hours_ago( 12 ) );

		remove_all_filters( 'wcorg_meetup_import_pre_fetch_rsvps' );
		add_filter(
			'wcorg_meetup_import_pre_fetch_rsvps',
			static function () {
				return new \WP_Error( 'http_request_failed', 'Timed out' );
			}
		);

		$failed = Meetup_Import\import_events( $this->site_id, $events, true );
		$this->assertSame( 'skipped', $failed[0]['status'] );
		$this->assertStringContainsString( 'Timed out', $failed[0]['message'] );

		remove_all_filters( 'wcorg_meetup_import_pre_fetch_rsvps' );
		$raw = array(
			array(
				'status'      => 'YES',
				'guestsCount' => 0,
				'member'      => array( 'email' => 'late@example.org' ),
			),
		);
		$this->fake_rsvps( $raw );

		$this->assertSame( 'backfilled', Meetup_Import\import_events( $this->site_id, $events, true )[0]['status'] );
		$this->assertSame( 'attending', $this->rsvp_status( $post->ID, $late ) );
	}

	/**
	 * On an upcoming event, Meetup's waiting list comes over as attending, for
	 * GatherPress to place.
	 */
	public function test_upcoming_event_keeps_waitlist() {
		list( $raw, $users ) = $this->setup_rsvps();

		add_filter(
			'wcorg_meetup_import_pre_fetch_rsvps',
			static function () use ( $raw ) {
				return $raw;
			}
		);

		$results = Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_event() ) ), true );

		$this->assertSame( 4, $results[0]['rsvps']['saved'] );
		$this->assertSame( 1, $results[0]['rsvps']['skipped'] );

		$post = $this->find_event( '315889305' );

		$this->assertSame(
			'attending',
			$this->on_site( fn() => ( new \GatherPress\Core\Rsvp\Rsvp( $post->ID ) )->get( $users['waitlist'] )['status'] ?? null )
		);
	}

	/**
	 * The account the Meetup connection belongs to is in every group on a Pro
	 * network. It isn't matched as a member, an organizer, or a host.
	 */
	public function test_connection_account_is_left_out() {
		$account = self::factory()->user->create( array( 'user_email' => 'meetups@example.org' ) );
		$member  = self::factory()->user->create( array( 'user_email' => 'member@example.org' ) );
		$node    = array(
			'id'    => 'pro',
			'email' => 'meetups@example.org',
		);

		$this->fake_events( array( $this->raw_event( array( 'eventHosts' => array( array( 'member' => $node ) ) ) ) ) );
		add_filter(
			'wcorg_meetup_import_pre_fetch_connection_member',
			static function () {
				return 'pro';
			}
		);
		add_filter(
			'wcorg_meetup_import_pre_fetch_organizers',
			static function () use ( $node ) {
				return array(
					array(
						'metadata' => array( 'role' => 'ORGANIZER' ),
						'node'     => $node,
					),
				);
			}
		);
		add_filter(
			'wcorg_meetup_import_pre_fetch_members',
			static function () use ( $node ) {
				return array(
					$node,
					array(
						'id'    => 'm1',
						'email' => 'member@example.org',
					),
				);
			}
		);

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, true, true );
		Meetup_Import\process_batch( $this->site_id );

		$plan = Meetup_Import\get_job( $this->site_id )['plan'];

		$this->assertSame( array(), $plan['organizer_counts'] );
		$this->assertSame( 1, $plan['member_counts']['join'] );

		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();

		$post = $this->find_event( '315889305' );

		$this->assertTrue( is_user_member_of_blog( $member, $this->site_id ) );
		$this->assertFalse( is_user_member_of_blog( $account, $this->site_id ) );
		$this->assertNotSame( $account, (int) $post->post_author );
		$this->assertEmpty( $this->on_site( fn() => get_post_meta( $post->ID, \WordCamp\Groups\Frontend\Event_Hosts\META_KEY, true ) ) );
	}

	/**
	 * Re-importing RSVPs updates them rather than adding more.
	 */
	public function test_rsvps_are_idempotent() {
		list( $raw, $users ) = $this->setup_rsvps();

		add_filter(
			'wcorg_meetup_import_pre_fetch_rsvps',
			static function () use ( $raw ) {
				return $raw;
			}
		);

		$events = array( Meetup_Import\normalize_event( $this->raw_event() ) );

		Meetup_Import\import_events( $this->site_id, $events, true );
		Meetup_Import\import_events( $this->site_id, $events, true );

		$post = $this->find_event( '315889305' );

		$this->assertSame(
			4,
			$this->on_site(
				static function () use ( $post ) {
					return count(
						get_comments(
							array(
								'post_id' => $post->ID,
								'type'    => 'gatherpress_rsvp',
								'fields'  => 'ids',
							)
						)
					);
				}
			)
		);
	}

	/**
	 * Without the matching box, no RSVPs are fetched at all.
	 */
	public function test_rsvps_need_matching() {
		$fetched = 0;

		add_filter(
			'wcorg_meetup_import_pre_fetch_rsvps',
			static function () use ( &$fetched ) {
				++$fetched;
				return array();
			}
		);

		$results = Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_event() ) ) );

		$this->assertSame( 0, $fetched );
		$this->assertNull( $results[0]['rsvps'] );
	}

	/**
	 * An RSVP request that fails leaves the event imported and counts the failure.
	 */
	public function test_failed_rsvp_fetch_still_imports_event() {
		add_filter( 'wcorg_meetup_import_publish_upcoming', '__return_false' );

		add_filter(
			'wcorg_meetup_import_pre_fetch_rsvps',
			static function () {
				return new \WP_Error( 'http_request_failed', 'Nope' );
			},
			20
		);

		$results = Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_event() ) ), true );

		$this->assertSame( 'created', $results[0]['status'] );
		$this->assertSame( 1, $results[0]['rsvps']['failed'] );
	}

	/**
	 * A past event whose RSVPs couldn't be fetched isn't published without
	 * them: it stays a marked draft, and the next run brings them across.
	 */
	public function test_failed_rsvp_fetch_keeps_past_event_pending() {
		list( $raw ) = $this->setup_rsvps();
		$events      = array( Meetup_Import\normalize_event( $this->raw_past_event() ) );
		$fail        = static function () {
			return new \WP_Error( 'http_request_failed', 'Nope' );
		};

		add_filter( 'wcorg_meetup_import_pre_fetch_rsvps', $fail, 20 );
		$results = Meetup_Import\import_events( $this->site_id, $events, true );
		remove_filter( 'wcorg_meetup_import_pre_fetch_rsvps', $fail, 20 );

		$this->assertSame( 'failed', $results[0]['status'] );
		$this->assertSame( 'draft', $this->find_event( '300000001' )->post_status );

		add_filter(
			'wcorg_meetup_import_pre_fetch_rsvps',
			static function () use ( $raw ) {
				return $raw;
			},
			20
		);
		$results = Meetup_Import\import_events( $this->site_id, $events, true );

		$this->assertSame( 'updated', $results[0]['status'] );
		$this->assertSame( 3, $results[0]['rsvps']['saved'] );
		$this->assertSame( 'publish', $this->find_event( '300000001' )->post_status );
		$this->assertSame( array(), $this->sent_mail );
	}

	/**
	 * Meetup statuses map to GatherPress ones; the rest are left out.
	 *
	 * @dataProvider data_normalize_rsvp
	 *
	 * @param string      $meetup     Meetup status.
	 * @param string|null $status     Expected GatherPress status.
	 * @param bool        $checked_in Whether it means they came.
	 */
	public function test_normalize_rsvp( string $meetup, ?string $status, bool $checked_in ) {
		$rsvp = Meetup_Import\normalize_rsvp(
			array(
				'status' => $meetup,
				'member' => array( 'email' => 'x@example.org' ),
			)
		);

		$this->assertSame( $status, $rsvp['status'] );
		$this->assertSame( $checked_in, $rsvp['checked_in'] );
	}

	/**
	 * Inputs for `test_normalize_rsvp()`.
	 */
	public function data_normalize_rsvp(): array {
		return array(
			'yes'              => array( 'YES', 'attending', false ),
			'yes, pending pay' => array( 'YES_PENDING_PAYMENT', 'attending', false ),
			'attended'         => array( 'ATTENDED', 'attending', true ),
			'no'               => array( 'NO', 'not_attending', false ),
			'waitlist'         => array( 'WAITLIST', 'attending', false ),
			'maybe'            => array( 'MAYBE', null, false ),
			'no show'          => array( 'NO_SHOW', null, false ),
			'excused'          => array( 'EXCUSED_ABSENCE', null, false ),
			'unanswered'       => array( 'HAVENT', null, false ),
		);
	}

	/**
	 * Return these raw events from the (faked) Meetup events request.
	 *
	 * @param array $events Raw event nodes.
	 */
	protected function fake_events( array $events ): void {
		add_filter(
			'wcorg_meetup_import_pre_fetch',
			static function () use ( $events ) {
				return $events;
			}
		);
	}

	/**
	 * `$count` upcoming events with distinct Meetup IDs.
	 *
	 * @param int $count How many.
	 */
	protected function many_events( int $count ): array {
		$events = array();

		for ( $i = 1; $i <= $count; $i++ ) {
			$events[] = $this->raw_event( array( 'id' => (string) ( 700000000 + $i ) ) );
		}

		return $events;
	}

	/**
	 * Send the screen's requests for the test site's job until it stops running.
	 *
	 * @param int $max Safety cap on the number of requests.
	 * @return int How many requests it took.
	 */
	protected function run_batches( int $max = 50 ): int {
		$runs = 0;

		// The screen sends the next request only while the last one says to.
		do {
			$step = Meetup_Import\run_step( $this->site_id );
			++$runs;
		} while ( $runs < $max && $step['running'] );

		return $runs;
	}

	/**
	 * Run a handler whose success path ends in a redirect, and return where it was sent.
	 *
	 * @param callable $callback Handler to run.
	 * @throws \RuntimeException Anything the handler throws other than the redirect sentinel.
	 */
	protected function catch_redirect( callable $callback ): string {
		$location = '';
		$catcher  = static function ( $target ) use ( &$location ) {
			$location = $target;
			throw new \RuntimeException( 'redirected' );
		};

		add_filter( 'wp_redirect', $catcher );

		try {
			$callback();
		} catch ( \RuntimeException $e ) {
			if ( 'redirected' !== $e->getMessage() ) {
				throw $e;
			}
		} finally {
			remove_filter( 'wp_redirect', $catcher );
		}

		return $location;
	}

	/**
	 * A job is checked before it's queued.
	 */
	public function test_start_job_validates() {
		$this->assertSame( 'invalid_group', Meetup_Import\start_job( '', $this->site_id, false, false )->get_error_code() );
		$this->assertSame( 'invalid_group_site', Meetup_Import\start_job( 'wma-wordpress-meetup', GROUPS_ROOT_BLOG_ID, false, false )->get_error_code() );
		$this->assertSame( array(), Meetup_Import\get_jobs() );
	}

	/**
	 * Preview queues a fetch; the fetch writes nothing; Import writes it all, in batches.
	 */
	public function test_job_end_to_end() {
		$this->fake_events( array( $this->raw_event(), $this->raw_past_event() ) );

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, true, false );

		$this->assertSame( 'fetching', $job['status'] );

		// The fetch: a preview, and nothing written.
		Meetup_Import\process_batch( $this->site_id );

		$job = Meetup_Import\get_job( $this->site_id );
		$this->assertSame( 'ready', $job['status'] );
		$this->assertSame( array( 'create', 'create' ), wp_list_pluck( $job['plan']['events'], 'status' ) );
		$this->assertSame( 'set', $job['plan']['group_results']['location'] );
		$this->assertSame( 0, $this->count_posts( Event::POST_TYPE ) );

		// Waiting on a person: more requests change nothing.
		Meetup_Import\process_batch( $this->site_id );
		$this->assertSame( 'ready', Meetup_Import\get_job( $this->site_id )['status'] );

		$this->assertNotWPError( Meetup_Import\confirm_job( $this->site_id, $job['id'] ) );
		$this->run_batches();

		$job = Meetup_Import\get_job( $this->site_id );
		$this->assertSame( 'done', $job['status'] );
		$this->assertSame( array( 'created', 'created' ), wp_list_pluck( $job['results']['events'], 'status' ) );
		$this->assertSame( 'set', $job['results']['group_results']['location'] );
		$this->assertArrayNotHasKey( 'data', $job );
		$this->assertSame( 2, $this->count_posts( Event::POST_TYPE ) );
		$this->assertSame( array(), $this->sent_mail );
	}

	/**
	 * Events are written `EVENTS_PER_BATCH` per request.
	 */
	public function test_events_are_batched() {
		$this->fake_events( $this->many_events( Meetup_Import\EVENTS_PER_BATCH * 2 + 5 ) );

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );

		// Group details, then the first batch of events.
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\process_batch( $this->site_id );

		$job = Meetup_Import\get_job( $this->site_id );
		$this->assertSame( 'importing', $job['status'] );
		$this->assertSame( Meetup_Import\EVENTS_PER_BATCH, $job['cursor']['offset'] );
		$this->assertSame( Meetup_Import\EVENTS_PER_BATCH, $this->count_posts( Event::POST_TYPE ) );
		$this->assertStringContainsString( '10 of 25', Meetup_Import\describe_job_status( $job ) );

		$this->assertSame( 2, $this->run_batches() );
		$this->assertSame( 'done', Meetup_Import\get_job( $this->site_id )['status'] );
		$this->assertSame( 25, $this->count_posts( Event::POST_TYPE ) );
	}

	/**
	 * A batch that dies partway is redone by the next request without duplicating anything.
	 */
	public function test_redone_batch_does_not_duplicate() {
		$this->fake_events( $this->many_events( 5 ) );

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		Meetup_Import\process_batch( $this->site_id );

		// What a request that died after writing the events, but before saving its cursor, leaves behind.
		$before = Meetup_Import\get_job( $this->site_id );
		Meetup_Import\import_events( $this->site_id, $before['data']['events'] );

		$this->run_batches();

		$this->assertSame( 'done', Meetup_Import\get_job( $this->site_id )['status'] );
		$this->assertSame( 5, $this->count_posts( Event::POST_TYPE ) );
	}

	/**
	 * Members are written `MEMBERS_PER_BATCH` per request, with their counts added up.
	 */
	public function test_members_are_batched() {
		$user_id = self::factory()->user->create( array( 'user_email' => 'match@example.org' ) );
		$members = array(
			array(
				'id'    => 'm0',
				'email' => 'match@example.org',
			),
		);

		for ( $i = 1; $i < Meetup_Import\MEMBERS_PER_BATCH + 50; $i++ ) {
			$members[] = array( 'id' => "m$i" );
		}

		$this->fake_events( array() );
		add_filter(
			'wcorg_meetup_import_pre_fetch_members',
			static function () use ( $members ) {
				return $members;
			}
		);

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, true, true );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );

		// Group details, organizers, then the first batch of members.
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\process_batch( $this->site_id );

		$this->assertSame( 'members', Meetup_Import\get_job( $this->site_id )['cursor']['step'] );

		$this->run_batches();

		$counts = Meetup_Import\get_job( $this->site_id )['results']['member_counts'];
		$this->assertSame( 'done', Meetup_Import\get_job( $this->site_id )['status'] );
		$this->assertSame( 1, $counts['join'] );
		$this->assertSame( Meetup_Import\MEMBERS_PER_BATCH + 49, $counts['no_email'] );
		$this->assertTrue( is_user_member_of_blog( $user_id, $this->site_id ) );
	}

	/**
	 * People are only fetched, previewed, and imported when matching is ticked.
	 */
	public function test_job_matches_people_only_when_asked() {
		list( $raw_organizers, $users ) = $this->setup_organizers();
		$fetched_members                = 0;

		$this->fake_events( array( $this->raw_event() ) );
		add_filter(
			'wcorg_meetup_import_pre_fetch_organizers',
			static function () use ( $raw_organizers ) {
				return $raw_organizers;
			}
		);
		add_filter(
			'wcorg_meetup_import_pre_fetch_members',
			static function () use ( &$fetched_members ) {
				++$fetched_members;
				return array();
			}
		);

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );
		$this->assertNull( Meetup_Import\get_job( $this->site_id )['plan']['organizer_counts'] );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();

		$this->assertSame( 0, $fetched_members );
		$this->assertFalse( is_user_member_of_blog( $users['organizer'], $this->site_id ) );

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, true, true );
		Meetup_Import\process_batch( $this->site_id );
		$this->assertSame( 2, Meetup_Import\get_job( $this->site_id )['plan']['organizer_counts']['added'] );
		$this->assertFalse( is_user_member_of_blog( $users['organizer'], $this->site_id ) );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();

		$this->assertSame( 1, $fetched_members );
		$this->assertSame( array( 'editor' ), ( new \WP_User( $users['organizer'], '', $this->site_id ) )->roles );
	}

	/**
	 * Meetup lists organizers as members too. One the import adds as an
	 * organizer is already in the group by the time members are imported, and
	 * the preview counts them the way the import will.
	 */
	public function test_preview_counts_joining_organizer_once() {
		list( $raw_organizers ) = $this->setup_organizers();

		$this->fake_events( array() );
		add_filter(
			'wcorg_meetup_import_pre_fetch_organizers',
			static function () use ( $raw_organizers ) {
				return $raw_organizers;
			}
		);
		add_filter(
			'wcorg_meetup_import_pre_fetch_members',
			static function () {
				return array(
					array(
						'id'    => 'l1',
						'email' => 'organizer@example.org',
					),
				);
			}
		);

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, true, true );
		Meetup_Import\process_batch( $this->site_id );

		$plan = Meetup_Import\get_job( $this->site_id )['plan'];

		$this->assertSame( 0, $plan['member_counts']['join'] );
		$this->assertSame( 1, $plan['member_counts']['already_member'] );

		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();

		$this->assertSame( $plan['member_counts'], Meetup_Import\get_job( $this->site_id )['results']['member_counts'] );
	}

	/**
	 * A site has one import in progress at a time, and other sites don't wait on it.
	 */
	public function test_start_refuses_only_for_the_same_site() {
		$this->fake_events( array() );
		$other = $this->create_other_site();

		Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );

		$this->assertSame( 'import_running', Meetup_Import\start_job( 'other-group', $this->site_id, false, false )->get_error_code() );
		$this->assertNotWPError( Meetup_Import\start_job( 'other-group', $other, false, false ) );

		// Once it's finished, the site can start a new one.
		$this->run_batches();
		Meetup_Import\confirm_job( $this->site_id, Meetup_Import\get_job( $this->site_id )['id'] );
		$this->run_batches();

		$this->assertNotWPError( Meetup_Import\start_job( 'other-group', $this->site_id, false, false ) );
	}

	/**
	 * Each request runs one batch and says how far along the import is, until the last one stops the screen.
	 */
	public function test_step_reports_progress() {
		$this->fake_events( $this->many_events( Meetup_Import\EVENTS_PER_BATCH * 2 + 5 ) );

		$job  = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		$step = Meetup_Import\run_step( $this->site_id );

		// The fetch ends with a preview, which waits for a person.
		$this->assertSame( 'ready', $step['status'] );
		$this->assertFalse( $step['running'] );

		Meetup_Import\confirm_job( $this->site_id, $job['id'] );

		$seen = array();

		do {
			$step   = Meetup_Import\run_step( $this->site_id );
			$seen[] = array( $step['done'], $step['total'] );
		} while ( $step['running'] );

		// Group details, then three batches of events.
		$this->assertSame( array( array( 1, 4 ), array( 2, 4 ), array( 3, 4 ), array( 0, 0 ) ), $seen );
		$this->assertSame( 'done', $step['status'] );
		$this->assertSame( 25, $this->count_posts( Event::POST_TYPE ) );
	}

	/**
	 * The progress bar counts batches, whichever step the import is on.
	 *
	 * @dataProvider data_batch_progress
	 *
	 * @param string $step         Cursor step.
	 * @param int    $offset       Cursor offset.
	 * @param bool   $match_people Whether people are imported.
	 * @param int[]  $expected     `[ done, total ]`.
	 */
	public function test_batch_progress( string $step, int $offset, bool $match_people, array $expected ) {
		$job = array(
			'status'        => 'importing',
			'match_people'  => $match_people,
			'match_members' => $match_people,
			'cursor'        => array(
				'step'   => $step,
				'offset' => $offset,
			),
			'data'         => array(
				'members' => array_fill( 0, Meetup_Import\MEMBERS_PER_BATCH + 50, array() ),
				'events'  => array_fill( 0, Meetup_Import\EVENTS_PER_BATCH * 2 + 5, array() ),
			),
		);

		$this->assertSame( $expected, Meetup_Import\batch_progress( $job ) );
	}

	/**
	 * Cursors, whether people are imported, and the progress for 250 members and 25 events.
	 */
	public function data_batch_progress(): array {
		return array(
			'group, no people'        => array( 'group', 0, false, array( 0, 4 ) ),
			'events, no people'       => array( 'events', 20, false, array( 3, 4 ) ),
			'organizers'              => array( 'organizers', 0, true, array( 1, 7 ) ),
			'second batch of members' => array( 'members', 200, true, array( 3, 7 ) ),
			'events, with people'     => array( 'events', 10, true, array( 5, 7 ) ),
		);
	}

	/**
	 * With members off, the progress bar has no members batches to count.
	 */
	public function test_batch_progress_members_off() {
		$job = array(
			'status'        => 'importing',
			'match_people'  => true,
			'match_members' => false,
			'cursor'        => array(
				'step'   => 'organizers',
				'offset' => 0,
			),
			'data'          => array(
				'members' => array(),
				'events'  => array_fill( 0, Meetup_Import\EVENTS_PER_BATCH * 2 + 5, array() ),
			),
		);

		// Group, organizers, three batches of events.
		$this->assertSame( array( 1, 5 ), Meetup_Import\batch_progress( $job ) );

		$job['cursor'] = array(
			'step'   => 'events',
			'offset' => 10,
		);

		$this->assertSame( array( 3, 5 ), Meetup_Import\batch_progress( $job ) );
	}

	/**
	 * Members are only brought over when the import asks for them (#2305),
	 * and bring the organizers' roles along, so ticking only the members box
	 * doesn't quietly do nothing (#2360).
	 */
	public function test_members_off_unless_asked() {
		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, true );

		$this->assertTrue( $job['match_people'] );
		$this->assertFalse( $job['match_members'] );

		Meetup_Import\cancel_job( $this->site_id );
		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false, true );

		$this->assertTrue( $job['match_people'] );
		$this->assertTrue( $job['match_members'] );

		Meetup_Import\cancel_job( $this->site_id );
		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, true, true );

		$this->assertTrue( $job['match_members'] );
	}

	/**
	 * With members off, "Match people" still gives Meetup organizers their
	 * role, and counts the members for the preview, but adds nobody else to
	 * the group (#2375).
	 */
	public function test_members_off_still_matches_organizers() {
		$organizer = self::factory()->user->create( array( 'user_email' => 'organizer@example.org' ) );
		$member    = self::factory()->user->create( array( 'user_email' => 'member@example.org' ) );
		$fetched   = false;

		$this->fake_events( array( $this->raw_event() ) );
		add_filter(
			'wcorg_meetup_import_pre_fetch_organizers',
			static function () {
				return array(
					array(
						'metadata' => array( 'role' => 'ORGANIZER' ),
						'node'     => array(
							'id'    => 'o1',
							'email' => 'organizer@example.org',
						),
					),
				);
			}
		);
		add_filter(
			'wcorg_meetup_import_pre_fetch_members',
			static function () use ( &$fetched ) {
				$fetched = true;

				return array(
					array(
						'id'    => 'm1',
						'email' => 'member@example.org',
					),
				);
			}
		);

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, true );
		Meetup_Import\process_batch( $this->site_id );

		$ready = Meetup_Import\get_job( $this->site_id );

		$this->assertTrue( $fetched, 'Members are fetched to be counted.' );
		$this->assertSame( 1, $ready['plan']['member_counts']['join'] );
		$this->assertSame( array(), $ready['data']['members'], 'Only the counts are kept.' );

		ob_start();
		Meetup_Import\render_job( $ready );
		$preview = ob_get_clean();

		$this->assertStringContainsString( '1 would join the group on the second import', $preview );
		$this->assertStringContainsString( 'This import doesn&#039;t add them.', $preview );

		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();

		$this->assertSame( 'done', Meetup_Import\get_job( $this->site_id )['status'] );
		$this->assertTrue( is_user_member_of_blog( $organizer, $this->site_id ) );
		$this->assertFalse( is_user_member_of_blog( $member, $this->site_id ) );
		$this->assertSame( array(), Meetup_Import\get_job( $this->site_id )['results']['member_counts'] );
	}

	/**
	 * A group's first import only brings its organizers in: hosts aren't
	 * credited, RSVPs aren't fetched, and nobody else joins the group before
	 * its members are told. The import after the wait, with the members, gives
	 * the events it published every host and RSVP (#2360).
	 */
	public function test_hosts_and_rsvps_wait_for_the_members() {
		list( $raw_organizers, $users ) = $this->setup_organizers();

		$host          = self::factory()->user->create( array( 'user_email' => 'host@example.org' ) );
		$rsvper        = self::factory()->user->create( array( 'user_email' => 'rsvper@example.org' ) );
		$fetched_rsvps = 0;

		$this->fake_events(
			array(
				$this->raw_event(
					array(
						'eventHosts' => array(
							array(
								'member' => array(
									'id'    => 'h1',
									'email' => 'host@example.org',
								),
							),
						),
					)
				),
			)
		);
		add_filter(
			'wcorg_meetup_import_pre_fetch_organizers',
			static function () use ( $raw_organizers ) {
				return $raw_organizers;
			}
		);
		add_filter( 'wcorg_meetup_import_pre_fetch_members', '__return_empty_array' );
		add_filter(
			'wcorg_meetup_import_pre_fetch_rsvps',
			static function () use ( &$fetched_rsvps ) {
				++$fetched_rsvps;

				return array(
					array(
						'status'      => 'YES',
						'guestsCount' => 0,
						'member'      => array( 'email' => 'rsvper@example.org' ),
					),
				);
			}
		);

		// First import: "Organizers" only.
		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, true );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();

		$post = $this->find_event( '315889305' );

		$this->assertSame( 'publish', $post->post_status );
		$this->assertSame( array( 'editor' ), ( new \WP_User( $users['organizer'], '', $this->site_id ) )->roles );
		$this->assertFalse( is_user_member_of_blog( $host, $this->site_id ) );
		$this->assertEmpty( $this->on_site( fn() => get_post_meta( $post->ID, \WordCamp\Groups\Frontend\Event_Hosts\META_KEY, true ) ) );
		$this->assertSame( 0, $fetched_rsvps );
		$this->assertNull( $this->rsvp_status( $post->ID, $rsvper ) );
		$this->assertSame( Meetup_Import\PEOPLE_NEVER_MATCHED, $this->on_site( fn() => get_post_meta( $post->ID, Meetup_Import\PEOPLE_MATCHED_META, true ) ) );

		// Second import, after the wait: members, which brings hosts and RSVPs.
		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false, true );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();

		$this->assertSame( 'done', Meetup_Import\get_job( $this->site_id )['status'] );
		$this->assertTrue( is_user_member_of_blog( $host, $this->site_id ) );
		$this->assertSame( array( $host ), array_map( 'intval', (array) $this->on_site( fn() => get_post_meta( $post->ID, \WordCamp\Groups\Frontend\Event_Hosts\META_KEY, true ) ) ) );
		$this->assertSame( 1, $fetched_rsvps );
		$this->assertSame( 'attending', $this->rsvp_status( $post->ID, $rsvper ) );
		$this->assertFalse( is_user_member_of_blog( $rsvper, $this->site_id ), 'RSVPing does not add anyone to the group.' );
	}

	/**
	 * An organizer hosting an event owns it from the group's first import, so
	 * an Event Organizer can edit it, as they could when the first import
	 * credited hosts. A later import never changes a published event's author
	 * (#2360).
	 */
	public function test_an_organizer_hosting_owns_the_event_from_the_first_import() {
		list( $raw_organizers, $users ) = $this->setup_organizers();

		$host = self::factory()->user->create( array( 'user_email' => 'host@example.org' ) );

		$this->fake_events(
			array(
				$this->raw_event(
					array(
						'eventHosts' => array(
							// Not an organizer, so not in the group yet: skipped, and not added.
							array(
								'member' => array(
									'id'    => 'h1',
									'email' => 'host@example.org',
								),
							),
							array(
								'member' => array(
									'id'    => 'h2',
									'email' => 'asst@example.org',
								),
							),
						),
					)
				),
			)
		);
		add_filter(
			'wcorg_meetup_import_pre_fetch_organizers',
			static function () use ( $raw_organizers ) {
				return $raw_organizers;
			}
		);
		add_filter( 'wcorg_meetup_import_pre_fetch_members', '__return_empty_array' );
		add_filter( 'wcorg_meetup_import_pre_fetch_rsvps', '__return_empty_array' );

		$can_edit = function ( int $user_id, int $post_id ): bool {
			return $this->on_site(
				static function () use ( $user_id, $post_id ) {
					wp_set_current_user( $user_id );
					$can = current_user_can( 'edit_post', $post_id );
					wp_set_current_user( 0 );

					return $can;
				}
			);
		};

		// First import: "Organizers" only.
		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, true );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();

		$post = $this->find_event( '315889305' );

		$this->assertSame( array( 'author' ), ( new \WP_User( $users['asst'], '', $this->site_id ) )->roles );
		$this->assertSame( $users['asst'], (int) $post->post_author );
		$this->assertTrue( $can_edit( $users['asst'], $post->ID ) );
		$this->assertFalse( is_user_member_of_blog( $host, $this->site_id ) );

		// Second import, after the wait: the author stays, the hosts come in.
		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false, true );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();

		$post = $this->find_event( '315889305' );

		$this->assertSame( $users['asst'], (int) $post->post_author );
		$this->assertTrue( $can_edit( $users['asst'], $post->ID ) );
		$this->assertSame( array( $host, $users['asst'] ), array_map( 'intval', (array) $this->on_site( fn() => get_post_meta( $post->ID, \WordCamp\Groups\Frontend\Event_Hosts\META_KEY, true ) ) ) );
	}

	/**
	 * Without the organizers, nobody is matched by email, not even a host
	 * already in the group: the event goes to the lead organizer.
	 */
	public function test_no_host_owns_the_event_without_the_organizers() {
		$host = self::factory()->user->create( array( 'user_email' => 'host@example.org' ) );
		add_user_to_blog( $this->site_id, $host, 'author' );

		$event = $this->raw_event( array( 'eventHosts' => array( array( 'member' => array( 'email' => 'host@example.org' ) ) ) ) );
		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $event ) ) );

		$this->assertNotSame( $host, (int) $this->find_event( '315889305' )->post_author );
	}

	/**
	 * A job left paused on its members step from before `match_members` goes
	 * on to the events without adding anyone.
	 */
	public function test_members_off_skips_a_paused_members_step() {
		$member = self::factory()->user->create( array( 'user_email' => 'member@example.org' ) );

		$this->fake_events( array( $this->raw_event() ) );
		add_filter(
			'wcorg_meetup_import_pre_fetch_members',
			static function () {
				return array(
					array(
						'id'    => 'm1',
						'email' => 'member@example.org',
					),
				);
			}
		);

		// A job from before `match_members`: members fetched, no such key.
		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, true, true );
		Meetup_Import\process_batch( $this->site_id );

		Meetup_Import\confirm_job( $this->site_id, $job['id'] );

		$stored = Meetup_Import\get_job( $this->site_id );
		unset( $stored['match_members'] );
		$stored['cursor'] = array(
			'step'   => 'members',
			'offset' => 0,
		);
		Meetup_Import\save_job( $stored );

		$this->run_batches();

		$this->assertSame( 'done', Meetup_Import\get_job( $this->site_id )['status'] );
		$this->assertFalse( is_user_member_of_blog( $member, $this->site_id ) );
		$this->assertNotNull( $this->find_event( '315889305' ) );
	}

	/**
	 * Members are their own checkbox, unticked, and say members must be told
	 * first. A previewed job's choice is kept when the form shows again.
	 */
	public function test_members_form_checkbox() {
		ob_start();
		Meetup_Import\render_start_form( array() );
		$fresh = ob_get_clean();

		ob_start();
		Meetup_Import\render_start_form( array( 'match_members' => true ) );
		$again = ob_get_clean();

		$this->assertStringContainsString( 'name="match_people"', $fresh );
		$this->assertMatchesRegularExpression( '/name="match_members" type="checkbox" value="1"\s*\/>/', $fresh );

		// In a row of its own, after the first import's options (#2360).
		$this->assertMatchesRegularExpression( '/name="match_people".*<\/tr>.*Second import.*name="match_members"/s', $fresh );
		$this->assertStringContainsString( 'Leave this off on a group&#039;s first import', $fresh );
		$this->assertStringContainsString( 'told on Meetup that they&#039;ll be added', $fresh );
		$this->assertMatchesRegularExpression( '/name="match_members" type="checkbox" value="1"\s*checked=\'checked\'/', $again );
	}

	/**
	 * A preview nobody imports stops blocking its site, and its Meetup data is dropped.
	 */
	public function test_unimported_preview_expires() {
		list( $raw_members ) = $this->setup_members();

		$this->fake_events( array( $this->raw_event() ) );
		add_filter(
			'wcorg_meetup_import_pre_fetch_members',
			static function () use ( $raw_members ) {
				return $raw_members;
			}
		);

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, true, true );
		Meetup_Import\process_batch( $this->site_id );
		$this->assertNotEmpty( Meetup_Import\get_job( $this->site_id )['data']['members'] );

		$this->age_job( $this->site_id, Meetup_Import\IDLE_TTL + 1 );

		$this->assertFalse( Meetup_Import\is_job_active( Meetup_Import\get_job( $this->site_id ) ) );
		$this->assertSame( 'job_not_ready', Meetup_Import\confirm_job( $this->site_id, $job['id'] )->get_error_code() );

		Meetup_Import\sweep_jobs();

		$expired = Meetup_Import\get_job( $this->site_id );
		$this->assertSame( 'expired', $expired['status'] );
		$this->assertArrayNotHasKey( 'data', $expired );
		$this->assertSame( 0, $this->count_posts( Event::POST_TYPE ) );
		$this->assertNotWPError( Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false ) );
	}

	/**
	 * An import that fails partway drops the Meetup data it held, member
	 * emails included, rather than keeping it for as long as the job is shown.
	 */
	public function test_failed_import_drops_fetched_data() {
		list( $raw_members ) = $this->setup_members();

		$this->fake_events( array( $this->raw_event() ) );
		add_filter(
			'wcorg_meetup_import_pre_fetch_members',
			static function () use ( $raw_members ) {
				return $raw_members;
			}
		);

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, true, true );
		Meetup_Import\process_batch( $this->site_id );
		$this->assertNotEmpty( Meetup_Import\get_job( $this->site_id )['data']['members'] );

		// The site is archived between the preview and the import.
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		update_blog_status( $this->site_id, 'archived', '1' );
		$this->run_batches();

		$failed = Meetup_Import\get_job( $this->site_id );

		$this->assertSame( 'failed', $failed['status'] );
		$this->assertArrayNotHasKey( 'data', $failed );
	}

	/**
	 * Finished jobs are deleted after a while.
	 */
	public function test_sweep_deletes_old_finished_jobs() {
		$this->fake_events( array() );

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();

		Meetup_Import\sweep_jobs();
		$this->assertSame( 'done', Meetup_Import\get_job( $this->site_id )['status'] );

		$this->age_job( $this->site_id, Meetup_Import\FINISHED_TTL + 1 );
		Meetup_Import\sweep_jobs();

		$this->assertSame( array(), Meetup_Import\get_job( $this->site_id ) );
	}

	/**
	 * When the sweep is next due on a site: false if it isn't scheduled there.
	 *
	 * @param int $site_id Site whose cron to check.
	 * @return int|false
	 */
	protected function sweep_scheduled( int $site_id ) {
		return Meetup_Import\with_site(
			$site_id,
			static function () {
				return wp_next_scheduled( Meetup_Import\SWEEP_HOOK );
			}
		);
	}

	/**
	 * An hourly sweep on the root site expires a job whose page nobody opens
	 * again, comes back if it goes missing, and stops once no job is left.
	 */
	public function test_sweep_runs_hourly_on_root_site_while_jobs_exist() {
		$this->fake_events( array() );
		Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );

		$this->assertNotFalse( $this->sweep_scheduled( GROUPS_ROOT_BLOG_ID ) );
		$this->assertFalse( $this->sweep_scheduled( $this->site_id ) );

		$this->age_job( $this->site_id, Meetup_Import\IDLE_TTL + 1 );
		do_action( Meetup_Import\SWEEP_HOOK );

		$this->assertSame( 'expired', Meetup_Import\get_job( $this->site_id )['status'] );

		// Lost, e.g. when two requests write the root site's `cron` option at once.
		Meetup_Import\with_site(
			GROUPS_ROOT_BLOG_ID,
			static function () {
				wp_clear_scheduled_hook( Meetup_Import\SWEEP_HOOK );
			}
		);
		Meetup_Import\sweep_jobs();

		$this->assertNotFalse( $this->sweep_scheduled( GROUPS_ROOT_BLOG_ID ) );

		$this->age_job( $this->site_id, Meetup_Import\FINISHED_TTL + 1 );
		do_action( Meetup_Import\SWEEP_HOOK );

		$this->assertSame( array(), Meetup_Import\get_job( $this->site_id ) );
		$this->assertFalse( $this->sweep_scheduled( GROUPS_ROOT_BLOG_ID ) );
	}

	/**
	 * An import whose screen nobody opens again expires partway, keeping what it wrote and dropping its Meetup data.
	 */
	public function test_abandoned_import_expires() {
		$this->fake_events( $this->many_events( Meetup_Import\EVENTS_PER_BATCH * 2 ) );

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\process_batch( $this->site_id );

		$this->age_job( $this->site_id, Meetup_Import\IDLE_TTL + 1 );

		// Opening the screen again a day later doesn't carry on.
		$step    = Meetup_Import\run_step( $this->site_id );
		$expired = Meetup_Import\get_job( $this->site_id );

		$this->assertFalse( $step['running'] );
		$this->assertSame( 'expired', $expired['status'] );
		$this->assertArrayNotHasKey( 'data', $expired );
		$this->assertStringContainsString( 'stopped partway', Meetup_Import\describe_job_status( $expired ) );
		$this->assertSame( Meetup_Import\EVENTS_PER_BATCH, $this->count_posts( Event::POST_TYPE ) );
		$this->assertNotWPError( Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false ) );
	}

	/**
	 * Renewing the lock keeps it for this request, with a new expiry.
	 */
	public function test_lock_is_renewed() {
		$this->assertTrue( Meetup_Import\acquire_lock() );
		$first = Meetup_Import\held_lock();

		$this->assertTrue( Meetup_Import\extend_lock() );
		$this->assertNotSame( $first, Meetup_Import\held_lock() );
		$this->assertFalse( Meetup_Import\acquire_lock() );
	}

	/**
	 * A batch whose lock was taken over stops, and leaves the batch to the request that holds it.
	 */
	public function test_batch_stops_when_lock_is_taken_over() {
		global $wpdb;

		$this->fake_events( $this->many_events( 5 ) );

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		Meetup_Import\process_batch( $this->site_id );

		// Once the first event is in, another request takes the lock over, as it
		// would if this one had held it past `LOCK_TIMEOUT`.
		$take_over = static function ( $post_id, $post ) use ( $wpdb ) {
			if ( Event::POST_TYPE === $post->post_type ) {
				$wpdb->update(
					Meetup_Import\lock_table(),
					array( 'option_value' => ( time() + Meetup_Import\LOCK_TIMEOUT ) . ':another-run' ),
					array( 'option_name' => Meetup_Import\LOCK_OPTION )
				);
			}
		};

		add_action( 'wp_insert_post', $take_over, 10, 2 );

		try {
			Meetup_Import\process_batch( $this->site_id );
		} finally {
			remove_action( 'wp_insert_post', $take_over, 10 );
		}

		$this->assertSame( 1, $this->count_posts( Event::POST_TYPE ) );
		$this->assertSame( 0, Meetup_Import\get_job( $this->site_id )['cursor']['offset'] );
		$this->assertSame( '', Meetup_Import\held_lock() );
	}

	/**
	 * Only the preview someone is looking at can be confirmed, and only once it's ready.
	 */
	public function test_confirm_needs_the_current_ready_job() {
		$this->fake_events( array() );
		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );

		$this->assertSame( 'job_not_ready', Meetup_Import\confirm_job( $this->site_id, $job['id'] )->get_error_code() );

		Meetup_Import\process_batch( $this->site_id );

		$this->assertSame( 'job_not_ready', Meetup_Import\confirm_job( $this->site_id, 'some-other-job' )->get_error_code() );
		$this->assertNotWPError( Meetup_Import\confirm_job( $this->site_id, $job['id'] ) );
	}

	/**
	 * A request that can't take the lock leaves the job alone, and tells the screen to ask again shortly.
	 */
	public function test_batch_waits_for_lock() {
		$this->fake_events( array( $this->raw_event() ) );
		Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );

		$this->assertTrue( Meetup_Import\acquire_lock() );
		$held = Meetup_Import\held_lock();
		Meetup_Import\held_lock( '' ); // Pretend another process holds it.

		$step = Meetup_Import\run_step( $this->site_id );

		$this->assertSame( 'fetching', Meetup_Import\get_job( $this->site_id )['status'] );
		$this->assertTrue( $step['running'] );
		$this->assertSame( Meetup_Import\BUSY_RETRY_SECONDS, $step['retry_after'] );

		Meetup_Import\held_lock( $held );
		Meetup_Import\release_lock();
	}

	/**
	 * Each request gives the lock back when it's done.
	 */
	public function test_batch_releases_lock() {
		$this->fake_events( array() );
		Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );

		Meetup_Import\process_batch( $this->site_id );

		$this->assertTrue( Meetup_Import\acquire_lock() );
	}

	/**
	 * A request that crashes keeps the job running and frees the lock, so the next request retries it.
	 */
	public function test_crashed_batch_is_retried() {
		add_filter(
			'wcorg_meetup_import_pre_fetch',
			static function () {
				throw new \Exception( 'Boom' );
			}
		);

		Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );

		$this->assertTrue( Meetup_Import\run_step( $this->site_id )['running'] );
		$this->assertSame( 'fetching', Meetup_Import\get_job( $this->site_id )['status'] );
		$this->assertTrue( Meetup_Import\acquire_lock() );
	}

	/**
	 * A fetch that fails ends the job with the reason, and stops the screen.
	 */
	public function test_failed_fetch_fails_job() {
		add_filter(
			'wcorg_meetup_import_pre_fetch',
			static function () {
				return new \WP_Error( 'meetup_group_not_found', 'Meetup did not return that group.' );
			}
		);

		Meetup_Import\start_job( 'not-a-group', $this->site_id, false, false );

		$this->assertFalse( Meetup_Import\run_step( $this->site_id )['running'] );

		$job = Meetup_Import\get_job( $this->site_id );
		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( 'Meetup did not return that group.', $job['error'] );
	}

	/**
	 * A batch that was running when someone cancelled doesn't bring the job back.
	 */
	public function test_cancelled_job_stays_cancelled() {
		$this->fake_events( $this->many_events( 15 ) );

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );

		$in_flight = Meetup_Import\get_job( $this->site_id );
		Meetup_Import\cancel_job( $this->site_id );

		$this->assertFalse( Meetup_Import\save_job( $in_flight ) );
		$this->assertSame( array(), Meetup_Import\get_job( $this->site_id ) );

		// A screen still open on it finds nothing to do, and stops.
		$this->assertSame( 1, $this->run_batches() );
		$this->assertSame( 0, $this->count_posts( Event::POST_TYPE ) );
	}

	/**
	 * A site's import page runs its job; the list of every import doesn't.
	 */
	public function test_render_runs_job_from_its_page() {
		$GLOBALS['super_admins'] = array( 'meetupimporter' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( self::factory()->user->create( array( 'user_login' => 'meetupimporter' ) ) );

		$this->fake_events( array() );
		Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );

		$render = static function ( int $site_id ): string {
			if ( $site_id ) {
				$_GET['site_id'] = (string) $site_id;
			}

			try {
				ob_start();
				Meetup_Import\render_admin_page();
				return ob_get_clean();
			} finally {
				unset( $_GET['site_id'] );
			}
		};

		try {
			$list = $render( 0 );
			$page = $render( $this->site_id );
		} finally {
			unset( $GLOBALS['super_admins'] );
		}

		$this->assertStringNotContainsString( 'wporg-meetup-import-loop', $list );
		$this->assertStringContainsString( 'id="wporg-meetup-import-loop"', $page );
		$this->assertStringContainsString( Meetup_Import\STEP_ACTION, $page );
		$this->assertStringContainsString( 'Fetching the group from Meetup', $page );
		$this->assertStringContainsString( 'id="wporg-meetup-import-eta"', $page );
		$this->assertStringContainsString( 'data-eta-minutes="About %d minutes left."', $page );
	}

	/**
	 * The screen's request runs a batch and answers with JSON.
	 */
	public function test_step_handler_runs_a_batch() {
		$GLOBALS['super_admins'] = array( 'meetupimporter' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( self::factory()->user->create( array( 'user_login' => 'meetupimporter' ) ) );

		$this->fake_events( array() );
		Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );

		$_POST['site_id']        = (string) $this->site_id;
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( Meetup_Import\STEP_ACTION );
		$this->as_ajax_request();
		ob_start();

		try {
			Meetup_Import\handle_step();
		} catch ( WPDieException $e ) {
			// `wp_send_json()` ends the request.
			unset( $e );
		} finally {
			$output = ob_get_clean();
			unset( $GLOBALS['super_admins'], $_POST['site_id'], $_REQUEST['_ajax_nonce'] );
		}

		$response = json_decode( $output, true );

		$this->assertTrue( $response['success'] );
		$this->assertSame( 'ready', $response['data']['status'] );
		$this->assertFalse( $response['data']['running'] );
	}

	/**
	 * Every admin-post handler checks the capability.
	 *
	 * @dataProvider data_handlers
	 *
	 * @param string $handler Handler function name.
	 * @param string $action  Its nonce action.
	 */
	public function test_handlers_require_manage_sites( string $handler, string $action ) {
		$user_id = self::factory()->user->create();
		add_user_to_blog( $this->site_id, $user_id, 'administrator' );
		wp_set_current_user( $user_id );

		// A valid nonce, so the capability check is the only thing that can
		// stop the request; a redirect means it got past it.
		$_REQUEST['_wpnonce'] = wp_create_nonce( $action );

		// Outside an AJAX request, the step handler's `wp_send_json()` exits
		// outright, so getting past the check would end the test run unnoticed.
		if ( 'handle_step' === $handler ) {
			$this->as_ajax_request();
		}

		try {
			$location = $this->catch_redirect( 'WordCamp\Groups\Meetup_Import\\' . $handler );
			$this->fail( "The handler redirected to $location instead of refusing." );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		} finally {
			unset( $_REQUEST['_wpnonce'] );
		}
	}

	/**
	 * Every admin-post handler refuses a request without a valid nonce, even from a network admin.
	 *
	 * @dataProvider data_handlers
	 *
	 * @param string $handler Handler function name.
	 * @param string $action  Its nonce action.
	 */
	public function test_handlers_require_nonce( string $handler, string $action ) {
		$GLOBALS['super_admins'] = array( 'meetupimporter' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( self::factory()->user->create( array( 'user_login' => 'meetupimporter' ) ) );

		$_REQUEST['_wpnonce'] = wp_create_nonce( 'some-other-action' );

		// Outside an AJAX request, a failed `check_ajax_referer()` exits outright.
		if ( 'handle_step' === $handler ) {
			$this->as_ajax_request();
		}

		try {
			$location = $this->catch_redirect( 'WordCamp\Groups\Meetup_Import\\' . $handler );
			$this->fail( "The handler redirected to $location without a valid nonce." );
		} catch ( WPDieException $e ) {
			$this->assertStringNotContainsString( 'not allowed', $e->getMessage() );

			// The step handler answers through `wp_die()` either way, so only
			// the nonce failure's own `-1` shows the check stopped it.
			if ( 'handle_step' === $handler ) {
				$this->assertSame( '-1', $e->getMessage() );
			}
		} finally {
			unset( $GLOBALS['super_admins'], $_REQUEST['_wpnonce'] );
		}

		$this->assertSame( array(), Meetup_Import\get_jobs() );
	}

	/**
	 * Inputs for the handler tests: function, and its nonce action.
	 */
	public function data_handlers(): array {
		return array(
			'start'   => array( 'handle_start', Meetup_Import\START_ACTION ),
			'confirm' => array( 'handle_confirm', Meetup_Import\CONFIRM_ACTION ),
			'cancel'  => array( 'handle_cancel', Meetup_Import\CANCEL_ACTION ),
			'step'    => array( 'handle_step', Meetup_Import\STEP_ACTION ),
			'welcome' => array( 'Welcome_Email\handle_send', Welcome_Email\SEND_ACTION ),
		);
	}

	/**
	 * The Preview button queues a job and sends the browser back to the screen.
	 */
	public function test_handle_start_queues_job() {
		$GLOBALS['super_admins'] = array( 'meetupimporter' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( self::factory()->user->create( array( 'user_login' => 'meetupimporter' ) ) );

		$_POST['meetup_group']  = 'https://www.meetup.com/wma-wordpress-meetup/events/1/';
		$_POST['site_id']       = (string) $this->site_id;
		$_POST['match_people']  = '1';
		$_POST['match_members'] = '1';
		$_REQUEST['_wpnonce']   = wp_create_nonce( Meetup_Import\START_ACTION );

		try {
			$location = $this->catch_redirect( 'WordCamp\Groups\Meetup_Import\handle_start' );
		} finally {
			unset( $GLOBALS['super_admins'], $_POST['meetup_group'], $_POST['site_id'], $_POST['match_people'], $_POST['match_members'], $_REQUEST['_wpnonce'] );
		}

		$job = Meetup_Import\get_job( $this->site_id );

		$this->assertStringContainsString( 'notice=queued', $location );
		$this->assertSame( 'fetching', $job['status'] );
		$this->assertSame( 'wma-wordpress-meetup', $job['urlname'] );
		$this->assertTrue( $job['match_people'] );
		$this->assertTrue( $job['match_members'] );
		$this->assertFalse( $job['include_past'] );
	}

	/**
	 * Past events are recognized from the raw status, not the client's rewritten one.
	 *
	 * `Meetup_Client::get_group_events()` reports past events as "upcoming";
	 * the importer asks for Meetup's own value as `meetupStatus`.
	 */
	public function test_past_status_survives_client_rewrite() {
		$client_shaped = $this->raw_past_event(
			array(
				'status'       => 'upcoming',
				'meetupStatus' => 'PAST',
			)
		);

		$this->assertTrue( Meetup_Import\normalize_event( $client_shaped )['is_past'] );
		$upcoming = $this->raw_event(
			array(
				'status'       => 'upcoming',
				'meetupStatus' => 'ACTIVE',
			)
		);

		$this->assertFalse( Meetup_Import\normalize_event( $upcoming )['is_past'] );

		$this->fake_events( array( $upcoming, $client_shaped ) );

		$this->assertCount( 1, Meetup_Import\fetch_group_events( 'wma-wordpress-meetup' ) );
		$this->assertCount( 2, Meetup_Import\fetch_group_events( 'wma-wordpress-meetup', true ) );

		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $client_shaped ) ) );
		$this->assertSame( 'publish', $this->find_event( '300000001' )->post_status );
	}

	/**
	 * An imported description opens in the event editor, rather than as an empty one.
	 */
	public function test_description_loads_in_editor() {
		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_event() ) ) );

		$post   = $this->find_event( '315889305' );
		$loaded = $this->on_site(
			static function () use ( $post ) {
				return \WordCamp\Groups\Frontend\Defaults\extract_description_blocks( $post->ID );
			}
		);

		$this->assertStringContainsString( 'Bring a project.', $loaded );
		$this->assertStringContainsString( 'How to find us: Room E103', $loaded );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $loaded );
	}

	/**
	 * Meetup returns descriptions as Markdown, which the import converts
	 * rather than showing `**bold**` and `[links](...)` as typed (#2332).
	 */
	public function test_event_description_markdown_is_converted() {
		$event = Meetup_Import\normalize_event(
			$this->raw_event(
				array(
					'description' => "Come join us at **The Venue** to connect.\n\n## Agenda\n\n- Talks\n- Networking\n\nRSVP on [our site](https://example.com/rsvp).",
				)
			)
		);

		$this->assertStringContainsString( '<strong>The Venue</strong>', $event['description'] );
		$this->assertStringContainsString( '<h2 class="wp-block-heading">Agenda</h2>', $event['description'] );
		$this->assertStringContainsString( '<!-- wp:list -->', $event['description'] );
		$this->assertStringContainsString( '<li>Talks</li>', $event['description'] );
		$this->assertStringContainsString( '<a href="https://example.com/rsvp">our site</a>', $event['description'] );
		$this->assertStringContainsString( 'How to find us: Room E103', $event['description'] );
		$this->assertStringNotContainsString( '**', $event['description'] );
		$this->assertStringNotContainsString( '](', $event['description'] );
	}

	/**
	 * The group description on the About page is converted too.
	 */
	public function test_group_description_markdown_is_converted() {
		$group = Meetup_Import\normalize_group(
			$this->raw_group( array( 'description' => "We're **local** WordPress users.\n\n- Monthly meetups\n- [Slack](https://example.com/slack)" ) )
		);

		$this->assertStringContainsString( '<strong>local</strong>', $group['description'] );
		$this->assertStringContainsString( '<li>Monthly meetups</li>', $group['description'] );
		$this->assertStringContainsString( '<a href="https://example.com/slack">Slack</a>', $group['description'] );
	}

	/**
	 * Descriptions without Markdown come out as before, so a rerun doesn't
	 * see every earlier import as needing a fix.
	 */
	public function test_plain_description_unchanged_by_markdown() {
		$event = Meetup_Import\normalize_event( $this->raw_event() );
		$group = Meetup_Import\normalize_group( $this->raw_group() );

		$this->assertSame( $event['legacy_html'], $event['description'] );
		$this->assertSame( $group['legacy_html'], $group['description'] );
	}

	/**
	 * Script tags in Meetup's description are still stripped after converting.
	 */
	public function test_markdown_description_is_still_sanitized() {
		$event = Meetup_Import\normalize_event(
			$this->raw_event( array( 'description' => "**Hi**\n\n<script>alert(1)</script>\n\n[x](javascript:alert(1))" ) )
		);

		$this->assertStringNotContainsString( '<script', $event['description'] );
		$this->assertStringNotContainsString( 'javascript:', $event['description'] );
	}

	/**
	 * Imports the event the way imports before #2332 did, Markdown as typed.
	 *
	 * @param array $event Normalized event.
	 */
	private function import_unconverted( array $event ): void {
		$event['description'] = $event['legacy_html'];

		Meetup_Import\import_events( $this->site_id, array( $event ) );
	}

	/**
	 * A published event an earlier import left with raw Markdown is fixed by
	 * a rerun, and is then left alone again.
	 */
	public function test_rerun_fixes_markdown_in_published_event() {
		$event = Meetup_Import\normalize_event( $this->raw_past_event( array( 'description' => 'Come join us at **The Venue** to connect.' ) ) );

		$this->import_unconverted( $event );

		$post = $this->find_event( '300000001' );
		$this->assertSame( 'publish', $post->post_status );
		$this->assertStringContainsString( '**The Venue**', $post->post_content );

		$this->assertSame( 'reformat', Meetup_Import\plan_events( $this->site_id, array( $event ) )[0]['status'] );
		$this->assertSame( 'reformatted', Meetup_Import\import_events( $this->site_id, array( $event ) )[0]['status'] );

		$after = $this->find_event( '300000001' );
		$this->assertStringContainsString( '<strong>The Venue</strong>', $after->post_content );
		$this->assertSame( 'publish', $after->post_status );
		$this->assertFalse(
			$this->on_site(
				static function () use ( $after ) {
					return Meetup_Import\is_edited_since_import( $after );
				}
			)
		);

		$this->assertSame( 'skip', Meetup_Import\plan_events( $this->site_id, array( $event ) )[0]['status'] );
		$this->assertSame( 'skipped', Meetup_Import\import_events( $this->site_id, array( $event ) )[0]['status'] );
	}

	/**
	 * An event edited on the site since the import is the organizer's, even
	 * if it still has Markdown in it.
	 */
	public function test_rerun_leaves_edited_published_event_markdown_alone() {
		$event = Meetup_Import\normalize_event( $this->raw_past_event( array( 'description' => 'Come join us at **The Venue**.' ) ) );

		$this->import_unconverted( $event );
		$post = $this->find_event( '300000001' );

		$this->on_site(
			static function () use ( $post ) {
				// One second on, so the modified date differs from the import's.
				$modified = gmdate( 'Y-m-d H:i:s', strtotime( $post->post_modified_gmt ) + 1 );

				$GLOBALS['wpdb']->update(
					$GLOBALS['wpdb']->posts,
					array(
						'post_content'      => $post->post_content . "\n<!-- wp:paragraph -->\n<p>Edited.</p>\n<!-- /wp:paragraph -->",
						'post_modified_gmt' => $modified,
					),
					array( 'ID' => $post->ID )
				);
				clean_post_cache( $post->ID );
			}
		);

		$this->assertSame( 'skipped', Meetup_Import\import_events( $this->site_id, array( $event ) )[0]['status'] );
		$this->assertStringContainsString( '**The Venue**', $this->find_event( '300000001' )->post_content );
	}

	/**
	 * A published event whose Meetup description has changed since is left
	 * alone: only what the old import wrote is fixed, nothing is refreshed.
	 */
	public function test_rerun_leaves_published_event_with_changed_meetup_description() {
		$this->import_unconverted( Meetup_Import\normalize_event( $this->raw_past_event( array( 'description' => 'Old **text**.' ) ) ) );

		$changed = Meetup_Import\normalize_event( $this->raw_past_event( array( 'description' => 'New **text**.' ) ) );

		$this->assertSame( 'skipped', Meetup_Import\import_events( $this->site_id, array( $changed ) )[0]['status'] );
		$this->assertStringContainsString( 'Old **text**.', $this->find_event( '300000001' )->post_content );
	}

	/**
	 * An imported description with headings, lists, quotes, and separators opens in the editor without losing markup.
	 */
	public function test_rich_description_blocks_load_in_editor() {
		$raw = $this->raw_event(
			array(
				'description' => "Welcome!\n\n<h2>Agenda</h2>\n<ul><li>Talk 1<ul><li>Sub 1</li><li>Sub 2</li></ul></li><li>Talk 2</li></ul>\n<hr>\n<blockquote>Note this</blockquote>\n<pre>console.log(\"hello\");</pre>",
			)
		);

		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $raw ) ) );

		$post   = $this->find_event( '315889305' );
		$loaded = $this->on_site(
			static function () use ( $post ) {
				return \WordCamp\Groups\Frontend\Defaults\extract_description_blocks( $post->ID );
			}
		);

		$this->assertStringContainsString( '<!-- wp:heading -->', $loaded );
		$this->assertStringContainsString( '<h2 class="wp-block-heading">Agenda</h2>', $loaded );
		$this->assertStringContainsString( '<!-- wp:list -->', $loaded );
		$this->assertStringContainsString( '<ul class="wp-block-list">', $loaded );
		$this->assertStringContainsString( '<!-- wp:list-item -->', $loaded );
		$this->assertStringContainsString( 'Talk 1', $loaded );
		$this->assertStringContainsString( 'Sub 1', $loaded );
		$this->assertStringContainsString( 'Sub 2', $loaded );
		$this->assertStringContainsString( 'Talk 2', $loaded );
		$this->assertStringContainsString( '<!-- wp:separator -->', $loaded );
		$this->assertStringContainsString( '<hr class="wp-block-separator has-alpha-channel-opacity"', $loaded );
		$this->assertStringContainsString( '<!-- wp:quote -->', $loaded );
		$this->assertStringContainsString( '<blockquote class="wp-block-quote">', $loaded );
		$this->assertStringContainsString( 'Note this', $loaded );
		$this->assertStringContainsString( '<!-- wp:code -->', $loaded );
		$this->assertStringContainsString( '<pre class="wp-block-code"><code>console.log("hello");</code></pre>', $loaded );

		$blocks     = parse_blocks( $loaded );
		$list_block = null;
		foreach ( $blocks as $block ) {
			if ( 'core/list' === $block['blockName'] ) {
				$list_block = $block;
				break;
			}
		}

		$this->assertNotNull( $list_block );
		$this->assertSame( 'core/list-item', $list_block['innerBlocks'][0]['blockName'] );
		$this->assertCount( 1, $list_block['innerBlocks'][0]['innerBlocks'] );
		$this->assertSame( 'core/list', $list_block['innerBlocks'][0]['innerBlocks'][0]['blockName'] );
		$this->assertCount( 2, $list_block['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'] );
		$this->assertSame( 'core/list-item', $list_block['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][0]['blockName'] );
		$this->assertSame( 'core/list-item', $list_block['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'][1]['blockName'] );
	}

	/**
	 * Loose block-level elements like table or div are not wrapped inside paragraph tags.
	 */
	public function test_to_paragraph_blocks_preserves_block_containers() {
		$html   = "<table><tr><td>Cell</td></tr></table>\n<div>Container</div>";
		$result = Meetup_Import\to_paragraph_blocks( $html );

		$this->assertStringNotContainsString( '<p><table>', $result );
		$this->assertStringNotContainsString( '<p><div>', $result );
		$this->assertStringContainsString( '<table><tr><td>Cell</td></tr></table>', $result );
		$this->assertStringContainsString( '<div>Container</div>', $result );
	}

	/**
	 * A draft the organizer has edited since the import is left alone by reruns.
	 */
	public function test_edited_draft_is_kept() {
		add_filter( 'wcorg_meetup_import_publish_upcoming', '__return_false' );

		$events = array( Meetup_Import\normalize_event( $this->raw_event() ) );
		Meetup_Import\import_events( $this->site_id, $events );

		$post = $this->find_event( '315889305' );

		// The organizer edits the draft a while later.
		$this->on_site(
			static function () use ( $post ) {
				wp_update_post(
					array(
						'ID'                => $post->ID,
						'post_title'        => 'Organizer title',
						'post_modified'     => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
						'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
					)
				);
				global $wpdb;
				$wpdb->update(
					$wpdb->posts,
					array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ),
					array( 'ID' => $post->ID )
				);
				clean_post_cache( $post->ID );
			}
		);

		$this->assertSame( 'keep', Meetup_Import\plan_events( $this->site_id, $events )[0]['status'] );

		$results = Meetup_Import\import_events( $this->site_id, $events );

		$this->assertSame( 'kept', $results[0]['status'] );
		$this->assertSame( 'Organizer title', $this->find_event( '315889305' )->post_title );
	}

	/**
	 * A refresh that dies partway isn't mistaken for an organizer's edit: the next run finishes it.
	 */
	public function test_interrupted_refresh_is_redone() {
		add_filter( 'wcorg_meetup_import_publish_upcoming', '__return_false' );

		$events = array( Meetup_Import\normalize_event( $this->raw_event() ) );
		Meetup_Import\import_events( $this->site_id, $events, true );

		$post = $this->find_event( '315889305' );

		// Imported an hour ago, so refreshing it changes `post_modified_gmt`.
		$this->on_site(
			static function () use ( $post ) {
				global $wpdb;

				$earlier = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
				$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $earlier ), array( 'ID' => $post->ID ) );
				update_post_meta( $post->ID, Meetup_Import\IMPORTED_MODIFIED_META, $earlier );
				clean_post_cache( $post->ID );
			}
		);

		// The refresh dies after updating the post, while fetching RSVPs.
		$crash = static function () {
			throw new \RuntimeException( 'Killed' );
		};

		add_filter( 'wcorg_meetup_import_pre_fetch_rsvps', $crash, 20 );

		try {
			Meetup_Import\import_events( $this->site_id, $events, true );
			$this->fail( 'The refresh should have died.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Killed', $e->getMessage() );
		} finally {
			remove_filter( 'wcorg_meetup_import_pre_fetch_rsvps', $crash, 20 );
		}

		$this->assertSame( 'update', Meetup_Import\plan_events( $this->site_id, $events )[0]['status'] );
		$this->assertSame( 'updated', Meetup_Import\import_events( $this->site_id, $events, true )[0]['status'] );
	}

	/**
	 * Refreshing a draft keeps the meeting link the organizer added.
	 */
	public function test_refresh_keeps_meeting_link() {
		add_filter( 'wcorg_meetup_import_publish_upcoming', '__return_false' );

		$events = array( Meetup_Import\normalize_event( $this->raw_event( array( 'eventType' => 'ONLINE' ) ) ) );
		Meetup_Import\import_events( $this->site_id, $events );

		$post = $this->find_event( '315889305' );
		$this->on_site(
			static function () use ( $post ) {
				update_post_meta( $post->ID, 'gatherpress_online_event_link', 'https://meet.example.org/wp' );
			}
		);

		$results = Meetup_Import\import_events( $this->site_id, $events );

		$this->assertSame( 'updated', $results[0]['status'] );
		$this->assertSame(
			'https://meet.example.org/wp',
			$this->on_site(
				static function () use ( $post ) {
					return get_post_meta( $post->ID, 'gatherpress_online_event_link', true );
				}
			)
		);
	}

	/**
	 * Someone who left after an import isn't added back as an organizer or a host.
	 */
	public function test_departed_member_not_re_added_by_other_steps() {
		list( $raw, $users ) = $this->setup_members();

		Meetup_Import\import_members( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_member', $raw ) );
		remove_user_from_blog( $users['match'], $this->site_id );

		$counts = Meetup_Import\import_organizers(
			$this->site_id,
			array(
				Meetup_Import\normalize_organizer(
					array(
						'metadata' => array( 'role' => 'COORGANIZER' ),
						'node'     => array(
							'id'    => 'l1',
							'email' => 'match@example.org',
						),
					)
				),
			)
		);

		$this->assertSame( 1, $counts['left'] );
		$this->assertFalse( is_user_member_of_blog( $users['match'], $this->site_id ) );

		$event = $this->raw_event( array( 'eventHosts' => array( array( 'member' => array( 'email' => 'match@example.org' ) ) ) ) );
		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $event ) ), true );

		$post = $this->find_event( '315889305' );
		$this->assertFalse( is_user_member_of_blog( $users['match'], $this->site_id ) );
		$this->assertSame(
			'',
			$this->on_site(
				static function () use ( $post ) {
					return get_post_meta( $post->ID, \WordCamp\Groups\Frontend\Event_Hosts\META_KEY, true );
				}
			)
		);
	}

	/**
	 * A batch holding a stale copy can't overwrite a job started after a cancel.
	 */
	public function test_stale_save_cannot_overwrite_replacement() {
		$this->fake_events( array() );

		Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		$stale = Meetup_Import\get_job( $this->site_id );

		Meetup_Import\cancel_job( $this->site_id );
		$replacement = Meetup_Import\start_job( 'other-group', $this->site_id, false, false );

		$stale['status'] = 'importing';

		$this->assertFalse( Meetup_Import\save_job( $stale ) );
		$this->assertSame( $replacement['id'], Meetup_Import\get_job( $this->site_id )['id'] );
		$this->assertSame( 'other-group', Meetup_Import\get_job( $this->site_id )['urlname'] );
		$this->assertSame( 'fetching', Meetup_Import\get_job( $this->site_id )['status'] );
	}

	/**
	 * Saving the current job does write it.
	 */
	public function test_save_job_writes_current_job() {
		$this->fake_events( array() );
		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );

		$job['status'] = 'failed';
		$job['error']  = 'Test';

		$this->assertTrue( Meetup_Import\save_job( $job ) );
		$this->assertSame( 'failed', Meetup_Import\get_job( $this->site_id )['status'] );
	}

	/**
	 * The About page the import filled is left alone by the next import.
	 */
	public function test_rerun_keeps_imported_about_page() {
		$about_id = $this->seed_about_page();
		$group    = Meetup_Import\normalize_group( $this->raw_group() );

		$this->assertSame( 'set', Meetup_Import\import_group( $this->site_id, $group )['about'] );

		$changed = Meetup_Import\normalize_group( $this->raw_group( array( 'description' => 'A different description.' ) ) );
		$this->assertSame( 'kept', Meetup_Import\import_group( $this->site_id, $changed )['about'] );

		$this->assertStringNotContainsString(
			'A different description.',
			$this->on_site(
				static function () use ( $about_id ) {
					return get_post( $about_id )->post_content;
				}
			)
		);
	}

	/**
	 * An About page an earlier import filled with raw Markdown is fixed by a
	 * rerun, while one edited since is left alone.
	 */
	public function test_rerun_fixes_markdown_in_imported_about_page() {
		$about_id = $this->seed_about_page();
		$group    = Meetup_Import\normalize_group( $this->raw_group( array( 'description' => "We're **local** WordPress users." ) ) );

		$unconverted                = $group;
		$unconverted['description'] = $group['legacy_html'];
		$this->assertSame( 'set', Meetup_Import\import_group( $this->site_id, $unconverted )['about'] );

		$content = function () use ( $about_id ) {
			return $this->on_site(
				static function () use ( $about_id ) {
					return get_post( $about_id )->post_content;
				}
			);
		};
		$this->assertStringContainsString( '**local**', $content() );

		$this->assertSame( 'fixed', Meetup_Import\plan_group( $this->site_id, $group )['about'] );
		$this->assertSame( 'fixed', Meetup_Import\import_group( $this->site_id, $group )['about'] );
		$this->assertStringContainsString( '<strong>local</strong>', $content() );

		// Fixed once, it's kept like any imported About page.
		$this->assertSame( 'kept', Meetup_Import\import_group( $this->site_id, $group )['about'] );
	}

	/**
	 * An About page an organizer edited keeps their text, Markdown or not.
	 */
	public function test_rerun_keeps_edited_about_page_with_markdown() {
		$about_id = $this->seed_about_page();
		$group    = Meetup_Import\normalize_group( $this->raw_group( array( 'description' => "We're **local** WordPress users." ) ) );

		$unconverted                = $group;
		$unconverted['description'] = $group['legacy_html'];
		Meetup_Import\import_group( $this->site_id, $unconverted );

		$this->on_site(
			static function () use ( $about_id ) {
				wp_update_post(
					array(
						'ID'           => $about_id,
						'post_content' => get_post( $about_id )->post_content . '<!-- wp:paragraph --><p>Edited.</p><!-- /wp:paragraph -->',
					)
				);
			}
		);

		$this->assertSame( 'kept', Meetup_Import\import_group( $this->site_id, $group )['about'] );
	}

	/**
	 * An organizer the group demoted after an import isn't promoted back by the next one.
	 */
	public function test_demoted_organizer_stays_demoted() {
		$user_id    = self::factory()->user->create( array( 'user_email' => 'coorg@example.org' ) );
		$organizers = array(
			Meetup_Import\normalize_organizer(
				array(
					'metadata' => array( 'role' => 'COORGANIZER' ),
					'node'     => array(
						'id'    => 'l1',
						'email' => 'coorg@example.org',
					),
				)
			),
		);

		$this->assertSame( 1, Meetup_Import\import_organizers( $this->site_id, $organizers )['added'] );

		( new \WP_User( $user_id, '', $this->site_id ) )->set_role( 'subscriber' );

		$counts = Meetup_Import\import_organizers( $this->site_id, $organizers );

		$this->assertSame( 1, $counts['kept'] );
		$this->assertSame( array( 'subscriber' ), ( new \WP_User( $user_id, '', $this->site_id ) )->roles );
	}

	/**
	 * An imported event belongs to its matched host, who can then edit it.
	 */
	public function test_event_author_is_matched_host() {
		$host = self::factory()->user->create( array( 'user_email' => 'host@example.org' ) );
		add_user_to_blog( $this->site_id, $host, 'author' );

		$event = $this->raw_event( array( 'eventHosts' => array( array( 'member' => array( 'email' => 'host@example.org' ) ) ) ) );
		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $event ) ), true );

		$post = $this->find_event( '315889305' );
		$this->assertSame( $host, (int) $post->post_author );

		$this->on_site(
			function () use ( $post, $host ) {
				wp_set_current_user( $host );
				$this->assertTrue( current_user_can( 'edit_post', $post->ID ) );
				wp_set_current_user( 0 );
			}
		);
	}

	/**
	 * Without a matched host, an imported event belongs to the site's lead organizer, not to nobody.
	 */
	public function test_event_author_falls_back_to_lead_organizer() {
		$lead = self::factory()->user->create();
		add_user_to_blog( $this->site_id, $lead, 'lead_organizer' );

		wp_set_current_user( 0 );
		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_event() ) ) );

		$this->assertSame( $lead, (int) $this->find_event( '315889305' )->post_author );
	}

	/**
	 * A host who's already an administrator keeps their role.
	 */
	public function test_admin_host_keeps_role() {
		$admin = self::factory()->user->create( array( 'user_email' => 'admin-host@example.org' ) );
		add_user_to_blog( $this->site_id, $admin, 'administrator' );

		$event = $this->raw_event( array( 'eventHosts' => array( array( 'member' => array( 'email' => 'admin-host@example.org' ) ) ) ) );
		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $event ) ), true );

		$this->assertSame( array( 'administrator' ), ( new \WP_User( $admin, '', $this->site_id ) )->roles );
		$this->assertSame( '', get_user_meta( $admin, \WordCamp\Groups\Frontend\Notifications\get_scoped_opt_in_meta_key( $this->site_id ), true ) );
	}

	/**
	 * A past event is dated when it happened, not when it was imported.
	 */
	public function test_past_event_is_dated_when_it_happened() {
		Meetup_Import\import_events( $this->site_id, array( Meetup_Import\normalize_event( $this->raw_past_event() ) ) );

		$post = $this->find_event( '300000001' );

		// 2025-03-12 18:00 in New York (EDT, UTC-4).
		$this->assertSame( '2025-03-12 22:00:00', $post->post_date_gmt );
		$this->assertSame( 'publish', $post->post_status );
	}

	/**
	 * A batch that keeps crashing is given up on, rather than retried forever.
	 */
	public function test_job_gives_up_after_repeated_failures() {
		$fetches = 0;

		add_filter(
			'wcorg_meetup_import_pre_fetch',
			static function () use ( &$fetches ) {
				++$fetches;
				throw new \Exception( 'Boom' );
			}
		);

		Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		$this->run_batches();

		$job = Meetup_Import\get_job( $this->site_id );

		$this->assertSame( 'failed', $job['status'] );
		$this->assertStringContainsString( 'Gave up after 3 failed attempts', $job['error'] );
		$this->assertSame( Meetup_Import\MAX_ATTEMPTS, $fetches );
	}

	/**
	 * Progress resets the count: only failures at the same point add up.
	 */
	public function test_attempts_reset_after_progress() {
		$this->fake_events( $this->many_events( 5 ) );

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );

		$this->assertSame( 0, Meetup_Import\get_job( $this->site_id )['attempts'] );

		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();

		$this->assertSame( 'done', Meetup_Import\get_job( $this->site_id )['status'] );
	}

	/**
	 * Requests while a preview waits for a person don't count against it.
	 */
	public function test_waiting_preview_is_not_failed() {
		$this->fake_events( array() );
		Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );

		for ( $i = 0; $i < Meetup_Import\MAX_ATTEMPTS + 2; $i++ ) {
			Meetup_Import\process_batch( $this->site_id );
		}

		$this->assertSame( 'ready', Meetup_Import\get_job( $this->site_id )['status'] );
	}

	/**
	 * Raw Meetup events at the given local start times, numbered from `$first_id`.
	 *
	 * @param string[] $starts   Local start times, `Y-m-d H:i`, in America/New_York.
	 * @param int      $first_id Meetup ID of the first one.
	 * @param array    $extra    Overrides for every event.
	 */
	protected function raw_dated_events( array $starts, int $first_id = 400000001, array $extra = array() ): array {
		$zone   = new \DateTimeZone( 'America/New_York' );
		$events = array();

		foreach ( array_values( $starts ) as $i => $start ) {
			$at       = new \DateTimeImmutable( $start, $zone );
			$events[] = $this->raw_event(
				array_merge(
					array(
						'id'       => (string) ( $first_id + $i ),
						'dateTime' => $at->format( 'c' ),
						'endTime'  => $at->modify( '+2 hours' )->format( 'c' ),
					),
					$extra
				)
			);
		}

		return $events;
	}

	/**
	 * A Meetup `series`, as the API returns it: by default, every second Wednesday.
	 *
	 * @param array $overrides Fields to replace.
	 */
	protected function raw_series( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'                => '48303683',
				'endDate'           => null,
				'monthlyRecurrence' => array(
					'monthlyWeekOfMonth' => 2,
					'monthlyDayOfWeek'   => 'WEDNESDAY',
				),
				'weeklyRecurrence'  => null,
			),
			$overrides
		);
	}

	/**
	 * Raw dates of one Meetup series, normalized and folded.
	 *
	 * @param string[] $starts   Local start times.
	 * @param array    $series   Overrides for `raw_series()`.
	 * @param int      $first_id Meetup ID of the first one.
	 */
	protected function folded_series( array $starts, array $series = array(), int $first_id = 400000001 ): array {
		$raw = $this->raw_dated_events( $starts, $first_id, array( 'series' => $this->raw_series( $series ) ) );

		return Meetup_Import\fold_series( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_event', $raw ) );
	}

	/**
	 * Meetup's `series` is read as given; anything malformed is no series.
	 */
	public function test_normalize_series() {
		$this->assertNull( Meetup_Import\normalize_series( null ) );
		$this->assertNull( Meetup_Import\normalize_series( array( 'id' => '' ) ) );

		$this->assertSame(
			array(
				'id'       => '51125381',
				'end_date' => '2027-01-27',
				'weekly'   => array(
					'interval' => 2,
					'days'     => array( 'MO', 'WE' ),
				),
				'monthly'  => null,
			),
			Meetup_Import\normalize_series(
				array(
					'id'                => '51125381',
					'endDate'           => '2027-01-27',
					'monthlyRecurrence' => null,
					'weeklyRecurrence'  => array(
						'weeklyInterval'   => 2,
						'weeklyDaysOfWeek' => array( 'WEDNESDAY', 'SOMEDAY', 'MONDAY', 'WEDNESDAY' ),
					),
				)
			)
		);

		$series = Meetup_Import\normalize_series(
			$this->raw_series(
				array(
					'endDate'           => 'not a date',
					'monthlyRecurrence' => array(
						'monthlyWeekOfMonth' => 5,
						'monthlyDayOfWeek'   => 'SUNDAY',
					),
				)
			)
		);

		$this->assertSame( '', $series['end_date'] );
		$this->assertSame(
			array(
				'week' => 5,
				'day'  => 'SU',
			),
			$series['monthly']
		);

		// Neither rule: still a series, but one `fold_series()` leaves alone.
		$series = Meetup_Import\normalize_series(
			$this->raw_series(
				array(
					'monthlyRecurrence' => array(
						'monthlyWeekOfMonth' => 0,
						'monthlyDayOfWeek'   => 'SUNDAY',
					),
				)
			)
		);

		$this->assertNull( $series['monthly'] );
		$this->assertNull( $series['weekly'] );
	}

	/**
	 * Meetup's rule maps onto the recurring-events plugin's, with a monthly
	 * series' interval read off its dates.
	 *
	 * @dataProvider data_series_rule
	 *
	 * @param array    $series Overrides for `raw_series()`.
	 * @param string[] $starts Local start times.
	 * @param array    $expect Expected rule fields.
	 */
	public function test_series_rule( array $series, array $starts, array $expect ) {
		$rule = Meetup_Import\series_rule(
			Meetup_Import\normalize_series( $this->raw_series( $series ) ),
			array_map( static fn( $start ) => new \DateTimeImmutable( $start, new \DateTimeZone( 'America/New_York' ) ), $starts )
		);

		$this->assertSame( $expect, array_intersect_key( $rule, $expect ) );
	}

	/**
	 * Cases for `test_series_rule()`.
	 */
	public function data_series_rule(): array {
		return array(
			'second Wednesday'               => array(
				array(),
				array( '2027-01-13 18:00', '2027-02-10 18:00' ),
				array(
					'frequency'       => 'monthly',
					'interval'        => 1,
					'monthly_mode'    => 'weekday',
					'monthly_order'   => 'second',
					'monthly_weekday' => 'WE',
					'end_type'        => 'never',
				),
			),
			'every 3 months, 4th Sunday'     => array(
				array(
					'monthlyRecurrence' => array(
						'monthlyWeekOfMonth' => 4,
						'monthlyDayOfWeek'   => 'SUNDAY',
					),
				),
				array( '2026-11-22 14:00', '2027-02-28 14:00' ),
				array(
					'interval'      => 3,
					'monthly_order' => 'fourth',
				),
			),
			'last Sunday, until'             => array(
				array(
					'endDate'           => '2027-02-28',
					'monthlyRecurrence' => array(
						'monthlyWeekOfMonth' => 5,
						'monthlyDayOfWeek'   => 'SUNDAY',
					),
				),
				array( '2026-11-29 14:00', '2026-12-27 14:00' ),
				array(
					'monthly_order'   => 'last',
					'monthly_weekday' => 'SU',
					'end_type'        => 'until',
					'until'           => '2027-02-28',
				),
			),
			'every 2 weeks, Thursday and Saturday' => array(
				array(
					'monthlyRecurrence' => null,
					'weeklyRecurrence'  => array(
						'weeklyInterval'   => 2,
						'weeklyDaysOfWeek' => array( 'SATURDAY', 'THURSDAY' ),
					),
				),
				array( '2027-01-07 19:00', '2027-01-09 19:00' ),
				array(
					'frequency' => 'weekly',
					'interval'  => 2,
					'weekdays'  => array( 'TH', 'SA' ),
				),
			),
		);
	}

	/**
	 * A Meetup series' upcoming dates fold into one row; its past dates, events
	 * outside any series, and series that don't fit are left as they are.
	 */
	public function test_fold_series() {
		$past_extra = array(
			'status' => 'PAST',
			'series' => $this->raw_series(),
		);
		$monday     = array(
			'id'                => '2',
			'monthlyRecurrence' => array(
				'monthlyWeekOfMonth' => 2,
				'monthlyDayOfWeek'   => 'MONDAY',
			),
		);

		$series    = $this->raw_dated_events( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00', '2027-04-14 18:00' ), 400000001, array( 'series' => $this->raw_series() ) );
		$past      = $this->raw_dated_events( array( '2026-01-14 18:00' ), 400000060, $past_extra );
		$twin      = $this->raw_dated_events( array( '2027-04-14 18:00' ), 400000050 );
		$gap       = $this->raw_dated_events( array( '2027-01-11 09:00', '2027-02-08 09:00', '2027-04-12 09:00' ), 400000070, array( 'series' => $this->raw_series( $monday ) ) );
		$lone      = $this->raw_dated_events( array( '2027-01-20 18:00' ), 400000080, array( 'series' => $this->raw_series( array( 'id' => '3' ) ) ) );
		$no_series = $this->raw_dated_events( array( '2027-01-25 09:00', '2027-02-22 09:00', '2027-03-29 09:00' ), 400000090, array( 'title' => 'Monday Morning' ) );

		$events = array_map( 'WordCamp\Groups\Meetup_Import\normalize_event', array_merge( array_reverse( $series ), $past, $twin, $gap, $lone, $no_series ) );
		$folded = Meetup_Import\fold_series( $this->site_id, $events );

		$this->assertCount( 10, $folded );

		$rows = wp_list_filter( $folded, array( 'meetup_id' => '400000001' ) );
		$row  = reset( $rows );

		$this->assertSame( '2027-01-13 18:00:00', $row['start'] );
		$this->assertSame( array( '400000001', '400000002', '400000003', '400000004' ), $row['series_ids'] );
		$this->assertSame( 'second', $row['recurrence']['monthly_order'] );
		$this->assertSame( 'recurring monthly on the second Wednesday, in place of 4 Meetup events', Meetup_Import\describe_recurrence( $row ) );

		foreach ( array( '400000060', '400000050', '400000070', '400000071', '400000072', '400000080', '400000090', '400000091', '400000092' ) as $meetup_id ) {
			$rows = wp_list_filter( $folded, array( 'meetup_id' => $meetup_id ) );
			$this->assertArrayNotHasKey( 'recurrence', reset( $rows ), $meetup_id );
		}
	}

	/**
	 * A series with a date edited on its own on Meetup isn't folded: the
	 * recurring event would show that date the same as the others.
	 */
	public function test_series_with_an_edited_date_is_not_folded() {
		$raw                  = $this->raw_dated_events( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00' ), 400000001, array( 'series' => $this->raw_series() ) );
		$moved                = $raw;
		$moved[1]             = $this->raw_dated_events( array( '2027-02-10 19:00' ), 400000002, array( 'series' => $this->raw_series() ) )[0];
		$retitled             = $raw;
		$retitled[2]['title'] = 'Holiday edition';

		foreach ( array( $moved, $retitled ) as $events ) {
			$folded = Meetup_Import\fold_series( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_event', $events ) );

			$this->assertCount( 3, $folded );
			$this->assertSame( array(), array_column( $folded, 'recurrence' ) );
		}
	}

	/**
	 * A weekly series on two days, with an end date, folds and says so, with
	 * its days in week order whatever order Meetup sends them in.
	 */
	public function test_weekly_series_on_two_days() {
		$events = $this->folded_series(
			array( '2027-01-04 19:00', '2027-01-06 19:00', '2027-01-11 19:00', '2027-01-13 19:00' ),
			array(
				'endDate'           => '2027-01-13',
				'monthlyRecurrence' => null,
				'weeklyRecurrence'  => array(
					'weeklyInterval'   => 1,
					'weeklyDaysOfWeek' => array( 'WEDNESDAY', 'MONDAY' ),
				),
			)
		);

		$this->assertCount( 1, $events );
		$this->assertSame( 'recurring every Monday and Wednesday until January 13, 2027, in place of 4 Meetup events', Meetup_Import\describe_recurrence( $events[0] ) );

		// The network's main site, where the job runs, has no date format of its own.
		$date_format = get_option( 'date_format' );
		delete_option( 'date_format' );

		try {
			$this->assertStringContainsString( 'until January 13, 2027,', Meetup_Import\describe_recurrence( $events[0] ) );
		} finally {
			update_option( 'date_format', $date_format );
		}
	}

	/**
	 * A folded series becomes one published recurring event with its dates
	 * projected; a rerun finds it by the Meetup series instead of making another.
	 */
	public function test_import_series_as_recurring_event() {
		$events = $this->folded_series( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00' ) );

		$this->assertSame( 'create', Meetup_Import\plan_events( $this->site_id, $events )[0]['status'] );

		$results = Meetup_Import\import_events( $this->site_id, $events, true );

		$this->assertCount( 1, $results );
		$this->assertSame( 'created', $results[0]['status'] );
		$this->assertStringContainsString( 'monthly on the second', $results[0]['message'] );
		$this->assertSame( 1, $this->count_posts( Event::POST_TYPE ) );

		$post_id = $results[0]['post_id'];
		$meta    = $this->on_site(
			static function () use ( $post_id ) {
				global $wpdb;

				return array(
					'recurring'   => Rule::is_recurring( $post_id ),
					'rule'        => Rule::from_post( $post_id ),
					'series'      => get_post_meta( $post_id, Meetup_Import\SERIES_ID_META, true ),
					'rsvp_yes'    => get_post_meta( $post_id, Meetup_Import\RSVP_YES_META, true ),
					'status'      => get_post_status( $post_id ),
					'occurrences' => (int) $wpdb->get_var(
						$wpdb->prepare(
							'SELECT COUNT(*) FROM ' . Database::occurrences_table() . ' WHERE series_post_id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
							$post_id
						)
					),
				);
			}
		);

		$this->assertTrue( $meta['recurring'] );
		$this->assertSame( 'publish', $meta['status'] );
		$this->assertGreaterThanOrEqual( 3, $meta['occurrences'] );
		$this->assertSame( 'weekday', $meta['rule']['monthly_mode'] );
		$this->assertSame( 'second', $meta['rule']['monthly_order'] );
		$this->assertSame( 'WE', $meta['rule']['monthly_weekday'] );
		$this->assertSame( 'never', $meta['rule']['end_type'] );
		$this->assertSame( '48303683', $meta['series'] );
		$this->assertSame( '', $meta['rsvp_yes'] );

		// Rerun: same series, one more date from Meetup.
		$events = $this->folded_series( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00', '2027-04-14 18:00' ) );

		$this->assertSame( 'skip', Meetup_Import\plan_events( $this->site_id, $events )[0]['status'] );
		$this->assertSame( 'skipped', Meetup_Import\import_events( $this->site_id, $events )[0]['status'] );
		$this->assertSame( 1, $this->count_posts( Event::POST_TYPE ) );
	}

	/**
	 * Meetup's end date carries over to the recurring event.
	 */
	public function test_series_end_date_is_imported() {
		$events  = $this->folded_series( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00' ), array( 'endDate' => '2027-03-10' ) );
		$post_id = Meetup_Import\import_events( $this->site_id, $events )[0]['post_id'];
		$rule    = $this->on_site( static fn() => Rule::from_post( $post_id ) );

		$this->assertSame( 'until', $rule['end_type'] );
		$this->assertSame( '2027-03-10', $rule['until'] );
	}

	/**
	 * Once a series is imported, a later run whose dates no longer fold (one
	 * was edited on Meetup) leaves them to it instead of adding one-offs.
	 */
	public function test_dates_of_imported_series_are_skipped() {
		Meetup_Import\import_events( $this->site_id, $this->folded_series( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00' ) ) );

		$raw             = $this->raw_dated_events( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00' ), 400000001, array( 'series' => $this->raw_series() ) );
		$raw[2]['title'] = 'Holiday edition';
		$events          = Meetup_Import\fold_series( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_event', $raw ) );

		$this->assertSame( array( 'in_series', 'in_series', 'in_series' ), wp_list_pluck( Meetup_Import\plan_events( $this->site_id, $events ), 'status' ) );
		$this->assertSame( array( 'in_series', 'in_series', 'in_series' ), wp_list_pluck( Meetup_Import\import_events( $this->site_id, $events ), 'status' ) );
		$this->assertSame( 1, $this->count_posts( Event::POST_TYPE ) );
	}

	/**
	 * Dates already imported as one-off events aren't folded into a series
	 * on a rerun, so the site never has both.
	 */
	public function test_one_off_dates_are_not_folded_later() {
		$raw = $this->raw_dated_events( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00' ) );
		Meetup_Import\import_events( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_event', $raw ) );

		$events = $this->folded_series( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00' ) );

		$this->assertCount( 3, $events );
		$this->assertSame( array(), array_column( $events, 'recurrence' ) );
		$this->assertSame( array( 'skip', 'skip', 'skip' ), wp_list_pluck( Meetup_Import\plan_events( $this->site_id, $events ), 'status' ) );
	}

	/**
	 * A rerun after a series' first dates have passed finds it by the Meetup
	 * series alone. A past date it covers is skipped; one from before it
	 * started is imported on its own, as history.
	 */
	public function test_series_found_after_its_first_dates_pass() {
		Meetup_Import\import_events( $this->site_id, $this->folded_series( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00' ) ) );

		$past    = array(
			'status' => 'PAST',
			'series' => $this->raw_series(),
		);
		$earlier = $this->raw_dated_events( array( '2026-12-09 18:00' ), 400000000, $past );
		$covered = $this->raw_dated_events( array( '2027-03-10 18:00' ), 400000003, $past );
		$later   = $this->raw_dated_events( array( '2027-04-14 18:00', '2027-05-12 18:00', '2027-06-09 18:00' ), 400000004, array( 'series' => $this->raw_series() ) );
		$events  = Meetup_Import\fold_series( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_event', array_merge( $earlier, $covered, $later ) ) );

		$this->assertSame( array( 'created', 'in_series', 'skipped' ), wp_list_pluck( Meetup_Import\import_events( $this->site_id, $events ), 'status' ) );
		$this->assertSame( 2, $this->count_posts( Event::POST_TYPE ) );
	}

	/**
	 * The series' own first date, once past, is one of its dates too: the
	 * recurring event carries that date's Meetup ID, but a rerun mustn't treat
	 * the date as the event and add its RSVPs to the series as a whole.
	 */
	public function test_series_first_date_is_in_series_after_it_passes() {
		$raw = array(
			array(
				'status'      => 'ATTENDED',
				'guestsCount' => 0,
				'member'      => array( 'email' => 'late@example.org' ),
			),
		);
		$this->fake_rsvps( $raw );

		$post_id = Meetup_Import\import_events( $this->site_id, $this->folded_series( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00' ) ), true )[0]['post_id'];
		$late    = $this->signs_up_later( 'late@example.org' );

		$first  = $this->raw_dated_events(
			array( '2027-01-13 18:00' ),
			400000001,
			array(
				'status' => 'PAST',
				'series' => $this->raw_series(),
			)
		);
		$events = Meetup_Import\fold_series( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_event', $first ) );

		$this->assertSame( 'in_series', Meetup_Import\plan_events( $this->site_id, $events )[0]['status'] );

		$results = Meetup_Import\import_events( $this->site_id, $events, true );

		$this->assertSame( 'in_series', $results[0]['status'] );
		$this->assertSame( $post_id, $results[0]['post_id'] );
		$this->assertNull( $this->rsvp_status( $post_id, $late ) );
		$this->assertSame( 1, $this->count_posts( Event::POST_TYPE ) );
	}

	/**
	 * The series' first date stays one of its dates when it now starts before
	 * the recurring event (moved on Meetup, or the event moved here), rather
	 * than being imported again as an event of its own.
	 */
	public function test_series_first_date_moved_earlier_is_in_series() {
		$post_id = Meetup_Import\import_events( $this->site_id, $this->folded_series( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00' ) ) )[0]['post_id'];

		$first  = $this->raw_dated_events( array( '2027-01-12 18:00' ), 400000001, array( 'series' => $this->raw_series() ) );
		$events = Meetup_Import\fold_series( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_event', $first ) );

		$this->assertSame( 'in_series', Meetup_Import\plan_events( $this->site_id, $events )[0]['status'] );

		$results = Meetup_Import\import_events( $this->site_id, $events );

		$this->assertSame( 'in_series', $results[0]['status'] );
		$this->assertSame( $post_id, $results[0]['post_id'] );
		$this->assertSame( 1, $this->count_posts( Event::POST_TYPE ) );
	}

	/**
	 * When the series no longer folds, its first date still brings the
	 * recurring event the hosts who signed up since, but not its RSVPs.
	 */
	public function test_series_first_date_backfills_hosts_of_the_series() {
		$host = self::factory()->user->create( array( 'user_email' => 'host@example.org' ) );
		$raw  = array(
			array(
				'status'      => 'YES',
				'guestsCount' => 0,
				'member'      => array( 'email' => 'late@example.org' ),
			),
		);
		$this->fake_rsvps( $raw );

		$hosts   = array(
			'eventHosts' => array(
				array( 'member' => array( 'email' => 'host@example.org' ) ),
				array( 'member' => array( 'email' => 'cohost@example.org' ) ),
			),
		);
		$dates   = $this->raw_dated_events( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00' ), 400000001, array_merge( $hosts, array( 'series' => $this->raw_series() ) ) );
		$post_id = Meetup_Import\import_events( $this->site_id, Meetup_Import\fold_series( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_event', $dates ) ), true )[0]['post_id'];

		$cohost = $this->signs_up_later( 'cohost@example.org' );
		$late   = $this->signs_up_later( 'late@example.org' );

		$first   = $this->raw_dated_events( array( '2027-01-13 18:00' ), 400000001, array_merge( $hosts, array( 'series' => $this->raw_series() ) ) );
		$results = Meetup_Import\import_events( $this->site_id, Meetup_Import\fold_series( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_event', $first ) ), true );

		$this->assertSame( 'backfilled', $results[0]['status'] );
		$this->assertSame( $post_id, $results[0]['post_id'] );
		$this->assertSame( 1, $results[0]['backfill']['hosts'] );
		$this->assertSame( 0, $results[0]['backfill']['rsvps'] );
		$this->assertNull( $this->rsvp_status( $post_id, $late ) );
		$this->assertSame(
			array( $host, $cohost ),
			$this->on_site(
				static function () use ( $post_id ) {
					return array_map( 'intval', (array) get_post_meta( $post_id, \WordCamp\Groups\Frontend\Event_Hosts\META_KEY, true ) );
				}
			)
		);
		$this->assertSame( 1, $this->count_posts( Event::POST_TYPE ) );
	}

	/**
	 * When the series no longer folds, its first date still gives the
	 * recurring event the photo it was imported without.
	 */
	public function test_series_first_date_adds_missing_photo_to_the_series() {
		$photo = array(
			'featuredEventPhoto' => $this->raw_photo(),
			'series'             => $this->raw_series(),
		);
		$dates = $this->raw_dated_events( array( '2027-01-13 18:00', '2027-02-10 18:00', '2027-03-10 18:00' ), 400000001, $photo );

		add_filter(
			'wcorg_meetup_import_pre_sideload_photo',
			static function () {
				return new \WP_Error( 'upload_error', 'Unable to create directory' );
			}
		);
		$post_id = Meetup_Import\import_events( $this->site_id, Meetup_Import\fold_series( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_event', $dates ) ) )[0]['post_id'];
		remove_all_filters( 'wcorg_meetup_import_pre_sideload_photo' );

		$first  = $this->raw_dated_events( array( '2027-01-13 18:00' ), 400000001, $photo );
		$events = Meetup_Import\fold_series( $this->site_id, array_map( 'WordCamp\Groups\Meetup_Import\normalize_event', $first ) );

		$this->assertSame( 'photo', Meetup_Import\plan_events( $this->site_id, $events )[0]['status'] );

		$downloads = 0;
		$this->fake_photo_downloads( $downloads );
		$results = Meetup_Import\import_events( $this->site_id, $events );

		$this->assertSame( 'photo_added', $results[0]['status'] );
		$this->assertSame( $post_id, $results[0]['post_id'] );
		$this->assertNotSame(
			0,
			$this->on_site(
				static function () use ( $post_id ) {
					return (int) get_post_thumbnail_id( $post_id );
				}
			)
		);
		$this->assertSame( 1, $this->count_posts( Event::POST_TYPE ) );
	}

	/**
	 * Without "Match people", members aren't fetched or counted.
	 */
	public function test_members_not_fetched_without_match_people() {
		$fetched = false;

		$this->fake_events( array( $this->raw_event() ) );
		add_filter(
			'wcorg_meetup_import_pre_fetch_members',
			static function () use ( &$fetched ) {
				$fetched = true;

				return array();
			}
		);

		Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );

		$this->assertFalse( $fetched );
		$this->assertNull( Meetup_Import\get_job( $this->site_id )['plan']['member_counts'] );
	}

	/**
	 * Members are asked for as active members and leaders only, which is what
	 * the group's Meetup page counts. With no status, Meetup also lists other
	 * memberships, and the import's total came out higher (#2375).
	 */
	public function test_members_fetched_by_counted_statuses() {
		$this->assertSame(
			array( 'filters' => array( 'status' => '[ACTIVE, LEADER]' ) ),
			Meetup_Import\member_query_args()
		);
	}

	/**
	 * The newest group is first in "Import into", since it's usually the one
	 * just created for the import (#2375).
	 */
	public function test_start_form_lists_newest_group_first() {
		$newer_id = self::factory()->blog->create(
			array(
				'domain'     => 'events.wordpress.test',
				'path'       => '/group/newer/',
				'network_id' => GROUPS_NETWORK_ID,
			)
		);

		ob_start();
		Meetup_Import\render_start_form( array() );
		$form = ob_get_clean();

		$this->assertLessThan(
			strpos( $form, 'value="' . $this->site_id . '"' ),
			strpos( $form, 'value="' . $newer_id . '"' )
		);
	}

	/**
	 * A site's import page with no import yet starts with the site picked, and
	 * the Meetup group an earlier import saved (#2375).
	 */
	public function test_site_page_prefills_start_form() {
		$GLOBALS['super_admins'] = array( 'meetupimporter' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( self::factory()->user->create( array( 'user_login' => 'meetupimporter' ) ) );
		update_blog_option( $this->site_id, Meetup_Import\GROUP_URLNAME_OPTION, 'wma-wordpress-meetup' );
		$_GET['site_id'] = (string) $this->site_id;

		try {
			ob_start();
			Meetup_Import\render_admin_page();
			$page = ob_get_clean();
		} finally {
			unset( $GLOBALS['super_admins'], $_GET['site_id'] );
		}

		$this->assertMatchesRegularExpression( '/id="meetup_group"[^>]*value="wma-wordpress-meetup"/', $page );
		$this->assertMatchesRegularExpression( '/value="' . $this->site_id . '"\s*selected=\'selected\'/', $page );
	}

	/**
	 * "Meetup" is flagged in any case, in words and names, but not as part of
	 * a URL, domain, email address, or HTML attribute (#2496).
	 *
	 * @dataProvider data_mentions_meetup
	 *
	 * @param string $text     Imported text.
	 * @param bool   $expected Whether it's flagged.
	 */
	public function test_mentions_meetup( string $text, bool $expected ) {
		$this->assertSame( $expected, Meetup_Import\mentions_meetup( $text ) );
	}

	/**
	 * Data for `test_mentions_meetup()`.
	 */
	public function data_mentions_meetup(): array {
		return array(
			'group name'                  => array( 'WordPress Meetup Greenfield', true ),
			'plural'                      => array( 'Monthly meetups for WordPress users', true ),
			'upper case'                  => array( 'THE MEETUP IS ON', true ),
			'end of sentence'             => array( 'See you at the meetup.', true ),
			'joined to the next sentence' => array( 'See you at the Meetup.Next time, bring a laptop.', true ),
			'hashtag'                     => array( 'Tag it #WPMeetup', true ),
			'at sign in a name'           => array( 'Kansai WordPress Meetup@大阪', true ),
			'a less-than sign'            => array( 'We <3 our Meetup', true ),
			'link text'                   => array( '<p><a href="https://www.meetup.com/wma/">Our Meetup page</a></p>', true ),
			'entity'                      => array( 'Tom &amp; Meetup', true ),
			'markdown-style link'         => array( '[Meetup](https://www.meetup.com/wma/)', true ),
			'next to a URL'               => array( 'Meetup: https://www.meetup.com/wma/', true ),
			'none'                        => array( 'WordPress Greenfield', false ),
			'empty'                       => array( '', false ),
			'URL'                         => array( 'https://www.meetup.com/wma-wordpress-meetup/events/1/', false ),
			'bare domain'                 => array( 'Find us on meetup.com.', false ),
			'bare domain and path'        => array( 'RSVP at Meetup.com/wma-wordpress-meetup, please.', false ),
			'www domain'                  => array( '(www.meetup.com)', false ),
			'email address'               => array( 'Write to info@meetup.com', false ),
			'email address, upper case'   => array( 'Write to Info@Meetup.COM', false ),
			'href only'                   => array( '<p><a href="https://www.meetup.com/wma/">RSVP here</a></p>', false ),
			'URL as link text'            => array( '<a href="https://meetup.com/wma/">https://meetup.com/wma/</a>', false ),
			'other attribute'             => array( '<img src="x.jpg" alt="" class="meetup-photo" />', false ),
		);
	}

	/**
	 * The preview lists the content that mentions Meetup without links, and
	 * the result links to each; nothing is reworded (#2496).
	 */
	public function test_preview_and_result_list_meetup_mentions() {
		$about_id = $this->seed_about_page();

		add_filter(
			'wcorg_meetup_import_pre_fetch_group',
			function () {
				return $this->raw_group(
					array(
						'name'        => 'WordPress Meetup Greenfield',
						'description' => "Welcome to our Meetup!\n\nRSVP at https://www.meetup.com/wma-wordpress-meetup/",
					)
				);
			}
		);

		$venue         = $this->raw_event()['venues'][0];
		$venue['id']   = '27650001';
		$venue['name'] = 'The Meetup Space';

		$this->fake_events(
			array(
				// Its title and venue say it.
				$this->raw_event(
					array(
						'id'     => '700000001',
						'title'  => 'Greenfield WordPress Meetup - General Q&A',
						'venues' => array( $venue ),
					)
				),
				// Only its description does.
				$this->raw_event(
					array(
						'id'          => '700000002',
						'title'       => 'Plugin night',
						'description' => 'Last month\'s meetup was great.',
						'venues'      => array( $venue ),
					)
				),
				// Only in a link: not flagged.
				$this->raw_event(
					array(
						'id'          => '700000003',
						'title'       => 'Theme night',
						'description' => '[RSVP here](https://www.meetup.com/wma-wordpress-meetup/events/700000003/)',
					)
				),
			)
		);

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );
		$job = Meetup_Import\get_job( $this->site_id );

		$expected = array(
			'Group name: WordPress Meetup Greenfield',
			'Group description, on the About page',
			'Event: Greenfield WordPress Meetup - General Q&A (in its title)',
			'Venue: The Meetup Space',
			'Event: Plugin night (in its description)',
		);

		$preview = Meetup_Import\meetup_mentions( $job );
		$this->assertSame( $expected, wp_list_pluck( $preview, 'label' ) );
		$this->assertSame( array( '' ), array_unique( wp_list_pluck( $preview, 'url' ) ), 'Nothing to link to before the import.' );

		ob_start();
		Meetup_Import\render_job( $job );
		$html = ob_get_clean();

		$this->assertStringContainsString( 'id="wporg-meetup-import-mentions"', $html );
		$this->assertMatchesRegularExpression( '#<li>\s*Venue: The Meetup Space\s*</li>#', $html );
		$this->assertStringNotContainsString( 'Theme night (in', $html );

		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();
		$job = Meetup_Import\get_job( $this->site_id );

		$this->assertSame( 'done', $job['status'] );

		$result = Meetup_Import\meetup_mentions( $job );
		$this->assertSame( $expected, wp_list_pluck( $result, 'label' ) );

		$event      = $this->find_event( '700000001' );
		$quiet      = $this->find_event( '700000002' );
		$venue_post = $this->on_site( fn() => Meetup_Import\find_imported_post( Venue::POST_TYPE, Meetup_Import\VENUE_ID_META, '27650001' ) );
		$edit       = fn( int $id ) => get_admin_url( $this->site_id, 'post.php?post=' . $id . '&action=edit' );

		$this->assertSame(
			array(
				get_admin_url( $this->site_id, 'options-general.php' ),
				$edit( $about_id ),
				$edit( $event->ID ),
				$edit( $venue_post->ID ),
				$edit( $quiet->ID ),
			),
			wp_list_pluck( $result, 'url' )
		);

		ob_start();
		Meetup_Import\render_job( $job );
		$html = ob_get_clean();

		$this->assertStringContainsString( '<a href="' . esc_url( $edit( $venue_post->ID ) ) . '">Venue: The Meetup Space</a>', $html );

		// Nothing was reworded.
		$this->assertStringContainsString( 'WordPress Meetup', $event->post_title );
		$this->assertSame( 'The Meetup Space', $venue_post->post_title );
		$this->assertStringContainsString( 'Welcome to our Meetup!', $this->on_site( fn() => get_post( $about_id )->post_content ) );
		$this->assertStringContainsString( 'meetup was great', $quiet->post_content );
	}

	/**
	 * Reformatting rewrites only a published event's description, so only
	 * that is listed for it, and not its title or venue.
	 */
	public function test_meetup_mentions_only_list_the_reformatted_description() {
		$row = array(
			'status'    => 'reformatted',
			'post_id'   => 0,
			'venue_id'  => 0,
			'meetup_in' => array( 'title', 'description', 'venue' ),
			'event'     => array(
				'title' => 'WP Meetup night',
				'venue' => array( 'name' => 'Meetup Hall' ),
			),
		);
		$job = array(
			'site_id' => $this->site_id,
			'status'  => 'done',
			'results' => array( 'events' => array( $row ) ),
		);

		$this->assertSame( array( 'Event: WP Meetup night (in its description)' ), wp_list_pluck( Meetup_Import\meetup_mentions( $job ), 'label' ) );

		$row['meetup_in'] = array( 'title', 'venue' );
		$job['results']   = array( 'events' => array( $row ) );

		$this->assertSame( array(), Meetup_Import\meetup_mentions( $job ) );
	}

	/**
	 * Content the import leaves alone isn't listed: an About page that's
	 * already edited, and published events a rerun skips.
	 */
	public function test_meetup_mentions_skip_content_not_written() {
		$this->fake_events( array( $this->raw_event() ) );

		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();

		$this->assertContains( 'Event: Greenfield WordPress Meetup - General Q&A (in its title)', wp_list_pluck( Meetup_Import\meetup_mentions( Meetup_Import\get_job( $this->site_id ) ), 'label' ) );

		// The rerun skips the published event, and there's no About draft to fill.
		add_filter(
			'wcorg_meetup_import_pre_fetch_group',
			function () {
				return $this->raw_group( array( 'description' => 'Our meetup.' ) );
			}
		);
		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, false );
		Meetup_Import\process_batch( $this->site_id );
		$job = Meetup_Import\get_job( $this->site_id );

		$this->assertSame( array( 'skip' ), wp_list_pluck( $job['plan']['events'], 'status' ) );
		$this->assertSame( array( 'Group name: Western Mass WordPress Meetups' ), wp_list_pluck( Meetup_Import\meetup_mentions( $job ), 'label' ) );
	}

	/**
	 * Finish an import, as a network admin, of a group with two Meetup members: one it adds, one who joined on their own.
	 */
	protected function finish_import( bool $match_members = true ): void {
		$GLOBALS['super_admins'] = array( 'meetupimporter' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_current_user( self::factory()->user->create( array( 'user_login' => 'meetupimporter' ) ) );
		update_blog_option( $this->site_id, 'blogname', "Kraków's WordPress & Friends" );

		self::factory()->user->create( array( 'user_email' => 'imported@example.org' ) );
		add_user_to_blog( $this->site_id, self::factory()->user->create( array( 'user_email' => 'joined@example.org' ) ), 'subscriber' );

		$this->fake_events( array() );
		add_filter(
			'wcorg_meetup_import_pre_fetch_members',
			static function () {
				return array(
					array(
						'id'    => 'm1',
						'email' => 'imported@example.org',
					),
					array(
						'id'    => 'm2',
						'email' => 'joined@example.org',
					),
				);
			}
		);

		$this->run_import( $match_members );
	}

	/**
	 * Import the faked Meetup group, from preview to done.
	 */
	protected function run_import( bool $match_members ): void {
		$job = Meetup_Import\start_job( 'wma-wordpress-meetup', $this->site_id, false, true, $match_members );
		Meetup_Import\process_batch( $this->site_id );
		Meetup_Import\confirm_job( $this->site_id, $job['id'] );
		$this->run_batches();
	}

	/**
	 * The test site's welcome email page, or its import page, as the browser gets it.
	 */
	protected function render_page( string $page = 'Welcome_Email\render_page' ): string {
		$_GET['site_id'] = (string) $this->site_id;

		try {
			ob_start();
			call_user_func( "WordCamp\Groups\Meetup_Import\\$page" );
			return ob_get_clean();
		} finally {
			unset( $_GET['site_id'] );
		}
	}

	/**
	 * Click one of the welcome email's buttons, and return the notice it leads to.
	 */
	protected function click_welcome_email( string $button = 'send' ): string {
		$_POST                = array(
			'site_id' => (string) $this->site_id,
			$button   => '1',
		);
		$_REQUEST['_wpnonce'] = wp_create_nonce( Welcome_Email\SEND_ACTION );

		try {
			$location = $this->catch_redirect( 'WordCamp\Groups\Meetup_Import\Welcome_Email\handle_send' );
		} finally {
			$_POST = array();
			unset( $_REQUEST['_wpnonce'] );
		}

		wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );

		return $query['notice'];
	}

	/**
	 * The welcome email is previewed, then sent once, to the members the import added.
	 */
	public function test_welcome_email_is_previewed_and_sent_once() {
		$this->finish_import();

		$this->assertStringContainsString( esc_url( Welcome_Email\page_url( $this->site_id ) ), $this->render_page( 'render_admin_page' ) );

		$page = $this->render_page();
		$this->assertStringContainsString( 'value="Send to 1 member"', $page );
		$this->assertStringNotContainsString( 'disabled', $page );
		$this->assertStringContainsString( esc_html( "Kraków's WordPress & Friends has moved" ), $page );
		$this->assertSame( array(), $this->sent_mail );

		$this->assertSame( 'queued', $this->click_welcome_email() );
		$this->assertSame( 'already_sent', $this->click_welcome_email() );

		while ( Messaging\get_jobs() ) {
			Messaging\process_batch();
		}

		// An import without members still shows that it was sent.
		$this->run_import( false );
		$page = $this->render_page();

		$this->assertCount( 1, $this->sent_mail );
		$mail = $this->sent_mail[0];
		$this->assertStringContainsString( '<imported@example.org>', $mail['to'][0] );
		$this->assertStringStartsWith( "Kraków's WordPress & Friends has moved", $mail['subject'] );
		$this->assertStringContainsString( "Meetup.com to say Kraków's WordPress & Friends is moving", $mail['message'] );
		$this->assertStringContainsString( "\n" . get_home_url( $this->site_id, '/' ) . "\n", $mail['message'] );
		$this->assertStringContainsString( "\nhttps://www.meetup.com/wma-wordpress-meetup/\n", $mail['message'] );

		$this->assertStringContainsString( 'It can only be sent once per group.', $page );
		$this->assertStringNotContainsString( 'name="send"', $page );
	}

	/**
	 * The welcome email goes out in the site's language, and only once all of it is translated.
	 */
	public function test_welcome_email_needs_a_full_translation() {
		$untranslated = 'Email notifications are off by default';
		$languages    = static function () {
			return array( 'pl_PL' );
		};
		$translate    = static function ( $translation, $text ) use ( &$untranslated ) {
			$is_missing = $untranslated && str_starts_with( $text, $untranslated );

			return 'pl_PL' === determine_locale() && ! $is_missing ? "[pl] $text" : $translation;
		};
		$switcher     = $GLOBALS['wp_locale_switcher'];

		add_filter( 'get_available_languages', $languages );
		add_filter( 'gettext', $translate, 10, 2 );
		$GLOBALS['wp_locale_switcher'] = new \WP_Locale_Switcher(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- it reads the installed languages once.
		$GLOBALS['wp_locale_switcher']->init();

		try {
			$this->finish_import();
			update_blog_option( $this->site_id, 'WPLANG', 'pl_PL' );

			$page = $this->render_page();
			$this->assertStringContainsString( 'fully translated into', $page );
			$this->assertMatchesRegularExpression( '/name="send"[^>]*disabled/', $page );
			$this->assertSame( 'untranslated', $this->click_welcome_email() );
			$this->assertSame( array(), Messaging\get_jobs() );

			$untranslated = '';

			$this->assertDoesNotMatchRegularExpression( '/name="send"[^>]*disabled/', $this->render_page() );
			$this->assertSame( 'queued', $this->click_welcome_email() );
			$this->assertStringStartsWith( '[pl] ', Messaging\get_jobs()[0]['subject'] );
			$this->assertSame( 6, substr_count( Messaging\get_jobs()[0]['subject'] . Messaging\get_jobs()[0]['body'], '[pl] ' ) );
			$this->assertSame( 'en_US', determine_locale() );
		} finally {
			remove_filter( 'locale', array( $GLOBALS['wp_locale_switcher'], 'filter_locale' ) );
			remove_filter( 'determine_locale', array( $GLOBALS['wp_locale_switcher'], 'filter_locale' ) );
			$GLOBALS['wp_locale_switcher'] = $switcher; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			remove_filter( 'gettext', $translate );
			remove_filter( 'get_available_languages', $languages );
		}
	}

	/**
	 * A group emailed by hand can be marked, which sends nothing and removes the buttons.
	 */
	public function test_welcome_email_can_be_marked_as_sent() {
		$this->finish_import();

		$this->assertSame( 'marked', $this->click_welcome_email( 'mark_sent' ) );
		$this->assertSame( array(), Messaging\get_jobs() );
		$this->assertSame( 'already_sent', $this->click_welcome_email() );
		$this->assertStringNotContainsString( 'name="send"', $this->render_page() );
	}

	/**
	 * A group's first import, without its members, doesn't offer the welcome email.
	 */
	public function test_welcome_email_needs_an_import_with_members() {
		$this->finish_import( false );

		$this->assertStringNotContainsString( Welcome_Email\PAGE_SLUG, $this->render_page( 'render_admin_page' ) );
		$this->assertStringNotContainsString( 'name="send"', $this->render_page() );
		$this->assertSame( 'unavailable', $this->click_welcome_email() );
	}

	/**
	 * Members of an archived group aren't invited to it.
	 */
	public function test_welcome_email_needs_an_active_group() {
		$this->finish_import();
		update_blog_status( $this->site_id, 'archived', '1' );

		$this->assertStringNotContainsString( Welcome_Email\PAGE_SLUG, $this->render_page( 'render_admin_page' ) );
		$this->assertStringNotContainsString( 'name="send"', $this->render_page() );
		$this->assertSame( 'unavailable', $this->click_welcome_email() );
	}
}
