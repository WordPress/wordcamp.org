<?php

namespace WordCamp\Groups\Tests;

use function WordCamp\Groups\Frontend\Modal\enqueue_supplementary_assets;
use function WordCamp\Groups\Frontend\Organizer_Tools\{ dequeue_after_import_map, enqueue_for_late_additions, enqueue_held_scripts, hold_back, hold_back_late_additions };

use const WordCamp\Groups\Frontend\Organizer_Tools\HELD_HANDLE;
use const WordCamp\Groups\Frontend\Organizer_Tools\LOADER_HANDLE;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * The event and settings modals' scripts are on the page, but don't load
 * until they're needed.
 *
 * @group groups
 */
class Test_Organizer_Tools extends Groups_TestCase {

	/**
	 * The queue before each test, which `wp_scripts()` keeps between them.
	 *
	 * @var array
	 */
	private $queue;

	/**
	 * Start with nothing held back.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->queue        = wp_scripts()->queue;
		wp_scripts()->queue = array();
		wp_scripts()->done  = array();
		wp_deregister_script( HELD_HANDLE );
	}

	/**
	 * Put the queue back.
	 */
	public function tear_down(): void {
		wp_scripts()->queue = $this->queue;
		wp_scripts()->done  = array();
		wp_deregister_script( HELD_HANDLE );

		parent::tear_down();
	}

	/**
	 * Render both blocks the way the group's home page does.
	 *
	 * @param string $role The current user's role.
	 */
	private function render_as( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		$this->go_to( home_url( '/' ) );

		do_blocks( '<!-- wp:wporg/event-manage {"mode":"create"} /--><!-- wp:wporg/group-settings /-->' );
	}

	/**
	 * An organizer's page queues the small loader, not the block editor.
	 */
	public function test_organizer_page_only_queues_the_loader(): void {
		$this->render_as( 'editor' );

		$this->assertTrue( wp_script_is( LOADER_HANDLE, 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'wporg-event-manage-view-script', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'wporg-group-settings-view-script', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'wp-block-editor', 'enqueued' ) );
	}

	/**
	 * The held back scripts are printed inside the template, each dependency
	 * before what needs it, along with the modal's config.
	 */
	public function test_held_scripts_are_printed_in_a_template(): void {
		$this->render_as( 'editor' );

		$html = get_echo( 'WordCamp\Groups\Frontend\Organizer_Tools\print_held_scripts' );

		$this->assertMatchesRegularExpression( '#^<template [^>]*data-create-hash="\#create-event">.*</template><div [^>]*role="status"#s', $html );
		$this->assertStringContainsString( 'var wporgGroupsEventModal =', $html );
		$this->assertStringContainsString( 'id="wporg-group-settings-view-script-js"', $html );
		$this->assertLessThan(
			strpos( $html, 'id="wporg-event-manage-view-script-js"' ),
			strpos( $html, 'id="wp-block-editor-js"' )
		);
	}

	/**
	 * A script the page has already printed isn't loaded a second time.
	 */
	public function test_printed_scripts_are_not_repeated(): void {
		$this->render_as( 'editor' );
		get_echo( 'wp_print_scripts', array( array( 'wp-i18n' ) ) );

		$html = get_echo( 'WordCamp\Groups\Frontend\Organizer_Tools\print_held_scripts' );

		$this->assertStringNotContainsString( 'id="wp-i18n-js"', $html );
		$this->assertStringContainsString( 'id="wp-components-js"', $html );
	}

	/**
	 * Members get neither the scripts nor the loader.
	 */
	public function test_member_page_has_nothing(): void {
		$this->render_as( 'subscriber' );

		$this->assertFalse( wp_script_is( LOADER_HANDLE, 'enqueued' ) );
		$this->assertSame( '', get_echo( 'WordCamp\Groups\Frontend\Organizer_Tools\print_held_scripts' ) );
	}

	/**
	 * The media library's scripts are held back too, but not one that was
	 * already in the queue for something else.
	 */
	public function test_media_library_is_held_back(): void {
		global $wp_actions;
		unset( $wp_actions['wp_enqueue_media'] ); // It only runs once per request.

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		wp_enqueue_script( 'media-audiovideo' );
		enqueue_supplementary_assets();

		$this->assertContains( 'media-editor', wp_scripts()->query( HELD_HANDLE )->deps );
		$this->assertSame( array( 'media-audiovideo' ), wp_scripts()->queue );
		$this->assertTrue( wp_style_is( 'media-views', 'enqueued' ) );
	}

	/**
	 * One missing script would otherwise stop all of them from being printed.
	 */
	public function test_unregistered_scripts_are_ignored(): void {
		$this->render_as( 'editor' );
		hold_back( array( 'wporg-no-such-script' ) );

		$this->assertStringContainsString(
			'id="wporg-event-manage-view-script-js"',
			get_echo( 'WordCamp\Groups\Frontend\Organizer_Tools\print_held_scripts' )
		);
	}

	/**
	 * The scripts are in the queue only while the import map is made from it.
	 */
	public function test_queued_for_the_import_map(): void {
		$this->render_as( 'editor' );

		enqueue_held_scripts();
		$this->assertTrue( wp_script_is( 'wp-block-library', 'enqueued' ) );

		dequeue_after_import_map();
		$this->assertFalse( wp_script_is( 'wp-block-library', 'enqueued' ) );
	}

	/**
	 * GatherPress adds its timezone fix only when `wp-date` is in the queue.
	 * It has to be held back along with it, not lost, while a script that
	 * doesn't need the held back ones stays in the queue.
	 */
	public function test_late_additions_are_kept(): void {
		$this->render_as( 'editor' );

		enqueue_for_late_additions();
		$this->assertTrue( wp_script_is( 'wp-date', 'enqueued' ) );
		wp_enqueue_script( 'test-date-fix', 'https://example.org/fix.js', array( 'wp-date' ), '1', true );
		wp_enqueue_script( 'test-unrelated', 'https://example.org/other.js', array(), '1', true );
		hold_back_late_additions();

		$this->assertFalse( wp_script_is( 'wp-date', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'test-date-fix', 'enqueued' ) );
		$this->assertTrue( wp_script_is( 'test-unrelated', 'enqueued' ) );

		// Before the modals' own scripts, which can open one as soon as they run.
		$html = get_echo( 'WordCamp\Groups\Frontend\Organizer_Tools\print_held_scripts' );
		$this->assertLessThan(
			strpos( $html, 'id="wporg-event-manage-view-script-js"' ),
			strpos( $html, 'id="test-date-fix-js"' )
		);
	}
}
