<?php
/**
 * Let organizers set the featured image on their own WordCamp post.
 *
 * Organizers are added to Central as Contributors, and core only adds the Featured image box for users who
 * can `upload_files`. So organizers could fill out their WordCamp listing but never add its image, and a
 * wrangler had to add it by hand (#597).
 *
 * Their role stays the same. They get `upload_files` only for requests about a WordCamp post they're the
 * author of and can already edit: its edit screen, and the media modal's upload and library requests, which
 * name the post in `post_id`. The modal can also ask for the details of their own uploads and of the post's
 * current image. While they have it this way, they can only upload images and the media modal only lists
 * their own uploads. They can't attach those to a post they can't edit.
 */

namespace WordCamp\WCPT\Organizer_Featured_Image;

use WP_Post;

defined( 'WPINC' ) || die();

add_filter( 'user_has_cap', __NAMESPACE__ . '\allow_uploads_for_own_wordcamp', 10, 4 );
add_filter( 'ajax_query_attachments_args', __NAMESPACE__ . '\limit_media_library_to_own_uploads' );
add_filter( 'upload_mimes', __NAMESPACE__ . '\limit_upload_types_to_images', 10, 2 );
add_filter( 'wp_insert_attachment_data', __NAMESPACE__ . '\keep_uploads_off_other_posts', 10, 4 );

/**
 * The WordCamp post the current admin request is about, if it's one this feature covers.
 *
 * @param \WP_User $user The user making the request.
 *
 * @return WP_Post|null
 */
function get_wordcamp_from_request( $user ) {
	global $pagenow;

	// This also covers REST requests that run inside an admin screen.
	if ( wp_is_rest_endpoint() ) {
		return null;
	}

	// phpcs:disable WordPress.Security.NonceVerification -- This only reads which post the request is about. Core checks the nonce and `edit_post` before it acts.
	$action = $_REQUEST['action'] ?? '';

	switch ( $pagenow ) {
		case 'post.php':
			$post_id = $_GET['post'] ?? $_POST['post_ID'] ?? 0;
			break;

		case 'async-upload.php':
			// Any other action reaches a legacy handler that shows the details of any attachment.
			$post_id = 'upload-attachment' === $action ? ( $_REQUEST['post_id'] ?? 0 ) : 0;
			break;

		case 'admin-ajax.php':
			// Core only sends the attachment's ID for this one.
			if ( 'get-attachment' === $action ) {
				return get_wordcamp_for_attachment( absint( $_REQUEST['id'] ?? 0 ), $user );
			}

			$post_id = in_array( $action, array( 'query-attachments', 'upload-attachment' ), true ) ? ( $_REQUEST['post_id'] ?? 0 ) : 0;
			break;

		default:
			$post_id = 0;
	}
	// phpcs:enable

	$post = $post_id ? get_post( absint( $post_id ) ) : null;

	if ( ! $post || WCPT_POST_TYPE_ID !== $post->post_type ) {
		return null;
	}

	return $post;
}

/**
 * The user's own WordCamp post that lets them see an attachment's details.
 *
 * That's the post whose current image it is, or any of their posts if they uploaded it themselves.
 *
 * @param int      $attachment_id The attachment ID.
 * @param \WP_User $user          The user making the request.
 *
 * @return WP_Post|null
 */
function get_wordcamp_for_attachment( $attachment_id, $user ) {
	$attachment = $attachment_id ? get_post( $attachment_id ) : null;

	if ( ! $attachment || 'attachment' !== $attachment->post_type || ! $user->exists() ) {
		return null;
	}

	$is_own_upload = (int) $attachment->post_author === $user->ID;
	$wordcamps     = get_posts(
		array(
			'post_type'   => WCPT_POST_TYPE_ID,
			'post_status' => array_values( get_post_stati() ),
			'author'      => $user->ID,
			'numberposts' => -1,
		)
	);

	foreach ( $wordcamps as $wordcamp ) {
		$is_current_image = get_post_thumbnail_id( $wordcamp ) === $attachment->ID;

		if ( ( $is_own_upload || $is_current_image ) && user_can( $user, 'edit_post', $wordcamp->ID ) ) {
			return $wordcamp;
		}
	}

	return null;
}

