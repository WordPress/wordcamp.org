<?php
/**
 * Interactivity API directives on group sites come from block render code,
 * not from saved content: block markup and attributes, footnotes, excerpts,
 * captions, and anything else that is stored as HTML.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Block_Directives;

defined( 'WPINC' ) || die();

/**
 * Register hooks.
 */
function bootstrap(): void {
	add_filter( 'render_block_data', __NAMESPACE__ . '\remove_saved_directives' );

	// Runs when content is saved, and when a block prints a stored field through `wp_kses_post()`.
	add_filter( 'pre_kses', __NAMESPACE__ . '\remove_directives_before_kses', 20 );
	add_filter( 'wp_kses_allowed_html', __NAMESPACE__ . '\disallow_reserved_ids', PHP_INT_MAX, 2 );

	// These print stored HTML without KSES.
	add_filter( 'get_the_excerpt', __NAMESPACE__ . '\remove_directives', PHP_INT_MAX );
	add_filter( 'do_shortcode_tag', __NAMESPACE__ . '\remove_directives', PHP_INT_MAX );

	// Block and shortcode settings, such as a block's anchor, can set an ID too.
	add_filter( 'render_block', __NAMESPACE__ . '\remove_reserved_ids', PHP_INT_MAX );
	add_filter( 'do_shortcode_tag', __NAMESPACE__ . '\remove_reserved_ids', PHP_INT_MAX );
}

/**
 * Remove directives from a block's saved markup and attributes before it renders.
 *
 * @param array $parsed_block The block about to render.
 *
 * @return array
 */
function remove_saved_directives( $parsed_block ) {
	if ( ! is_array( $parsed_block ) ) {
		return $parsed_block;
	}

	if ( isset( $parsed_block['innerHTML'] ) && is_string( $parsed_block['innerHTML'] ) ) {
		$parsed_block['innerHTML'] = remove_directives( $parsed_block['innerHTML'] );
	}

	if ( ! empty( $parsed_block['innerContent'] ) && is_array( $parsed_block['innerContent'] ) ) {
		foreach ( $parsed_block['innerContent'] as $index => $chunk ) {
			if ( is_string( $chunk ) ) {
				$parsed_block['innerContent'][ $index ] = remove_directives( $chunk );
			}
		}
	}

	if ( ! empty( $parsed_block['attrs'] ) && is_array( $parsed_block['attrs'] ) ) {
		array_walk_recursive(
			$parsed_block['attrs'],
			static function ( &$value ) {
				// Without a tag it's a plain value, such as a URL.
				if ( is_string( $value ) && str_contains( $value, '<' ) ) {
					$value = remove_directives( $value );
				}
			}
		);
	}

	// A block can render its inner blocks without this filter running for each of them.
	if ( ! empty( $parsed_block['innerBlocks'] ) && is_array( $parsed_block['innerBlocks'] ) ) {
		$parsed_block['innerBlocks'] = array_map( __FUNCTION__, $parsed_block['innerBlocks'] );
	}

	return $parsed_block;
}

/**
 * Remove directives from HTML that is about to go through KSES.
 *
 * @param mixed $html Markup.
 *
 * @return mixed
 */
function remove_directives_before_kses( $html ) {
	// Without a tag this is text, or the attributes a block prints on its own wrapper.
	if ( ! is_string( $html ) || ! str_contains( $html, '<' ) ) {
		return $html;
	}

	// GatherPress's calendar prints its rendered inner blocks through KSES. Their saved content is already clean.
	if ( 'gatherpress/calendar' === ( \WP_Block_Supports::$block_to_render['blockName'] ?? '' ) ) {
		return $html;
	}

	return remove_directives( $html );
}

/**
 * Remove `data-wp-*` attributes from an HTML string.
 *
 * @param mixed $html Markup. Filters can pass other types, which are returned as they are.
 *
 * @return mixed
 */
function remove_directives( $html ) {
	if ( ! is_string( $html ) || false === stripos( $html, 'data-wp-' ) ) {
		return $html;
	}

	$tags = new \WP_HTML_Tag_Processor( $html );

	while ( $tags->next_tag() ) {
		foreach ( (array) $tags->get_attribute_names_with_prefix( 'data-wp-' ) as $name ) {
			$tags->remove_attribute( $name );
		}
	}

	// What is left reads as text here, but a browser can parse it differently.
	// Encoded, it has the same value and can't be an attribute name. Block settings are JSON, the rest is HTML.
	$html = preg_replace_callback(
		'/<!--\s+wp:[^>]*-->/',
		static fn( $delimiter ) => preg_replace( '/(data)-(wp-)/i', '$1\\\\u002d$2', $delimiter[0] ),
		$tags->get_updated_html()
	);

	return preg_replace( '/(data)-(wp-)/i', '$1&#45;$2', $html );
}

/**
 * Remove the IDs the Interactivity API finds its data by from rendered HTML.
 *
 * @param mixed $html Markup. Filters can pass other types, which are returned as they are.
 *
 * @return mixed
 */
function remove_reserved_ids( $html ) {
	if ( ! is_string( $html ) || is_allowed_id( $html ) ) {
		return $html;
	}

	$tags = new \WP_HTML_Tag_Processor( $html );

	while ( $tags->next_tag() ) {
		if ( ! is_allowed_id( (string) $tags->get_attribute( 'id' ) ) ) {
			$tags->remove_attribute( 'id' );
		}
	}

	return $tags->get_updated_html();
}

/**
 * Have KSES check the IDs in post content.
 *
 * @param array        $tags    Allowed tags and their attributes.
 * @param string|array $context KSES context.
 *
 * @return array
 */
function disallow_reserved_ids( $tags, $context ) {
	static $checked = array( null, null );

	if ( 'post' !== $context || ! is_array( $tags ) ) {
		return $tags;
	}

	// KSES asks for the same list for every tag it reads.
	if ( $tags !== $checked[0] ) {
		$checked = array( $tags, $tags );

		foreach ( $tags as $tag => $attributes ) {
			if ( ! empty( $attributes['id'] ) ) {
				$checked[1][ $tag ]['id'] = array( 'value_callback' => __NAMESPACE__ . '\is_allowed_id' );
			}
		}
	}

	return $checked[1];
}

/**
 * Whether an ID, or any in a string of HTML, is free of the names the Interactivity API finds its data by.
 *
 * @param string $value ID or HTML.
 *
 * @return bool
 */
function is_allowed_id( $value ): bool {
	return ! preg_match( '/wp-(script-module-data-|interactivity-data)/', \WP_HTML_Decoder::decode_attribute( $value ) );
}
