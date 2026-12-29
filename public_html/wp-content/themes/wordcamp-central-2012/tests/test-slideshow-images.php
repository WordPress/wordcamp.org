<?php

namespace WordCamp\Central_Theme\Tests;

use WordCamp_Central_Theme;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * Tests for the images in the homepage slideshow.
 *
 * @group central-theme
 */
class Test_Slideshow_Images extends WP_UnitTestCase {
	/**
	 * The page the images are attached to.
	 *
	 * @var int
	 */
	protected static $page_id;

	/**
	 * User IDs, keyed by role.
	 *
	 * @var int[]
	 */
	protected static $users = array();

	/**
	 * Load the theme's functions; `wordcamp-central-2012` isn't the active theme here.
	 *
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		require_once SUT_WP_CONTENT_DIR . 'themes/wordcamp-central-2012/functions.php';

		foreach ( array( 'administrator', 'editor', 'author', 'contributor' ) as $role ) {
			self::$users[ $role ] = $factory->user->create( array( 'role' => $role ) );
		}

		self::$page_id = $factory->post->create(
			array(
				'post_type'   => 'page',
				'post_author' => self::$users['administrator'],
			)
		);
	}

	/**
	 * Attach a file to the page.
	 *
	 * @param string $role      The role of the file's author.
	 * @param int    $day       The day of the month it was added.
	 * @param string $mime_type The file's type.
	 *
	 * @return int
	 */
	protected function attach( $role, $day, $mime_type = 'image/jpeg' ) {
		return self::factory()->attachment->create(
			array(
				'post_parent'    => self::$page_id,
				'post_author'    => self::$users[ $role ],
				'post_mime_type' => $mime_type,
				'post_date'      => sprintf( '2024-01-%02d 10:00:00', $day ),
			)
		);
	}

	/**
	 * Get the IDs of the slideshow's images.
	 *
	 * @return int[]
	 */
	protected function get_image_ids() {
		return wp_list_pluck( WordCamp_Central_Theme::get_slideshow_images( self::$page_id ), 'ID' );
	}

	/**
	 * @covers WordCamp_Central_Theme::get_slideshow_images
	 */
	public function test_shows_images_from_people_who_can_edit_the_page() {
		$admin_image  = $this->attach( 'administrator', 1 );
		$editor_image = $this->attach( 'editor', 2 );
		$this->attach( 'author', 3 );
		$this->attach( 'contributor', 4 );
		$this->attach( 'editor', 5, 'application/pdf' );

		$this->assertSame( array( $editor_image, $admin_image ), $this->get_image_ids() );
	}

	/**
	 * @covers WordCamp_Central_Theme::get_slideshow_images
	 */
	public function test_limit_applies_to_the_images_shown() {
		$expected = array();

		for ( $day = 1; $day <= 11; $day++ ) {
			$expected[] = $this->attach( 'editor', $day );
			$this->attach( 'author', $day + 12 );
		}

		$expected = array_slice( array_reverse( $expected ), 0, 10 );

		$this->assertSame( $expected, $this->get_image_ids() );
	}

	/**
	 * @covers WordCamp_Central_Theme::get_slideshow_images
	 */
	public function test_no_page_has_no_images() {
		self::factory()->attachment->create(
			array(
				'post_author'    => self::$users['editor'],
				'post_mime_type' => 'image/jpeg',
			)
		);

		$this->assertSame( array(), WordCamp_Central_Theme::get_slideshow_images( 0 ) );
	}
}
