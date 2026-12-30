<?php

namespace WordCamp\WC_Post_Types\Tests;

use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * The legacy list shortcodes inside posts they list.
 *
 * @group wc-post-types
 */
class Test_List_Shortcodes extends WP_UnitTestCase {
	/**
	 * A list shortcode in a listed post is left out, so each list renders once.
	 *
	 * @dataProvider data_list_shortcodes
	 *
	 * @param string $tag       The shortcode.
	 * @param string $post_type The post type it lists.
	 */
	public function test_list_shortcode_inside_a_listed_post_is_left_out( $tag, $post_type ) {
		$args = array(
			'post_type'    => $post_type,
			'post_status'  => 'publish',
			'post_content' => "Listed body. [$tag]",
		);

		self::factory()->post->create_many( 3, $args );

		$output = do_shortcode( "[$tag]" );

		$this->assertSame( 3, substr_count( $output, 'Listed body.' ) );

		// The next top-level list still renders.
		$this->assertSame( $output, do_shortcode( "[$tag]" ) );
	}

	/**
	 * Each list shortcode and the post type it lists.
	 *
	 * @return array
	 */
	public function data_list_shortcodes() {
		return array(
			'speakers'   => array( 'speakers', 'wcb_speaker' ),
			'organizers' => array( 'organizers', 'wcb_organizer' ),
		);
	}
}
