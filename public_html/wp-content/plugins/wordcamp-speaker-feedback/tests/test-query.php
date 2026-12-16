<?php

namespace WordCamp\SpeakerFeedback\Tests;

use WP_UnitTestCase, WP_UnitTest_Factory;
use WP_Comment, WP_Post, WP_User;
use const WordCamp\SpeakerFeedback\Comment\COMMENT_TYPE;

defined( 'WPINC' ) || die();

/**
 * Class Test_SpeakerFeedback_Query
 *
 * @group wordcamp-speaker-feedback
 */
class Test_SpeakerFeedback_Query extends WP_UnitTestCase {
	/**
	 * @var WP_User[]
	 */
	protected static $users = array();

	/**
	 * @var WP_Post[]
	 */
	protected static $posts = array();

	/**
	 * @var WP_Comment
	 */
	protected static $feedback;

	/**
	 * Set up shared fixtures for these tests.
	 *
	 * @param WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$users['speaker']     = $factory->user->create_and_get( array( 'role' => 'subscriber' ) );
		self::$users['non-speaker'] = $factory->user->create_and_get( array( 'role' => 'subscriber' ) );
		self::$users['editor']      = $factory->user->create_and_get( array( 'role' => 'editor' ) );
		self::$users['contributor'] = $factory->user->create_and_get( array( 'role' => 'contributor' ) );

		self::$posts['speaker'] = $factory->post->create_and_get( array(
			'post_type'  => 'wcb_speaker',
			'meta_input' => array( '_wcpt_user_id' => self::$users['speaker']->ID ),
		) );
		self::$posts['session'] = $factory->post->create_and_get( array(
			'post_type' => 'wcb_session',
		) );
		add_post_meta( self::$posts['session']->ID, '_wcpt_speaker_id', self::$posts['speaker']->ID );

		self::$feedback = $factory->comment->create_and_get( array(
			'comment_type'     => COMMENT_TYPE,
			'comment_post_ID'  => self::$posts['session']->ID,
			'comment_approved' => 1,
		) );
	}

	/**
	 * Remove fixtures.
	 */
	public static function wpTearDownAfterClass() {
		wp_delete_comment( self::$feedback, true );

		foreach ( self::$posts as $post ) {
			wp_delete_post( $post->ID, true );
		}

		foreach ( self::$users as $user ) {
			wp_delete_user( $user->ID );
		}
	}

	/**
	 * Get a feedback comment through the core comments endpoint.
	 *
	 * @return int The response status.
	 */
	protected function get_feedback_status() {
		$request  = new \WP_REST_Request( 'GET', '/wp/v2/comments/' . self::$feedback->comment_ID );
		$response = rest_do_request( $request );

		return $response->get_status();
	}

	/**
	 * Data provider for test_rest_comment_read().
	 *
	 * @return array
	 */
	public function data_rest_comment_read() {
		return array(
			'anonymous'   => array( '', 404 ),
			'non-speaker' => array( 'non-speaker', 404 ),
			'speaker'     => array( 'speaker', 200 ),
			'editor'      => array( 'editor', 200 ),
		);
	}

	/**
	 * @covers \WordCamp\SpeakerFeedback\Query\rest_prepare_comment()
	 * @dataProvider data_rest_comment_read
	 *
	 * @param string $user
	 * @param int    $expected_status
	 */
	public function test_rest_comment_read( $user, $expected_status ) {
		wp_set_current_user( $user ? self::$users[ $user ]->ID : 0 );

		$this->assertSame( $expected_status, $this->get_feedback_status() );
	}

	/**
	 * @covers \WordCamp\SpeakerFeedback\Query\rest_prepare_comment()
	 */
	public function test_rest_comment_read_other_types() {
		wp_set_current_user( 0 );

		$comment_id = self::factory()->comment->create( array(
			'comment_post_ID'  => self::factory()->post->create(),
			'comment_approved' => 1,
		) );

		$response = rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/comments/' . $comment_id ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Data provider for test_rest_comment_list().
	 *
	 * @return array
	 */
	public function data_rest_comment_list() {
		return array(
			'contributor' => array( 'contributor', 0 ),
			'editor'      => array( 'editor', 1 ),
		);
	}

	/**
	 * @covers \WordCamp\SpeakerFeedback\Query\rest_comment_query()
	 * @dataProvider data_rest_comment_list
	 *
	 * @param string $user
	 * @param int    $expected_total
	 */
	public function test_rest_comment_list( $user, $expected_total ) {
		wp_set_current_user( self::$users[ $user ]->ID );

		$request = new \WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'type', COMMENT_TYPE );
		$request->set_param( 'post', self::$posts['session']->ID );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( $expected_total, $response->get_data() );
		$this->assertSame( $expected_total, (int) $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * Data provider for test_comment_feeds().
	 *
	 * @return array
	 */
	public function data_comment_feeds() {
		return array(
			'site comments feed'    => array( false ),
			'session comments feed' => array( true ),
		);
	}

	/**
	 * @covers \WordCamp\SpeakerFeedback\Query\comment_feed_where()
	 * @dataProvider data_comment_feeds
	 *
	 * @param bool $singular
	 */
	public function test_comment_feeds( $singular ) {
		$comment_id = self::factory()->comment->create( array(
			'comment_post_ID'  => self::$posts['session']->ID,
			'comment_approved' => 1,
		) );

		$query_args = $singular
			? array(
				'p'         => self::$posts['session']->ID,
				'post_type' => 'wcb_session',
				'feed'      => 'rss2',
			)
			: array( 'feed' => 'comments-rss2' );

		$query = new \WP_Query( $query_args );

		$this->assertTrue( $query->is_comment_feed() );
		$comment_ids = wp_list_pluck( $query->comments, 'comment_ID' );
		$this->assertContains( (string) $comment_id, $comment_ids );
		$this->assertNotContains( self::$feedback->comment_ID, $comment_ids );
	}
}
