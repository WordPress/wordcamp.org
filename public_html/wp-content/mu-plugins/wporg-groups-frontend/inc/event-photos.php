<?php
/**
 * Photos uploaded to a past event (#2469).
 *
 * Organizers and the event's hosts add photos to the group site's media
 * library, so they count toward its upload space. Each is attached to the
 * event and marked with the date it's from: a recurrence ID for a series, or
 * `''` for a plain event. The mark is also what tells an event photo from a
 * featured image attached to the same event.
 *
 * Media library files can be opened by their URL, so only people whose photos
 * need no approval can upload here.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Event_Photos;

use GatherPress\Core\Event\Event;
use GdImage;
use Imagick;
use ImagickException;
use WordPressdotorg\GatherPress_Recurring_Events\Occurrences;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function WordCamp\Groups\Frontend\Capabilities\current_user_can_manage_events;
use function WordCamp\Groups\Frontend\Event_Hosts\get_event_hosts;
use function WordCamp\Groups\Frontend\Event_Resources\resolve_date;
use function WordCamp\Groups\Frontend\REST\current_user_can_edit_event;

use const WordCamp\Groups\Frontend\REST\NAMESPACE_V1;

defined( 'WPINC' ) || die();

/**
 * Attachment meta marking an event photo, holding the date it's from.
 */
const DATE_META_KEY = '_event_photo_date';

/**
 * Largest photo accepted, in bytes. The network's own limit applies if lower.
 */
const MAX_FILE_SIZE = 10 * MB_IN_BYTES;

/**
 * Largest photo accepted, in pixels, so decoding one can't run out of memory.
 */
const MAX_PIXELS = 50000000;

/**
 * Accepted types, and the extension each is saved with.
 */
const MIME_TYPES = array(
	'image/jpeg' => 'jpg',
	'image/png'  => 'png',
	'image/webp' => 'webp',
);

/** Register hooks. */
function bootstrap(): void {
	add_action( 'rest_api_init', __NAMESPACE__ . '\register_routes' );
}

