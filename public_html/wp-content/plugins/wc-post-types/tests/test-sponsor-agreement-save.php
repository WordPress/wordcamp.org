<?php

namespace WordCamp\WC_Post_Types\Tests;

use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * Tests for the agreement ID `save_post_sponsor()` stores.
 *
 * @group wc-post-types
 */
class Test_Sponsor_Agreement_Save extends WP_UnitTestCase {
	/**
	 * @var int
	 */
	protected static $contributor;

	/**
	 * @var int
	 */
	protected static $editor;

	/**
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$contributor = $factory->user->create( array( 'role' => 'contributor' ) );
		self::$editor      = $factory->user->create( array( 'role' => 'editor' ) );
	}

	/**
	 * Reset the request.
	 */
	public function tear_down() {
		unset( $_POST['wcpt-meta-sponsor-info'], $_POST['_wcpt_sponsor_agreement'] );
		parent::tear_down();
	}

	/**
	 * Create an attachment.
	 *
	 * @param int $author
	 *
	 * @return int
	 */
	protected function create_file( $author ) {
		return self::factory()->attachment->create_object( array(
			'file'           => 'file.pdf',
			'post_parent'    => 0,
			'post_status'    => 'inherit',
			'post_mime_type' => 'application/pdf',
			'post_author'    => $author,
		) );
	}

	/**
	 * Save a sponsor as the current user, the way its edit screen does.
	 *
	 * @param int $sponsor_id
	 * @param int $agreement_id
	 *
	 * @return int The stored agreement ID.
	 */
	protected function save_sponsor( $sponsor_id, $agreement_id ) {
		$_POST['wcpt-meta-sponsor-info']  = wp_create_nonce( 'edit-sponsor-info' );
		$_POST['_wcpt_sponsor_agreement'] = (string) $agreement_id;

		wp_update_post( array( 'ID' => $sponsor_id ) );

		return absint( get_post_meta( $sponsor_id, '_wcpt_sponsor_agreement', true ) );
	}

	/**
	 * A Contributor can name their own upload, but not someone else's file or a non-attachment.
	 *
	 * @covers \WordCamp_Post_Types_Plugin::save_post_sponsor
	 */
	public function test_contributor_agreement() {
		wp_set_current_user( self::$contributor );

		$sponsor_id  = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'draft',
			'post_author' => self::$contributor,
		) );
		$own_file    = $this->create_file( self::$contributor );
		$others_file = $this->create_file( self::$editor );

		$this->assertSame( $own_file, $this->save_sponsor( $sponsor_id, $own_file ) );
		$this->assertSame( $own_file, $this->save_sponsor( $sponsor_id, $others_file ) );
		$this->assertSame( $own_file, $this->save_sponsor( $sponsor_id, $sponsor_id ) );
		$this->assertSame( 0, $this->save_sponsor( $sponsor_id, 0 ) );
	}

	/**
	 * An existing agreement an organizer set is kept when the Contributor saves again.
	 *
	 * @covers \WordCamp_Post_Types_Plugin::save_post_sponsor
	 */
	public function test_unchanged_agreement_is_kept() {
		$sponsor_id  = self::factory()->post->create( array(
			'post_type'   => 'wcb_sponsor',
			'post_status' => 'draft',
			'post_author' => self::$contributor,
		) );
		$others_file = $this->create_file( self::$editor );

		wp_set_current_user( self::$editor );
		$this->assertSame( $others_file, $this->save_sponsor( $sponsor_id, $others_file ) );

		wp_set_current_user( self::$contributor );
		$this->assertSame( $others_file, $this->save_sponsor( $sponsor_id, $others_file ) );
	}
}
