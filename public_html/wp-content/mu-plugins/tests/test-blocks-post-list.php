<?php

namespace WordCamp\Tests;

use WP_Block_Type_Registry;
use WP_HTML_Tag_Processor;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

require_once dirname( __DIR__ ) . '/blocks/blocks.php';
require_once dirname( __DIR__ ) . '/blocks/includes/definitions.php';
require_once dirname( __DIR__ ) . '/blocks/includes/content.php';
require_once dirname( __DIR__ ) . '/blocks/source/components/item/controller.php';
require_once dirname( __DIR__ ) . '/blocks/source/components/image/controller.php';
require_once dirname( __DIR__ ) . '/blocks/source/components/post-list/controller.php';
require_once dirname( __DIR__ ) . '/blocks/source/blocks/organizers/controller.php';
require_once dirname( __DIR__ ) . '/blocks/source/blocks/sessions/controller.php';
require_once dirname( __DIR__ ) . '/blocks/source/blocks/speakers/controller.php';
require_once dirname( __DIR__ ) . '/blocks/source/blocks/sponsors/controller.php';

/**
 * Tests for the wrapper of the blocks that list posts.
 *
 * @group blocks
 */
class Test_Blocks_Post_List extends WP_UnitTestCase {
	/**
	 * Register the blocks, and render them from a page, since Sessions refuses to render inside a session.
	 */
	public function set_up() {
		parent::set_up();

		foreach ( array( 'organizers', 'sessions', 'speakers', 'sponsors' ) as $name ) {
			if ( ! WP_Block_Type_Registry::get_instance()->is_registered( "wordcamp/$name" ) ) {
				call_user_func( 'WordCamp\\Blocks\\' . ucfirst( $name ) . '\\init' );
			}
		}

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tear_down().
		$GLOBALS['post'] = self::factory()->post->create_and_get( array( 'post_type' => 'page' ) );
	}

	/**
	 * Reset the global the blocks read their current post from.
	 */
	public function tear_down() {
		unset( $GLOBALS['post'] );

		parent::tear_down();
	}

	/**
	 * The list keeps the classes that sites' custom CSS targets, and has the ones core adds.
	 *
	 * @dataProvider data_wrapper_classes
	 *
	 * @param string $name       The block's name, without its namespace.
	 * @param string $attributes The block's attributes, as saved in a post.
	 * @param array  $expected   The classes expected besides those every list has.
	 */
	public function test_wrapper_classes( string $name, string $attributes, array $expected ) {
		self::factory()->post->create( array(
			'post_type'  => 'wcb_' . rtrim( $name, 's' ),
			'post_title' => 'Listed item',
			'meta_input' => array( '_wcpt_session_time' => time() ),
		) );

		$output = do_blocks( "<!-- wp:wordcamp/$name $attributes /-->" );
		$this->assertStringContainsString( 'Listed item', $output );

		$tags = new WP_HTML_Tag_Processor( $output );
		$this->assertTrue( $tags->next_tag( 'ul' ) );

		$this->assertEqualsCanonicalizing(
			array_merge( array( 'wordcamp-block', 'wordcamp-post-list', "wordcamp-$name", "wp-block-wordcamp-$name" ), $expected ),
			iterator_to_array( $tags->class_list(), false )
		);
	}

	/**
	 * Each block with its default and its customized wrapper.
	 *
	 * @return array
	 */
	public function data_wrapper_classes(): array {
		$cases = array();

		foreach ( array( 'organizers', 'sessions', 'speakers', 'sponsors' ) as $name ) {
			$cases[ "$name, defaults" ]   = array( $name, '{"mode":"all"}', array( 'has-layout-list' ) );
			$cases[ "$name, customized" ] = array(
				$name,
				'{"mode":"all","layout":"grid","grid_columns":3,"align":"wide","className":"one two"}',
				array( 'has-layout-grid', 'has-grid-columns-3', 'alignwide', 'one', 'two' ),
			);
		}

		return $cases;
	}
}
