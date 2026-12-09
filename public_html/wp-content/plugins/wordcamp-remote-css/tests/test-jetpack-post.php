<?php

namespace WordCamp\RemoteCSS;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * Finding the CSS post that Remote CSS stored before it had its own post type.
 *
 * @group remote-css
 */
class Test_Jetpack_Post extends WP_UnitTestCase {
	/**
	 * Register the post type the way Jetpack's old Custom CSS module did.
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
	 * Create a private `safecss` post.
	 *
	 * @param string $slug The post's slug.
	 * @param string $date The post's date.
	 *
	 * @return int
	 */
	protected function create_safecss_post( $slug, $date ) {
		return self::factory()->post->create( array(
			'post_type'   => 'safecss',
			'post_status' => 'private',
			'post_name'   => $slug,
			'post_date'   => $date,
		) );
	}

	/**
	 * Another private `safecss` post may be the newer one.
	 *
	 * @covers \WordCamp\RemoteCSS\get_jetpack_post()
	 */
	public function test_finds_the_remote_css_post_by_its_slug() {
		$remote_css = $this->create_safecss_post( SAFE_CSS_POST_SLUG, '2016-01-01 00:00:00' );
		$this->create_safecss_post( 'safecss', '2016-06-01 00:00:00' );

		$post = get_jetpack_post();

		$this->assertInstanceOf( \WP_Post::class, $post );
		$this->assertSame( $remote_css, $post->ID );
	}

	/**
	 * @covers \WordCamp\RemoteCSS\get_jetpack_post()
	 */
	public function test_ignores_other_safecss_posts() {
		$this->create_safecss_post( 'safecss', '2016-06-01 00:00:00' );

		$this->assertFalse( get_jetpack_post() );
	}
}
