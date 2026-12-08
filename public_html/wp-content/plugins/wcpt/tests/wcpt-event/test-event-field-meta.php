<?php

namespace WordCamp\WCPT\Tests;

use WP_UnitTestCase;
use WordPress_Community\Applications\Meetup_Application;
use function WordPress_Community\Applications\Tracker\get_active_events;

require_once dirname( __DIR__ ) . '/trait-wordcamp-fixtures.php';

defined( 'WPINC' ) || die();

/**
 * Tests for how WordCamp and Meetup fields are written, and how the tracker links to them.
 *
 * @group wcpt
 */
class Test_Event_Field_Meta extends WP_UnitTestCase {

	use \WordCamp_Fixtures;

	/**
	 * Load the admin functions core's edit screen uses.
	 */
	public function set_up() {
		parent::set_up();

		require_once ABSPATH . 'wp-admin/includes/post.php';
	}

	/**
	 * Clear the request and the subroles.
	 */
	public function tear_down() {
		$_POST                     = array();
		$GLOBALS['wcorg_subroles'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test fixture.

		parent::tear_down();
	}

	/**
	 * Save a post through core's edit handler with a custom field added.
	 *
	 * @param int    $post_id The post.
	 * @param string $key     The custom field name.
	 * @param string $value   The custom field value.
	 */
	protected function save_with_custom_field( $post_id, $key, $value ) {
		$post = get_post( $post_id );

		$_POST = array(
			'post_ID'      => $post_id,
			'post_type'    => $post->post_type,
			'post_title'   => $post->post_title,
			'post_status'  => $post->post_status,
			'post_author'  => $post->post_author,
			'user_ID'      => get_current_user_id(),
			'metakeyinput' => $key,
			'metavalue'    => $value,
		);

		edit_post( $_POST );
	}

	/**
	 * @return array
	 */
	public function data_wordcamp_keys() {
		return array(
			'URL'                  => array( 'URL' ),
			'start date'           => array( 'Start Date (YYYY-mm-dd)' ),
			'mentor'               => array( 'Mentor WordPress.org User Name' ),
			'transparency report'  => array( 'Transparency Report Received' ),
			'sponsor groups'       => array( 'mes_sponsor_groups' ),
			'event subtype'        => array( 'event_subtype' ),
			'reminders sent'       => array( 'wcor_sent_email_ids' ),
			'different case'       => array( 'url' ),
			'not a WordCamp field' => array( 'Some other key' ),
		);
	}

	/**
	 * A lead organizer can't write WordCamp meta as custom fields.
	 *
	 * @dataProvider data_wordcamp_keys
	 *
	 * @param string $key The meta key.
	 */
	public function test_wordcamp_meta_is_not_added_as_custom_fields( $key ) {
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );

		$this->assertTrue( current_user_can( 'edit_post', $wordcamp ), 'The fixture cannot edit its application.' );
		$this->assertFalse( current_user_can( 'add_post_meta', $wordcamp, $key ) );
		$this->assertFalse( current_user_can( 'edit_post_meta', $wordcamp, $key ) );
		$this->assertFalse( current_user_can( 'delete_post_meta', $wordcamp, $key ) );

		$this->save_with_custom_field( $wordcamp, $key, 'custom-field-value' );

		$this->assertSame( array(), get_post_meta( $wordcamp, $key, false ) );
	}

	/**
	 * Adding a custom field through one of the application's revisions doesn't reach the application.
	 */
	public function test_wordcamp_meta_is_not_added_through_a_revision() {
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );
		$revision  = _wp_put_post_revision( get_post( $wordcamp ) );

		$this->assertIsInt( $revision );
		$this->assertTrue( current_user_can( 'edit_post', $revision ), 'The fixture cannot edit the revision.' );
		$this->assertFalse( current_user_can( 'add_post_meta', $revision, 'URL' ) );

		$_POST = array(
			'metakeyinput' => 'URL',
			'metavalue'    => 'https://other.wordcamp.test/2027/',
		);

