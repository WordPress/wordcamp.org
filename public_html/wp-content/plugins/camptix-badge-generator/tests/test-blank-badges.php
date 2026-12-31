<?php

use function CampTix\Badge_Generator\HTML\render_badges_template;

defined( 'WPINC' ) || die();

require_once WP_PLUGIN_DIR . '/camptix/tests/trait-wordcamp-root-blog.php';

/**
 * Tests for the blank badges after the attendees' HTML badges.
 *
 * @group camptix-badge-generator
 */
class Test_Blank_Badges extends WP_UnitTestCase {
	use CampTix_Root_Blog_Fixture;

	/**
	 * Provision central, because the badges show the WordCamp's name from there.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		if ( ! get_site( WORDCAMP_ROOT_BLOG_ID ) ) {
			self::create_wordcamp_root_blog( $factory );
		}
	}

	/**
	 * Remove the root blog this class provisioned.
	 */
	public static function wpTearDownAfterClass() {
		if ( self::$wordcamp_root_blog_id ) {
			self::delete_wordcamp_root_blog();

			self::$wordcamp_root_blog_id = null;
		}
	}

	/**
	 * Create attendees and render the badges page.
	 *
	 * @param int $attendee_count
	 *
	 * @return DOMXPath
	 */
	protected function render( $attendee_count ) {
		for ( $i = 1; $i <= $attendee_count; $i++ ) {
			$attendee_id = self::factory()->post->create( array(
				'post_type'  => 'tix_attendee',
				'post_title' => "Attendee $i",
			) );

			update_post_meta( $attendee_id, 'tix_first_name', 'Attendee' );
			update_post_meta( $attendee_id, 'tix_last_name', "Number$i" );
			update_post_meta( $attendee_id, 'tix_email', "attendee$i@example.org" );
		}

		// The page's own markup is all that matters here.
		remove_all_actions( 'wp_head' );
		remove_all_actions( 'wp_footer' );

		ob_start();
		render_badges_template();
		$html = ob_get_clean();

		$document = new DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR );

		return new DOMXPath( $document );
	}

	/**
	 * The default design prints two badges per page, so the blank ones fill up the attendees' last page, and
	 * then take a page of their own.
	 *
	 * @dataProvider data_blank_badge_counts
	 *
	 * @covers \CampTix\Badge_Generator\HTML\get_blank_badges
	 *
	 * @param int $attendee_count
	 * @param int $expected
	 */
	public function test_last_page_only_has_blank_badges( $attendee_count, $expected ) {
		$page   = $this->render( $attendee_count );
		$badges = $page->query( '//article' );

		$this->assertSame( $attendee_count + $expected, $badges->length );
		$this->assertSame( 0, $badges->length % 2 );

		foreach ( $badges as $index => $badge ) {
			$is_blank = in_array( 'blank-badge', explode( ' ', $badge->getAttribute( 'class' ) ), true );

			$this->assertSame( $index >= $attendee_count, $is_blank );
		}
	}

	/**
	 * How many blank badges to expect.
	 *
	 * @return array
	 */
	public function data_blank_badge_counts() {
		return array(
			'one attendee'    => array( 1, 3 ),
			'a full page'     => array( 2, 2 ),
			'a page and half' => array( 3, 3 ),
		);
	}

	/**
	 * Blank badges have the event's design, and nothing from an attendee.
	 *
	 * @covers \CampTix\Badge_Generator\HTML\get_blank_badges
	 */
	public function test_blank_badges_have_no_attendee_details() {
		update_option( 'cbg_qr_code_type', 'gravatar' );

		$page  = $this->render( 2 );
		$blank = '//article[ contains( @class, "blank-badge" ) ]';

		// Both sides of the two attendees' badges.
		$this->assertSame( 4, $page->query( '//*[ @class = "attendee-avatar" ]' )->length );
		$this->assertSame( 4, $page->query( '//*[ @class = "attendee-qrcode" ]' )->length );

		$this->assertSame( 0, $page->query( "$blank//img[ @class = 'attendee-avatar' ]" )->length );
		$this->assertSame( 0, $page->query( "$blank//*[ @class = 'attendee-qrcode' ]" )->length );
		$this->assertSame( 0, $page->query( "$blank//li" )->length );
		$this->assertSame( 4, $page->query( "$blank//*[ @class = 'wordcamp-name' ]" )->length );

		foreach ( $page->query( "$blank//*[ @class = 'attendee-name' ]" ) as $name ) {
			$this->assertSame( '', $page->evaluate( 'normalize-space( . )', $name ) );
		}
	}

	/**
	 * Without attendees, the page only says so.
	 *
	 * @covers \CampTix\Badge_Generator\HTML\render_badges_template
	 */
	public function test_no_blank_badges_without_attendees() {
		$page = $this->render( 0 );

		$this->assertSame( 0, $page->query( '//article' )->length );
		$this->assertStringContainsString( 'No attendees were found', $page->evaluate( 'string( //body )' ) );
	}
}
