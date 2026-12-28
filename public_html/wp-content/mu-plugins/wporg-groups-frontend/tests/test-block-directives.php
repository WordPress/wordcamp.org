<?php

namespace WordCamp\Groups\Tests;

defined( 'WPINC' ) || die();

require_once __DIR__ . '/class-groups-testcase.php';

/**
 * Covers `inc/block-directives.php`.
 *
 * @group groups
 */
class Test_Groups_Block_Directives extends Groups_TestCase {

	const BLOCK = 'wporg-groups-test/rendered-directives';
	const URL   = 'https://example.org/data-wp-context/';

	/**
	 * Registers a block that adds its own directive, and prints its settings.
	 */
	public function set_up() {
		parent::set_up();

		register_block_type(
			self::BLOCK,
			array(
				'attributes'      => array(
					'url'   => array( 'type' => 'string' ),
					'items' => array( 'type' => 'array' ),
				),
				'render_callback' => static fn( $attributes ) => sprintf(
					'<a data-wp-interactive="wporg/test" href="%s">%s</a>',
					esc_url( $attributes['url'] ),
					$attributes['items'][0]['html']
				),
			)
		);
	}

	/**
	 * Unregisters the test block.
	 */
	public function tear_down() {
		unregister_block_type( self::BLOCK );
		kses_remove_filters();
		_wp_footnotes_remove_filters();

		parent::tear_down();
	}

	/**
	 * A page prints the directives its blocks add, and none from the HTML stored in any of its fields.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $filtered Whether KSES ran on save. If not, the content is from before saving cleaned it.
	 */
	public function test_stored_html_has_no_directives( bool $filtered ) {
		if ( $filtered ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
			kses_init_filters();
			_wp_footnotes_kses_init_filters();
		} else {
			kses_remove_filters();
			_wp_footnotes_remove_filters();
		}

		$pattern = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_content' => '<!-- wp:paragraph --><p>' . $this->stored( 'pattern' ) . '</p><!-- /wp:paragraph -->',
			)
		);
		$image   = self::factory()->attachment->create_object(
			'image.jpg',
			0,
			array(
				'post_mime_type' => 'image/jpeg',
				'post_excerpt'   => $this->stored( 'gallery' ),
			)
		);
		$block   = array(
			'blockName'    => self::BLOCK,
			'attrs'        => array(
				'url'   => self::URL,
				'items' => array( array( 'html' => $this->stored( 'attribute' ) ) ),
			),
			'innerContent' => array(),
		);
		$content = array(
			$this->stored( 'classic' ),
			'<!-- wp:paragraph --><p id="wp-interactivity-data">' . $this->stored( 'paragraph' ) . '</p><!-- /wp:paragraph -->',
			serialize_block( $block ),
			'<!-- wp:block {"ref":' . $pattern . '} /-->',
			'<!-- wp:latest-posts {"displayPostContent":true} /-->',
			'<!-- wp:post-excerpt {"anchor":"wp-script-module-data-@wordpress/interactivity"} /-->',
			'<!-- wp:footnotes /-->',
			'[gallery ids="' . $image . '"]',
			'[caption id="wp-interactivity-data" width="100"]<img src="a.jpg" />Caption[/caption]',
			// The calendar renders its inner blocks itself, and prints them through KSES.
			'<!-- wp:query {"query":{"postType":"gatherpress_event"}} --><div><!-- wp:gatherpress/calendar --><!-- wp:gatherpress/calendar-week --><!-- wp:gatherpress/calendar-day -->' .
				'<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"gatherpress/calendar-day"}}}} --><p data-stored="calendar" data-wp-init="actions.go"></p><!-- /wp:paragraph -->' .
				'<!-- /wp:gatherpress/calendar-day --><!-- /wp:gatherpress/calendar-week --><!-- /wp:gatherpress/calendar --></div><!-- /wp:query -->',
			// Browsers read tags here that the tag processor takes for text.
			'<p><math><title /></math>' . $this->stored( 'mathml' ) . '</p>',
		);

		if ( $filtered ) {
			// Only KSES can catch the first, and only KSES repairs the second. Some versions drop it, so it has no closing tag.
			$content[] = '<p><math><title /></math><b id="wp-interactivity-data">B</b></p>';
			$content[] = '<span<i data-wp-init="actions.go">Malformed';
		}

		$post = self::factory()->post->create_and_get(
			array(
				'post_content' => wp_slash( implode( "\n", $content ) ),
				'post_excerpt' => $this->stored( 'excerpt' ),
				'meta_input'   => array(
					'footnotes' => wp_slash( wp_json_encode( array(
						array(
							'id' => 'wp-interactivity-data', 'content' => $this->stored( 'footnote' ),
						),
					) ) ),
				),
			)
		);

		foreach ( array( $post->post_content, $post->post_excerpt, $post->footnotes ) as $value ) {
			$this->assertSame( ! $filtered, str_contains( $value, 'data-wp-init' ) );
		}

		$this->go_to( '?p=' . $post->ID );
		$html   = apply_filters( 'the_content', $post->post_content );
		$tags   = \WP_HTML_Processor::create_fragment( $html );
		$stored = array();

		while ( $tags->next_tag() ) {
			$stored[] = $tags->get_attribute( 'data-stored' );
			$this->assertNotSame( 'actions.go', $tags->get_attribute( 'data-wp-init' ), 'Directive in: ' . $tags->get_attribute( 'data-stored' ) );
			$this->assertDoesNotMatchRegularExpression( '/^wp-(script-module-data-|interactivity-data)/', (string) $tags->get_attribute( 'id' ) );
		}

		$this->assertNull( $tags->get_last_error() );
		$this->assertEqualsCanonicalizing(
			array( 'attribute', 'calendar', 'classic', 'excerpt', 'footnote', 'gallery', 'mathml', 'paragraph', 'pattern' ),
			array_values( array_unique( array_filter( $stored ) ) )
		);
		$this->assertStringContainsString( 'data-wp-interactive="wporg/test"', $html );
		$this->assertStringContainsString( 'data-wp-interactive="gatherpress/calendar-day"', $html );
		$this->assertStringContainsString( 'href="' . self::URL . '"', $html );
	}

	/**
	 * HTML with a directive, and an attribute that stays.
	 */
	private function stored( string $name ): string {
		return sprintf( '<em data-stored="%s" data-wp-init="actions.go">Text</em>', $name );
	}
}
