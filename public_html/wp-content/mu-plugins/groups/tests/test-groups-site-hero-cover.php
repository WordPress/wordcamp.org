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
	 * Re-add the theme's hook for every test: `WP_UnitTestCase` restores its
	 * saved hooks after each one, and `functions.php` is only loaded once.
	 */
	protected function setUp(): void {
		parent::setUp();

		add_filter( 'render_block_data', 'WordCamp\\Groups\\Site\\name_the_home_hero_image', 10, 3 );
		add_filter( 'render_block_core/post-featured-image', 'WordCamp\\Groups\\Site\\render_home_hero_image', 10, 2 );
	}

	/**
	 * Put back the front page settings and cover a test changed.
	 */
	protected function tearDown(): void {
		delete_option( \WordCamp\Groups\Frontend\REST\COVER_IMAGE_OPTION );
		delete_option( 'page_on_front' );
		update_option( 'show_on_front', 'posts' );

		// Back to the admin this bootstrap runs in. See `go_to_front_page()`.
		$GLOBALS['current_screen'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		parent::tearDown();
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
	 * Load the front page as a visitor sees it.
	 *
	 * This bootstrap defines `WP_ADMIN`, and in the admin core's main query
	 * isn't the home page, so `is_front_page()` would be false. `go_to()`
	 * clears `$current_screen`, so the front-end screen goes in from
	 * `parse_request`, ahead of the main query.
	 */
	private function go_to_front_page(): void {
		$front = static function (): void {
			set_current_screen( 'front' );
		};

		add_action( 'parse_request', $front );
		$this->go_to( home_url( '/' ) );
		remove_action( 'parse_request', $front );

		$this->assertTrue( is_front_page() );
	}

	/**
	 * Render the hero image on the front page, which lists the latest posts.
	 */
	private function render_hero_image(): string {
		$this->go_to_front_page();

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
	 * A site with a static front page keeps that page's featured image until a cover is set.
	 */
	public function test_falls_back_to_a_static_front_pages_featured_image() {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		set_post_thumbnail( $page_id, $this->create_image( 'about.jpg' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page_id );

		$this->assertStringContainsString( 'about.jpg', $this->render_hero_image() );

		update_option( \WordCamp\Groups\Frontend\REST\COVER_IMAGE_OPTION, $this->create_image( 'cover.jpg' ) );

		$html = $this->render_hero_image();
		$this->assertStringContainsString( 'cover.jpg', $html );
		$this->assertStringNotContainsString( 'about.jpg', $html );

		// Removed on the settings screen, which keeps the option as 0.
		update_option( \WordCamp\Groups\Frontend\REST\COVER_IMAGE_OPTION, 0 );

		$this->assertSame( '', $this->render_hero_image() );
	}

	/**
	 * The image drawn instead of core's keeps the loading hints core gave the block.
	 *
	 * On a static front page core renders that page's featured image first, and gives
	 * it `fetchpriority="high"` as the first large image on the page.
	 */
	public function test_keeps_the_loading_hints_core_gave_the_hero() {
		update_option( \WordCamp\Groups\Frontend\REST\COVER_IMAGE_OPTION, $this->create_image( 'cover.jpg' ) );
		$this->go_to_front_page();

		$block = array( 'attrs' => array( 'className' => 'groups-site-home-hero-image' ) );

		$html = \WordCamp\Groups\Site\render_home_hero_image(
			'<figure><img src="about.jpg" fetchpriority="high" decoding="async" /></figure>',
			$block
		);

		$this->assertStringContainsString( 'cover.jpg', $html );
		$this->assertStringContainsString( 'fetchpriority="high"', $html );
		$this->assertStringNotContainsString( 'loading=', $html );

		$html = \WordCamp\Groups\Site\render_home_hero_image(
			'<figure><img src="about.jpg" loading="lazy" decoding="async" /></figure>',
			$block
		);

		$this->assertStringContainsString( 'loading="lazy"', $html );
		$this->assertStringNotContainsString( 'fetchpriority=', $html );
	}

	/**
	 * A front-page template saved in the Site Editor between #1957 and #2350
	 * has the hero image block without its class, inside the hero card. It
	 * shows the cover too.
	 */
	public function test_shows_the_cover_in_a_template_saved_before_the_class() {
		update_option( \WordCamp\Groups\Frontend\REST\COVER_IMAGE_OPTION, $this->create_image( 'cover.jpg' ) );
		$this->go_to_front_page();

		$html = do_blocks(
			'<!-- wp:group {"className":"groups-site-hero-card"} --><div class="wp-block-group groups-site-hero-card">' .
			'<!-- wp:post-featured-image {"aspectRatio":"16/9","style":{"border":{"radius":"2px"}}} /-->' .
			'</div><!-- /wp:group -->'
		);

		$this->assertStringContainsString( 'cover.jpg', $html );
		$this->assertStringContainsString( 'groups-site-home-hero-image', $html );
	}

	/**
	 * A front-page template saved in the Site Editor before #1957 has the hero
	 * image block with `groups-site-hero-media`. It shows the cover too.
	 */
	public function test_shows_the_cover_in_a_template_saved_before_the_hero_card() {
		update_option( \WordCamp\Groups\Frontend\REST\COVER_IMAGE_OPTION, $this->create_image( 'cover.jpg' ) );
		$this->go_to_front_page();

		$html = do_blocks(
			'<!-- wp:group {"className":"groups-site-hero"} --><div class="wp-block-group groups-site-hero">' .
			'<!-- wp:post-featured-image {"aspectRatio":"4/1","className":"groups-site-hero-media","style":{"border":{"radius":"4px"}}} /-->' .
			'</div><!-- /wp:group -->'
		);

		$this->assertStringContainsString( 'cover.jpg', $html );
	}

	/**
	 * Cards in a query loop on the front page keep their own images.
	 *
	 * Rendered through a real query loop: core's post template doesn't pass
	 * `queryId` to its inner blocks, so a block built by hand doesn't show
	 * what the front page does.
	 */
	public function test_leaves_featured_images_in_a_query_loop_alone() {
		update_option( \WordCamp\Groups\Frontend\REST\COVER_IMAGE_OPTION, $this->create_image( 'cover.jpg' ) );

		$with_image = self::factory()->post->create();
		set_post_thumbnail( $with_image, $this->create_image( 'card.jpg' ) );

		$this->go_to_front_page();

		$html = do_blocks(
			'<!-- wp:query {"queryId":1,"query":{"postType":"post","perPage":3,"inherit":false}} --><div class="wp-block-query">' .
			'<!-- wp:post-template --><!-- wp:post-featured-image /--><!-- /wp:post-template -->' .
			'</div><!-- /wp:query -->'
		);

		$this->assertStringContainsString( 'card.jpg', $html );
		$this->assertStringNotContainsString( 'cover.jpg', $html );
		$this->assertStringNotContainsString( 'groups-site-home-hero-image', $html );
	}

	/**
	 * A featured image block on the front page that isn't the hero is left alone.
	 */
	public function test_leaves_a_featured_image_outside_the_hero_alone() {
		update_option( \WordCamp\Groups\Frontend\REST\COVER_IMAGE_OPTION, $this->create_image( 'cover.jpg' ) );
		$this->go_to_front_page();

		$this->assertStringNotContainsString( 'cover.jpg', do_blocks( '<!-- wp:post-featured-image /-->' ) );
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
		update_option( \WordCamp\Groups\Frontend\REST\COVER_IMAGE_OPTION, $this->create_image( 'cover.jpg' ) );

		$block = array(
			'blockName' => 'core/post-featured-image',
			'attrs'     => array( 'className' => 'groups-site-event-hero-image' ),
		);

		$this->assertSame( '<figure>event</figure>', \WordCamp\Groups\Site\render_home_hero_image( '<figure>event</figure>', $block ) );
	}
}
