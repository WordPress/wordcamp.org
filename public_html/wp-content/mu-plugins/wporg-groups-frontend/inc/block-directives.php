<?php
/**
 * Interactivity API directives on group sites come from block render code,
 * not from a block's saved markup or attributes.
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
				if ( is_string( $value ) ) {
					$value = remove_directives( $value );
				}
			}
		);
	}

	return $parsed_block;
}

/**
 * Remove `data-wp-*` attributes from every tag in an HTML string.
 *
 * @param string $html Markup.
 *
 * @return string
 */
function remove_directives( string $html ): string {
	if ( false === stripos( $html, 'data-wp-' ) ) {
		return $html;
	}

	$tags = new \WP_HTML_Tag_Processor( $html );

	while ( $tags->next_tag() ) {
		foreach ( (array) $tags->get_attribute_names_with_prefix( 'data-wp-' ) as $name ) {
			$tags->remove_attribute( $name );
		}
	}

	return $tags->get_updated_html();
}
