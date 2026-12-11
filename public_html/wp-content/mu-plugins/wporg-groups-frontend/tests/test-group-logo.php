<?php

namespace WordCamp\Groups\Tests;

use WP_REST_Request;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * The group's logo, set on the settings screen's Design tab (#2438).
 *
 * Who may use the route is covered by the authorization matrix in
 * `test-rest-authorization.php`.
 *
 * @group groups
 */
class Test_Groups_Group_Logo extends Groups_TestCase {

	/**
	 * Act as an organizer, who may change this group's settings.
	 */
	protected function setUp(): void {
		parent::setUp();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
	}

	/**
	 * Remove the logo a test set.
	 */
	protected function tearDown(): void {
		delete_option( 'site_logo' );

		parent::tearDown();
	}

	/**
	 * An image in the media library. Nothing here needs the file itself.
	 */
	private function create_image(): int {
		return self::factory()->attachment->create_object(
			array(
				'file'           => 'logo.png',
				'post_mime_type' => 'image/png',
			)
		);
	}

	/**
	 * Save group settings through the REST API, so the argument schema applies.
	 *
	 * @param array $params Settings to send.
	 */
	private function save( array $params ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wporg-groups/v1/group-info' );
		$request->set_body_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * The logo goes into core's option, so core's Site Logo block shows it.
	 */
	public function test_saves_the_logo_where_the_site_logo_block_reads_it() {
		$image_id = $this->create_image();
		$response = $this->save( array( 'site_logo' => $image_id ) );
		$block    = do_blocks( '<!-- wp:site-logo {"width":200,"isLink":false} /-->' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $image_id, $response->get_data()['logo']['id'] );
		$this->assertStringContainsString( 'logo.png', $response->get_data()['logo']['url'] );
		$this->assertStringContainsString( 'logo.png', $block );
	}

	/**
	 * Removing the logo leaves nothing behind on the page.
	 */
	public function test_zero_removes_the_logo() {
		update_option( 'site_logo', $this->create_image() );

		$response = $this->save( array( 'site_logo' => 0 ) );

		$this->assertSame(
			array(
				'id'  => 0,
				'url' => '',
			),
			$response->get_data()['logo']
		);
		$this->assertFalse( get_option( 'site_logo' ) );
		$this->assertSame( '', do_blocks( '<!-- wp:site-logo {"width":200,"isLink":false} /-->' ) );
	}

	/**
	 * Saving the other settings, on this tab or another, keeps the logo.
	 */
	public function test_a_request_without_the_logo_leaves_it_alone() {
		$image_id = $this->create_image();
		update_option( 'site_logo', $image_id );

		$this->save( array( 'date_format' => '' ) );

		$this->assertSame( $image_id, (int) get_option( 'site_logo' ) );
	}

	/**
	 * Anything but an image is refused, and nothing else in the request is saved.
	 */
	public function test_rejects_what_is_not_an_image() {
		$name     = get_option( 'blogname' );
		$response = $this->save(
			array(
				'title'     => 'Renamed Group',
				'site_logo' => self::factory()->post->create(),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wporg_groups_invalid_site_logo', $response->get_data()['code'] );
		$this->assertFalse( get_option( 'site_logo' ) );
		$this->assertSame( $name, get_option( 'blogname' ) );
	}

	/**
	 * A logo whose image was deleted reads as none, so the form offers to choose one.
	 */
	public function test_a_deleted_image_counts_as_no_logo() {
		$image_id = $this->create_image();
		update_option( 'site_logo', $image_id );
		wp_delete_attachment( $image_id, true );

		$data = rest_do_request( new WP_REST_Request( 'GET', '/wporg-groups/v1/group-info' ) )->get_data();

		$this->assertSame( 0, $data['logo']['id'] );
	}
}
