<?php

namespace WordCamp\Central_Theme\Tests;

use WordCamp_Central_Theme;
use WP_Post;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

/**
 * Tests for the classes the Central theme puts on menu items.
 *
 * @group central-theme
 */
class Test_Nav_Menu_CSS_Class extends WP_UnitTestCase {
	/**
	 * Load the theme's functions; `wordcamp-central-2012` isn't the active theme here.
	 *
	 * @param \WP_UnitTest_Factory $factory
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		require_once SUT_WP_CONTENT_DIR . 'themes/wordcamp-central-2012/functions.php';
	}

	/**
	 * Filter a menu item's classes while a post of the given type is the current post.
	 *
	 * @param string $post_type The type of the post being viewed.
	 * @param string $path      The path the menu item links to.
	 * @param array  $classes   The classes core gave the menu item.
	 *
	 * @return array
	 */
	protected function filter_classes( $post_type, $path, $classes ) {
		// `get_post_type()` reads the global post. Reset by `tear_down()`.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- standing in for the viewed post.
		$GLOBALS['post'] = new WP_Post(
			(object) array(
				'ID'        => 987654321,
				'post_type' => $post_type,
				'filter'    => 'raw',
			)
		);

		$item = (object) array( 'url' => home_url( $path ) );

		return array_values( WordCamp_Central_Theme::nav_menu_css_class( $classes, $item, (object) array() ) );
	}

	/**
	 * @covers WordCamp_Central_Theme::nav_menu_css_class
	 *
	 * @dataProvider data_nav_menu_css_class
	 *
	 * @param string $post_type
	 * @param string $path
	 * @param array  $classes
	 * @param array  $expected
	 */
	public function test_nav_menu_css_class( $post_type, $path, $classes, $expected ) {
		$this->assertSame( $expected, $this->filter_classes( $post_type, $path, $classes ) );
	}

	/**
	 * Test cases for test_nav_menu_css_class().
	 *
	 * @return array
	 */
	public function data_nav_menu_css_class() {
		return array(
			'WordCamp page, other item keeps its classes' => array(
				'post_type' => 'wordcamp',
				'path'      => '/about/',
				'classes'   => array( 'menu-item', 'menu-item-type-post_type', 'menu-item-has-children', 'menu-item-42' ),
				'expected'  => array( 'menu-item', 'menu-item-type-post_type', 'menu-item-has-children', 'menu-item-42' ),
			),

			'WordCamp page, other item loses only the current classes' => array(
				'post_type' => 'wordcamp',
				'path'      => '/about/',
				'classes'   => array( 'menu-item', 'current-menu-item', 'current_page_parent', 'current_page_ancestor', 'menu-item-42' ),
				'expected'  => array( 'menu-item', 'menu-item-42' ),
			),

			'WordCamp page, Schedule becomes current' => array(
				'post_type' => 'wordcamp',
				'path'      => '/schedule/',
				'classes'   => array( 'menu-item', 'menu-item-7' ),
				'expected'  => array( 'menu-item', 'menu-item-7', 'current-menu-item' ),
			),

			'WordCamp page, Schedule link without a trailing slash' => array(
				'post_type' => 'wordcamp',
				'path'      => '/schedule',
				'classes'   => array( 'menu-item', 'menu-item-7' ),
				'expected'  => array( 'menu-item', 'menu-item-7', 'current-menu-item' ),
			),

			'Other page, classes untouched' => array(
				'post_type' => 'page',
				'path'      => '/about/',
				'classes'   => array( 'menu-item', 'current-menu-item', 'menu-item-42' ),
				'expected'  => array( 'menu-item', 'current-menu-item', 'menu-item-42' ),
			),
		);
	}
}
