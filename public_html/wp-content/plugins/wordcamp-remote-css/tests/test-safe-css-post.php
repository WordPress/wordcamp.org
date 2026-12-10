<?php

namespace WordCamp\RemoteCSS;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * The post that Remote CSS stores its sanitized CSS in.
 *
 * @group remote-css
 */
class Test_Safe_CSS_Post extends WP_UnitTestCase {
	/**
	 * Register the post type of Jetpack's old Custom CSS module, which Remote CSS used to store its CSS in.
	 */
	public function set_up() {
		parent::set_up();

		register_post_type( 'safecss', array( 'public' => false ) );
	}

	/**
	 * Remove it again.
	 */
	public function tear_down() {
		unregister_post_type( 'safecss' );

		parent::tear_down();
	}

	/**
	 * Count the Remote CSS posts.
	 *
	 * @return int
	 */
	protected function count_remote_css_posts() {
		return count( get_posts( array(
			'post_type'   => POST_TYPE,
			'post_status' => 'any',
			'fields'      => 'ids',
		) ) );
	}

	/**
	 * @covers \WordCamp\RemoteCSS\get_safe_css_post()
	 */
	public function test_creates_the_post_once() {
		$post = get_safe_css_post();

		$this->assertSame( POST_TYPE, $post->post_type );
		$this->assertSame( 'private', $post->post_status );
		$this->assertSame( SAFE_CSS_POST_SLUG, $post->post_name );
		$this->assertSame( '', $post->post_content );

		$this->assertSame( $post->ID, get_safe_css_post()->ID );
		$this->assertSame( 1, $this->count_remote_css_posts() );
	}

	/**
	 * @covers \WordCamp\RemoteCSS\get_safe_css_post()
	 */
	public function test_returns_the_existing_post() {
		$existing = self::factory()->post->create( array(
			'post_type'    => POST_TYPE,
			'post_status'  => 'private',
			'post_name'    => SAFE_CSS_POST_SLUG,
			'post_content' => 'body { color: red; }',
		) );

		$this->assertSame( $existing, get_safe_css_post()->ID );
		$this->assertSame( 1, $this->count_remote_css_posts() );
	}

	/**
	 * A `safecss` post from before Remote CSS had its own post type is left as it is.
	 *
	 * @covers \WordCamp\RemoteCSS\get_safe_css_post()
	 */
	public function test_leaves_an_old_safecss_post_alone() {
		$old = self::factory()->post->create( array(
			'post_type'    => 'safecss',
			'post_status'  => 'private',
			'post_name'    => SAFE_CSS_POST_SLUG,
			'post_content' => 'body { color: red; }',
		) );

		$post = get_safe_css_post();

		$this->assertSame( POST_TYPE, $post->post_type );
		$this->assertSame( '', $post->post_content );

		$old = get_post( $old );
		$this->assertSame( 'private', $old->post_status );
		$this->assertSame( SAFE_CSS_POST_SLUG, $old->post_name );
	}
}
