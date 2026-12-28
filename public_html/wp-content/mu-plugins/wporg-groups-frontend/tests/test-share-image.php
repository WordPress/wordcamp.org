<?php

namespace WordCamp\Groups\Tests;

use const WordCamp\Groups\Frontend\REST\COVER_IMAGE_OPTION;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * The link preview image on pages that aren't a single post or event.
 *
 * @group groups
 */
class Test_Share_Image extends Groups_TestCase {
	/**
	 * The group's cover replaces Jetpack's generated image, once there is one.
	 */
	public function test_share_image_is_the_cover() {
		$this->assertSame( array(), apply_filters( 'jetpack_og_default_site_image', array(), array() ) );

		$cover_id = self::factory()->attachment->create_object( 'cover.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
		wp_update_attachment_metadata(
			$cover_id,
			array(
				'file'   => 'cover.jpg',
				'width'  => 1000,
				'height' => 600,
			)
		);
		update_option( COVER_IMAGE_OPTION, $cover_id );

		$image = apply_filters( 'jetpack_og_default_site_image', array(), array() );

		$this->assertSame( 'cover.jpg', basename( $image['src'] ) );
		$this->assertSame( array( 1000, 600 ), array( $image['width'], $image['height'] ) );
	}
}
