<?php

namespace WordCamp\Groups\Tests;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/../../wporg-groups-frontend/tests/class-groups-testcase.php';

/**
 * Coverage for the `groups-site` header's local navigation bar.
 *
 * The bar's items are hardcoded in the theme rather than provisioned as a nav
 * menu, so `add_local_navigation_menus()` is the whole definition of what a
 * visitor sees up there — and it is built per request, because some of the
 * items depend on who is looking.
 *
 * @group groups
 */
class Test_Groups_Site_Navigation extends Groups_TestCase {

	const THEME_DIR = SUT_WP_CONTENT_DIR . 'themes/groups-site/';

	/**
	 * Load the theme's functions; `groups-site` isn't the active theme here.
	 *
	 * @param \WP_UnitTest_Factory $factory Shared fixture factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		parent::wpSetUpBeforeClass( $factory );

		require_once self::THEME_DIR . 'functions.php';
	}

	/**
	 * Reset the current user between tests; the filter reads it.
	 */
	protected function tearDown(): void {
		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * The labels of the local-navigation items, in the order they render.
	 *
	 * @return string[]
	 */
	protected function get_labels(): array {
		$menus = \WordCamp\Groups\Site\add_local_navigation_menus( array() );

		return wp_list_pluck( $menus['local-navigation'], 'label' );
	}

	/**
	 * Publish one of the pages provisioning gives a group.
	 *
	 * @param string $slug   Page slug.
	 * @param string $status Post status to create it with.
	 * @return int Page ID.
	 */
	protected function create_group_page( string $slug, string $status = 'publish' ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => $slug,
				'post_status' => $status,
			)
		);
	}

	/**
	 * Every visitor gets the group's pages, since the bar is served from the
	 * page cache. Only the account item depends on who's looking.
	 */
	public function test_everyone_gets_the_groups_pages() {
		$this->create_group_page( 'members' );
		$this->create_group_page( 'contact' );

		$this->assertSame( array( 'All Events', 'Members', 'Contact', 'Log in' ), $this->get_labels() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( array( 'All Events', 'Members', 'Contact', 'Log out' ), $this->get_labels() );
	}

	/**
	 * The URLs are relative because the navigation extension resolves them
	 * through `get_page_by_path()` to mark the item current; an absolute URL
	 * renders the link but never highlights it.
	 */
	public function test_page_links_can_be_marked_current() {
		$page_ids = array( $this->create_group_page( 'members' ), $this->create_group_page( 'contact' ) );

		$menus = \WordCamp\Groups\Site\add_local_navigation_menus( array() );

		foreach ( $page_ids as $index => $page_id ) {
			$url = $menus['local-navigation'][ $index + 1 ]['url'];

			$this->assertStringStartsWith( '/', $url );
			$this->assertSame( $page_id, get_page_by_path( $url )->ID );
			$this->assertSame( get_permalink( $page_id ), home_url( $url ) );
		}
	}

	/**
	 * A missing or unpublished page would 404 for visitors, so it isn't linked.
	 */
	public function test_missing_and_unpublished_pages_are_not_linked() {
		$this->assertSame( array( 'All Events', 'Log in' ), $this->get_labels() );

		$this->create_group_page( 'members', 'draft' );
		$this->create_group_page( 'contact', 'draft' );

		$this->assertSame( array( 'All Events', 'Log in' ), $this->get_labels() );
	}

	/**
	 * Menus for other slugs are left alone.
	 */
	public function test_other_menus_are_preserved() {
		$menus = \WordCamp\Groups\Site\add_local_navigation_menus(
			array(
				'global-navigation' => array(
					array(
						'label' => 'Kept', 'url' => 'https://example.org/',
					),
				),
			)
		);

		$this->assertArrayHasKey( 'global-navigation', $menus );
		$this->assertSame( 'Kept', $menus['global-navigation'][0]['label'] );
	}
}
