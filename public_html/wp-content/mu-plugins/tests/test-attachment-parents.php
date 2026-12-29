<?php

namespace WordCamp\Attachment_Parents\Tests;

use WP_REST_Request;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * @group mu-plugins
 * @group attachment-parents
 */
class Test_Attachment_Parents extends WP_UnitTestCase {
	/**
	 * User IDs, keyed by role.
	 *
	 * @var int[]
	 */
	protected static $users = array();

	/**
	 * Create the users.
	 *
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		foreach ( array( 'editor', 'author' ) as $role ) {
			self::$users[ $role ] = $factory->user->create( array( 'role' => $role ) );
		}
	}

	/**
	 * Create a post.
	 *
	 * @param string $role The role of its author.
	 * @param array  $args Other post fields.
	 *
	 * @return int
	 */
	protected function create_post( $role, $args = array() ) {
		return self::factory()->post->create( array( 'post_author' => self::$users[ $role ] ) + $args );
	}

	/**
	 * Create a file.
	 *
	 * @param string $role   The role of its author.
	 * @param int    $parent The post it's attached to.
	 *
	 * @return int
	 */
	protected function create_file( $role, $parent = 0 ) {
		return self::factory()->attachment->create(
			array(
				'post_author'    => self::$users[ $role ],
				'post_parent'    => $parent,
				'post_mime_type' => 'image/jpeg',
			)
		);
	}

	/**
	 * Save a file with a new parent.
	 *
	 * @param int $file   The file.
	 * @param int $parent The new parent.
	 *
	 * @return int The parent it has afterwards.
	 */
	protected function move_file( $file, $parent ) {
		wp_update_post( array(
			'ID'          => $file,
			'post_parent' => $parent,
		) );

		return get_post( $file )->post_parent;
	}

	/**
	 * @covers \WordCamp\Attachment_Parents\keep_parent_unless_editable
	 */
	public function test_author_can_attach_to_own_post() {
		wp_set_current_user( self::$users['author'] );
		$post = $this->create_post( 'author' );

		$this->assertSame( $post, $this->move_file( $this->create_file( 'author' ), $post ) );
	}

	/**
	 * @covers \WordCamp\Attachment_Parents\keep_parent_unless_editable
	 */
	public function test_file_stays_on_its_post_when_new_one_is_not_editable() {
		wp_set_current_user( self::$users['author'] );
		$own   = $this->create_post( 'author' );
		$other = $this->create_post( 'editor' );

		$this->assertSame( 0, $this->move_file( $this->create_file( 'author' ), $other ) );
		$this->assertSame( $own, $this->move_file( $this->create_file( 'author', $own ), $other ) );
	}

	/**
	 * @covers \WordCamp\Attachment_Parents\keep_parent_unless_editable
	 */
	public function test_rest_request_keeps_parent() {
		wp_set_current_user( self::$users['author'] );
		$file    = $this->create_file( 'author' );
		$request = new WP_REST_Request( 'POST', '/wp/v2/media/' . $file );
		$request->set_param( 'post', $this->create_post( 'editor' ) );
		$request->set_param( 'title', 'New title' );

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( 0, get_post( $file )->post_parent );
		$this->assertSame( 'New title', get_post( $file )->post_title );
	}

	/**
	 * @covers \WordCamp\Attachment_Parents\keep_parent_unless_editable
	 */
	public function test_file_already_on_the_post_can_be_saved_and_detached() {
		wp_set_current_user( self::$users['author'] );
		$other = $this->create_post( 'editor' );
		$file  = $this->create_file( 'author', $other );

		$this->assertSame( $other, $this->move_file( $file, $other ) );
		$this->assertSame( 0, $this->move_file( $file, 0 ) );
	}

	/**
	 * @covers \WordCamp\Attachment_Parents\keep_parent_unless_editable
	 */
	public function test_editor_and_code_without_a_user_can_attach_to_any_post() {
		$post = $this->create_post( 'author' );

		wp_set_current_user( self::$users['editor'] );
		$this->assertSame( $post, $this->move_file( $this->create_file( 'author' ), $post ) );

		wp_set_current_user( 0 );
		$this->assertSame( $post, $this->move_file( $this->create_file( 'author' ), $post ) );
	}

	/**
	 * @covers \WordCamp\Attachment_Parents\detach_files_before_delete
	 *
	 * @dataProvider data_deleting_user
	 *
	 * @param string|null $role The role of the user deleting the post, or null for none.
	 */
	public function test_deleting_a_post_only_moves_files_that_belong_on_its_parent( $role ) {
		$parent      = $this->create_post( 'editor', array( 'post_type' => 'page' ) );
		$post        = $this->create_post( 'author', array( 'post_parent' => $parent ) );
		$author_file = $this->create_file( 'author', $post );
		$editor_file = $this->create_file( 'editor', $post );

		wp_set_current_user( $role ? self::$users[ $role ] : 0 );
		wp_delete_post( $post, true );
		clean_post_cache( $author_file );
		clean_post_cache( $editor_file );

		$this->assertSame( 0, get_post( $author_file )->post_parent );
		$this->assertSame( $parent, get_post( $editor_file )->post_parent );
	}

	/**
	 * Test cases for test_deleting_a_post_only_moves_files_that_belong_on_its_parent().
	 *
	 * @return array
	 */
	public function data_deleting_user() {
		return array(
			'author'  => array( 'author' ),
			'editor'  => array( 'editor' ),
			'no user' => array( null ),
		);
	}
}
