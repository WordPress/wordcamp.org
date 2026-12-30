<?php

namespace WordCamp\WCPT\Tests;

use WP_REST_Request;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/trait-wordcamp-fixtures.php';

defined( 'WPINC' ) || die();

/**
 * Tests for which images can be a WordCamp's featured image.
 *
 * @group wcpt
 *
 * @covers \WordCamp_Loader::limit_featured_image
 */
class Test_Featured_Image_Choice extends WP_UnitTestCase {

	use \WordCamp_Fixtures;

	/**
	 * Forget the subroles given out by `become_wrangler()`.
	 */
	public function tear_down() {
		unset( $GLOBALS['wcorg_subroles'][ get_current_user_id() ] );

		parent::tear_down();
	}

	/**
	 * Create an image.
	 *
	 * @param int $author_id
	 *
	 * @return int
	 */
	protected function create_image( $author_id ) {
		$image = self::factory()->attachment->create_object(
			array(
				'file'           => 'image.jpg',
				'post_author'    => $author_id,
				'post_mime_type' => 'image/jpeg',
			)
		);

		wp_update_attachment_metadata(
			$image,
			array(
				'file'   => 'image.jpg',
				'width'  => 100,
				'height' => 100,
			)
		);

		return $image;
	}

	/**
	 * Save a post the way its edit screen does.
	 *
	 * @param int $post_id
	 * @param int $image_id
	 *
	 * @return int The featured image it has afterwards.
	 */
	protected function save_with_image( $post_id, $image_id ) {
		wp_update_post( array(
			'ID'            => $post_id,
			'_thumbnail_id' => $image_id,
		) );

		return get_post_thumbnail_id( $post_id );
	}

	/**
	 * Organizers can use their own image.
	 */
	public function test_organizer_can_choose_own_image() {
		$organizer = $this->become_contributor();
		$image     = $this->create_image( $organizer );

		$this->assertSame( $image, $this->save_with_image( $this->create_wordcamp( $organizer ), $image ) );
	}

	/**
	 * Another person's image isn't one they can choose, whether or not the camp has one already.
	 */
	public function test_organizer_cannot_choose_other_image() {
		$other     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );
		$own_image = $this->create_image( $organizer );

		$this->assertSame( 0, $this->save_with_image( $wordcamp, $this->create_image( $other ) ) );
		$this->assertSame( $own_image, $this->save_with_image( $wordcamp, $own_image ) );
		$this->assertSame( $own_image, $this->save_with_image( $wordcamp, $this->create_image( $other ) ) );
	}

	/**
	 * The REST API follows the same rule.
	 */
	public function test_organizer_cannot_choose_other_image_through_rest() {
		$other     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );
		$request   = new WP_REST_Request( 'POST', '/wp/v2/wordcamps/' . $wordcamp );
		$request->set_param( 'featured_media', $this->create_image( $other ) );

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( 0, get_post_thumbnail_id( $wordcamp ) );
	}

	/**
	 * An image a wrangler set stays when the organizer saves, and the organizer can remove it.
	 */
	public function test_organizer_can_keep_or_remove_current_image() {
		$other     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$image     = $this->create_image( $other );
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );

		wp_set_current_user( 0 );
		$this->assertSame( $image, $this->save_with_image( $wordcamp, $image ) );

		wp_set_current_user( $organizer );
		$this->assertSame( $image, $this->save_with_image( $wordcamp, $image ) );
		$this->assertSame( 0, $this->save_with_image( $wordcamp, -1 ) );
	}

	/**
	 * Wranglers can choose any image, even when their role is Contributor.
	 */
	public function test_wrangler_can_choose_any_image() {
		$other    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$wordcamp = $this->create_wordcamp( $other );
		$image    = $this->create_image( $other );

		$this->become_contributor();
		$this->become_wrangler();

		$this->assertFalse( current_user_can( 'edit_post', $image ) );
		$this->assertSame( $image, $this->save_with_image( $wordcamp, $image ) );
	}

	/**
	 * Other post types keep core's behavior.
	 */
	public function test_other_post_types_are_not_limited() {
		$other     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$organizer = $this->become_contributor();
		$post      = self::factory()->post->create( array( 'post_author' => $organizer ) );
		$image     = $this->create_image( $other );

		$this->assertNotFalse( set_post_thumbnail( $post, $image ) );
		$this->assertSame( $image, get_post_thumbnail_id( $post ) );
	}
}
