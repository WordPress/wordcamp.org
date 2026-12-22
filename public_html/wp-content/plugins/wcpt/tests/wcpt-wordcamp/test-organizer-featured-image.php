<?php

namespace WordCamp\WCPT\Tests;

use WP_UnitTestCase;
use function WordCamp\WCPT\Organizer_Featured_Image\{ limit_media_library_to_own_uploads, limit_upload_types_to_images };

require_once dirname( __DIR__ ) . '/trait-wordcamp-fixtures.php';

defined( 'WPINC' ) || die();

/**
 * Tests for letting organizers set the featured image on their own WordCamp post.
 *
 * Organizers are Contributors on Central, and core only shows the Featured image box to
 * users who can `upload_files`. They get that one capability while they're working on a
 * WordCamp post they can already edit, and nowhere else.
 *
 * @group wcpt
 */
class Test_Organizer_Featured_Image extends WP_UnitTestCase {

	use \WordCamp_Fixtures;

	/**
	 * Reset the request after each test.
	 */
	public function tear_down() {
		global $pagenow;

		$pagenow  = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		parent::tear_down();
	}

	/**
	 * Pretend the current request is for a given admin screen.
	 *
	 * @param string $page    The value of `$pagenow`.
	 * @param array  $request Request variables, copied into `$_GET`, `$_POST` and `$_REQUEST`.
	 */
	protected function set_request( $page, $request ) {
		global $pagenow;

		$pagenow  = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_GET     = $request;
		$_POST    = $request;
		$_REQUEST = $request;
	}

	/**
	 * The lead organizer can upload while editing their own camp.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\allow_uploads_for_own_wordcamp
	 */
	public function test_organizer_can_upload_on_own_wordcamp_edit_screen() {
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );

		$request = array(
			'post'   => $wordcamp,
			'action' => 'edit',
		);

		$this->set_request( 'post.php', $request );

		$this->assertTrue( current_user_can( 'upload_files' ) );
	}

	/**
	 * Someone else's camp doesn't count.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\allow_uploads_for_own_wordcamp
	 */
	public function test_organizer_cannot_upload_on_other_wordcamp() {
		$other    = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$wordcamp = $this->create_wordcamp( $other );
		$this->become_contributor();

		$request = array(
			'post'   => $wordcamp,
			'action' => 'edit',
		);

		$this->set_request( 'post.php', $request );

		$this->assertFalse( current_user_can( 'upload_files' ) );
	}

	/**
	 * A regular post on Central doesn't count, even their own.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\allow_uploads_for_own_wordcamp
	 */
	public function test_organizer_cannot_upload_on_own_regular_post() {
		$organizer = $this->become_contributor();
		$post      = self::factory()->post->create( array( 'post_author' => $organizer ) );

		$request = array(
			'post'   => $post,
			'action' => 'edit',
		);

		$this->set_request( 'post.php', $request );

		$this->assertFalse( current_user_can( 'upload_files' ) );
	}

	/**
	 * Outside a request about their camp, nothing changes.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\allow_uploads_for_own_wordcamp
	 */
	public function test_organizer_cannot_upload_elsewhere() {
		$organizer = $this->become_contributor();
		$this->create_wordcamp( $organizer );

		$this->set_request( 'upload.php', array() );

		$this->assertFalse( current_user_can( 'upload_files' ) );
	}

	/**
	 * The media modal uploads through async-upload.php with the camp in `post_id`.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\allow_uploads_for_own_wordcamp
	 */
	public function test_organizer_can_upload_through_media_modal() {
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );

		$request = array(
			'action'  => 'upload-attachment',
			'post_id' => $wordcamp,
		);

		$this->set_request( 'async-upload.php', $request );

		$this->assertTrue( current_user_can( 'upload_files' ) );
	}

	/**
	 * The media modal lists attachments through admin-ajax.php with the camp in `post_id`.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\allow_uploads_for_own_wordcamp
	 */
	public function test_organizer_can_open_media_modal_library() {
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );

		$request = array(
			'action'  => 'query-attachments',
			'post_id' => $wordcamp,
		);

		$this->set_request( 'admin-ajax.php', $request );

		$this->assertTrue( current_user_can( 'upload_files' ) );
	}

	/**
	 * Other AJAX actions that name the camp don't get the capability.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\allow_uploads_for_own_wordcamp
	 */
	public function test_other_ajax_actions_are_not_allowed() {
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );

		$request = array(
			'action'  => 'save-attachment',
			'post_id' => $wordcamp,
		);

		$this->set_request( 'admin-ajax.php', $request );

		$this->assertFalse( current_user_can( 'upload_files' ) );
	}

	/**
	 * Organizers only see their own uploads in the media modal.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\limit_media_library_to_own_uploads
	 */
	public function test_media_library_is_limited_to_own_uploads() {
		$organizer = $this->become_contributor();

		$query = limit_media_library_to_own_uploads( array( 'post_type' => 'attachment' ) );

		$this->assertSame( $organizer, $query['author'] );
	}

	/**
	 * Users who could already upload see the library as before.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\limit_media_library_to_own_uploads
	 */
	public function test_media_library_is_not_limited_for_real_uploaders() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$query = limit_media_library_to_own_uploads( array( 'post_type' => 'attachment' ) );

		$this->assertArrayNotHasKey( 'author', $query );
	}

	/**
	 * Organizers can only upload images.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\limit_upload_types_to_images
	 */
	public function test_organizer_uploads_are_limited_to_images() {
		$this->become_contributor();

		$mimes = limit_upload_types_to_images(
			array(
				'jpg|jpeg|jpe' => 'image/jpeg',
				'png'          => 'image/png',
				'pdf'          => 'application/pdf',
				'zip'          => 'application/zip',
			)
		);

		$this->assertSame( array( 'jpg|jpeg|jpe', 'png' ), array_keys( $mimes ) );
	}

	/**
	 * Users who could already upload keep every file type.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\limit_upload_types_to_images
	 */
	public function test_upload_types_are_unchanged_for_real_uploaders() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$mimes = array(
			'png' => 'image/png',
			'pdf' => 'application/pdf',
		);

		$this->assertSame( $mimes, limit_upload_types_to_images( $mimes ) );
	}
}
