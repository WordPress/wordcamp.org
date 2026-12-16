<?php

namespace WordCamp\WCPT\Tests;
use WP_UnitTestCase;
use WordPress_Community\Applications\Events_Application;
use WordPress_Community\Applications\WordCamp_Application;

defined( 'WPINC' ) || die();

/**
 * @group wcpt
 * @group wcpt-application
 */
class Test_WordCamp_Application extends WP_UnitTestCase {
	/**
	 * The submitted location has to reach `post_title` as text, not as markup.
	 *
	 * `sanitize_text_field()` does not manage that on its own: it is built on `strip_tags()`, which
	 * only treats `<` as a tag opener when a letter, `/`, `!` or `?` follows it, while the
	 * `wp_filter_kses()` that core puts on `title_save_pre` also accepts whitespace there and
	 * rebuilds the element. See `wcorg_sanitize_plain_text()`.
	 *
	 * @covers WordPress_Community\Applications\WordCamp_Application::create_post
	 */
	public function test_create_post_does_not_store_markup_in_the_title() {
		// A user without `unfiltered_html`, so `title_save_pre` filters through kses.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$application = new WordCamp_Application();
		$data        = $application->get_default_application_values();

		$data['q_1079103_wordcamp_location'] = 'Portland< code >" data-x="< /code >Oregon';
		$data['q_4236565_wporg_username']    = 'nobody-with-this-name';

		$post_id = $application->create_post( $data );

		$this->assertNotWPError( $post_id );

		$title = get_post( $post_id )->post_title;

		$this->assertFalse(
			( new \WP_HTML_Tag_Processor( $title ) )->next_tag(),
			"Stored title read back as markup: $title"
		);
		// In full, so that a value which lost text on the way through fails too.
		$this->assertSame( 'WordCamp Portland&lt; code &gt;" data-x="&lt; /code &gt;Oregon', $title );
	}

	/**
	 * The location is stored as plain text, like the title.
	 *
	 * @covers WordPress_Community\Applications\WordCamp_Application::create_post
	 */
	public function test_create_post_stores_location_as_text() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$application = new WordCamp_Application();
		$data        = $application->get_default_application_values();

		$data['q_1079103_wordcamp_location'] = 'Portland < em >Oregon< /em >';
		$data['q_4236565_wporg_username']    = 'nobody-with-this-name';

		$post_id = $application->create_post( $data );

		$this->assertNotWPError( $post_id );
		$this->assertSame( 'Portland &lt; em >Oregon&lt; /em >', get_post_meta( $post_id, 'Location', true ) );
	}

	/**
	 * The Events form stores its location as plain text too.
	 *
	 * @covers WordPress_Community\Applications\Events_Application::create_post
	 */
	public function test_events_create_post_stores_location_as_text() {
		self::factory()->user->create( array( 'user_email' => 'support@wordcamp.org' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$application = new Events_Application();
		$data        = $application->get_default_application_values();

		$data['q_event_location'] = 'Portland < em >Oregon< /em >';
		$data['q_wporg_username'] = 'nobody-with-this-name';

		$post_id = $application->create_post( $data );

		$this->assertNotWPError( $post_id );
		$this->assertSame( 'Portland &lt; em >Oregon&lt; /em >', get_post_meta( $post_id, 'City', true ) );
		$this->assertSame( 'Portland &lt; em >Oregon&lt; /em >', get_post_meta( $post_id, 'Location', true ) );
	}

	/**
	 * The list table prints the location under the title as text.
	 *
	 * @covers WordCamp_Admin::post_row_actions
	 */
	public function test_row_actions_print_location_as_text() {
		$post_id = self::factory()->post->create( array(
			'post_type'   => WCPT_POST_TYPE_ID,
			'post_status' => WCPT_DEFAULT_STATUS,
		) );
		update_post_meta( $post_id, 'Location', 'Portland <em>Oregon</em>' );

		// The template tags read the WordCamp from a loop another test may have left behind.
		add_filter(
			'wcpt_get_wordcamp_id',
			function () use ( $post_id ) {
				return $post_id;
			}
		);

		ob_start();
		$GLOBALS['wordcamp_admin']->post_row_actions( array(), get_post( $post_id ) );
		$output = ob_get_clean();

		$this->assertFalse(
			( new \WP_HTML_Tag_Processor( $output ) )->next_tag(),
			"Location printed as markup: $output"
		);
		$this->assertSame( 'Portland &lt;em&gt;Oregon&lt;/em&gt;', $output );
	}
}
