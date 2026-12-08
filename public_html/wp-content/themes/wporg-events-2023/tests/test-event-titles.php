<?php

namespace WordPressdotorg\Theme\Events_2023\Tests;

use WP_Query, WP_UnitTestCase;
use function WordPressdotorg\Events_2023\inject_events_into_query;
use function WordPressdotorg\Theme\Events_2023\WordPress_Event_List\render;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/fixtures/google-map-get-events.php';
require_once dirname( __DIR__ ) . '/inc/events-query.php';
require_once dirname( __DIR__ ) . '/src/event-list/index.php';

/**
 * Event titles in the `wporg_events` archive and the Event List block.
 *
 * @group events-2023
 */
class Test_Event_Titles extends WP_UnitTestCase {
	/**
	 * The script handle the Event List block adds its events to.
	 */
	const LIST_SCRIPT = 'wporg-event-list-view-script-2';

	/**
	 * Use the `get_events()` stand-in.
	 */
	public function set_up() {
		parent::set_up();

		if ( ! defined( 'EVENTS_2023_TEST_GET_EVENTS' ) ) {
			$this->markTestSkipped( 'The Google Map block is loaded, so its events can\'t be set here.' );
		}

		self::factory()->post->create();
	}

	/**
	 * Clear the events set by the test.
	 */
	public function tear_down() {
		unset( $GLOBALS['events_2023_test_events'] );
		wp_deregister_script( self::LIST_SCRIPT );

		parent::tear_down();
	}

	/**
	 * Set the events `get_events()` returns.
	 *
	 * @param string[] $titles One event per title.
	 */
	protected function set_events( array $titles ) {
		$GLOBALS['events_2023_test_events'] = array();

		foreach ( array_values( $titles ) as $index => $title ) {
			$GLOBALS['events_2023_test_events'][] = (object) array(
				'id'          => $index + 1,
				'type'        => 'meetup',
				'title'       => $title,
				'url'         => 'https://www.meetup.com/example/events/' . ( $index + 1 ) . '/',
				'description' => '',
				'meetup'      => 'Example',
				'location'    => 'Example City',
				'latitude'    => '1.5',
				'longitude'   => '2.5',
				'timestamp'   => time() + DAY_IN_SECONDS,
				'tz_offset'   => 0,
			);
		}
	}

	/**
	 * The title the archive prints for an event title.
	 *
	 * @param string $title The event title.
	 *
	 * @return string
	 */
	protected function get_archive_title( $title ) {
		$this->set_events( array( $title ) );

		$query = new WP_Query();
		$query->set( 'post_type', 'wporg_events' );

		$posts = inject_events_into_query( null, $query );

		return get_the_title( $posts[0] );
	}

	/**
	 * @dataProvider data_titles
	 *
	 * @param string $title    The event title.
	 * @param string $expected The title as printed.
	 */
	public function test_archive_title_is_text( $title, $expected ) {
		$this->assertSame( $expected, $this->get_archive_title( $title ) );
	}

	/**
	 * @return array
	 */
	public function data_titles() {
		return array(
			'plain'     => array( 'WordPress Meetup', 'WordPress Meetup' ),
			'ampersand' => array( 'Coffee & Code', 'Coffee &amp; Code' ),
			'entity'    => array( 'Coffee &amp; Code', 'Coffee &amp; Code' ),
			'markup'    => array( '<b>Meetup</b>', '&lt;b&gt;Meetup&lt;/b&gt;' ),
			'less than' => array( 'I <3 WordPress', 'I &lt;3 WordPress' ),
		);
	}

	/**
	 * The Event List block's event data has no literal `<`, `>` or `&`.
	 */
	public function test_event_list_data_is_encoded() {
		$this->set_events( array( '<b>One</b> & <i>Two</i>', 'Coffee &amp; Code' ) );

		wp_register_script( self::LIST_SCRIPT, false, array(), '1' );

		render(
			array(
				'events'       => 'all-upcoming',
				'id'           => 'events-test',
				'limit'        => 10,
				'groupByMonth' => false,
			),
			'',
			null
		);

		$data = implode( '', (array) wp_scripts()->get_data( self::LIST_SCRIPT, 'before' ) );

		$this->assertStringContainsString( 'events-test', $data );

		preg_match( '/= (\{.*\});\s*$/s', $data, $matches );
		$payload = json_decode( $matches[1] ?? '', true );

		$this->assertSame( '<b>One</b> & <i>Two</i>', $payload['events'][0]['title'] ?? null );
		$this->assertSame( 'Coffee &amp; Code', $payload['events'][1]['title'] ?? null );
		$this->assertStringNotContainsString( '<', $data );
		$this->assertStringNotContainsString( '>', $data );
		$this->assertStringNotContainsString( '&', $data );
	}
}
