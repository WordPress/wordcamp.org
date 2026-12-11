<?php

namespace WordCamp\Groups\Tests;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/../../wporg-groups-frontend/tests/class-groups-testcase.php';

/**
 * The cover image in the `groups-site` front page hero (#2438).
 *
 * Group sites have no static Home page, so the hero's featured image block
 * draws the cover set on the settings screen instead of a post's image.
 *
 * @group groups
 */
class Test_Groups_Site_Hero_Cover extends Groups_TestCase {

	const THEME_DIR = SUT_WP_CONTENT_DIR . 'themes/groups-site/';

	/**
	 * The hero's image block, as `templates/front-page.html` has it.
	 */
	const HERO_IMAGE = '<!-- wp:post-featured-image {"aspectRatio":"16/9","className":"groups-site-home-hero-image","style":{"border":{"radius":"2px"}}} /-->';

	/**
	 * Load the theme's hooks. `groups-site` isn't the active theme in this suite.
	 *
	 * @param \WP_UnitTest_Factory $factory Shared fixture factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		parent::wpSetUpBeforeClass( $factory );

		require_once self::THEME_DIR . 'functions.php';
	}

	/**
	 * An image in the media library.
	 *
	 * @param string $file File name.
	 */
	private function create_image( string $file ): int {
		return self::factory()->attachment->create_object(
			array(
				'file'           => $file,
				'post_mime_type' => 'image/jpeg',
			)
		);
	}

	/**
	 * Render the hero image on the front page, which lists the latest posts.
	 */
	private function render_hero_image(): string {
		$this->go_to( home_url( '/' ) );

		return do_blocks( self::HERO_IMAGE );
	}

	/**
	 * The cover set on the settings screen is the hero's image.
	 */
	public function test_shows_the_cover() {
		update_option( \WordCamp\Groups\Frontend\REST\COVER_IMAGE_OPTION, $this->create_image( 'cover.jpg' ) );

		$html = $this->render_hero_image();

		$this->assertStringContainsString( 'groups-site-home-hero-image', $html );
		$this->assertStringContainsString( 'cover.jpg', $html );
	}

	/**
	 * Without a cover, the latest news post's image doesn't stand in for one.
	 */
	public function test_shows_nothing_without_a_cover() {
		$post_id = self::factory()->post->create();
		set_post_thumbnail( $post_id, $this->create_image( 'news.jpg' ) );

		$this->assertSame( '', $this->render_hero_image() );
	}

	/**
	 * A cover whose image was deleted shows nothing, so the hero drops its media column.
	 */
	public function test_shows_nothing_when_the_cover_was_deleted() {
		$image_id = $this->create_image( 'cover.jpg' );
		update_option( \WordCamp\Groups\Frontend\REST\COVER_IMAGE_OPTION, $image_id );
		wp_delete_attachment( $image_id, true );

		$this->assertSame( '', $this->render_hero_image() );
	}

	/**
	 * Featured images elsewhere, such as an event's hero, are left alone.
	 */
	public function test_leaves_other_featured_images_alone() {
		$post_id = self::factory()->post->create();
		set_post_thumbnail( $post_id, $this->create_image( 'news.jpg' ) );
		$this->go_to( get_permalink( $post_id ) );

		$this->assertStringContainsString( 'news.jpg', do_blocks( '<!-- wp:post-featured-image /-->' ) );
	}
}
