<?php

namespace WordCamp\Page_Cache\Tests;

use WP_Post;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * @group mu-plugins
 * @group page-cache
 */
class Test_Page_Cache extends WP_UnitTestCase {
	/**
	 * What WP Super Cache would do for each time it's asked to clear the cache, in order.
	 *
	 * @var bool[]
	 */
	protected $clears = array();

	/**
	 * Ask the filter at the same points as WP Super Cache does.
	 *
	 * See `wpsc_register_post_hooks()` and `wp_cache_post_edit()`. The plugin itself isn't loaded in tests.
	 */
	public function set_up() {
		parent::set_up();

		$this->clears = array();

		// These come from Jetpack and CampTix, which aren't always loaded. The last one is a made-up type.
		foreach ( array( 'feedback', 'jetpack_form', 'tix_email', 'wcorg_unknown' ) as $post_type ) {
			if ( ! post_type_exists( $post_type ) ) {
				register_post_type( $post_type, array( 'public' => false ) );
			}
		}

		add_action( 'wp_trash_post', array( $this, 'record_clear' ), 0 );
		add_action( 'delete_post', array( $this, 'record_clear' ), 0 );
		add_action( 'clean_post_cache', array( $this, 'record_clear' ) );
	}

	/**
	 * Mimic `wp_cache_post_edit()`.
	 *
	 * @param int $post_id
	 */
	public function record_clear( $post_id ) {
		$post = get_post( $post_id );

		if ( ! $post || ! in_array( get_post_status( $post ), array( 'publish', 'private' ), true ) ) {
			return;
		}

		$this->clears[] = apply_filters( 'wp_super_cache_clear_post_cache', true, $post );
	}

	/**
	 * @covers WordCamp\Page_Cache\skip_types_no_page_shows
	 *
	 * @dataProvider data_saving_a_post
	 *
	 * @param string $post_type
	 * @param bool   $expected
	 */
	public function test_saving_a_post( $post_type, $expected ) {
		$post_id = wp_insert_post( array(
			'post_type'   => $post_type,
			'post_status' => 'publish',
			'post_title'  => 'Page cache test',
		) );

		$this->assertNotEmpty( $this->clears );
		$this->assertSame( array( $expected ), array_values( array_unique( $this->clears ) ), 'Creating' );

		$this->clears = array();
		wp_update_post( array(
			'ID'         => $post_id,
			'post_title' => 'Page cache test, updated',
		) );

		$this->assertNotEmpty( $this->clears );
		$this->assertSame( array( $expected ), array_values( array_unique( $this->clears ) ), 'Updating' );
	}

	/**
	 * Test cases for `test_saving_a_post()`.
	 *
	 * @return array
	 */
	public function data_saving_a_post() {
		return array(
			'form response'                   => array( 'feedback', false ),
			'CampTix Notify job'              => array( 'tix_email', false ),
			'post'                            => array( 'post', true ),
			'page'                            => array( 'page', true ),
			'form'                            => array( 'jetpack_form', true ),
			'non-public type that is unknown' => array( 'wcorg_unknown', true ),
		);
	}

	/**
	 * @covers WordCamp\Page_Cache\skip_types_no_page_shows
	 *
	 * These aren't public either, but pages show the tickets that are left, who's attending, and so on. They're
	 * passed to the filter directly, because saving them makes CampTix look up the WordCamp on Central.
	 */
	public function test_non_public_types_that_affect_pages_still_clear() {
		foreach ( array( 'tix_attendee', 'tix_ticket', 'tix_coupon', 'tix_question', 'wp_template', 'wp_block' ) as $post_type ) {
			$post = new WP_Post( (object) array(
				'ID'          => 1,
				'post_type'   => $post_type,
				'post_status' => 'publish',
			) );

			$this->assertTrue( apply_filters( 'wp_super_cache_clear_post_cache', true, $post ), $post_type );
		}
	}

	/**
	 * @covers WordCamp\Page_Cache\skip_types_no_page_shows
	 *
	 * @dataProvider data_removing_a_response
	 *
	 * @param bool $force_delete
	 */
	public function test_removing_a_response_still_clears( $force_delete ) {
		$post_id = wp_insert_post( array(
			'post_type'   => 'feedback',
			'post_status' => 'publish',
			'post_title'  => 'Page cache test',
		) );

		$this->clears = array();

		if ( $force_delete ) {
			wp_delete_post( $post_id, true );
		} else {
			wp_trash_post( $post_id );
		}

		$this->assertContains( true, $this->clears );
	}

	/**
	 * Test cases for `test_removing_a_response_still_clears()`.
	 *
	 * @return array
	 */
	public function data_removing_a_response() {
		return array(
			'trash'  => array( false ),
			'delete' => array( true ),
		);
	}

	/**
	 * @covers WordCamp\Page_Cache\skip_types_no_page_shows
	 *
	 * Another plugin's decision to keep the cache should stand.
	 */
	public function test_earlier_refusal_is_kept() {
		$page = self::factory()->post->create_and_get( array( 'post_type' => 'page' ) );

		$this->assertFalse( apply_filters( 'wp_super_cache_clear_post_cache', false, $page ) );
	}
}
