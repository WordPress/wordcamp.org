<?php

namespace WordCamp\Attachment_Parents;

defined( 'WPINC' ) || die();

/*
 * Files are attached to posts by people who can edit both the file and the post.
 *
 * Priority 20, so plugins with their own rules for their posts, like WordCamp Payments, go first.
 */
add_filter( 'wp_insert_attachment_data', __NAMESPACE__ . '\keep_parent_unless_editable', 20, 4 );
add_action( 'before_delete_post', __NAMESPACE__ . '\detach_files_before_delete', 10, 2 );

/**
 * Keep a file on its current post unless the user can edit the new one.
 *
 * Code that runs without a user, like cron and WP-CLI, isn't limited. Neither is detaching a file.
 *
 * @param array $data        The attachment's post fields.
 * @param array $postarr     The fields passed in, `ID` among them on an update.
 * @param array $unsanitized Unused.
 * @param bool  $update      Whether an existing attachment is being saved.
 *
 * @return array
 */
function keep_parent_unless_editable( $data, $postarr, $unsanitized = array(), $update = false ) {
	$new_parent = (int) $data['post_parent'];

	// Core checks the post itself when a file is uploaded.
	if ( ! $update || ! $new_parent || ! get_current_user_id() ) {
		return $data;
	}

	$current_parent = (int) get_post_field( 'post_parent', $postarr['ID'] );

	if ( $new_parent !== $current_parent && ! current_user_can( 'edit_post', $new_parent ) ) {
		$data['post_parent'] = $current_parent;
	}

	return $data;
}

/**
 * Detach files from a post that's about to be deleted, when they don't belong on its parent.
 *
 * Core moves a deleted post's files to the post's parent. This goes by the file's author, because cron deletes
 * trashed posts without a user.
 *
 * @param int      $post_id
 * @param \WP_Post $post
 */
function detach_files_before_delete( $post_id, $post ) {
	global $wpdb;

	if ( ! $post->post_parent || 'revision' === $post->post_type ) {
		return;
	}

	// Not `get_posts()`, because files can have any status, including `private` and `trash`.
	$files = $wpdb->get_results( $wpdb->prepare(
		"SELECT ID, post_author FROM $wpdb->posts WHERE post_parent = %d AND post_type = 'attachment'",
		$post_id
	) );

	foreach ( $files as $file ) {
		if ( user_can( (int) $file->post_author, 'edit_post', $post->post_parent ) ) {
			continue;
		}

		wp_update_post( array(
			'ID'          => (int) $file->ID,
			'post_parent' => 0,
		) );
	}
}