/** Register the upload and removal routes. */
function register_routes(): void {
	register_rest_route(
		NAMESPACE_V1,
		'/event/(?P<id>\d+)/photos',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\upload_photo',
			'permission_callback' => __NAMESPACE__ . '\photo_permissions_check',
			'args'                => array(
				// Which date of a series the photo is from.
				'recurrence_id' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);

	register_rest_route(
		NAMESPACE_V1,
		'/event/(?P<id>\d+)/photos/(?P<photo_id>\d+)',
		array(
			'methods'             => WP_REST_Server::DELETABLE,
			'callback'            => __NAMESPACE__ . '\remove_photo',
			'permission_callback' => __NAMESPACE__ . '\photo_permissions_check',
		)
	);
}

/**
 * The permission check of both routes.
 *
 * @param WP_REST_Request $request The request.
 */
function photo_permissions_check( WP_REST_Request $request ): bool {
	return current_user_can_manage_photos( (int) $request->get_param( 'id' ) );
}

/**
 * Who may add photos without approval, and remove any of them: whoever can edit
 * the event, and its hosts.
 *
 * Hosting grants no capability (see `event-hosts.php`), so hosts are checked
 * here. They have to still be members of the group.
 *
 * @param int $event_id Event post ID.
 */
function current_user_can_manage_photos( int $event_id ): bool {
	if ( ! is_user_logged_in() || Event::POST_TYPE !== get_post_type( $event_id ) ) {
		return false;
	}

	if ( current_user_can_manage_events() && current_user_can_edit_event( $event_id ) ) {
		return true;
	}

	return is_user_member_of_blog()
		&& in_array( get_current_user_id(), wp_list_pluck( get_event_hosts( $event_id ), 'ID' ), true );
}

/**
 * POST /event/{id}/photos
 *
 * Adds one photo, sent as the `photo` file field.
 *
 * @param WP_REST_Request $request The upload request.
 * @return WP_REST_Response|WP_Error
 */
function upload_photo( WP_REST_Request $request ) {
	$event_id = (int) $request->get_param( 'id' );
	$date     = get_past_date( $event_id, (string) $request->get_param( 'recurrence_id' ) );

	if ( is_wp_error( $date ) ) {
		return $date;
	}

	$file = $request->get_file_params()['photo'] ?? array();
	$mime = validate_file( $file );

	if ( is_wp_error( $mime ) ) {
		return $mime;
	}

	// Before the file reaches the uploads folder, so no copy keeps the metadata.
	$stripped = strip_metadata( $file['tmp_name'], $mime );

	if ( is_wp_error( $stripped ) ) {
		return $stripped;
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$name = pathinfo( sanitize_file_name( $file['name'] ?? '' ), PATHINFO_FILENAME );

	$attachment_id = media_handle_sideload(
		array(
			'name'     => ( $name ? $name : 'event-photo' ) . '.' . MIME_TYPES[ $mime ],
			'tmp_name' => $file['tmp_name'],
		),
		$event_id,
		null,
		array( 'meta_input' => array( DATE_META_KEY => $date ) )
	);

	if ( is_wp_error( $attachment_id ) ) {
		$attachment_id->add_data( array( 'status' => 500 ) );

		return $attachment_id;
	}

	return new WP_REST_Response(
		array(
			'id'  => $attachment_id,
			'url' => wp_get_attachment_url( $attachment_id ),
		),
		201
	);
}

/**
 * DELETE /event/{id}/photos/{photo_id}
 *
 * Deletes the photo and its files, which frees the group's upload space. Only
 * the event's own photos: not its featured image, or anything else attached.
 *
 * @param WP_REST_Request $request The removal request.
 * @return WP_REST_Response|WP_Error
 */
function remove_photo( WP_REST_Request $request ) {
	$event_id = (int) $request->get_param( 'id' );
	$photo_id = (int) $request->get_param( 'photo_id' );

	if ( 'attachment' !== get_post_type( $photo_id )
		|| wp_get_post_parent_id( $photo_id ) !== $event_id
		|| ! metadata_exists( 'post', $photo_id, DATE_META_KEY )
	) {
		return new WP_Error( 'wporg_groups_photo_not_found', __( 'That photo isn’t on this event.', 'wordcamporg' ), array( 'status' => 404 ) );
	}

	if ( ! wp_delete_attachment( $photo_id, true ) ) {
		return new WP_Error( 'wporg_groups_photo_not_removed', __( 'The photo could not be removed.', 'wordcamporg' ), array( 'status' => 500 ) );
	}

	return new WP_REST_Response( array( 'id' => $photo_id ) );
}

/**
 * The date a photo is for, as long as that date has happened.
 *
 * @param int    $event_id      Event post ID.
 * @param string $recurrence_id Recurrence ID the request names, if any.
 * @return string|WP_Error Recurrence ID, `''` for a plain event.
 */
function get_past_date( int $event_id, string $recurrence_id ) {
	$error = new WP_Error(
		'wporg_groups_event_not_past',
		__( 'Photos can be added once the event has taken place.', 'wordcamporg' ),
		array( 'status' => 400 )
	);

	$date = resolve_date( $event_id, $recurrence_id );

	if ( 'publish' !== get_post_status( $event_id ) || null === $date ) {
		return $error;
	}

	if ( '' === $date ) {
		return ( new Event( $event_id ) )->has_event_past() ? $date : $error;
	}

	$occurrence = Occurrences::get( $event_id, $date );

	if ( 'cancelled' === $occurrence->status || $occurrence->datetime_end_gmt >= current_time( 'mysql', true ) ) {
		return $error;
	}

	return $date;
}

/**
 * The photos to show on an event's page, oldest upload first.
 *
 * Only once the event has ended, and not behind its password. On a series,
 * both the photos and whether it has ended are those of the date being viewed.
 *
 * @param int $event_id Event post ID.
 * @return int[] Attachment IDs.
 */
function get_photos_to_show( int $event_id ): array {
	if ( ! $event_id || Event::POST_TYPE !== get_post_type( $event_id ) || post_password_required( $event_id ) ) {
		return array();
	}

	$date = resolve_date( $event_id, (string) apply_filters( 'wporg_groups_frontend_current_recurrence_id', '', $event_id ) );

	if ( null === $date || ! ( new Event( $event_id ) )->has_event_past() ) {
		return array();
	}

	return get_posts(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image',
			'post_parent'    => $event_id,
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
			'meta_query'     => array(
				array(
					'key'   => DATE_META_KEY,
					'value' => $date,
				),
			),
		)
	);
}

/**
 * Check an uploaded file's size and type, and that the group has room for it.
 *
 * Core only hooks its upload space check up in wp-admin, so it's repeated here.
 *
 * @param array $file One entry of the request's file params.
 * @return string|WP_Error The file's MIME type.
 */
function validate_file( array $file ) {
	$path  = $file['tmp_name'] ?? '';
	$error = $file['error'] ?? UPLOAD_ERR_OK;

	if ( in_array( $error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
		return new WP_Error( 'wporg_groups_photo_too_large', __( 'That photo is too large.', 'wordcamporg' ), array( 'status' => 413 ) );
	}

	if ( UPLOAD_ERR_OK !== $error || ! is_string( $path ) || ! is_file( $path ) ) {
		return new WP_Error( 'wporg_groups_photo_missing', __( 'No photo was received.', 'wordcamporg' ), array( 'status' => 400 ) );
	}

	$size = (int) filesize( $path );

	if ( ! get_site_option( 'upload_space_check_disabled' ) && get_upload_space_available() < $size ) {
		return new WP_Error(
			'wporg_groups_no_upload_space',
			__( 'This group doesn’t have enough upload space left for that photo.', 'wordcamporg' ),
			array( 'status' => 400 )
		);
	}

	$max_size = min( MAX_FILE_SIZE, wp_max_upload_size() );

	if ( $size > $max_size ) {
		return new WP_Error(
			'wporg_groups_photo_too_large',
			/* translators: %s: File size, e.g. "10 MB". */
			sprintf( __( 'Photos can be up to %s each.', 'wordcamporg' ), size_format( $max_size ) ),
			array( 'status' => 413 )
		);
	}

	// Read from the file's contents: its name and declared type can say anything.
	// Under 12 bytes, core's check logs a notice instead of just saying no.
	$mime = $size < 12 ? '' : (string) wp_get_image_mime( $path );

	if ( ! isset( MIME_TYPES[ $mime ] ) ) {
		return new WP_Error(
			'wporg_groups_photo_type',
			__( 'Photos need to be JPEG, PNG or WebP files.', 'wordcamporg' ),
			array( 'status' => 415 )
		);
	}

	$dimensions = wp_getimagesize( $path );

	if ( $dimensions && $dimensions[0] * $dimensions[1] > MAX_PIXELS ) {
		return new WP_Error( 'wporg_groups_photo_too_large', __( 'That photo’s dimensions are too large.', 'wordcamporg' ), array( 'status' => 413 ) );
	}

	return $mime;
}

/**
 * Rewrite a photo without its metadata, turned the way it was meant to be seen.
 *
 * A phone photo records where it was taken, and core keeps that in the original
 * and in the sizes it makes.
 *
 * @param string $path File to rewrite in place.
 * @param string $mime One of the `MIME_TYPES`.
 * @return true|WP_Error
 */
function strip_metadata( string $path, string $mime ) {
	wp_raise_memory_limit( 'image' );

	$stripped = class_exists( Imagick::class )
		? strip_with_imagick( $path )
		: strip_with_gd( $path, $mime );

	if ( ! $stripped ) {
		return new WP_Error(
			'wporg_groups_photo_unreadable',
			__( 'That photo couldn’t be processed. Try saving it again as a JPEG.', 'wordcamporg' ),
			array( 'status' => 400 )
		);
	}

	clearstatcache( true, $path );

	return true;
}

/**
 * Strip with Imagick, which keeps the color profile.
 *
 * @param string $path File to rewrite in place.
 */
function strip_with_imagick( string $path ): bool {
	try {
		$image = new Imagick( $path );

		switch ( $image->getImageOrientation() ) {
			case Imagick::ORIENTATION_TOPRIGHT:
				$image->flopImage();
				break;
			case Imagick::ORIENTATION_BOTTOMRIGHT:
				$image->rotateImage( 'none', 180 );
				break;
			case Imagick::ORIENTATION_BOTTOMLEFT:
				$image->flipImage();
				break;
			case Imagick::ORIENTATION_LEFTTOP:
				$image->transposeImage();
				break;
			case Imagick::ORIENTATION_RIGHTTOP:
				$image->rotateImage( 'none', 90 );
				break;
			case Imagick::ORIENTATION_RIGHTBOTTOM:
				$image->transverseImage();
				break;
			case Imagick::ORIENTATION_LEFTBOTTOM:
				$image->rotateImage( 'none', 270 );
				break;
		}

		$image->setImageOrientation( Imagick::ORIENTATION_TOPLEFT );
		$image->setImagePage( 0, 0, 0, 0 );

		$profiles = $image->getImageProfiles( 'icc', true );
		$image->stripImage();

		if ( ! empty( $profiles['icc'] ) ) {
			$image->profileImage( 'icc', $profiles['icc'] );
		}

		$written = $image->writeImage( $path );
		$image->clear();

		return $written;
	} catch ( ImagickException $exception ) {
		return false;
	}
}

/**
 * Strip with GD, which writes pixels and nothing else.
 *
 * @param string $path File to rewrite in place.
 * @param string $mime One of the `MIME_TYPES`.
 */
function strip_with_gd( string $path, string $mime ): bool {
	// GD warns as well as returning false on a damaged file.
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	$image = @imagecreatefromstring( (string) file_get_contents( $path ) );

	if ( ! $image ) {
		return false;
	}

	if ( 'image/jpeg' === $mime ) {
		$image = orient_with_gd( $image, $path );

		return imagejpeg( $image, $path, 90 );
	}

	imagepalettetotruecolor( $image );
	imagesavealpha( $image, true );

	return 'image/png' === $mime ? imagepng( $image, $path ) : imagewebp( $image, $path, 90 );
}

/**
 * Turn a JPEG's pixels to match its EXIF orientation.
 *
 * @param GdImage $image Decoded image.
 * @param string  $path  File it came from.
 */
function orient_with_gd( GdImage $image, string $path ): GdImage {
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Warns on malformed EXIF.
	$exif        = function_exists( 'exif_read_data' ) ? @exif_read_data( $path ) : false;
	$orientation = (int) ( $exif['Orientation'] ?? 1 );

	// `imagerotate()` turns counter-clockwise.
	$angle = array(
		3 => 180,
		5 => 270,
		6 => 270,
		7 => 90,
		8 => 90,
	)[ $orientation ] ?? 0;

	if ( $angle ) {
		$image = imagerotate( $image, $angle, 0 );
	}

	if ( in_array( $orientation, array( 2, 5, 7 ), true ) ) {
		imageflip( $image, IMG_FLIP_HORIZONTAL );
	} elseif ( 4 === $orientation ) {
		imageflip( $image, IMG_FLIP_VERTICAL );
	}

	return $image;
}