		$this->assertFalse( add_meta( $revision ) );
		$this->assertSame( array(), get_post_meta( $wordcamp, 'URL', false ) );
	}

	/**
	 * A lead organizer can't change a stored WordCamp field through its custom field row.
	 */
	public function test_stored_wordcamp_field_is_not_updated_as_a_custom_field() {
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );
		$meta_id   = add_post_meta( $wordcamp, 'URL', 'https://city.wordcamp.test/2027/' );
		$post      = get_post( $wordcamp );

		$_POST = array(
			'post_ID'     => $wordcamp,
			'post_type'   => $post->post_type,
			'post_title'  => $post->post_title,
			'post_status' => $post->post_status,
			'post_author' => $post->post_author,
			'user_ID'     => $organizer,
			'meta'        => array(
				$meta_id => array(
					'key'   => 'URL',
					'value' => 'https://other.wordcamp.test/2027/',
				),
			),
		);

		edit_post( $_POST );

		$this->assertSame( array( 'https://city.wordcamp.test/2027/' ), get_post_meta( $wordcamp, 'URL', false ) );
	}

	/**
	 * The edit screen's own fields still save.
	 */
	public function test_wordcamp_fields_save_from_the_edit_screen() {
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );

		// The form always sends the address. Unchanged, it isn't geocoded again.
		update_post_meta( $wordcamp, 'Physical Address', '1 Example Street' );

		$_POST = array(
			'action'                => 'editpost',
			'wcpt_venue_name'       => 'Example Hall',
			'wcpt_physical_address' => '1 Example Street',
		);

		$GLOBALS['wordcamp_admin']->metabox_save( $wordcamp, get_post( $wordcamp ), false );

		$this->assertSame( 'Example Hall', get_post_meta( $wordcamp, 'Venue Name', true ) );
	}

	/**
	 * Custom fields on other post types are unaffected.
	 */
	public function test_other_post_types_keep_custom_fields() {
		$author  = $this->become_contributor();
		$post_id = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_status' => 'draft',
			)
		);

		$this->assertTrue( current_user_can( 'add_post_meta', $post_id, 'URL' ) );

		$this->save_with_custom_field( $post_id, 'URL', 'https://example.org/' );

		$this->assertSame( 'https://example.org/', get_post_meta( $post_id, 'URL', true ) );
	}

	/**
	 * @return array
	 */
	public function data_meetup_keys() {
		return array(
			'Meetup URL'         => array( 'Meetup URL' ),
			'primary organizer'  => array( 'Primary organizer WordPress.org username' ),
			'last API sync'      => array( 'Last meetup.com API sync' ),
			'event subtype'      => array( 'event_subtype' ),
			'not a Meetup field' => array( 'Some other key' ),
		);
	}

	/**
	 * Meetup meta isn't written as custom fields, by a Meetup wrangler either.
	 *
	 * @dataProvider data_meetup_keys
	 *
	 * @param string $key The meta key.
	 */
	public function test_meetup_meta_is_not_added_as_custom_fields( $key ) {
		$wrangler = $this->become_contributor();
		$meetup   = self::factory()->post->create(
			array(
				'post_type'   => Meetup_Application::POST_TYPE,
				'post_status' => 'draft',
				'post_author' => self::factory()->user->create(),
			)
		);

		$GLOBALS['wcorg_subroles'][ $wrangler ] = array( 'meetup_wrangler' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Unset in tear_down().

		$this->assertTrue( current_user_can( 'edit_post', $meetup ), 'The fixture cannot edit the Meetup.' );
		$this->assertFalse( current_user_can( 'add_post_meta', $meetup, $key ) );
		$this->assertFalse( current_user_can( 'edit_post_meta', $meetup, $key ) );
	}

	/**
	 * @return array
	 */
	public function data_tracker_urls() {
		return array(
			'https'      => array( 'https://city.wordcamp.test/2027/', 'https://city.wordcamp.test/2027/' ),
			'http'       => array( 'http://city.wordcamp.test/2027/', 'http://city.wordcamp.test/2027/' ),
			'ftp'        => array( 'ftp://city.wordcamp.test/2027/', '' ),
			'data'       => array( 'data://text/html,hello', '' ),
			'no scheme'  => array( 'city.wordcamp.test', '' ),
			'empty'      => array( '', '' ),
		);
	}

	/**
	 * The Application Status tracker links a city to its web address only.
	 *
	 * @dataProvider data_tracker_urls
	 *
	 * @param string $url      The stored URL.
	 * @param string $expected The link the tracker uses.
	 */
	public function test_tracker_links_cities_to_web_addresses( $url, $expected ) {
		$wordcamp = $this->create_wordcamp( self::factory()->user->create() );

		update_post_meta( $wordcamp, 'URL', $url );
		add_post_meta( $wordcamp, '_status_change_log_' . WCPT_POST_TYPE_ID . '_' . time(), time() );

		$rows = wp_list_filter( get_active_events( 'wordcamp' ), array( 'city' => get_the_title( $wordcamp ) ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( $expected, (string) current( $rows )['cityUrl'] );
	}
}
