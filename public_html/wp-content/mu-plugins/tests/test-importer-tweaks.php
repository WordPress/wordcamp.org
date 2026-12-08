<?php

namespace WordCamp\Tests;

use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * Class Test_Importer_Tweaks
 *
 * @group mu-plugins
 * @group importer-tweaks
 *
 * @package WordCamp\Tests
 */
class Test_Importer_Tweaks extends WP_UnitTestCase {

	/**
	 * Run a meta key through the registered `import_post_meta_key` filters.
	 *
	 * @param string|false $key The meta key the importer read from the WXR file.
	 *
	 * @return string|false The key the importer would store, or false if it is skipped.
	 */
	private function filter_key( $key ) {
		return apply_filters( 'import_post_meta_key', $key, 1, array() );
	}

	/**
	 * Meta keys that name a file on disk are not imported.
	 *
	 * @dataProvider data_file_path_meta_keys
	 *
	 * @param string $key A meta key that stores a filesystem path.
	 */
	public function test_file_path_meta_is_skipped( $key ) {
		$this->assertFalse( $this->filter_key( $key ) );
	}

	/**
	 * Data provider for test_file_path_meta_is_skipped().
	 *
	 * @return array[]
	 */
	public function data_file_path_meta_keys() {
		return array(
			'attached file'       => array( '_wp_attached_file' ),
			'attachment metadata' => array( '_wp_attachment_metadata' ),
			'font face file'      => array( '_wp_font_face_file' ),
		);
	}

	/**
	 * Meta the importer needs is still imported.
	 *
	 * Featured images, page templates and nav menu items all use protected (`_`-prefixed) keys, so
	 * they would be lost if the filter went by that prefix instead of naming the keys it skips.
	 *
	 * @dataProvider data_importable_meta_keys
	 *
	 * @param string $key A meta key a normal import depends on.
	 */
	public function test_importable_meta_is_kept( $key ) {
		$this->assertSame( $key, $this->filter_key( $key ) );
	}

	/**
	 * Data provider for test_importable_meta_is_kept().
	 *
	 * @return array[]
	 */
	public function data_importable_meta_keys() {
		return array(
			'featured image'   => array( '_thumbnail_id' ),
			'page template'    => array( '_wp_page_template' ),
			'menu item type'   => array( '_menu_item_type' ),
			'menu item parent' => array( '_menu_item_menu_item_parent' ),
			'menu item object' => array( '_menu_item_object_id' ),
			'image alt text'   => array( '_wp_attachment_image_alt' ),
			'unprotected key'  => array( 'tix_coupon' ),
		);
	}

	/**
	 * Anything that isn't a string is passed through untouched.
	 *
	 * `false` is the case that matters, since it means an earlier filter already skipped the key.
	 * The others are here to pin the guard, which exists so that a filter returning something
	 * unexpected is handed on rather than swallowed.
	 *
	 * @dataProvider data_non_string_keys
	 *
	 * @param mixed $key A value another filter could have returned in place of the key.
	 */
	public function test_non_string_key_passes_through( $key ) {
		$this->assertSame( $key, $this->filter_key( $key ) );
	}

	/**
	 * Data provider for test_non_string_key_passes_through().
	 *
	 * @return array[]
	 */
	public function data_non_string_keys() {
		return array(
			'already skipped' => array( false ),
			'null'            => array( null ),
			'array'           => array( array( 'unexpected' ) ),
		);
	}

	/**
	 * Run parsed posts through the registered `wp_import_posts` filters.
	 *
	 * @param array $posts The posts the importer read from the WXR file.
	 *
	 * @return string[] The titles left to import.
	 */
	private function imported_titles( $posts ) {
		return array_values( wp_list_pluck( apply_filters( 'wp_import_posts', $posts ), 'post_title' ) );
	}

	/**
	 * A post as the importer reads it from a WXR file.
	 *
	 * @param int    $post_id     The post ID in the file, or 0 for none.
	 * @param string $post_type   The post type.
	 * @param int    $post_parent The parent's ID in the file.
	 * @param array  $postmeta    The post's meta, as `key`/`value` pairs.
	 *
	 * @return array
	 */
	private function parsed_post( $post_id, $post_type, $post_parent = 0, $postmeta = array() ) {
		$post = array(
			'post_id'     => $post_id,
			'post_title'  => "$post_type $post_id",
			'post_type'   => $post_type,
			'post_parent' => (string) $post_parent,
			'status'      => 'attachment' === $post_type ? 'inherit' : 'publish',
			'postmeta'    => $postmeta,
		);

		if ( ! $post_id ) {
			unset( $post['post_id'] );
		}

		return $post;
	}

	/**
	 * A meta entry as the importer reads it from a WXR file.
	 *
	 * @param string $key   The meta key.
	 * @param string $value The meta value.
	 *
	 * @return array
	 */
	private function meta( $key, $value ) {
		return array(
			'key'   => $key,
			'value' => $value,
		);
	}

	/**
	 * @return array[]
	 */
	public function data_budget_imports() {
		$cases = array();

		foreach ( array( 'wcp_payment_request', 'wcb_reimbursement', 'wcb_sponsor_invoice' ) as $post_type ) {
			foreach ( array( 'site admin', 'super admin' ) as $user ) {
				$cases[ "$post_type, $user" ] = array( $post_type, $user );
			}
		}

		return $cases;
	}

	/**
	 * Imports leave out budget requests and their files, and keep everything else.
	 *
	 * @dataProvider data_budget_imports
	 *
	 * @param string $post_type A budget request post type.
	 * @param string $user      Who runs the import.
	 */
	public function test_import_leaves_out_budget_requests_and_their_files( $post_type, $user ) {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		if ( 'super admin' === $user ) {
			grant_super_admin( $user_id );
		}

		wp_set_current_user( $user_id );

		$this->assertSame( 'super admin' === $user, is_super_admin(), 'The fixture has the wrong role.' );

		$this->assertTrue( current_user_can( 'import' ), 'The fixture cannot import.' );

		$posts = array(
			$this->parsed_post( 5, 'attachment', 20 ),
			$this->parsed_post( 10, 'post' ),
			$this->parsed_post( 11, 'attachment', 10 ),
			$this->parsed_post( 20, $post_type ),
			$this->parsed_post( 21, 'attachment', 20 ),
			$this->parsed_post( 30, 'page' ),
			$this->parsed_post( 31, 'attachment' ),
			$this->parsed_post( 0, $post_type ),
		);

		$this->assertSame(
			array( 'post 10', 'attachment 11', 'page 30', 'attachment 31' ),
			$this->imported_titles( $posts )
		);
	}

	/**
	 * A budget file is left out even when its request isn't in the file.
	 */
	public function test_import_leaves_out_budget_files_on_their_own() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$posts = array(
			$this->parsed_post( 40, 'attachment', 20, array( $this->meta( '_wcorg_budget_file', '1' ) ) ),
			$this->parsed_post( 41, 'attachment', 0, array( $this->meta( '_wp_attachment_image_alt', 'Logo' ) ) ),
		);

		$this->assertSame( array( 'attachment 41' ), $this->imported_titles( $posts ) );
	}
}
