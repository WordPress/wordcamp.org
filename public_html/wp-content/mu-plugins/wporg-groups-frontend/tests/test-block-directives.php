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

	/**
	 * Fields that blocks and shortcodes print are cleaned, including values stored before saving cleaned them.
	 *
	 * @dataProvider data_stored_fields
	 *
	 * @param string $field   Post field or meta key to store the HTML in.
	 * @param string $content Content that prints the field. `%d` is the post's ID.
	 */
	public function test_stored_fields_render_without_directives( string $field, string $content ) {
		global $wpdb;

		$html    = '<em class="note" data-note="kept" data-wp-init="actions.go">Stored</em>';
		$post_id = self::factory()->post->create( array( 'post_excerpt' => 'Excerpt' ) );

		if ( 'caption' === $field ) {
			$post_id = self::factory()->attachment->create_object(
				'image.jpg',
				$post_id,
				array( 'post_mime_type' => 'image/jpeg' )
			);
		}

		// Straight to the database, so only rendering can clean it.
		if ( 'footnotes' === $field ) {
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $post_id,
					'meta_key'   => 'footnotes',
					'meta_value' => $this->footnotes( $html ),
				)
			);
			wp_cache_delete( $post_id, 'post_meta' );
		} else {
			$wpdb->update( $wpdb->posts, array( 'post_excerpt' => $html ), array( 'ID' => $post_id ) );
			clean_post_cache( $post_id );
		}

		$this->go_to( '?p=' . $post_id );
		$output = apply_filters( 'the_content', sprintf( $content, $post_id ) );

		$this->assertStringContainsString( 'data-note="kept"', $output );
		$this->assertStringContainsString( 'Stored', $output );
		$this->assertStringNotContainsString( 'data-wp-init', $output );
	}

	/**
	 * Data provider.
	 */
	public function data_stored_fields(): array {
		return array(
			'footnotes'            => array( 'footnotes', '<!-- wp:footnotes /-->' ),
			'latest posts excerpt' => array( 'excerpt', '<!-- wp:latest-posts {"displayPostContent":true} /-->' ),
			'gallery caption'      => array( 'caption', '[gallery ids="%d"]' ),
		);
	}

	/**
	 * Saving drops directives and keeps other data attributes.
	 */
	public function test_saving_drops_directives() {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		kses_init();

		$html    = '<em data-note="kept" DATA-WP-INIT="actions.go">Stored</em>';
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => $author,
				'post_content' => '<!-- wp:footnotes /-->' . $html,
				'post_excerpt' => $html,
				'meta_input'   => array( 'footnotes' => wp_slash( $this->footnotes( $html ) ) ),
			)
		);
		$post    = get_post( $post_id );

		foreach ( array( $post->post_content, $post->post_excerpt, get_post_meta( $post_id, 'footnotes', true ) ) as $saved ) {
			$this->assertStringContainsString( 'data-note=', $saved );
			$this->assertStringNotContainsStringIgnoringCase( 'data-wp-', $saved );
		}
	}

	/**
	 * KSES repairs malformed tags, and the repaired tags have no directives either.
	 */
	public function test_malformed_tags_are_cleaned() {
		$html = wp_kses_post( '<b" data-wp-init="actions.go">One</b> <span<i data-wp-init="actions.go">Two</i>' );

		$this->assertStringContainsString( '<b>One</b>', $html );
		$this->assertStringContainsString( 'Two', $html );
		$this->assertStringNotContainsString( 'data-wp-init', $html );
	}

	/**
	 * Markup that browsers and the tag processor parse differently is cleaned, and text looks the same.
	 */
	public function test_markup_hidden_from_the_tag_processor_is_cleaned() {
		$html = wp_kses_post( '<p><math><title /></math><em data-wp-init="actions.go">Hidden</em></p><code>data-wp-init</code>' );
		$tags = \WP_HTML_Processor::create_fragment( $html );

		while ( $tags->next_tag() ) {
			$this->assertEmpty( $tags->get_attribute_names_with_prefix( 'data-wp-' ) );
		}

		$this->assertNull( $tags->get_last_error() );
		$this->assertStringContainsString( '<code>data-wp-init</code>', html_entity_decode( $html ) );
	}

	/**
	 * Saved content can't use the IDs the Interactivity API finds its data by.
	 *
	 * @dataProvider data_reserved_ids
	 *
	 * @param string $html Markup with a reserved ID.
	 */
	public function test_reserved_ids_are_removed( string $html ) {
		$tags = \WP_HTML_Processor::create_fragment( do_blocks( wp_kses_post( $html ) ) );
		$ids  = array();

		while ( $tags->next_tag() ) {
			$ids[] = $tags->get_attribute( 'id' );
		}

		$this->assertNull( $tags->get_last_error() );
		$this->assertSame( array( 'kept' ), array_values( array_filter( $ids ) ) );
	}

	/**
	 * Data provider.
	 */
	public function data_reserved_ids(): array {
		return array(
			'plain'        => array( '<p id="kept">A</p><p id="wp-script-module-data-@wordpress/interactivity">B</p>' ),
			'older name'   => array( '<p id="kept">A</p><p id="wp-interactivity-data">B</p>' ),
			'encoded'      => array( '<p id="kept">A</p><p id="wp&#45;interactivity-data">B</p>' ),
			'after MathML' => array( '<p id="kept">A<math><title /></math><b id="wp-interactivity-data">B</b></p>' ),
		);
	}

	/**
	 * Block and shortcode settings can't set those IDs either.
	 */
	public function test_reserved_ids_from_settings_are_removed() {
		$post_id = self::factory()->post->create( array( 'post_excerpt' => 'Stored excerpt' ) );
		update_post_meta( $post_id, 'footnotes', wp_slash( '[{"id":"wp-interactivity-data","content":"Stored footnote"}]' ) );

		$this->go_to( '?p=' . $post_id );
		$html = apply_filters(
			'the_content',
			'<!-- wp:post-excerpt {"anchor":"wp-script-module-data-@wordpress/interactivity"} /--><!-- wp:footnotes /-->' .
			'[caption id="wp-interactivity-data" width="100"]<img src="a.jpg" />Stored caption[/caption]'
		);

		foreach ( array( 'Stored excerpt', 'Stored footnote', 'Stored caption' ) as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
		$this->assertDoesNotMatchRegularExpression( '/ id="wp-(script-module-data-|interactivity-data)/', $html );
	}

	/**
	 * Block settings that mention a directive keep their value.
	 */
	public function test_block_settings_keep_their_value() {
		$url   = 'https://example.org/data-wp-context/';
		$saved = wp_kses_post( '<!-- wp:navigation-link {"label":"Docs","url":"' . $url . '"} /-->' );
		$block = remove_saved_directives( parse_blocks( $saved )[0] );

		$this->assertSame( $url, $block['attrs']['url'] );
	}

	/**
	 * Inner blocks that a block renders itself are cleaned with it.
	 */
	public function test_directly_rendered_inner_blocks_are_cleaned() {
		$block = remove_saved_directives(
			parse_blocks( '<!-- wp:group --><div><!-- wp:paragraph --><p data-wp-init="actions.go">Inner</p><!-- /wp:paragraph --></div><!-- /wp:group -->' )[0]
		);
		$html  = ( new \WP_Block( $block['innerBlocks'][0] ) )->render();

		$this->assertStringContainsString( 'Inner', $html );
		$this->assertStringNotContainsString( 'data-wp-', $html );
	}

	/**
	 * GatherPress's calendar keeps the directives its blocks add, and none from saved content.
	 */
	public function test_calendar_keeps_its_own_directives() {
		$html = do_blocks(
			'<!-- wp:query {"queryId":1,"query":{"postType":"gatherpress_event","perPage":5}} --><div class="wp-block-query">' .
			'<!-- wp:gatherpress/calendar --><!-- wp:gatherpress/calendar-week --><!-- wp:gatherpress/calendar-day -->' .
			'<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"gatherpress/calendar-day"}}}} --><p data-note="kept" data-wp-init="actions.go"></p><!-- /wp:paragraph -->' .
			'<!-- /wp:gatherpress/calendar-day --><!-- /wp:gatherpress/calendar-week --><!-- /wp:gatherpress/calendar --></div><!-- /wp:query -->'
		);

		$this->assertStringContainsString( 'data-wp-interactive="gatherpress/calendar-day"', $html );
		$this->assertStringContainsString( 'data-note="kept"', $html );
		$this->assertStringNotContainsString( 'actions.go', $html );
	}

	/**
	 * One footnote, as the `footnotes` meta stores it.
	 */
	private function footnotes( string $html ): string {
		$footnote = array(
			'id'      => 'n1',
			'content' => $html,
		);

		return wp_json_encode( array( $footnote ) );
	}
}
