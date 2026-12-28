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

use WP_Term;
use function WordCamp\Groups\Frontend\REST\get_cover_image_id;

defined( 'WPINC' ) || die();

/** Registers the image filter. */
function bootstrap(): void {
	add_filter( 'jetpack_og_default_site_image', __NAMESPACE__ . '\filter_site_image' );
}

/**
 * Use an event's photo on a topic page, and the group's cover elsewhere.
 *
 * Without either, Jetpack generates its own image.
 *
 * @param array $image Image to use in place of Jetpack's, empty for none.
 *
 * @return array
 */
function filter_site_image( $image ) {
	$image_ids = array( get_cover_image_id() );

	if ( is_tax( 'gatherpress_topic' ) ) {
		array_unshift( $image_ids, get_topic_image_id( get_queried_object() ) );
	}

	// Core reads an ID of 0 as the current post.
	foreach ( array_filter( $image_ids ) as $image_id ) {
		$source = wp_get_attachment_image_src( $image_id, 'large' );

		if ( $source ) {
			return array(
				'src'    => $source[0],
				'width'  => $source[1],
				'height' => $source[2],
			);
		}
	}

	return $image;
}

/**
 * The featured image of the topic's latest event that has one, or 0.
 *
 * @param WP_Term|null $topic Topic term.
 */
function get_topic_image_id( ?WP_Term $topic ): int {
	if ( ! $topic ) {
		return 0;
	}

	$events = get_posts(
		array(
			'post_type'    => 'gatherpress_event',
			'numberposts'  => 1,
			'fields'       => 'ids',
			'has_password' => false,
			'meta_key'     => '_thumbnail_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'tax_query'    => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => $topic->taxonomy,
					'terms'    => $topic->term_id,
				),
			),
		)
	);

	return $events ? (int) get_post_thumbnail_id( $events[0] ) : 0;
}
