<?php

namespace WordPressdotorg\Events_2023;

defined( 'WPINC' ) || die();

add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\move_view_scripts_to_footer' );

/**
 * Print the map and event list scripts in the footer, so that React doesn't block the first paint.
 *
 * React is listed because Gutenberg registers it for the header, where it would stay.
 */
function move_view_scripts_to_footer() {
	$handles = array(
		'react',
		'react-dom',
		'react-jsx-runtime',
		'wporg-google-map-view-script',
		'wporg-event-list-view-script-2',
	);

	foreach ( $handles as $handle ) {
		wp_script_add_data( $handle, 'group', 1 );
	}
}
