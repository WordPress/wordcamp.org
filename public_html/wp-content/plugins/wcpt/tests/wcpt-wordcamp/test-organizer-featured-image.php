<?php

namespace WordCamp\WCPT\Tests;

use WP_REST_Request;
use WP_UnitTestCase;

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
		$draft     = array(
			'post_author' => $organizer,
			'post_status' => 'draft',
		);
		$post      = self::factory()->post->create( $draft );

		$request = array(
			'post'   => $post,
			'action' => 'edit',
		);

		$this->set_request( 'post.php', $request );

		$this->assertTrue( current_user_can( 'edit_post', $post ) );
		$this->assertFalse( current_user_can( 'upload_files' ) );
	}

	/**
	 * Being the author isn't enough, they also have to be able to edit the camp.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\allow_uploads_for_own_wordcamp
	 */
	public function test_author_who_cannot_edit_the_wordcamp_cannot_upload() {
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );

		wp_get_current_user()->set_role( 'subscriber' );

		$request = array(
			'post'   => $wordcamp,
			'action' => 'edit',
		);

		$this->set_request( 'post.php', $request );

		$this->assertFalse( current_user_can( 'edit_post', $wordcamp ) );
		$this->assertFalse( current_user_can( 'upload_files' ) );
	}

	/**
	 * REST requests don't count, even when they run inside the camp's edit screen.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\get_wordcamp_from_request
	 */
	public function test_organizer_cannot_upload_through_rest() {
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );

		$request = array(
			'post'   => $wordcamp,
			'action' => 'edit',
		);

		$this->set_request( 'post.php', $request );
		$this->assertTrue( current_user_can( 'upload_files' ) );

		$response = rest_do_request( new WP_REST_Request( 'POST', '/wp/v2/media' ) );

		$this->assertSame( 'rest_cannot_create', $response->as_error()->get_error_code() );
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
	 * The legacy handler in async-upload.php shows any attachment's details, so it stays closed.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\allow_uploads_for_own_wordcamp
	 */
	public function test_legacy_attachment_details_are_not_allowed() {
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );

		$request = array(
			'attachment_id' => 1,
			'fetch'         => 3,
			'post_id'       => $wordcamp,
		);

		$this->set_request( 'async-upload.php', $request );
		$this->assertFalse( current_user_can( 'upload_files' ) );

		// Only `upload-attachment` skips the legacy handler.
		$request['action'] = 'query-attachments';

		$this->set_request( 'async-upload.php', $request );
		$this->assertFalse( current_user_can( 'upload_files' ) );
	}

	/**
	 * Mentors can edit their mentee's camp, but its image is up to the organizer.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\allow_uploads_for_own_wordcamp
	 */
	public function test_mentor_cannot_upload_on_mentee_wordcamp() {
		$organizer = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$wordcamp  = $this->create_wordcamp( $organizer );
		$this->become_contributor();

		update_post_meta( $wordcamp, 'Mentor WordPress.org User Name', wp_get_current_user()->user_login );

		$request = array(
			'post'   => $wordcamp,
			'action' => 'edit',
		);

		$this->set_request( 'post.php', $request );

		$this->assertTrue( current_user_can( 'edit_post', $wordcamp ) );
		$this->assertFalse( current_user_can( 'upload_files' ) );
	}

	/**
	 * Organizers can see the details of their own uploads. Core doesn't name the camp in this request.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\get_wordcamp_for_attachment
	 */
	public function test_organizer_can_see_details_of_own_upload() {
		$organizer = $this->become_contributor();
		$image     = $this->create_image( $organizer );

		$this->set_details_request( $image );
		$this->assertFalse( current_user_can( 'upload_files' ), 'Someone without a camp gets nothing.' );

		$this->create_wordcamp( $organizer );

		$response = $this->run_ajax_handler( 'wp_ajax_get_attachment' );

		$this->assertTrue( $response['success'] );
		$this->assertSame( $image, $response['data']['id'] );
	}

	/**
	 * Other people's uploads stay closed, even as the current image of the organizer's own camp.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\get_wordcamp_for_attachment
	 */
	public function test_organizer_cannot_see_details_of_other_images() {
		$other     = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$organizer = $this->become_contributor();
		$image     = $this->create_image( $other );
		$wordcamp  = $this->create_wordcamp( $organizer );

		set_post_thumbnail( $wordcamp, $image );
		$this->assertSame( $image, get_post_thumbnail_id( $wordcamp ) );

		$this->set_details_request( $image );

		$response = $this->run_ajax_handler( 'wp_ajax_get_attachment' );

		$this->assertFalse( $response['success'] );
	}

	/**
	 * Organizers can only attach their upload to their own camps, not to any other post they can edit.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\keep_uploads_on_own_wordcamps
	 */
	public function test_organizer_cannot_move_upload_to_other_post() {
		$other     = self::factory()->user->create( array( 'role' => 'author' ) );
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );
		$image     = $this->create_image( $organizer, $wordcamp );

		$this->move_image( $image, self::factory()->post->create( array( 'post_author' => $other ) ) );
		$this->assertSame( $wordcamp, wp_get_post_parent_id( $image ) );

		$this->move_image( $image, $this->create_wordcamp( $other ) );
		$this->assertSame( $wordcamp, wp_get_post_parent_id( $image ) );

		$draft = array(
			'post_author' => $organizer,
			'post_status' => 'draft',
		);
		$draft = self::factory()->post->create( $draft );

		$this->assertTrue( current_user_can( 'edit_post', $draft ) );
		$this->move_image( $image, $draft );
		$this->assertSame( $wordcamp, wp_get_post_parent_id( $image ) );
	}

	/**
	 * Deleting a post moves its attachments to its parent, so organizers can't change their camp's parent.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\keep_wordcamp_parent
	 */
	public function test_organizer_cannot_move_upload_by_deleting_wordcamp() {
		$other     = self::factory()->user->create( array( 'role' => 'author' ) );
		$post      = self::factory()->post->create( array( 'post_author' => $other ) );
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );
		$image     = $this->create_image( $organizer, $wordcamp );

		$this->set_parent( $wordcamp, $post );
		$this->assertSame( 0, wp_get_post_parent_id( $wordcamp ) );

		wp_delete_post( $wordcamp, true );
		clean_post_cache( $image );

		$this->assertNull( get_post( $wordcamp ) );
		$this->assertSame( 0, wp_get_post_parent_id( $image ) );
	}

	/**
	 * Organizers can't create a camp with a parent either.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\keep_wordcamp_parent
	 */
	public function test_organizer_cannot_create_wordcamp_with_parent() {
		$post = self::factory()->post->create();
		$this->become_contributor();

		$wordcamp = wp_insert_post(
			array(
				'post_type'   => WCPT_POST_TYPE_ID,
				'post_title'  => 'WordCamp Test',
				'post_parent' => $post,
			)
		);

		$this->assertGreaterThan( 0, $wordcamp );
		$this->assertSame( 0, wp_get_post_parent_id( $wordcamp ) );
	}

	/**
	 * Only WordCamp posts keep their parent, and only for organizers.
	 *
	 * @dataProvider data_real_uploaders
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\keep_wordcamp_parent
	 *
	 * @param string $source Where their `upload_files` comes from.
	 */
	public function test_other_parent_changes_are_unchanged( $source ) {
		$post      = self::factory()->post->create();
		$page      = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );

		$this->set_parent( $page, $post );
		$this->assertSame( $post, wp_get_post_parent_id( $page ) );

		$this->become_real_uploader( $source );
		$this->set_parent( $wordcamp, $post );
		$this->assertSame( $post, wp_get_post_parent_id( $wordcamp ) );
	}

	/**
	 * Organizers can move their upload between their own camps, or detach it.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\keep_uploads_on_own_wordcamps
	 */
	public function test_organizer_can_move_upload_between_own_wordcamps() {
		$organizer = $this->become_contributor();
		$image     = $this->create_image( $organizer, $this->create_wordcamp( $organizer ) );
		$second    = $this->create_wordcamp( $organizer );

		$this->move_image( $image, $second );
		$this->assertSame( $second, wp_get_post_parent_id( $image ) );

		$this->move_image( $image, 0 );
		$this->assertSame( 0, wp_get_post_parent_id( $image ) );
	}

	/**
	 * Users who could already upload can attach their files as before.
	 *
	 * @dataProvider data_real_uploaders
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\keep_uploads_on_own_wordcamps
	 *
	 * @param string $source Where their `upload_files` comes from.
	 */
	public function test_moving_uploads_is_unchanged_for_real_uploaders( $source ) {
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$user  = $this->become_real_uploader( $source );
		$image = $this->create_image( $user, $this->create_wordcamp( $user ) );
		$post  = self::factory()->post->create( array( 'post_author' => $other ) );

		$this->move_image( $image, $post );

		$this->assertSame( $post, wp_get_post_parent_id( $image ) );
	}

	/**
	 * Code that runs without a user, like cron, can still move attachments.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\keep_uploads_on_own_wordcamps
	 */
	public function test_moving_uploads_is_unchanged_without_a_user() {
		$image = $this->create_image( $this->become_contributor() );
		$post  = self::factory()->post->create();

		wp_set_current_user( 0 );

		$this->set_parent( $image, $post );

		$this->assertSame( $post, wp_get_post_parent_id( $image ) );
	}

	/**
	 * The media modal's library only returns the organizer's own uploads.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\limit_media_library_to_own_uploads
	 */
	public function test_media_library_is_limited_to_own_uploads() {
		$other     = self::factory()->user->create( array( 'role' => 'author' ) );
		$organizer = $this->become_contributor();
		$wordcamp  = $this->create_wordcamp( $organizer );
		$own_image = $this->create_image( $organizer );
		$this->create_image( $other );

		$this->set_library_request( $wordcamp );

		$this->assertSame( array( $own_image ), $this->get_library_ids() );
	}

	/**
	 * Users who could already upload see the whole library, even on their own camp.
	 *
	 * @dataProvider data_real_uploaders
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\uploads_only_through_wordcamp
	 *
	 * @param string $source Where their `upload_files` comes from.
	 */
	public function test_media_library_is_not_limited_for_real_uploaders( $source ) {
		$other    = self::factory()->user->create( array( 'role' => 'author' ) );
		$user     = $this->become_real_uploader( $source );
		$wordcamp = $this->create_wordcamp( $user );
		$images   = array( $this->create_image( $user ), $this->create_image( $other ) );

		$this->set_library_request( $wordcamp );

		$this->assertEqualSets( $images, $this->get_library_ids() );
	}

	/**
	 * Organizers can upload an image but not a PDF.
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\limit_upload_types_to_images
	 */
	public function test_organizer_uploads_are_limited_to_images() {
		$organizer = $this->become_contributor();
		$this->set_upload_request( $this->create_wordcamp( $organizer ) );

		$image = $this->upload( 'images/canola.jpg' );
		$pdf   = $this->upload( 'images/wordpress-gsoc-flyer.pdf' );

		$this->assertArrayNotHasKey( 'error', $image, $image['error'] ?? '' );
		$this->assertSame( 'image/jpeg', $image['type'] );
		$this->assertArrayHasKey( 'error', $pdf );
	}

	/**
	 * Users who could already upload keep every file type, even on their own camp.
	 *
	 * @dataProvider data_real_uploaders
	 *
	 * @covers \WordCamp\WCPT\Organizer_Featured_Image\uploads_only_through_wordcamp
	 *
	 * @param string $source Where their `upload_files` comes from.
	 */
	public function test_upload_types_are_unchanged_for_real_uploaders( $source ) {
		$user = $this->become_real_uploader( $source );
		$this->set_upload_request( $this->create_wordcamp( $user ) );

		$pdf = $this->upload( 'images/wordpress-gsoc-flyer.pdf' );

		$this->assertArrayNotHasKey( 'error', $pdf, $pdf['error'] ?? '' );
		$this->assertSame( 'application/pdf', $pdf['type'] );
	}

	/**
	 * The ways someone can have `upload_files` without this feature.
	 *
	 * @return array
	 */
	public function data_real_uploaders() {
		return array(
			'role'        => array( 'role' ),
			'super admin' => array( 'super admin' ),
			'filter'      => array( 'filter' ),
		);
	}

	/**
	 * Become a user who can upload without this feature.
	 *
	 * @param string $source Where their `upload_files` comes from.
	 *
	 * @return int The user ID.
	 */
	protected function become_real_uploader( $source ) {
		$user = $this->become_contributor();

		switch ( $source ) {
			case 'role':
				wp_get_current_user()->set_role( 'author' );
				break;

			case 'super admin':
				grant_super_admin( $user );
				break;

			case 'filter':
				add_filter(
					'user_has_cap',
					function ( $allcaps ) {
						$allcaps['upload_files'] = true;

						return $allcaps;
					}
				);
				break;
		}

		return $user;
	}

	/**
	 * Create an image in the media library.
	 *
	 * @param int $author_id Who uploaded it.
	 * @param int $parent_id The post it's attached to.
	 *
	 * @return int The attachment ID.
	 */
	protected function create_image( $author_id, $parent_id = 0 ) {
		return self::factory()->attachment->create(
			array(
				// Core refuses a featured image without a file.
				'file'           => 'image.jpg',
				'post_author'    => $author_id,
				'post_mime_type' => 'image/jpeg',
				'post_parent'    => $parent_id,
			)
		);
	}

	/**
	 * Pretend the media modal is asking for its library.
	 *
	 * @param int $wordcamp The camp being edited.
	 */
	protected function set_library_request( $wordcamp ) {
		$request = array(
			'action'  => 'query-attachments',
			'post_id' => $wordcamp,
		);

		$this->set_request( 'admin-ajax.php', $request );
	}

	/**
	 * Pretend the media modal is uploading a file, on a network that allows images and PDFs.
	 *
	 * `Database_TestCase` truncates `sitemeta`, so without the filter `check_upload_mimes()` may fall back to
	 * its image-only default, and PDFs would be refused for everyone.
	 *
	 * @param int $wordcamp The camp being edited.
	 */
	protected function set_upload_request( $wordcamp ) {
		add_filter(
			'pre_site_option_upload_filetypes',
			function () {
				return 'jpg jpeg png gif pdf';
			}
		);

		$request = array(
			'action'  => 'upload-attachment',
			'post_id' => $wordcamp,
		);

		$this->set_request( 'async-upload.php', $request );
	}

	/**
	 * Pretend the media modal is asking for the details of one attachment.
	 *
	 * @param int $attachment The attachment ID.
	 */
	protected function set_details_request( $attachment ) {
		$request = array(
			'action' => 'get-attachment',
			'id'     => $attachment,
		);

		$this->set_request( 'admin-ajax.php', $request );
	}

	/**
	 * Change a post's parent.
	 *
	 * @param int $post_id    The post to change.
	 * @param int $new_parent Its new parent.
	 */
	protected function set_parent( $post_id, $new_parent ) {
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_parent' => $new_parent,
			)
		);
	}

	/**
	 * Attach an image to another post through core's `save-attachment` handler.
	 *
	 * @param int $image      The attachment ID.
	 * @param int $new_parent The post to attach it to.
	 */
	protected function move_image( $image, $new_parent ) {
		$request = array(
			'action'  => 'save-attachment',
			'id'      => $image,
			'nonce'   => wp_create_nonce( 'update-post_' . $image ),
			'changes' => array( 'parent' => $new_parent ),
		);

		$this->set_request( 'admin-ajax.php', $request );

		$response = $this->run_ajax_handler( 'wp_ajax_save_attachment' );

		$this->assertTrue( $response['success'] );
	}

	/**
	 * Run core's `query-attachments` handler and return the IDs it responds with.
	 *
	 * @return int[]
	 */
	protected function get_library_ids() {
		$response = $this->run_ajax_handler( 'wp_ajax_query_attachments' );

		$this->assertTrue( $response['success'] );

		return wp_list_pluck( $response['data'], 'id' );
	}

	/**
	 * Run one of core's AJAX handlers and return its response.
	 *
	 * @param callable $handler The handler's function name.
	 *
	 * @return array
	 */
	protected function run_ajax_handler( $handler ) {
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';

		$die_handler = function () {
			return function () {
				throw new \WPDieException();
			};
		};

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die_handler );

		ob_start();

		try {
			// The handlers send headers, which PHPUnit's own output has already sent.
			@$handler(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} catch ( \WPDieException $exception ) {
			unset( $exception );
		} finally {
			$response = json_decode( ob_get_clean(), true );
		}

		return $response;
	}

	/**
	 * Put one of core's test files through the upload checks.
	 *
	 * `wp_handle_upload()` only accepts files PHP received over HTTP, so this uses the sideload version, which
	 * runs the same file type check.
	 *
	 * @param string $file Path inside core's test data directory.
	 *
	 * @return array
	 */
	protected function upload( $file ) {
		$tmp_name = wp_tempnam( $file );
		copy( DIR_TESTDATA . '/' . $file, $tmp_name );

		$upload = array(
			'name'     => basename( $file ),
			'tmp_name' => $tmp_name,
			'size'     => filesize( $tmp_name ),
			'error'    => 0,
		);

		$result = wp_handle_sideload( $upload, array( 'test_form' => false ) );

		wp_delete_file( $result['file'] ?? $tmp_name );

		return $result;
	}
}
