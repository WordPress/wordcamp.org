<?php

namespace WordCamp\Tests;

use WP_Block;
use WP_Block_Type_Registry;
use WP_UnitTestCase;

defined( 'WPINC' ) || die();

require_once dirname( __DIR__ ) . '/blocks/source/blocks/session-date/controller.php';

/**
 * Tests for the date format the Session Date & Time block renders.
 *
 * @group blocks
 */
class Test_Session_Date_Block extends WP_UnitTestCase {
	/**
	 * The session the block renders for.
	 *
	 * @var int
	 */
	protected $session_id;

	/**
	 * Register the block, so that rendering it resolves its context.
	 */
	public static function wpSetUpBeforeClass(): void {
		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( 'wordcamp/session-date' ) ) {
			\WordCamp\Blocks\SessionDate\init();
		}
	}

	/**
	 * Create a session with a start time.
	 */
	public function set_up() {
		parent::set_up();

		update_option( 'timezone_string', 'UTC' );

		$this->session_id = self::factory()->post->create( array( 'post_type' => 'wcb_session' ) );
		update_post_meta( $this->session_id, '_wcpt_session_time', 1700000000 );
	}

	/**
	 * Render the block for the test session.
	 *
	 * @param array $attributes Block attributes.
	 *
	 * @return string
	 */
	protected function render( array $attributes ): string {
		$block = new WP_Block(
			array(
				'blockName' => 'wordcamp/session-date',
				'attrs'     => $attributes,
			),
			array( 'postId' => $this->session_id )
		);

		return $block->render();
	}

	/**
	 * A custom format string is rendered as given.
	 */
	public function test_custom_format() {
		$output = $this->render( array(
			'format'       => 'Y-m-d \a\t H:i',
			'showTimezone' => false,
		) );

		$this->assertStringContainsString( '>2023-11-14 at 22:13</time>', $output );
	}

	/**
	 * An emptied custom format falls back to the default instead of printing nothing.
	 */
	public function test_empty_format_uses_default() {
		$output = $this->render( array(
			'format'       => '',
			'showTimezone' => false,
		) );

		$this->assertStringContainsString( '>November 14, 2023 10:13 pm</time>', $output );
	}
}
