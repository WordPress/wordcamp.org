<?php

defined( 'WPINC' ) || die();

/**
 * The default_avatar attribute of [camptix_attendees].
 *
 * @group camptix
 */
class Test_CampTix_Attendees_Default_Avatar extends WP_UnitTestCase {
	/**
	 * Run a value through the shortcode's sanitizing.
	 *
	 * @param array $attr Shortcode attributes.
	 *
	 * @return string
	 */
	protected function sanitized( $attr ) {
		require_once dirname( __DIR__, 2 ) . '/addons/shortcodes.php';

		return ( new CampTix_Addon_Shortcodes() )->sanitize_attendees_atts( $attr )['default_avatar'];
	}

	/**
	 * Keywords and web URLs are kept, anything else is dropped.
	 */
	public function test_default_avatar_is_sanitized() {
		$this->assertSame( '', $this->sanitized( array() ) );
		$this->assertSame( 'identicon', $this->sanitized( array( 'default_avatar' => 'identicon' ) ) );
		$this->assertSame(
			'https://example.org/wapuu.png',
			$this->sanitized( array( 'default_avatar' => 'https://example.org/wapuu.png' ) )
		);
		$this->assertSame( '', $this->sanitized( array( 'default_avatar' => 'javascript:alert(1)' ) ) );
	}
}
