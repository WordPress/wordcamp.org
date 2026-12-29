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
 * name the post in `post_id`. The modal can also ask for the details of their own uploads. While they
 * have it this way, they can only upload images and the media modal only lists their own uploads. They can
 * only attach those to their own WordCamp posts.
 */

namespace WordCamp\WCPT\Organizer_Featured_Image;

use WP_Post;

defined( 'WPINC' ) || die();

add_filter( 'user_has_cap', __NAMESPACE__ . '\allow_uploads_for_own_wordcamp', 10, 4 );
add_filter( 'ajax_query_attachments_args', __NAMESPACE__ . '\limit_media_library_to_own_uploads' );
add_filter( 'upload_mimes', __NAMESPACE__ . '\limit_upload_types_to_images', 10, 2 );
add_filter( 'wp_insert_attachment_data', __NAMESPACE__ . '\keep_uploads_on_own_wordcamps', 10, 4 );
add_filter( 'wp_insert_post_parent', __NAMESPACE__ . '\keep_wordcamp_parent', 10, 3 );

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
 * A WordCamp post of the user's own that lets them see the details of an attachment they uploaded.
 *
 * @param int      $attachment_id The attachment ID.
 * @param \WP_User $user          The user making the request.
 *
 * @return WP_Post|null
 */
function get_wordcamp_for_attachment( $attachment_id, $user ) {
	$attachment = $attachment_id ? get_post( $attachment_id ) : null;

	if ( ! $attachment || 'attachment' !== $attachment->post_type || ! $user->exists() || (int) $attachment->post_author !== $user->ID ) {
		return null;
	}

	$wordcamps = get_posts(
		array(
			'post_type'   => WCPT_POST_TYPE_ID,
			'post_status' => array_values( get_post_stati() ),
			'author'      => $user->ID,
			'numberposts' => -1,
		)
	);

	foreach ( $wordcamps as $wordcamp ) {
		if ( user_can( $user, 'edit_post', $wordcamp->ID ) ) {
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
 * Whether the current user is someone who can't upload without this feature.
 *
 * This is for saving posts, where `uploads_only_through_wordcamp()` doesn't work because `upload_files` isn't
 * needed. Code that runs without a user, like cron, isn't an organizer.
 *
 * @return bool
 */
function is_current_user_limited() {
	$user = wp_get_current_user();

	return $user->exists() && ! can_upload_without_grant( $user );
}

/**
 * Only let organizers attach their uploads to their own WordCamp posts.
 *
 * Core lets anyone who can edit an attachment change its parent, without checking the new one.
 *
 * @param array $data                Slashed, sanitized attachment data.
 * @param array $postarr             Slashed, sanitized attachment data, before processing.
 * @param array $unsanitized_postarr Slashed attachment data as passed to `wp_insert_post()`.
 * @param bool  $update              Whether an existing attachment is being updated.
 *
 * @return array
 */
function keep_uploads_on_own_wordcamps( $data, $postarr, $unsanitized_postarr, $update ) {
	$new_parent = (int) $data['post_parent'];

	// Detaching doesn't affect another post.
	if ( ! $update || ! $new_parent || ! is_current_user_limited() ) {
		return $data;
	}

	$current_parent = (int) get_post( $postarr['ID'] )->post_parent;
	$wordcamp       = get_post( $new_parent );
	$is_own         = $wordcamp && WCPT_POST_TYPE_ID === $wordcamp->post_type && get_current_user_id() === (int) $wordcamp->post_author;

	if ( $new_parent !== $current_parent && ! ( $is_own && current_user_can( 'edit_post', $new_parent ) ) ) {
		$data['post_parent'] = $current_parent;
	}

	return $data;
}

/**
 * Don't let organizers change the parent of a WordCamp post.
 *
 * WordCamp posts don't use one, but core moves a deleted post's attachments to its parent. So an organizer
 * could use it to get their uploads onto any post.
 *
 * @param int   $post_parent The new parent.
 * @param int   $post_id     The post being saved, or 0 for a new one.
 * @param array $new_postarr The data being saved.
 *
 * @return int
 */
function keep_wordcamp_parent( $post_parent, $post_id, $new_postarr ) {
	if ( ! $post_parent || WCPT_POST_TYPE_ID !== $new_postarr['post_type'] || ! is_current_user_limited() ) {
		return $post_parent;
	}

	return $post_id ? (int) get_post( $post_id )->post_parent : 0;
}
