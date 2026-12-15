<?php

namespace WordCamp\Groups\Tests;

use WP_REST_Request;
use WP_REST_Response;

use const WordCamp\Groups\Frontend\REST\COVER_IMAGE_OPTION;
use const WordCamp\Groups\Frontend\REST\SITE_ICON_CHOSEN_OPTION;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * The group's cover image and site icon, set on the settings screen's Design tab (#2438).
 *
 * Who may use the route is covered by the authorization matrix in
 * `test-rest-authorization.php`.
 *
 * @group groups
 */
class Test_Groups_Group_Cover_And_Icon extends Groups_TestCase {

	/**
	 * Act as an organizer, who may change this group's settings.
	 */
	protected function setUp(): void {
		parent::setUp();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
	}

	/**
	 * Remove what a test set.
	 */
	protected function tearDown(): void {
		delete_option( 'site_icon' );
		delete_option( SITE_ICON_CHOSEN_OPTION );
		delete_option( COVER_IMAGE_OPTION );
		delete_option( 'page_on_front' );
		update_option( 'show_on_front', 'posts' );

		parent::tearDown();
	}

	/**
	 * An image in the media library, with the size its metadata records.
	 *
	 * @param int    $width  Width in pixels.
	 * @param int    $height Height in pixels.
	 * @param string $file   File name.
	 */
	private function create_image( int $width = 1600, int $height = 900, string $file = 'cover.jpg' ): int {
		$image_id = self::factory()->attachment->create_object(
			array(
				'file'           => $file,
				'post_mime_type' => 'image/jpeg',
			)
		);

		wp_update_attachment_metadata(
			$image_id,
			array(
				'width'  => $width,
				'height' => $height,
				'file'   => $file,
			)
		);

		return $image_id;
	}

	/**
	 * Save group settings through the REST API, so the argument schema applies.
	 *
	 * @param array $params Settings to send.
	 */
	private function save( array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wporg-groups/v1/group-info' );
		$request->set_body_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * Read group settings through the REST API.
	 */
	private function read(): array {
		return rest_do_request( new WP_REST_Request( 'GET', '/wporg-groups/v1/group-info' ) )->get_data();
	}

	/**
	 * The cover is kept in its own option, which the theme's hero reads.
	 */
	public function test_saves_the_cover() {
		$image_id = $this->create_image();
		$response = $this->save( array( 'cover_image' => $image_id ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $image_id, (int) get_option( COVER_IMAGE_OPTION ) );
		$this->assertSame( $image_id, $response->get_data()['cover']['id'] );
		$this->assertStringContainsString( 'cover.jpg', $response->get_data()['cover']['url'] );
	}

	/**
	 * Group sites have no static Home page, and don't need one for a cover.
	 */
	public function test_saves_the_cover_without_a_home_page() {
		$this->assertNotSame( 'page', get_option( 'show_on_front' ) );

		$response = $this->save( array( 'cover_image' => $this->create_image() ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertGreaterThan( 0, $this->read()['cover']['id'] );
	}

	/**
	 * Removing the cover leaves the hero with the name only.
	 */
	public function test_zero_removes_the_cover() {
		update_option( COVER_IMAGE_OPTION, $this->create_image() );

		$response = $this->save( array( 'cover_image' => 0 ) );

		$this->assertSame( 200, $response->get_status() );
		// Kept as 0, so a static front page's featured image doesn't come back.
		$this->assertSame( '0', (string) get_option( COVER_IMAGE_OPTION ) );
		$this->assertSame(
			array(
				'id'  => 0,
				'url' => '',
			),
			$response->get_data()['cover']
		);
	}

	/**
	 * Until a cover is chosen, a static front page's featured image is the
	 * cover, in the form as in the hero. Removing it keeps it removed.
	 */
	public function test_shows_a_static_front_pages_featured_image_until_one_is_chosen() {
		$page_id  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$image_id = $this->create_image();
		set_post_thumbnail( $page_id, $image_id );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page_id );

		$this->assertSame( $image_id, $this->read()['cover']['id'] );

		$this->save( array( 'cover_image' => 0 ) );

		$this->assertSame( 0, $this->read()['cover']['id'] );
	}

	/**
	 * Anything but an image is refused, and nothing else in the request is saved.
	 */
	public function test_rejects_a_cover_that_is_not_an_image() {
		$name     = get_option( 'blogname' );
		$response = $this->save(
			array(
				'title'       => 'Renamed Group',
				'cover_image' => self::factory()->post->create(),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wporg_groups_invalid_cover_image', $response->get_data()['code'] );
		$this->assertFalse( get_option( COVER_IMAGE_OPTION ) );
		$this->assertSame( $name, get_option( 'blogname' ) );
	}

	/**
	 * The icon goes into core's option, so core prints it in the page's head.
	 */
	public function test_saves_a_square_icon_where_core_reads_it() {
		$image_id = $this->create_image( 512, 512, 'icon.jpg' );
		$response = $this->save( array( 'site_icon' => $image_id ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $image_id, (int) get_option( 'site_icon' ) );
		$this->assertSame( $image_id, $response->get_data()['icon']['id'] );
		$this->assertStringContainsString( 'icon.jpg', get_site_icon_url() );
		$this->assertTrue( (bool) get_option( SITE_ICON_CHOSEN_OPTION ) );
	}

	/**
	 * Images that would be squashed or blurry as an icon are refused.
	 *
	 * @dataProvider data_unusable_icon_sizes
	 *
	 * @param int $width  Width in pixels.
	 * @param int $height Height in pixels.
	 */
	public function test_rejects_an_icon_that_is_not_square_or_too_small( int $width, int $height ) {
		$response = $this->save( array( 'site_icon' => $this->create_image( $width, $height, 'icon.jpg' ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wporg_groups_invalid_site_icon', $response->get_data()['code'] );
		// Core installs the option as '0', so "no icon" may be '0' or missing.
		$this->assertSame( 0, (int) get_option( 'site_icon' ) );
		$this->assertFalse( get_option( SITE_ICON_CHOSEN_OPTION ) );
	}

	/**
	 * Sizes the icon field refuses.
	 */
	public function data_unusable_icon_sizes(): array {
		return array(
			'wide'      => array( 1024, 512 ),
			'tall'      => array( 512, 1024 ),
			'too small' => array( 256, 256 ),
		);
	}

	/**
	 * Anything but an image is refused as an icon.
	 */
	public function test_rejects_an_icon_that_is_not_an_image() {
		$response = $this->save( array( 'site_icon' => self::factory()->post->create() ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wporg_groups_invalid_site_icon', $response->get_data()['code'] );
	}

	/**
	 * Removing the icon gives the browser's default back.
	 */
	public function test_zero_removes_the_icon() {
		update_option( 'site_icon', $this->create_image( 512, 512, 'icon.jpg' ) );

		$this->save( array( 'site_icon' => 0 ) );

		$this->assertFalse( get_option( 'site_icon' ) );
		$this->assertSame( 0, $this->read()['icon']['id'] );
		// So the next Meetup import doesn't put the group's Meetup photo back.
		$this->assertTrue( (bool) get_option( SITE_ICON_CHOSEN_OPTION ) );
	}

	/**
	 * Saving the other settings, on this tab or another, keeps both images.
	 */
	public function test_a_request_without_them_leaves_them_alone() {
		$cover_id = $this->create_image();
		$icon_id  = $this->create_image( 512, 512, 'icon.jpg' );
		update_option( COVER_IMAGE_OPTION, $cover_id );
		update_option( 'site_icon', $icon_id );

		$this->save( array( 'date_format' => '' ) );

		$this->assertSame( $cover_id, (int) get_option( COVER_IMAGE_OPTION ) );
		$this->assertSame( $icon_id, (int) get_option( 'site_icon' ) );
	}
}
