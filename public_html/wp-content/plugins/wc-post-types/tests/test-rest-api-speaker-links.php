<?php

namespace WordCamp\WC_Post_Types\Tests;

use WP_UnitTestCase;
use WP_REST_Request;

defined( 'WPINC' ) || die();

/**
 * Speaker REST responses link the speaker's sessions, but only when the caller asks for links.
 *
 * @group wc-post-types
 * @group rest-api
 */
class Test_Speaker_Links_REST extends WP_UnitTestCase {
	/**
	 * A published speaker.
	 *
	 * @var int
	 */
	protected static $speaker_id;

	/**
	 * A published session given by the speaker.
	 *
	 * @var int
	 */
	protected static $session_id;

	/**
	 * Create a speaker with one session.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$speaker_id = $factory->post->create(
			array(
				'post_type'  => 'wcb_speaker',
				'post_title' => 'Ana & Борис',
			)
		);
		self::$session_id = $factory->post->create( array( 'post_type' => 'wcb_session' ) );
		add_post_meta( self::$session_id, '_wcpt_speaker_id', self::$speaker_id );

		do_action( 'rest_api_init' );
	}

	/**
	 * Request the speakers collection, and count the session lookups it makes.
	 *
	 * @param array $params Query parameters.
	 *
	 * @return array {
	 *     @type array $speaker The speaker's entry in the collection.
	 *     @type int   $lookups How many session queries ran.
	 * }
	 */
	protected function get_speaker( array $params ): array {
		$lookups = 0;
		$counter = function ( $query ) use ( &$lookups ) {
			if ( 'wcb_session' === $query->get( 'post_type' ) ) {
				++$lookups;
			}
		};

		$request = new WP_REST_Request( 'GET', '/wp/v2/speakers' );
		$request->set_query_params( $params + array( 'include' => array( self::$speaker_id ) ) );

		add_action( 'pre_get_posts', $counter );
		$response = rest_get_server()->dispatch( $request );
		remove_action( 'pre_get_posts', $counter );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $response->get_data() );

		return array(
			'speaker' => $response->get_data()[0],
			'lookups' => $lookups,
		);
	}

	/**
	 * A request for a few fields, like the speaker picker's, doesn't look up sessions.
	 */
	public function test_sessions_not_looked_up_when_links_not_requested() {
		$result = $this->get_speaker( array( '_fields' => 'id,title' ) );

		$this->assertSame( 0, $result['lookups'] );
		$this->assertSame( self::$speaker_id, $result['speaker']['id'] );
		$this->assertSame( get_the_title( self::$speaker_id ), $result['speaker']['title']['rendered'] );
		$this->assertArrayNotHasKey( '_links', $result['speaker'] );
	}

	/**
	 * Every request that can show the links still gets them.
	 *
	 * @dataProvider data_requests_with_links
	 */
	public function test_sessions_linked_when_links_requested( array $params ) {
		$result = $this->get_speaker( $params );

		$this->assertSame( 1, $result['lookups'] );
		$this->assertCount( 1, $result['speaker']['_links']['sessions'] );
		$this->assertStringContainsString(
			'/sessions/' . self::$session_id . '&',
			urldecode( $result['speaker']['_links']['sessions'][0]['href'] )
		);
	}

	/**
	 * Requests whose response includes the session links.
	 */
	public static function data_requests_with_links(): array {
		return array(
			'no fields'          => array( array() ),
			'empty fields'       => array( array( '_fields' => '' ) ),
			'links'              => array( array( '_fields' => 'id,_links' ) ),
			'links with a space' => array( array( '_fields' => 'id, _links' ) ),
			'links as an array'  => array( array( '_fields' => array( 'id', '_links' ) ) ),
			'one nested link'    => array( array( '_fields' => 'id,_links.sessions' ) ),
			'fields and embed'   => array(
				array(
					'_fields' => 'id,_embedded',
					'_embed'  => '1',
				),
			),
		);
	}
}
