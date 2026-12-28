<?php

namespace WordCamp\RemoteCSS;
use WP_UnitTestCase;
use function WordCamp\Jetpack_Tweaks\sanitize_unsafe_css;

defined( 'WPINC' ) || die();

/**
 * Class Test_Synchronize_Remote_CSS
 *
 * @group remote-css
 */
class Test_Synchronize_Remote_CSS extends WP_UnitTestCase {
	/**
	 * Test that the sanitized css matches a known good version
	 *
	 * @covers \WordCamp\Jetpack_Tweaks\sanitize_unsafe_css()
	 */
	public function test_css_was_sanitized() {
		$unsanitized_css          = file_get_contents( __DIR__ . '/unsanitized.css' );
		$known_good_sanitized_css = file_get_contents( __DIR__ . '/sanitized.css'   );
		$maybe_sanitized_css      = sanitize_unsafe_css( $unsanitized_css );

		$this->assertSame( $known_good_sanitized_css, $maybe_sanitized_css );
	}
}