/**
 * Give `upload_files` to an organizer working on their own WordCamp post.
 *
 * Mentors can edit their mentee's post too, so `edit_post` isn't enough to tell that it's theirs.
 *
 * @param array    $allcaps All the capabilities of the user.
 * @param string[] $caps    The primitive capabilities being checked.
 * @param array    $args    The requested capability and its arguments.
 * @param \WP_User $user    The user being checked.
 *
 * @return array
 */
function allow_uploads_for_own_wordcamp( $allcaps, $caps, $args, $user ) {
	static $checking = false;

	if ( $checking || ! in_array( 'upload_files', $caps, true ) || ! empty( $allcaps['upload_files'] ) ) {
		return $allcaps;
	}

	// `edit_post` runs this filter again, so don't let it recurse.
	$checking = true;
	$wordcamp = get_wordcamp_from_request( $user );
	$is_own   = $wordcamp && (int) $wordcamp->post_author === $user->ID;
	$can_edit = $is_own && user_can( $user, 'edit_post', $wordcamp->ID );
	$checking = false;

	if ( $can_edit ) {
		$allcaps['upload_files'] = true;
	}

	return $allcaps;
}

/**
 * Whether a user can upload without this feature.
 *
 * This turns the grant off to check, rather than looking at their role, because super admins and subroles can
 * have the capability without it being in `WP_User::$allcaps`.
 *
 * @param \WP_User $user
 *
 * @return bool
 */
function can_upload_without_grant( $user ) {
	remove_filter( 'user_has_cap', __NAMESPACE__ . '\allow_uploads_for_own_wordcamp', 10 );
	$can_upload = user_can( $user, 'upload_files' );
	add_filter( 'user_has_cap', __NAMESPACE__ . '\allow_uploads_for_own_wordcamp', 10, 4 );

	return $can_upload;
}

/**
 * Whether a user can upload only because of this feature.
 *
 * @param \WP_User|null $user Defaults to the current user.
 *
 * @return bool
 */
function uploads_only_through_wordcamp( $user = null ) {
	$user = $user ?? wp_get_current_user();

	return user_can( $user, 'upload_files' ) && ! can_upload_without_grant( $user );
}

/**
 * Only list an organizer's own uploads in the media modal.
 *
 * @param array $query Query arguments for the media modal's library.
 *
 * @return array
 */
function limit_media_library_to_own_uploads( $query ) {
	if ( uploads_only_through_wordcamp() ) {
		$query['author'] = get_current_user_id();
	}

	return $query;
}

/**
 * Only allow organizers to upload images.
 *
 * @param array             $mimes Allowed file extensions and their MIME types.
 * @param int|\WP_User|null $user  The user the list is for, if core passed one.
 *
 * @return array
 */
function limit_upload_types_to_images( $mimes, $user = null ) {
	if ( is_int( $user ) ) {
		$user = get_user_by( 'id', $user );
	}

	if ( ! uploads_only_through_wordcamp( $user instanceof \WP_User ? $user : null ) ) {
		return $mimes;
	}

	return array_filter(
		$mimes,
		function ( $mime ) {
			return 0 === strpos( $mime, 'image/' );
		}
	);
}

/**
 * Don't let organizers attach their uploads to a post they can't edit.
 *
 * Core lets anyone who can edit an attachment change its parent, without checking the new one. This can't use
 * `uploads_only_through_wordcamp()`, because saving an attachment doesn't need `upload_files`.
 *
 * @param array $data                Slashed, sanitized attachment data.
 * @param array $postarr             Slashed, sanitized attachment data, before processing.
 * @param array $unsanitized_postarr Slashed attachment data as passed to `wp_insert_post()`.
 * @param bool  $update              Whether an existing attachment is being updated.
 *
 * @return array
 */
function keep_uploads_off_other_posts( $data, $postarr, $unsanitized_postarr, $update ) {
	$user       = wp_get_current_user();
	$new_parent = (int) $data['post_parent'];

	// Detaching doesn't affect another post, and code that runs without a user isn't an organizer.
	if ( ! $update || ! $new_parent || ! $user->exists() ) {
		return $data;
	}

	$current_parent = (int) get_post( $postarr['ID'] )->post_parent;

	if ( $new_parent === $current_parent || can_upload_without_grant( $user ) || user_can( $user, 'edit_post', $new_parent ) ) {
		return $data;
	}

	$data['post_parent'] = $current_parent;

	return $data;
}
