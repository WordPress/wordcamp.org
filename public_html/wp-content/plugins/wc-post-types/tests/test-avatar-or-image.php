<?php

namespace WordCamp\WC_Post_Types\Tests;

use WP_UnitTestCase;
use function WordCamp\Post_Types\Utilities\get_avatar_or_image;

defined( 'WPINC' ) || die();

/**
 * Tests for the speaker that `get_avatar_or_image()` picks for a session.
 *
 * @group wc-post-types
 */
class Test_Avatar_Or_Image extends WP_UnitTestCase {
	/**
	 * @var int
	 */
	protected $author_id;

	/**
	 * Create an author for the fixtures.
	 */
	public function set_up() {
		parent::set_up();

		$this->author_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( 0 );
	}

	/**
	 * Create a session with the given speaker IDs.
	 *
	 * @param int[] $speaker_ids
	 * @param array $args
	 *
	 * @return int
	 */
	protected function create_session( $speaker_ids, $args = array() ) {
		$session_id = self::factory()->post->create( array_merge(
			array(
				'post_type'   => 'wcb_session',
				'post_title'  => 'Session title',
				'post_author' => $this->author_id,
			),
			$args
		) );

		foreach ( $speaker_ids as $speaker_id ) {
			add_post_meta( $session_id, '_wcpt_speaker_id', $speaker_id );
		}

		return $session_id;
	}

	/**
	 * Create a post.
	 *
	 * @param string $post_type
	 * @param string $status
	 * @param string $title
	 *
	 * @return int
	 */
	protected function create_post( $post_type, $status, $title ) {
		return self::factory()->post->create( array(
			'post_type'   => $post_type,
			'post_status' => $status,
			'post_title'  => $title,
			'post_author' => $this->author_id,
		) );
	}

	/**
	 * @covers \WordCamp\Post_Types\Utilities\get_avatar_or_image
	 */
	public function test_published_speaker() {
		$speaker_id = $this->create_post( 'wcb_speaker', 'publish', 'Published speaker' );

		$this->assertStringContainsString( 'alt="Published speaker"', get_avatar_or_image( $this->create_session( array( $speaker_id ) ), 96 ) );
	}

	/**
	 * Data provider for test_unreadable_target().
	 *
	 * @return array
	 */
	public function data_unreadable_target() {
		return array(
			'draft speaker'   => array( 'wcb_speaker', 'draft' ),
			'private speaker' => array( 'wcb_speaker', 'private' ),
			'published post'  => array( 'post', 'publish' ),
			'draft post'      => array( 'post', 'draft' ),
			'draft page'      => array( 'page', 'draft' ),
		);
	}

	/**
	 * @covers \WordCamp\Post_Types\Utilities\get_avatar_or_image
	 * @dataProvider data_unreadable_target
	 *
	 * @param string $post_type
	 * @param string $status
	 */
	public function test_unreadable_target( $post_type, $status ) {
		$target_id = $this->create_post( $post_type, $status, 'Target title' );
		$html      = get_avatar_or_image( $this->create_session( array( $target_id ) ), 96 );

		$this->assertStringNotContainsString( 'Target title', $html );

		// A user who can read the draft speaker still gets it.
		if ( 'wcb_speaker' === $post_type ) {
			wp_set_current_user( $this->author_id );
			$this->assertStringContainsString( 'alt="Target title"', get_avatar_or_image( $this->create_session( array( $target_id ) ), 96 ) );
		}
	}

	/**
	 * @covers \WordCamp\Post_Types\Utilities\get_avatar_or_image
	 */
	public function test_skips_to_readable_speaker() {
		$draft_id     = $this->create_post( 'wcb_speaker', 'draft', 'Draft speaker' );
		$published_id = $this->create_post( 'wcb_speaker', 'publish', 'Published speaker' );
		$html         = get_avatar_or_image( $this->create_session( array( $draft_id, $published_id ) ), 96 );

		$this->assertStringContainsString( 'alt="Published speaker"', $html );
		$this->assertStringNotContainsString( 'Draft speaker', $html );
	}

	/**
	 * @covers \WordCamp\Post_Types\Utilities\get_avatar_or_image
	 */
	public function test_password_protected_session() {
		$speaker_id = $this->create_post( 'wcb_speaker', 'publish', 'Published speaker' );
		$session_id = $this->create_session( array( $speaker_id ), array( 'post_password' => 'secret' ) );

		$this->assertSame( '', get_avatar_or_image( $session_id, 96 ) );
	}
}
