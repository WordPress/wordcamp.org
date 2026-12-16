<?php

namespace WordCamp\Groups\Tests;

use function WordCamp\Groups\Frontend\Block_Directives\remove_saved_directives;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * Covers `inc/block-directives.php`.
 *
 * @group groups
 */
class Test_Groups_Block_Directives extends Groups_TestCase {

	const RENDERED_BLOCK = 'wporg-groups-test/rendered-directives';

	/**
	 * Registers a block whose render adds its own directives.
	 */
	public function set_up() {
		parent::set_up();

		register_block_type(
			self::RENDERED_BLOCK,
			array(
				'attributes'      => array( 'label' => array( 'type' => 'string' ) ),
				'render_callback' => static function ( $attributes ) {
					return sprintf(
						'<div data-wp-interactive="wporg/test" data-wp-context="%s">%s</div>',
						esc_attr( wp_json_encode( array( 'id' => 1 ) ) ),
						wp_kses_post( $attributes['label'] ?? '' )
					);
				},
			)
		);
	}

	/**
	 * Unregisters the test block.
	 */
	public function tear_down() {
		unregister_block_type( self::RENDERED_BLOCK );

		parent::tear_down();
	}

	/**
	 * Saved block markup renders without `data-wp-*` attributes, keeping everything else.
	 */
	public function test_saved_markup_renders_without_directives() {
		$html = do_blocks(
			'<!-- wp:paragraph --><p class="note" data-note="kept" data-wp-interactive="wporg/event-rsvp" data-wp-context=\'{"a":1}\' DATA-WP-INIT="actions.go" data-wp-on--click="actions.go">Text</p><!-- /wp:paragraph -->'
		);

		$this->assertStringNotContainsStringIgnoringCase( 'data-wp-', $html );
		$this->assertStringContainsString( 'class="note', $html );
		$this->assertStringContainsString( 'data-note="kept"', $html );
		$this->assertStringContainsString( '>Text</p>', $html );
	}

	/**
	 * Inner blocks and markup outside any block are covered too.
	 */
	public function test_nested_and_classic_markup_renders_without_directives() {
		$html = do_blocks(
			'<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p><span data-wp-init="actions.go">Nested</span></p><!-- /wp:paragraph --></div><!-- /wp:group -->' .
			'<p data-wp-interactive="wporg/event-rsvp">Classic</p>'
		);

		$this->assertStringNotContainsString( 'data-wp-', $html );
		$this->assertStringContainsString( 'Nested', $html );
		$this->assertStringContainsString( 'Classic', $html );
	}

	/**
	 * Synced patterns render their content through the same path.
	 */
	public function test_synced_pattern_renders_without_directives() {
		$pattern_id = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p data-wp-init="actions.go">Pattern</p><!-- /wp:paragraph -->',
			)
		);

		$html = do_blocks( '<!-- wp:block {"ref":' . $pattern_id . '} /-->' );

		$this->assertStringNotContainsString( 'data-wp-', $html );
		$this->assertStringContainsString( 'Pattern', $html );
	}

	/**
	 * A block's render code adds directives; attribute values it outputs don't.
	 */
	public function test_directives_added_by_render_code_are_kept() {
		$html = do_blocks(
			serialize_block(
				array(
					'blockName'    => self::RENDERED_BLOCK,
					'attrs'        => array( 'label' => '<span data-wp-init="actions.go">Label</span>' ),
					'innerBlocks'  => array(),
					'innerHTML'    => '',
					'innerContent' => array(),
				)
			)
		);

		$this->assertStringContainsString( 'data-wp-interactive="wporg/test"', $html );
		$this->assertStringContainsString( 'data-wp-context=', $html );
		$this->assertStringNotContainsString( 'data-wp-init', $html );
		$this->assertStringContainsString( 'Label', $html );
	}

	/**
	 * String attribute values are cleaned at any depth; other values are left alone.
	 */
	public function test_nested_attribute_values_are_cleaned() {
		$block = remove_saved_directives(
			array(
				'blockName'    => 'core/paragraph',
				'attrs'        => array(
					'count' => 3,
					'items' => array( array( 'html' => '<b data-wp-text="state.x">Bold</b>' ) ),
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '<p>Plain</p>',
				'innerContent' => array( '<p>Plain</p>', null ),
			)
		);

		$this->assertStringNotContainsString( 'data-wp-', $block['attrs']['items'][0]['html'] );
		$this->assertStringEndsWith( '>Bold</b>', $block['attrs']['items'][0]['html'] );
		$this->assertSame( 3, $block['attrs']['count'] );
		$this->assertSame( array( '<p>Plain</p>', null ), $block['innerContent'] );
	}
}
