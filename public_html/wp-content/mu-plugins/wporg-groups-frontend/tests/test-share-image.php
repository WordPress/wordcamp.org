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
	 * An image attachment with dimensions, without a file on disk.
	 *
	 * @param string $file File name.
	 */
	private function create_image( string $file ): int {
		$image_id = self::factory()->attachment->create_object( $file, 0, array( 'post_mime_type' => 'image/jpeg' ) );

		wp_update_attachment_metadata(
			$image_id,
			array(
				'file'   => $file,
				'width'  => 1000,
				'height' => 600,
			)
		);

		return $image_id;
	}

	/**
	 * The file name of the image Jetpack is told to use for a page.
	 *
	 * @param string $url Page URL.
	 */
	private function get_share_image( string $url ): string {
		$this->go_to( $url );

		return basename( apply_filters( 'jetpack_og_default_site_image', array(), array() )['src'] ?? '' );
	}

	/**
	 * Topic pages show their latest public event photo, and other pages the cover.
	 */
	public function test_share_image() {
		$home  = home_url( '/' );
		$topic = home_url( '?gatherpress_topic=share-topic' );
		$term  = self::factory()->term->create(
			array(
				'taxonomy' => 'gatherpress_topic',
				'slug'     => 'share-topic',
			)
		);

		$this->assertSame( '', $this->get_share_image( $home ), 'Without a cover, Jetpack picks the image.' );

		update_option( COVER_IMAGE_OPTION, $this->create_image( 'cover.jpg' ) );
		$this->assertSame( 'cover.jpg', $this->get_share_image( $home ) );
		$this->assertSame( 'cover.jpg', $this->get_share_image( $topic ), 'A topic without photos uses the cover.' );

		$events = array(
			'older.jpg'  => array( 'post_date' => '2026-01-01 10:00:00' ),
			'latest.jpg' => array( 'post_date' => '2026-02-01 10:00:00' ),
			'secret.jpg' => array(
				'post_date'     => '2026-03-01 10:00:00',
				'post_password' => 'secret',
			),
			''           => array( 'post_date' => '2026-04-01 10:00:00' ),
		);

		foreach ( $events as $file => $args ) {
			$event_id = self::factory()->post->create( $args + array( 'post_type' => 'gatherpress_event' ) );
			wp_set_object_terms( $event_id, $term, 'gatherpress_topic' );

			if ( $file ) {
				set_post_thumbnail( $event_id, $this->create_image( $file ) );
			}
		}

		$this->assertSame( 'latest.jpg', $this->get_share_image( $topic ) );
		$this->assertSame( 'cover.jpg', $this->get_share_image( $home ) );
	}
}
