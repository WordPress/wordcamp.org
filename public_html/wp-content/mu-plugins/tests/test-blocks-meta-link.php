<?php

namespace WordCamp\Tests;

use WP_UnitTestCase;
use function WordCamp\Blocks\MetaLink\render;

defined( 'WPINC' ) || die();

require_once dirname( __DIR__ ) . '/blocks/source/blocks/meta-link/controller.php';

/**
 * Tests for the Meta Link block's output.
 *
 * @group blocks
 */
class Test_Meta_Link_Block extends WP_UnitTestCase {
	/**
	 * A published session with slides and a video.
	 *
	 * @var int
	 */
	protected $session_id;

	/**
	 * A published speaker.
	 *
	 * @var int
	 */
	protected $speaker_id;

	/**
	 * A published sponsor.
	 *
	 * @var int
	 */
	protected $sponsor_id;

	/**
	 * Meta keys registered for the tests, by post type, as `wc-post-types` registers them.
	 *
	 * @var array
	 */
	protected $registered_keys = array(
		'wcb_session' => array(
			'_wcpt_session_slides' => array( 'context' => array( 'edit' ) ),
			'_wcpt_session_video'  => array( 'context' => array( 'edit' ) ),
			'_wcpt_session_type'   => true,
		),
		'wcb_speaker' => array(
			'_wcb_speaker_email'      => array( 'context' => array( 'edit' ) ),
			'_wcb_speaker_first_time' => array( 'context' => array( 'edit' ) ),
		),
		'wcb_sponsor' => array(
			'_wcpt_sponsor_website'   => true,
			'_wcb_sponsor_first_time' => array( 'context' => array( 'edit' ) ),
		),
	);

	/**
	 * Create a session, a speaker and a sponsor.
	 */
	public function set_up() {
		parent::set_up();

		foreach ( $this->registered_keys as $post_type => $keys ) {
			foreach ( $keys as $key => $show_in_rest ) {
				$args = array(
					'type'         => 'string',
					'single'       => true,
					'show_in_rest' => is_array( $show_in_rest ) ? array( 'schema' => $show_in_rest ) : $show_in_rest,
				);

				register_post_meta( $post_type, $key, $args );
			}
		}

		$this->session_id = self::factory()->post->create( array(
			'post_type'   => 'wcb_session',
			'post_status' => 'publish',
		) );

		update_post_meta( $this->session_id, '_wcpt_session_slides', 'https://example.org/slides' );
		update_post_meta( $this->session_id, '_wcpt_session_video', 'https://wordpress.tv/video/' );
		update_post_meta( $this->session_id, '_wcpt_session_type', 'session' );

		$this->speaker_id = self::factory()->post->create( array(
			'post_type'   => 'wcb_speaker',
			'post_status' => 'publish',
		) );

		update_post_meta( $this->speaker_id, '_wcb_speaker_email', 'speaker@example.org' );
		update_post_meta( $this->speaker_id, '_wcb_speaker_first_time', 'yes' );
		update_post_meta( $this->speaker_id, '_wcpt_session_slides', 'https://example.org/speaker-slides' );

		$this->sponsor_id = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'publish',
		) );

		update_post_meta( $this->sponsor_id, '_wcpt_sponsor_website', 'https://sponsor.example.org/' );
		update_post_meta( $this->sponsor_id, '_wcb_sponsor_first_time', 'yes' );

		wp_set_current_user( 0 );
	}

	/**
	 * Unregister the test meta keys.
	 */
	public function tear_down() {
		foreach ( $this->registered_keys as $post_type => $keys ) {
			foreach ( array_keys( $keys ) as $key ) {
				unregister_post_meta( $post_type, $key );
			}
		}

		parent::tear_down();
	}

	/**
	 * Render the block for a post.
	 *
	 * @param int    $post_id   The post in context.
	 * @param string $key       The block's `key` attribute.
	 * @param string $post_type The `postType` in context.
	 *
	 * @return string
	 */
	protected function render_for( $post_id, $key, $post_type = '' ) {
		$block = (object) array(
			'context' => array(
				'postId'   => $post_id,
				'postType' => $post_type ?: get_post_type( $post_id ),
			),
		);

		$attributes = array(
			'key'  => $key,
			'text' => 'Link',
		);

		return render( $attributes, '', $block );
	}

	/**
	 * The session slides and video links render.
	 *
	 * @dataProvider data_session_link_keys
	 *
	 * @param string $key      The meta key.
	 * @param string $expected The URL it holds.
	 */
	public function test_session_links_render( $key, $expected ) {
		$this->assertStringContainsString( $expected, $this->render_for( $this->session_id, $key ) );
	}

	/**
	 * @return array
	 */
	public function data_session_link_keys() {
		return array(
			'slides' => array( '_wcpt_session_slides', 'https://example.org/slides' ),
			'video'  => array( '_wcpt_session_video', 'https://wordpress.tv/video/' ),
		);
	}

	/**
	 * The sponsor website link renders.
	 */
	public function test_sponsor_website_renders() {
		$this->assertStringContainsString( 'https://sponsor.example.org/', $this->render_for( $this->sponsor_id, '_wcpt_sponsor_website' ) );
	}

	/**
	 * The session links follow the session's password.
	 */
	public function test_session_links_are_empty_for_a_password_protected_session() {
		wp_update_post( array(
			'ID'            => $this->session_id,
			'post_password' => 'secret-pass',
		) );

		$this->assertSame( '', $this->render_for( $this->session_id, '_wcpt_session_slides' ) );
		$this->assertSame( '', $this->render_for( $this->session_id, '_wcpt_session_video' ) );
	}

	/**
	 * Only the link fields render, for every viewer.
	 *
	 * @dataProvider data_other_keys
	 *
	 * @param string $post      Which fixture is in context: `session`, `speaker` or `sponsor`.
	 * @param string $key       The block's `key` attribute.
	 * @param string $post_type The `postType` in context, if not the post's own.
	 */
	public function test_other_keys_render_nothing( $post, $key, $post_type = '' ) {
		$post_id = $this->{ $post . '_id' };

		$this->assertSame( '', $this->render_for( $post_id, $key, $post_type ), 'Rendered when logged out.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->assertSame( '', $this->render_for( $post_id, $key, $post_type ), 'Rendered for a Contributor.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( '', $this->render_for( $post_id, $key, $post_type ), 'Rendered for an Administrator.' );
	}

	/**
	 * @return array
	 */
	public function data_other_keys() {
		return array(
			'speaker e-mail'                 => array( 'speaker', '_wcb_speaker_email' ),
			'speaker first time'             => array( 'speaker', '_wcb_speaker_first_time' ),
			'session type'                   => array( 'session', '_wcpt_session_type' ),
			'slides key on a speaker'        => array( 'speaker', '_wcpt_session_slides' ),
			'speaker with a session context' => array( 'speaker', '_wcpt_session_slides', 'wcb_session' ),
			'sponsor first time'             => array( 'sponsor', '_wcb_sponsor_first_time' ),
			'no key'                         => array( 'session', '' ),
		);
	}

	/**
	 * A block saved without a key or text renders nothing.
	 */
	public function test_block_without_attributes_renders_nothing() {
		$block = (object) array(
			'context' => array(
				'postId'   => $this->session_id,
				'postType' => 'wcb_session',
			),
		);

		$this->assertSame( '', render( array(), '', $block ) );
	}
}
