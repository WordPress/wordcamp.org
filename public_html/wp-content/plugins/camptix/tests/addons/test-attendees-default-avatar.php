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
	 *
	 * @dataProvider data_default_avatar
	 *
	 * @param string $value    Attribute value.
	 * @param string $expected Sanitized value.
	 */
	public function test_default_avatar_is_sanitized( $value, $expected ) {
		$this->assertSame( $expected, $this->sanitized( array( 'default_avatar' => $value ) ) );
	}

	/**
	 * Data provider for test_default_avatar_is_sanitized().
	 *
	 * @return array
	 */
	public static function data_default_avatar() {
		return array(
			'keyword'              => array( 'identicon', 'identicon' ),
			'initials keyword'     => array( 'initials', 'initials' ),
			'color keyword'        => array( 'color', 'color' ),
			'capitalized keyword'  => array( 'Identicon', 'identicon' ),
			'https URL'            => array( 'https://example.org/wapuu.png', 'https://example.org/wapuu.png' ),
			'http URL'             => array( 'http://example.org/wapuu.png', 'http://example.org/wapuu.png' ),
			'unknown word'         => array( 'wapuu', '' ),
			'broken image keyword' => array( '404', '' ),
			'URL without a scheme' => array( 'example.org/wapuu.png', '' ),
			'disallowed protocol'  => array( 'javascript:alert(1)', '' ),
		);
	}

	/**
	 * Without the attribute, the value is empty, so the site's setting is used.
	 */
	public function test_default_avatar_is_empty_when_not_set() {
		$this->assertSame( '', $this->sanitized( array() ) );
	}
}
