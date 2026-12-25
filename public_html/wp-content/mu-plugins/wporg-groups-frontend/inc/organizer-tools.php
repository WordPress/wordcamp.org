<?php
/**
 * Loads the organizer tools' scripts when they're first needed.
 *
 * The event and settings modals are built on the block editor, about 80
 * scripts that used to run on every page view by an organizer, whether or not
 * they opened one. Here those scripts are held back, and printed inside a
 * `<template>` at the end of the page, where the browser neither downloads
 * nor runs them. `js/organizer-tools.js` puts them on the page when an
 * organizer goes to open a modal.
 *
 * WordPress still resolves and prints them, so the order, translations,
 * settings and nonces are the ones the page would have had anyway.
 * Stylesheets aren't held back: they'd land after the theme's and win.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Organizer_Tools;

defined( 'WPINC' ) || die();

use const WordCamp\Groups\Frontend\Modal\CREATE_EVENT_FRAGMENT;

/**
 * A script with no file of its own. The held back scripts are its dependencies.
 */
const HELD_HANDLE   = 'wporg-groups-organizer-tools';
const LOADER_HANDLE = 'wporg-groups-organizer-tools-loader';

/**
 * Bootstrap.
 */
function bootstrap(): void {
	// After `Modal\localize_block_script()`, on the same hooks.
	add_filter( 'render_block_wporg/event-manage', __NAMESPACE__ . '\hold_back_view_script', 11, 3 );
	add_filter( 'render_block_wporg/group-settings', __NAMESPACE__ . '\hold_back_view_script', 11, 3 );

	// Either side of the last `wp_enqueue_scripts` callbacks.
	add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\enqueue_for_late_additions', PHP_INT_MAX - 1 );
	add_action( 'wp_head', __NAMESPACE__ . '\hold_back_late_additions', 2 );

	// Either side of `WP_Script_Modules::print_import_map()`, after the head's scripts are printed.
	add_action( 'wp_head', __NAMESPACE__ . '\enqueue_held_scripts', 9 );
	add_action( 'wp_head', __NAMESPACE__ . '\dequeue_after_import_map', 11 );

	// After `wp_print_footer_scripts()`, so scripts the page has already printed aren't repeated.
	add_action( 'wp_footer', __NAMESPACE__ . '\print_held_scripts', 21 );
}

/**
 * Take scripts out of the page's queue, to be loaded when they're needed.
 *
 * One that something else on the page depends on is still printed normally.
 *
 * The newest go first, so the modals' own scripts, held back while the page's
 * blocks render, run last. A modal can open as soon as its script runs.
 *
 * @param string[] $handles Script handles.
 */
function hold_back( array $handles ): void {
	$handles = array_filter( $handles, fn( $handle ) => wp_script_is( $handle, 'registered' ) );

	wp_dequeue_script( $handles );
	wp_register_script( HELD_HANDLE, false, array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- No file.

	$held       = wp_scripts()->query( HELD_HANDLE );
	$held->deps = array_values( array_unique( array_merge( $handles, $held->deps ) ) );
}

/**
 * Hold back a modal block's view script, and add the script that loads it.
 *
 * @param string    $content  Block HTML.
 * @param array     $block    Parsed block data.
 * @param \WP_Block $instance The block.
 * @return string Unmodified block HTML.
 */
function hold_back_view_script( string $content, array $block, \WP_Block $instance ): string {
	// Nothing to open. Core drops an empty block's scripts by itself.
	if ( '' === trim( $content ) ) {
		return $content;
	}

	hold_back( $instance->block_type->view_script_handles );

	wp_enqueue_script(
		LOADER_HANDLE,
		plugins_url( 'js/organizer-tools.js', __DIR__ ),
		array(),
		filemtime( dirname( __DIR__ ) . '/js/organizer-tools.js' ),
		true
	);

	return $content;
}

/**
 * Whether the page has a modal block, and so needs the held back scripts.
 */
function has_tools(): bool {
	return wp_script_is( LOADER_HANDLE, 'enqueued' ) || wp_script_is( LOADER_HANDLE, 'done' );
}

/**
 * Queue the held back scripts for the last `wp_enqueue_scripts` callbacks.
 *
 * GatherPress adds a timezone fix there, only if `wp-date` is in the queue.
 */
function enqueue_for_late_additions(): void {
	if ( has_tools() ) {
		wp_scripts()->add_data( HELD_HANDLE, 'wporg_queue_before', wp_scripts()->queue );
		enqueue_held_scripts();
	}
}

/**
 * Take the held back scripts out of the queue again, and with them any that
 * those callbacks added and that need one of them.
 */
function hold_back_late_additions(): void {
	$before = wp_scripts()->get_data( HELD_HANDLE, 'wporg_queue_before' );

	if ( ! $before ) {
		return;
	}

	$added = array_diff( wp_scripts()->queue, $before, array( HELD_HANDLE ) );
	wp_dequeue_script( array( HELD_HANDLE, ...$added ) );

	foreach ( $added as $handle ) {
		$deps  = wp_scripts()->query( $handle )->deps ?? array();
		$unmet = array_filter( $deps, fn( $dep ) => ! wp_script_is( $dep, 'enqueued' ) );

		if ( $unmet ) {
			hold_back( array( $handle ) );
		} else {
			wp_enqueue_script( $handle );
		}
	}
}

/**
 * Queue the held back scripts while the import map is printed.
 *
 * The block editor imports some script modules by name, such as the one for
 * inline math. Those names only work if they're in the page's import map, and
 * core builds that from the scripts in the queue.
 */
function enqueue_held_scripts(): void {
	if ( has_tools() ) {
		wp_enqueue_script( HELD_HANDLE );
	}
}

/**
 * Take the held back scripts out of the queue again.
 */
function dequeue_after_import_map(): void {
	wp_dequeue_script( HELD_HANDLE );
}

/**
 * Print the held back scripts where they don't load, and the element that
 * says how loading them is going.
 */
function print_held_scripts(): void {
	if ( ! has_tools() ) {
		return;
	}

	printf(
		'<template id="wporg-groups-organizer-tools" data-create-hash="%s">',
		esc_attr( '#' . CREATE_EVENT_FRAGMENT )
	);
	wp_scripts()->do_items( array( HELD_HANDLE ) );
	echo '</template>';

	printf(
		'<div id="wporg-groups-organizer-tools-status" class="wporg-groups-tools-status" role="status" data-loading="%1$s" data-failed="%2$s" data-retry="%3$s"></div>',
		esc_attr__( 'Loading organizer tools…', 'wordcamporg' ),
		esc_attr__( 'The organizer tools could not be loaded. Check your connection and try again.', 'wordcamporg' ),
		esc_attr__( 'Try again', 'wordcamporg' )
	);
}
