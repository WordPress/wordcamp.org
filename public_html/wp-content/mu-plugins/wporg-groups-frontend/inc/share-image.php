<?php
/**
 * The link preview image for pages that aren't a single post or event.
 *
 * Jetpack generates one from the group's logo and name, which crops the logo
 * and drops characters its font doesn't have, such as Japanese.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Share_Image;

use function WordCamp\Groups\Frontend\REST\get_cover_image_id;

defined( 'WPINC' ) || die();

/** Registers the image filter. */
function bootstrap(): void {
	add_filter( 'jetpack_og_default_site_image', __NAMESPACE__ . '\use_cover_image' );
}

/**
 * Use the group's cover, if it has one, in place of Jetpack's generated image.
 *
 * @param array $image Image to use in place of Jetpack's, empty for none.
 *
 * @return array
 */
function use_cover_image( $image ) {
	$cover_id = get_cover_image_id();
	// Core reads an ID of 0 as the current post.
	$cover = $cover_id ? wp_get_attachment_image_src( $cover_id, 'large' ) : false;

	if ( ! $cover ) {
		return $image;
	}

	return array(
		'src'    => $cover[0],
		'width'  => $cover[1],
		'height' => $cover[2],
	);
}
