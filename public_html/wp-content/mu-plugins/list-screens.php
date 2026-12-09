<?php

namespace WordCamp\List_Screens;

defined( 'WPINC' ) || die();

add_action( 'load-edit.php', __NAMESPACE__ . '\require_screen_post_type' );

/**
 * List only the post type the screen was loaded for.
 */
function require_screen_post_type() {
	$screen = get_current_screen();

	// Read the way `wp_edit_posts_query()` reads it.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nothing is changed.
	$listed = $_GET['post_type'] ?? 'post';
	$listed = is_string( $listed ) && in_array( $listed, get_post_types(), true ) ? $listed : 'post';

	if ( ! $screen || $listed !== $screen->post_type ) {
		wp_die( esc_html__( 'Invalid post type.' ), '', array( 'response' => 400 ) );
	}
}
