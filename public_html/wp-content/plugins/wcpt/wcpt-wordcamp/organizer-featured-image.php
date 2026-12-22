<?php
/**
 * Let organizers set the featured image on their own WordCamp post.
 *
 * Organizers are added to Central as Contributors, and core only adds the Featured image box for users who
 * can `upload_files`. So organizers could fill out their WordCamp listing but never add its image, and a
 * wrangler had to add it by hand (#597).
 *
 * Their role stays the same. They get `upload_files` only for requests about a WordCamp post they can
 * already edit: its edit screen, and the media modal's upload and library requests, which name the post in
 * `post_id`. While they have it this way, they can only upload images and the media modal only lists their
 * own uploads.
 */

namespace WordCamp\WCPT\Organizer_Featured_Image;

use WP_Post;

defined( 'WPINC' ) || die();

add_filter( 'user_has_cap', __NAMESPACE__ . '\allow_uploads_for_own_wordcamp', 10, 4 );
add_filter( 'ajax_query_attachments_args', __NAMESPACE__ . '\limit_media_library_to_own_uploads' );
add_filter( 'upload_mimes', __NAMESPACE__ . '\limit_upload_types_to_images', 10, 2 );

/**
 * The WordCamp post the current admin request is about, if it's one this feature covers.
 *
 * @return WP_Post|null
 */
function get_wordcamp_from_request() {
	global $pagenow;

	if ( wp_is_serving_rest_request() ) {
		return null;
	}

	// phpcs:disable WordPress.Security.NonceVerification -- This only reads which post the request is about. Core checks the nonce and `edit_post` before it acts.
	switch ( $pagenow ) {
		case 'post.php':
			$post_id = $_GET['post'] ?? $_POST['post_ID'] ?? 0;
			break;

		case 'async-upload.php':
			$post_id = $_REQUEST['post_id'] ?? 0;
			break;

		case 'admin-ajax.php':
			$action  = $_REQUEST['action'] ?? '';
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
 * Give `upload_files` to someone working on a WordCamp post they can edit.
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

	$wordcamp = get_wordcamp_from_request();

	if ( ! $wordcamp ) {
		return $allcaps;
	}

	// `edit_post` runs this filter again, so don't let it recurse.
	$checking = true;
	$can_edit = user_can( $user, 'edit_post', $wordcamp->ID );
	$checking = false;

	if ( $can_edit ) {
		$allcaps['upload_files'] = true;
	}

	return $allcaps;
}

/**
 * Whether a user can upload only because of this feature.
 *
 * `WP_User::$allcaps` holds the capabilities from their role, before the `user_has_cap` filter.
 *
 * @param \WP_User|null $user Defaults to the current user.
 *
 * @return bool
 */
function uploads_only_through_wordcamp( $user = null ) {
	$user = $user ?? wp_get_current_user();

	return $user->exists() && empty( $user->allcaps['upload_files'] );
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
