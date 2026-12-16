<?php
namespace WordCamp\Blocks\MetaLink;

defined( 'WPINC' ) || die();

/**
 * Register block types and enqueue scripts.
 *
 * @return void
 */
function init() {
	register_block_type_from_metadata(
		__DIR__,
		array(
			'render_callback' => __NAMESPACE__ . '\render',
		)
	);
}
add_action( 'init', __NAMESPACE__ . '\init' );


/**
 * Renders the block on the server.
 *
 * @param array    $attributes Block attributes.
 * @param string   $content    Block default content.
 * @param WP_Block $block      Block instance.
 * @return string Returns an HTML link using the selected meta value as the URL.
 */
function render( $attributes, $content, $block ) {
	if ( ! isset( $block->context['postId'] ) ) {
		return '';
	}

	$post_ID = $block->context['postId'];
	$key     = $attributes['key'] ?? '';

	if ( ! in_array( $key, get_link_keys( get_post_type( $post_ID ) ), true ) ) {
		return '';
	}

	// A password-protected post withholds its content; its meta links must
	// follow the same gate rather than printing above the password form.
	if ( post_password_required( $post_ID ) ) {
		return '';
	}

	$url  = get_post_meta( $post_ID, $key, true );
	$text = $attributes['text'] ?? '';

	if ( ! $url ) {
		return '';
	}

	$classes = array_filter( array(
		isset( $attributes['textAlign'] ) ? 'has-text-align-' . $attributes['textAlign'] : false,
	) );
	$wrapper_attributes = get_block_wrapper_attributes( array( 'class' => implode( ' ', $classes ) ) );

	return sprintf(
		'<div %1$s><a href="%2$s">%3$s</a></div>',
		$wrapper_attributes,
		esc_url( $url ),
		wp_kses_post( $text )
	);
}

/**
 * The meta keys the block links to, for a post type.
 *
 * @param string|false $post_type The post type.
 * @return string[]
 */
function get_link_keys( $post_type ) {
	$keys = array(
		'wcb_session' => array( '_wcpt_session_slides', '_wcpt_session_video' ),
		'wcb_sponsor' => array( '_wcpt_sponsor_website' ),
	);

	return $keys[ (string) $post_type ] ?? array();
}

/**
 * Enable the meta-link block & variations.
 *
 * @param array $data
 * @return array
 */
function add_script_data( array $data ) {
	$data['meta-link'] = true;

	return $data;
}
add_filter( 'wordcamp_blocks_script_data', __NAMESPACE__ . '\add_script_data' );
